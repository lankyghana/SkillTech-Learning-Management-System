<?php

namespace App\Services\Admin;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\PaymentAllocator;
use App\Support\Admin\Refused;
use App\Support\AuditTrail;
use App\Support\InstructorAlerts;
use App\Support\Payments\CourseLock;
use App\Support\Payments\PaidAmount;
use App\Support\Payments\PlatformCurrencyLock;
use App\Support\Payments\StudentPaymentLock;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Administrator changes to enrolments.
 *
 * Every method follows the payment rules: it takes the student's lock as the first statement of
 * its transaction (see StudentPaymentLock), finds rows by ordinary reads and locks them by key,
 * and never accepts a money amount: totals come from the course price and the successful
 * payments, exactly as payment fulfilment computes them. Every change is audited in the same
 * transaction.
 */
final class EnrollmentAdministration
{
    /** Allowed status moves: from => [to, ...]. Payment settlement moves pending to active by itself. */
    private const TRANSITIONS = [
        Enrollment::STATUS_PENDING => [Enrollment::STATUS_WITHDRAWN],
        Enrollment::STATUS_ACTIVE => [Enrollment::STATUS_WITHDRAWN, Enrollment::STATUS_COMPLETED],
        Enrollment::STATUS_WITHDRAWN => [Enrollment::STATUS_ACTIVE],
        Enrollment::STATUS_COMPLETED => [],
    ];

