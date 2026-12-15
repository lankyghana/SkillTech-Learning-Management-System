<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Restriction;
use App\Models\StudentInstallment;
use App\Models\User;
use App\Services\Admin\InstallmentSchedule;
use App\Support\AuditTrail;
use App\Support\EnrollmentStatus;
use App\Support\Payments\StudentPaymentLock;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Lifts a student's learning restriction as soon as its release condition is true, without anyone
 * asking (#48).
 *
 * The release conditions (see docs/RESTRICTION_RELEASE.md):
 *
 *  - an overdue balance, enforced today from the payment deadline on every request: released when
 *    the whole outstanding balance is paid. Nothing is stored for it, so paying lifts it at once;
 *    what this adds is the record that it was lifted, and by what.
 *  - a restriction record whose condition is `overdue_settled`: released when no installment of the
 *    enrolment is overdue under the one rule in {@see InstallmentSchedule} (an administrator's
 *    waiver counts as settled).
 *  - a restriction record whose condition is `fully_settled`: released when the balance is zero.
 *  - `admin_only`, and every account-wide restriction: never released here.
 *
 * It runs straight after a confirmed payment, which is how a student who has paid is not left
 * waiting for the next scheduled run, and again on a schedule as a backstop for what no payment
 * changes (an installment waived, a balance corrected).
 *
 * What a release changes is the restriction record, and nothing else. It never writes
 * enrollments.access_locked: that flag is an administrator's hold, which payments never change, so
 * restoring "what the restriction blocked, and nothing more" means a hold or an account restriction
 * that is still in force keeps blocking. It deletes nothing: the enrolment, submissions, grades and
 * payment history are not touched.
 *
 * Every release is audited as `restriction.released` with the trigger that caused it. Safe to
 * repeat: a restriction that is already released is not released twice.
 */
final class RestrictionRelease
{
    /** A confirmed payment, however it arrived (browser, webhook or an administrator's re-check). */
    public const TRIGGER_PAYMENT = 'payment_confirmed';

    /** The scheduled backstop. */
    public const TRIGGER_SCHEDULED = 'scheduled_check';

    /** The release conditions this service evaluates. The rest are the administrator's to release. */
    public const AUTOMATIC = [Restriction::RELEASE_OVERDUE_SETTLED, Restriction::RELEASE_FULLY_SETTLED];

    /**
     * Called once a payment is confirmed and its enrolment brought up to date.
     *
     * @param  array{overdue: bool, balance_due: float}  $before  the enrolment as it was before the payment was applied
     */
    public function afterPayment(string $enrollmentId, Payment $payment, array $before): void
    {
        $this->recordLiftedOverdueBalance($enrollmentId, $payment, $before);
        $this->releaseSatisfied($enrollmentId, self::TRIGGER_PAYMENT, $payment);
    }

    /**
     * The scheduled backstop: every enrolment that still has an automatic restriction. One that
     * fails is reported and does not stop the others.
     *
     * @return array{enrolments: int, released: int, failed: int}
     */
    public function run(bool $dryRun = false): array
    {
        $totals = ['enrolments' => 0, 'released' => 0, 'failed' => 0];

        $ids = Restriction::query()->active()
            ->where('scope', Restriction::SCOPE_ENROLLMENT)
            ->whereIn('release_condition', self::AUTOMATIC)
            ->whereNotNull('enrollment_id')
            ->distinct()
            ->orderBy('enrollment_id')
            ->pluck('enrollment_id');

        foreach ($ids as $enrollmentId) {
            try {
                $totals['released'] += $this->releaseSatisfied((string) $enrollmentId, self::TRIGGER_SCHEDULED, null, $dryRun);
                $totals['enrolments']++;
            } catch (Throwable $e) {
                report($e);
                $totals['failed']++;
            }
        }

        return $totals;
    }

    /**
     * Releases each active automatic restriction on the enrolment whose condition is now true.
     *
     * @return int how many were (or, on a dry run, would be) released
     */
    public function releaseSatisfied(string $enrollmentId, string $trigger, ?Payment $payment = null, bool $dryRun = false): int
    {
        $studentId = DB::table('enrollments')->where('id', $enrollmentId)->value('student_id');
        if ($studentId === null) {
            return 0;
        }

        return DB::transaction(function () use ($enrollmentId, $studentId, $trigger, $payment, $dryRun) {
            // First, as everywhere that reads what a student has paid: see StudentPaymentLock.
            StudentPaymentLock::acquire($studentId);

            $enrolment = DB::table('enrollments')->where('id', $enrollmentId)->first();
            // A withdrawn enrolment is closed: nothing a payment does brings it back.
            if ($enrolment === null || EnrollmentStatus::isWithdrawn($enrolment)) {
                return 0;
            }

            $released = 0;
            $restrictions = Restriction::query()->active()
                ->where('scope', Restriction::SCOPE_ENROLLMENT)
                ->where('enrollment_id', $enrollmentId)
                ->whereIn('release_condition', self::AUTOMATIC)
                ->orderBy('restricted_at')
                ->get();

            foreach ($restrictions as $restriction) {
                if (! $this->conditionMet($restriction, $enrolment)) {
                    continue;
                }

                if (! $dryRun) {
                    $restriction->release(null, $this->note($restriction, $trigger, $payment), $this->trigger($trigger, $payment));
                }
                $released++;
            }

            return $released;
        }, 3);
    }

    private function conditionMet(Restriction $restriction, object $enrolment): bool
    {
        return match ($restriction->release_condition) {
            Restriction::RELEASE_OVERDUE_SETTLED => ! $this->hasOverdueInstallment($enrolment),
            // An enrolment with no recorded price (legacy data) cannot be said to be settled.
            Restriction::RELEASE_FULLY_SETTLED => (float) ($enrolment->total_price ?? 0) > 0 && (float) ($enrolment->balance_due ?? 0) <= 0,
            default => false,
        };
    }

    /** The #46 rule, applied to what has been paid now. A waived installment is not overdue. */
    private function hasOverdueInstallment(object $enrolment): bool
    {
        $rows = StudentInstallment::query()
            ->where('enrollment_id', $enrolment->id)
            ->whereNull('superseded_at')
            ->where('status', '<>', StudentInstallment::STATUS_WAIVED)
            ->orderBy('sequence')
            ->get();

        if ($rows->isEmpty()) {
            return false;
        }

        $paid = InstallmentSchedule::paidMinor($enrolment->student_id, (string) $enrolment->course_id, (string) $rows->first()->currency);

        return collect(InstallmentSchedule::allocate($rows, $paid))->contains('overdue', true);
    }

    /**
     * The overdue-balance block has no record to release: it is worked out from the deadline on each
     * request. When a payment is what lifts it, that is written down here, so that the release is as
     * visible as the pause was.
     *
     * @param  array{overdue: bool, balance_due: float}  $before
     */
    private function recordLiftedOverdueBalance(string $enrollmentId, Payment $payment, array $before): void
    {
        if (! $before['overdue']) {
            return;
        }

        $enrolment = DB::table('enrollments')->where('id', $enrollmentId)->first();
        if ($enrolment === null || EnrollmentStatus::isWithdrawn($enrolment) || EnrollmentAccessService::isOverdue($enrolment)) {
            return;
        }

        $student = User::query()->find($enrolment->student_id);
        AuditTrail::log(
            'restriction.released',
            null,
            'enrollment',
            $enrollmentId,
            before: ['overdue' => true, 'balance_due' => $before['balance_due']],
            after: ['overdue' => false, 'balance_due' => (float) $enrolment->balance_due, 'release_type' => Restriction::RELEASED_CONDITION_MET]
                + ['release_trigger' => $this->trigger(self::TRIGGER_PAYMENT, $payment)],
            context: [
                'scope' => Restriction::SCOPE_ENROLLMENT,
                'enrollment_id' => $enrollmentId,
                'restriction_reason' => 'overdue_balance',
                // An administrator's hold is not lifted by a payment: say so when it is still there.
                'still_restricted_by' => EnrollmentAccessService::isManuallyRestricted($enrolment) ? ['admin_hold'] : [],
            ],
            subject: $student,
            source: request()->route() ? 'api' : 'console',
        );
    }

    /** @return array{trigger: string, payment_id?: string} */
    private function trigger(string $trigger, ?Payment $payment): array
    {
        return array_filter(['trigger' => $trigger, 'payment_id' => $payment ? (string) $payment->id : null]);
    }

    private function note(Restriction $restriction, string $trigger, ?Payment $payment): string
    {
        $condition = $restriction->release_condition === Restriction::RELEASE_FULLY_SETTLED ? 'the balance was paid in full' : 'no installment is overdue';

        return $trigger === self::TRIGGER_PAYMENT
            ? "Released automatically: {$condition} after payment " . ($payment ? $payment->reference : '') . ' was confirmed.'
            : "Released automatically by the scheduled check: {$condition}.";
    }
}
