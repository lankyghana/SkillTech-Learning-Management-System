<?php

namespace App\Services;

use App\Models\Notice;
use App\Services\Admin\InstallmentSchedule;
use App\Support\Currency;
use App\Support\EnrollmentStatus;
use App\Support\Notifications\NotificationType;
use App\Support\Notifications\Notifier;
use App\Support\Payments\StudentPaymentLock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells students about payments before and after they are due (#49, PAY-10). Each message is a
 * payment notice on the account (#62) and a notification (#7). The schedule is in
 * config/notifications.php and docs/NOTIFICATIONS.md.
 *
 * A "subject" is what a message is about: one unpaid installment, or the enrolment's payment
 * deadline (the date course access pauses, which is not an installment date). For each subject
 * only the latest stage reached is sent, once, so a missed run never produces a backlog. A notice
 * is taken down when its subject is paid or no longer applies, or a later message replaces it.
 *
 * It reads balances and schedules and changes neither.
 */
final class PaymentReminders
{
    /**
     * Send what is due and retire what no longer applies, for every enrolment. Safe to repeat.
     * One enrolment that fails is reported and does not stop the others.
     *
     * @param  bool  $dryRun  count what would happen and keep nothing
     * @return array{sent: int, retired: int, failed: int}
     */
    public function run(bool $dryRun = false): array
    {
        $totals = ['sent' => 0, 'retired' => 0, 'failed' => 0];

        $owing = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments')->where('balance_due', '>', 0))->pluck('id');
        $open = DB::table('payment_reminders')->whereNull('resolved_at')->whereNotNull('enrollment_id')->pluck('enrollment_id');

        foreach ($owing->merge($open)->map(fn ($id) => (string) $id)->unique() as $enrollmentId) {
            try {
                $result = $this->reconcile($enrollmentId, send: true, dryRun: $dryRun);
                $totals['sent'] += $result['sent'];
                $totals['retired'] += $result['retired'];
            } catch (Throwable $e) {
                report($e);
                $totals['failed']++;
            }
        }

        // Reminders whose enrolment has since been deleted.
        $orphans = DB::table('payment_reminders')->whereNull('resolved_at')->whereNull('enrollment_id')->get(['id', 'notice_id']);
        if (! $dryRun) {
            DB::transaction(fn () => $this->retire($orphans));
        }
        $totals['retired'] += $orphans->count();

        return $totals;
    }

    /**
     * Take down what a payment has just made untrue, without sending anything. Called after a
     * payment is confirmed, so a student who has paid is not left reading that they have not.
     */
    public function retireSettled(string $enrollmentId): void
    {
        // The payment code may be uploaded before this feature's migration has run.
        if (Schema::hasTable('payment_reminders')) {
            $this->reconcile($enrollmentId, send: false);
        }
    }

    /** @return array{sent: int, retired: int} */
    private function reconcile(string $enrollmentId, bool $send, bool $dryRun = false): array
    {
        $studentId = DB::table('enrollments')->where('id', $enrollmentId)->value('student_id');
        if ($studentId === null) {
            return ['sent' => 0, 'retired' => 0];
        }

        DB::beginTransaction();

        try {
            // First, so that a payment cannot be confirmed between reading the balance and writing.
            $student = StudentPaymentLock::acquire($studentId);
            $row = DB::table('enrollments')->where('id', $enrollmentId)->first();
            $subjects = $student && $row && $student->role === 'student' ? $this->subjects($row) : [];

            $sent = 0;
            $open = DB::table('payment_reminders')->where('enrollment_id', $enrollmentId)->whereNull('resolved_at')->get();
            $retire = $open->reject(fn ($reminder) => array_key_exists($reminder->subject_key, $subjects));

            foreach ($send ? $subjects : [] as $key => $message) {
                if ($message === null) {
                    continue;
                }

                // The unique key is what stops a second copy, even if two runs overlap.
                $id = (string) Str::uuid();
                $added = DB::table('payment_reminders')->insertOrIgnore([
                    'id' => $id,
                    'enrollment_id' => $enrollmentId,
                    'subject_key' => $key,
                    'stage' => $message['stage'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                if ($added === 0) {
                    continue;
                }

                $notice = Notice::query()->create([
                    'title' => $message['title'],
                    'body' => $message['body'],
                    'category' => 'payment',
                    'audience' => Notice::AUDIENCE_STUDENT,
                    'user_id' => $student->id,
                    'status' => Notice::PUBLISHED,
                    'publish_at' => now(),
                    'published_at' => now(),
                    'expires_at' => $message['expires_at'],
                ]);
                DB::table('payment_reminders')->where('id', $id)->update(['notice_id' => $notice->id]);

                // create(), not send(): if the notification cannot be stored, nothing is recorded
                // as sent and the next run tries again.
                Notifier::create($student, $message['type'], $message['title'], $message['body'],
                    subject: $notice, link: '/pay-balance/' . $row->course_id);

                $retire = $retire->merge($open->where('subject_key', $key));
                $sent++;
            }

            $this->retire($retire);

            $dryRun ? DB::rollBack() : DB::commit();

            return ['sent' => $sent, 'retired' => $retire->count()];
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }
    }

    private function retire(iterable $reminders): void
    {
        foreach ($reminders as $reminder) {
            if ($reminder->notice_id !== null) {
                // One an administrator has already taken down keeps the state they gave it.
                Notice::query()->whereKey($reminder->notice_id)->where('status', Notice::PUBLISHED)
                    ->update(['status' => Notice::ARCHIVED, 'updated_at' => now()]);
            }

            DB::table('payment_reminders')->where('id', $reminder->id)->update(['resolved_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * What this enrolment still has to pay for, keyed by subject. The value is the message that is
     * due now, or null where the subject is still open but there is nothing new to say.
     *
     * @return array<string, ?array<string, mixed>>
     */
    private function subjects(object $enrollment): array
    {
        if (EnrollmentStatus::isWithdrawn($enrollment) || (float) $enrollment->balance_due <= 0) {
            return [];
        }

        $course = (string) DB::table('courses')->where('id', $enrollment->course_id)->value('title');

        return $this->installmentSubjects($enrollment, $course) + $this->deadlineSubject($enrollment, $course);
    }

    /** @return array<string, ?array<string, mixed>> */
    private function installmentSubjects(object $enrollment, string $course): array
    {
        $today = Carbon::today();
        $subjects = [];

        // The same rule the student's schedule and the administrators' overdue report use.
        $schedule = InstallmentSchedule::forEnrollment((string) $enrollment->id, $enrollment->student_id, (string) $enrollment->course_id, $today->copy());

        foreach ($schedule as $installment) {
            if ($installment['status'] === InstallmentSchedule::PAID) {
                continue;
            }

            // By what it asks for, not by row id: issuing the same schedule again says nothing new.
            $key = "installment:{$enrollment->id}:{$installment['sequence']}:{$installment['due_on']}:{$installment['grace_ends_on']}:{$installment['amount_minor']}";
            $due = Carbon::parse($installment['due_on']);
            $graceEnds = Carbon::parse($installment['grace_ends_on']);
            $name = "installment {$installment['sequence']} for {$course}";
            $unpaid = $installment['currency'] . ' ' . number_format($installment['outstanding_minor'] / 100, 2);

            if ($installment['status'] === InstallmentSchedule::OVERDUE) {
                $stage = $this->overdueStage((int) $graceEnds->diffInDays($today));
                $subjects[$key] = $this->message(
                    NotificationType::PaymentOverdue,
                    $stage,
                    Str::limit(($stage === 'overdue' ? 'Payment overdue: ' : 'Payment still overdue: ') . $name, 150),
                    "Installment {$installment['sequence']} for {$course} was due on {$this->date($due)} and is now overdue. "
                        . "{$unpaid} of it was unpaid when this notice was sent. You can pay from your dashboard.",
                );

                continue;
            }

            // After the due date but within grace there is nothing new to say.
            $stage = $due->gte($today) ? $this->beforeStage((int) $today->diffInDays($due)) : null;
            $grace = $graceEnds->gt($due) ? " It becomes overdue if it is not paid by {$this->date($graceEnds)}." : '';

            $subjects[$key] = $stage === null ? null : $this->message(
                NotificationType::PaymentDueSoon,
                $stage,
                Str::limit("Payment due {$this->date($due)}: {$name}", 150),
                "Installment {$installment['sequence']} for {$course} is due on {$this->date($due)}.{$grace} "
                    . "{$unpaid} of it was unpaid when this notice was sent. You can pay from your dashboard.",
            );
        }

        return $subjects;
    }

    /**
     * The warning before access pauses. There is none where nothing can still be prevented: no
     * deadline, a deadline already reached, or access an administrator has already restricted.
     *
     * @return array<string, ?array<string, mixed>>
     */
    private function deadlineSubject(object $enrollment, string $course): array
    {
        if (! $enrollment->payment_deadline || EnrollmentAccessService::isOverdue($enrollment) || EnrollmentAccessService::isManuallyRestricted($enrollment)) {
            return [];
        }

        $deadline = Carbon::parse($enrollment->payment_deadline);
        $stage = $this->beforeStage((int) Carbon::today()->diffInDays($deadline->copy()->startOfDay()));
        $key = "deadline:{$enrollment->id}:{$deadline->format('Y-m-d H:i')}";
        $when = $deadline->format('j F Y, H:i T');
        $balance = number_format((float) $enrollment->balance_due, 2);
        $currency = $this->currencyOf($enrollment);

        return [$key => $stage === null ? null : $this->message(
            NotificationType::PaymentDueSoon,
            $stage,
            Str::limit("Course access pauses {$this->date($deadline)}: {$course}", 150),
            "Your access to {$course} will be paused from {$when} unless the outstanding balance is paid first. "
                . "The balance was {$currency}{$balance} when this notice was sent. You can pay from your dashboard.",
            // From then on the course is paused and the portal says so itself.
            expiresAt: $deadline,
        )];
    }

    /** The currency with a trailing space, or nothing where none is configured. */
    private function currencyOf(object $enrollment): string
    {
        $currency = Currency::forCourse(DB::table('courses')->where('id', $enrollment->course_id)->value('currency'));

        return $currency === '' ? '' : $currency . ' ';
    }

    /** The closest "days before" step reached, or null when the date is still further off. */
    private function beforeStage(int $daysLeft): ?string
    {
        $reached = array_filter((array) config('notifications.payment_reminders.days_before'), fn ($days) => $daysLeft <= $days);

        return $reached === [] ? null : 'before_' . min($reached);
    }

    /** The latest overdue step reached: the first notice, then each follow-up. */
    private function overdueStage(int $daysPastGrace): string
    {
        // The first overdue day is one day past grace; follow-ups are counted from that day.
        $reached = array_filter((array) config('notifications.payment_reminders.overdue_follow_up_days'), fn ($days) => $daysPastGrace - 1 >= $days);

        return $reached === [] ? 'overdue' : 'overdue_' . max($reached);
    }

    /** @return array<string, mixed> */
    private function message(NotificationType $type, string $stage, string $title, string $body, ?Carbon $expiresAt = null): array
    {
        return ['type' => $type, 'stage' => $stage, 'title' => $title, 'body' => $body, 'expires_at' => $expiresAt];
    }

    private function date(Carbon $date): string
    {
        return $date->format('j F Y');
    }
}