    /**
     * Enrol a student in a course. Prices come from the course; what was already paid is read
     * from successful payments. The student's account is activated unless it is restricted.
     */
    public function enrol(User $actor, int $studentId, string $courseId, ?CarbonInterface $deadline, string $reason): Enrollment
    {
        // The platform currency's lock row has to exist before any transaction takes the lock.
        PlatformCurrencyLock::ensureRow();

        $id = DB::transaction(function () use ($actor, $studentId, $courseId, $deadline, $reason) {
            $student = StudentPaymentLock::acquire($studentId)
                ?? throw (new ModelNotFoundException)->setModel(User::class, [$studentId]);

            if (! $student->isStudent()) {
                throw new Refused(422, 'NOT_A_STUDENT', 'Only student accounts can be enrolled.');
            }
            if ($student->isAccountRestricted()) {
                throw new Refused(422, 'ACCOUNT_RESTRICTED', 'This account is restricted and cannot be enrolled.');
            }

            // Shared lock on the platform currency, after the student's, held to the end of this
            // transaction: a platform currency change waits for this enrolment, and this enrolment
            // waits for a change in progress. See PlatformCurrencyLock.
            $platform = PlatformCurrencyLock::inForce(PlatformCurrencyLock::shared()) ?? '';

            // Shared lock on the course, after the platform currency's, held to the end of this
            // transaction: an edit of its price or currency waits for this enrolment, and this
            // enrolment is priced with what that edit wrote. See CourseLock.
            /** @var Course $course */
            $course = CourseLock::shared($courseId);
            if (! $course->published && $course->status !== 'published') {
                throw new Refused(422, 'COURSE_NOT_AVAILABLE', 'The course is not published, so students cannot be enrolled in it.');
            }

            $existing = DB::table('enrollments')
                ->where('student_id', $student->id)
                ->where('course_id', $course->id)
                ->first(['id', 'status']);
            if ($existing) {
                $withdrawn = ($existing->status ?? null) === Enrollment::STATUS_WITHDRAWN;

                throw new Refused(
                    409,
                    $withdrawn ? 'ENROLLMENT_WITHDRAWN' : 'ALREADY_ENROLLED',
                    $withdrawn
                        ? 'This student was withdrawn from the course. Reinstate that enrolment instead of creating a new one.'
                        : 'This student is already enrolled in the course.',
                    ['enrollment_id' => (string) $existing->id],
                );
            }

            // Same arithmetic as payment fulfilment: what is owed is the price less successful payments.
            $price = (float) $course->price;
            // Only payments in the course's currency: a payment in another currency never settles this price.
            // The platform currency is the one read under the lock above, not the cached setting.
            if (PaidAmount::currencyFor($course, null, $platform) === '') {
                throw new Refused(422, 'CURRENCY_NOT_CONFIGURED', 'The course has no currency and the platform has none configured, so what was paid cannot be compared with its price.');
            }
            $paid = PaidAmount::forCourse($student->id, $course, null, $platform);
            $balance = max(0.0, $price - $paid);

            // Without an explicit deadline the course start is used, but only while it is still ahead:
            // a deadline already in the past would lock the student out on their first request.
            $deadline ??= $course->start_date && $course->start_date->isFuture() ? $course->start_date : null;

            $enrollmentId = (string) Str::uuid();
            DB::table('enrollments')->insert([
                'id' => $enrollmentId,
                'student_id' => $student->id,
                'course_id' => (string) $course->id,
                'enrolled_at' => now(),
                'payment_status' => $balance <= 0.0 ? 'paid' : 'pending',
                'amount_paid' => $paid,
                'total_price' => $price,
                'balance_due' => $balance,
                'payment_deadline' => $deadline,
                'access_locked' => false,
                'status' => Enrollment::STATUS_ACTIVE,
                'activated_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $student->status = 'active';
            $student->has_active_enrollment = true;
            $student->save();

            // Same transaction: the enrolment and its schedule appear together or not at all.
            app(InstallmentPlans::class)->generateForNewEnrollment($enrollmentId, $course, (int) round($price * 100), $student, $actor);
            // Payments made before the enrolment existed are recorded against its new schedule (#44).
            DB::afterCommit(fn () => rescue(fn () => app(PaymentAllocator::class)->sync($enrollmentId, $actor)));

            InstructorAlerts::studentEnrolled($course, $student);

            AuditTrail::log(
                'enrollment.created',
                $actor,
                'enrollment',
                $enrollmentId,
                after: [
                    'student_id' => $student->id,
                    'course_id' => (string) $course->id,
                    'status' => Enrollment::STATUS_ACTIVE,
                    'total_price' => $price,
                    'amount_paid' => $paid,
                    'balance_due' => $balance,
                    'payment_deadline' => $deadline?->toIso8601String(),
                ],
                reason: $reason,
                subject: $student,
            );

            return $enrollmentId;
        }, 3);

        return Enrollment::query()->findOrFail($id);
    }

    /** Move an enrolment to withdrawn, completed, or back to active. Money is never touched. */
    public function changeStatus(User $actor, string $enrollmentId, string $to, string $reason): Enrollment
    {
        // Read first, only to learn whose lock to take: everything is read again under the lock.
        $studentId = DB::table('enrollments')->where('id', $enrollmentId)->value('student_id');
        if ($studentId === null) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollmentId]);
        }

        DB::transaction(function () use ($actor, $studentId, $enrollmentId, $to, $reason) {
            $student = StudentPaymentLock::acquire($studentId)
                ?? throw (new ModelNotFoundException)->setModel(User::class, [$studentId]);

            $row = DB::table('enrollments')->where('id', $enrollmentId)->lockForUpdate()->first()
                ?? throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollmentId]);

            $from = (string) $row->status;
            if (! in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                throw new Refused(409, 'INVALID_TRANSITION', "An enrolment that is {$from} cannot be changed to {$to}.", [
                    'status' => $from,
                    'allowed' => self::TRANSITIONS[$from] ?? [],
                ]);
            }

            $changes = ['status' => $to, 'updated_at' => now()];
            if ($to === Enrollment::STATUS_WITHDRAWN) {
                $changes['withdrawn_at'] = now();
            } elseif ($to === Enrollment::STATUS_COMPLETED) {
                $changes['completed_at'] = now();
            } else {
                // Reinstated. The withdrawal date stays as history.
                $changes['activated_at'] = $row->activated_at ?? now();
            }
            DB::table('enrollments')->where('id', $enrollmentId)->update($changes);

