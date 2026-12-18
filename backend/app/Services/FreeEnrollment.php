<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\EnrollmentIntent;
use App\Models\User;
use App\Services\Discounts\DiscountPricing;
use App\Services\Discounts\DiscountRefusal;
use App\Services\Discounts\DiscountReservations;
use App\Support\Currency;
use App\Support\Admin\Refused;
use App\Support\AuditTrail;
use App\Support\InstructorAlerts;
use App\Support\Payments\CourseLock;
use App\Support\Payments\PaymentFulfillment;
use App\Support\Payments\PlatformCurrencyLock;
use App\Support\Payments\StudentPaymentLock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A student enrols themselves in a course an administrator has marked free. Nothing is paid, so
 * there is no payment and no payment page: the enrolment starts active and settled, the account is
 * activated like one that paid, and the instructors and the student are told as they would be.
 *
 * Only a course marked free (courses.is_free) qualifies, never one that merely has a price of 0.
 * A course that costs money is enrolled in the same way when a discount code takes the whole price
 * off: the code is checked and redeemed here, in the same transaction, and no payment is made.
 *
 * Asking again for a course the student is already in changes nothing.
 */
final class FreeEnrollment
{
    /** @return array{enrollment_id: string, created: bool, course: Course, user: User} */
    public function enrol(User $student, string $courseId, ?string $intentId = null, ?string $discountCode = null): array
    {
        // The platform currency's lock row has to exist before any transaction takes the lock.
        PlatformCurrencyLock::ensureRow();

        return DB::transaction(function () use ($student, $courseId, $intentId, $discountCode) {
            // Lock order, as for payments: the student, then the enrolment intent, then the course.
            $locked = StudentPaymentLock::acquire($student->getKey())
                ?? throw (new ModelNotFoundException)->setModel(User::class, [$student->getKey()]);

            if (! $locked->isStudent()) {
                throw new Refused(403, 'NOT_A_STUDENT', 'Only student accounts can enrol in a course.');
            }
            if ($locked->isAccountRestricted()) {
                throw new Refused(403, 'ACCOUNT_RESTRICTED', 'This account is restricted. Please contact an administrator.');
            }

            $intent = null;
            if ($intentId !== null) {
                $intent = EnrollmentIntent::query()->whereKey($intentId)->where('user_id', $locked->id)->lockForUpdate()->first()
                    ?? throw new Refused(404, 'INTENT_NOT_FOUND', 'That enrolment could not be found.');
            }

            // Shared lock on the platform currency, then the course, in the order every money transaction takes them.
            $platformCurrency = PlatformCurrencyLock::inForce(PlatformCurrencyLock::shared());

            // Shared lock on the course, held to the end of this transaction: an administrator cannot
            // change its price or untag it between the check below and the enrolment.
            /** @var Course $course */
            $course = CourseLock::shared($courseId);
            if (! $course->published && $course->status !== 'published') {
                throw new Refused(422, 'COURSE_NOT_AVAILABLE', 'Course is not available for enrollment.');
            }

            $existing = DB::table('enrollments')
                ->where('student_id', $locked->id)
                ->where('course_id', (string) $course->id)
                ->first(['id', 'status']);
            if ($existing && ($existing->status ?? null) === Enrollment::STATUS_WITHDRAWN) {
                throw new Refused(422, 'ENROLLMENT_WITHDRAWN', 'Your enrolment in this course has ended. Please contact an administrator.');
            }
            if ($existing) {
                $this->complete($locked, $course, $intent);

                return ['enrollment_id' => (string) $existing->id, 'created' => false, 'course' => $course, 'user' => $locked->fresh()];
            }

            $discount = null;
            if (! $course->is_free) {
                if ($discountCode === null || trim($discountCode) === '') {
                    throw new Refused(422, 'COURSE_NOT_FREE', 'This course is not free. Enrol by paying for it.');
                }

                $currency = Currency::normalize((string) ($course->currency ?: $platformCurrency)) ?: '';
                $result = app(DiscountPricing::class)->evaluate($discountCode, $locked, $course, (int) round((float) $course->price * 100), $currency, lock: true);
                if ($result instanceof DiscountRefusal) {
                    throw new Refused(422, $result->code, $result->message);
                }
                if ($result->finalMinor > 0) {
                    throw new Refused(422, DiscountRefusal::NOT_FULL, 'This code does not cover the whole price. Pay the rest of the way instead.');
                }
                $discount = $result;
            }

            if ($intent && ! in_array((string) $intent->state, ['awaiting_course', 'awaiting_payment'], true)) {
                throw new Refused(422, 'INTENT_NOT_AVAILABLE', 'This enrolment step is no longer available.');
            }

            $enrollmentId = (string) Str::uuid();
            DB::table('enrollments')->insert([
                'id' => $enrollmentId,
                'student_id' => $locked->id,
                'course_id' => (string) $course->id,
                'enrolled_at' => now(),
                'payment_status' => 'paid',
                'amount_paid' => 0,
                'total_price' => 0,
                'balance_due' => 0,
                'payment_deadline' => null,
                'access_locked' => false,
                'status' => Enrollment::STATUS_ACTIVE,
                'activated_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->complete($locked, $course, $intent);
            InstructorAlerts::studentEnrolled($course, $locked);

            if ($discount) {
                app(DiscountReservations::class)->redeemWithoutPayment($discount, $locked, $course, $enrollmentId);
            }

            AuditTrail::log(
                $discount ? 'enrollment.discount_enrolled' : 'enrollment.free_enrolled',
                $locked,
                'enrollment',
                $enrollmentId,
                after: ['student_id' => $locked->id, 'course_id' => (string) $course->id, 'status' => Enrollment::STATUS_ACTIVE]
                    + ($discount ? ['discount_code' => $discount->code->code, 'original_total_minor' => $discount->originalMinor, 'discount_minor' => $discount->discountMinor] : []),
                subject: $locked,
            );

            PaymentFulfillment::queueConfirmationOnce($locked, $course, $enrollmentId);

            return ['enrollment_id' => $enrollmentId, 'created' => true, 'course' => $course, 'user' => $locked->fresh()];
        }, 3);
    }

    /** The account becomes active, as it does when a payment is confirmed, and the onboarding step is done. */
    private function complete(User $student, Course $course, ?EnrollmentIntent $intent): void
    {
        if (! $student->isAccountRestricted()) {
            $student->status = 'active';
        }
        $student->has_active_enrollment = true;
        $student->save();

        // The intent the student came in with, or else their open one.
        $intent ??= EnrollmentIntent::query()
            ->where('user_id', $student->id)
            ->whereIn('state', ['awaiting_course', 'awaiting_payment'])
            ->latest('created_at')
            ->first();

        if ($intent && in_array((string) $intent->state, ['awaiting_course', 'awaiting_payment'], true)) {
            $intent->state = 'completed';
            $intent->course_id = (string) $course->id;
            $intent->save();
        }
    }
}
