<?php

namespace App\Services\Admin;

use App\Models\Payment;
use App\Models\StudentInstallment;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What a schedule issued to an enrolment says today. Nothing here is stored: the paid part of each
 * installment is worked out from the enrolment's successful payments every time, so it can never
 * drift from the payments. A schedule changes no balance and writes no payment.
 *
 * Rules:
 *  - Only successful payments in the schedule's currency count. Other currencies are ignored,
 *    never converted or added.
 *  - Payments are applied to the installments in order, oldest first, whatever the payment type.
 *  - An installment is overdue when something is still unpaid and today is after its due date
 *    plus the grace days that were fixed when the schedule was issued.
 */
final class InstallmentSchedule
{
    public const PAID = 'paid';

    public const UPCOMING = 'upcoming';

    public const DUE = 'due';

    public const OVERDUE = 'overdue';

    /** Successful payments of one student for one course, in one currency, in minor units. */
    public static function paidMinor(int|string $studentId, string $courseId, string $currency): int
    {
        return self::sumMinor(
            Payment::query()
                ->withRefunded()
                ->where('student_id', $studentId)
                ->where('course_id', $courseId)
                ->where('status', Payment::SUCCESSFUL)
                ->get(['id', 'amount', 'amount_minor', 'currency']),
            $currency,
        );
    }

    /**
     * Sum of the payments that are in the given currency, in minor units. Payments in any other
     * currency are skipped, never converted. The caller passes successful payments only.
     *
     * @param  iterable<Payment>  $payments
     */
    public static function sumMinor(iterable $payments, string $currency): int
    {
        return Collection::make($payments)
            ->filter(fn (Payment $payment) => strtoupper((string) ($payment->currency ?: $currency)) === strtoupper($currency))
            // Less refunds recorded against each payment (#44).
            ->sum(fn (Payment $payment) => $payment->netMinor());
    }

    /**
     * @param  iterable<StudentInstallment>  $rows  the current (not superseded) rows of one enrolment
     * @return list<array<string, mixed>>
     */
    public static function allocate(iterable $rows, int $paidMinor, ?CarbonInterface $today = null): array
    {
        $today ??= Carbon::today();
        $remaining = max(0, $paidMinor);
        $result = [];

        $ordered = Collection::make($rows)->sortBy('sequence')->values();

        foreach ($ordered as $row) {
            $covered = min($remaining, (int) $row->amount_minor);
            $remaining -= $covered;
            $outstanding = (int) $row->amount_minor - $covered;
            $status = self::statusOf($outstanding, $row, $today);

            $result[] = [
                'id' => (string) $row->id,
                'sequence' => (int) $row->sequence,
                'amount_minor' => (int) $row->amount_minor,
                'paid_minor' => $covered,
                'outstanding_minor' => $outstanding,
                'currency' => (string) $row->currency,
                'due_on' => $row->due_on->toDateString(),
                'grace_ends_on' => $row->grace_ends_on->toDateString(),
                'status' => $status,
                'overdue' => $status === self::OVERDUE,
                // Whole days since the grace period ended; 0 unless overdue.
                'days_overdue' => $status === self::OVERDUE
                    ? (int) $row->grace_ends_on->copy()->startOfDay()->diffInDays($today->copy()->startOfDay())
                    : 0,
            ];
        }

        return $result;
    }

    private static function statusOf(int $outstanding, StudentInstallment $row, CarbonInterface $today): string
    {
        if ($outstanding <= 0) {
            return self::PAID;
        }

        if ($today->startOfDay()->gt($row->grace_ends_on->startOfDay())) {
            return self::OVERDUE;
        }

        return $today->startOfDay()->gte($row->due_on->startOfDay()) ? self::DUE : self::UPCOMING;
    }

    /**
     * The current schedule of an enrolment with its present state.
     *
     * @return list<array<string, mixed>>
     */
    public static function forEnrollment(string $enrollmentId, int|string $studentId, string $courseId, ?CarbonInterface $today = null): array
    {
        $rows = StudentInstallment::query()
            ->where('enrollment_id', $enrollmentId)
            ->whereNull('superseded_at')
            ->orderBy('sequence')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $currency = (string) $rows->first()->currency;

        return self::allocate($rows, self::paidMinor($studentId, $courseId, $currency), $today);
    }
}