            if ($to === Enrollment::STATUS_WITHDRAWN) {
                // The portal opens for students with a current enrolment. Account status is left alone.
                $student->has_active_enrollment = DB::table('enrollments')
                    ->where('student_id', $student->id)
                    ->where('id', '!=', $enrollmentId)
                    ->where('status', '<>', Enrollment::STATUS_WITHDRAWN)
                    ->exists();
                $student->save();
            } elseif ($to === Enrollment::STATUS_ACTIVE) {
                if (! $student->isAccountRestricted()) {
                    $student->status = 'active';
                }
                $student->has_active_enrollment = true;
                $student->save();
            }

            AuditTrail::log(
                'enrollment.status_changed',
                $actor,
                'enrollment',
                $enrollmentId,
                before: ['status' => $from],
                after: ['status' => $to],
                reason: $reason,
                context: ['student_id' => $student->id, 'course_id' => (string) $row->course_id],
                subject: $student,
            );
        }, 3);

        return Enrollment::query()->findOrFail($enrollmentId);
    }

    /**
     * Delete an enrolment that never took effect. Refused as soon as any academic or financial
     * record is attached, or the enrolment was ever in force: activated (it gave the student
     * access), completed, or withdrawn. Those are withdrawn, not deleted, so the history stays.
     */
    public function delete(User $actor, string $enrollmentId): void
    {
        $studentId = DB::table('enrollments')->where('id', $enrollmentId)->value('student_id');
        if ($studentId === null) {
            throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollmentId]);
        }

        DB::transaction(function () use ($actor, $studentId, $enrollmentId) {
            $student = StudentPaymentLock::acquire($studentId)
                ?? throw (new ModelNotFoundException)->setModel(User::class, [$studentId]);

            $row = DB::table('enrollments')->where('id', $enrollmentId)->lockForUpdate()->first()
                ?? throw (new ModelNotFoundException)->setModel(Enrollment::class, [$enrollmentId]);

            $records = array_filter([
                'payments' => DB::table('payments')
                    ->where('student_id', $row->student_id)->where('course_id', $row->course_id)->count(),
                'submissions' => DB::table('submissions')
                    ->join('assignments', 'assignments.id', '=', 'submissions.assignment_id')
                    ->where('submissions.user_id', $row->student_id)
                    ->where('assignments.course_id', $row->course_id)
                    ->count(),
                'certificates' => DB::table('certificates')
                    ->where('student_id', $row->student_id)->where('course_id', $row->course_id)->count(),
                'installment_schedules' => DB::table('student_installments')->where('enrollment_id', $enrollmentId)->count(),
                'paid_amount' => (float) $row->amount_paid > 0 ? 1 : 0,
                'withdrawal_history' => ($row->withdrawn_at ?? null) !== null || ($row->status ?? null) === Enrollment::STATUS_WITHDRAWN ? 1 : 0,
                'activation_history' => ($row->activated_at ?? null) !== null || ($row->status ?? null) === Enrollment::STATUS_ACTIVE ? 1 : 0,
                'completion_history' => ($row->completed_at ?? null) !== null || ($row->status ?? null) === Enrollment::STATUS_COMPLETED ? 1 : 0,
            ]);

            if ($records !== []) {
                throw new Refused(
                    409,
                    'ENROLLMENT_HAS_RECORDS',
                    'This enrolment has payment, academic or history records and cannot be deleted. Withdraw it instead to keep the history.',
                    ['records' => $records],
                );
            }

            DB::table('enrollments')->where('id', $enrollmentId)->delete();

            $student->has_active_enrollment = DB::table('enrollments')
                ->where('student_id', $student->id)
                ->where('status', '<>', Enrollment::STATUS_WITHDRAWN)
                ->exists();
            $student->save();

            AuditTrail::log(
                'enrollment.deleted',
                $actor,
                'enrollment',
                $enrollmentId,
                before: ['student_id' => $student->id, 'course_id' => (string) $row->course_id, 'status' => $row->status],
                subject: $student,
            );
        }, 3);
    }
}
