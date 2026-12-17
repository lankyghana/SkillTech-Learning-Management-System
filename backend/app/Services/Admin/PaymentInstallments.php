<?php

namespace App\Services\Admin;

use App\Models\Enrollment;
use App\Models\Payment;
use App\Models\StudentInstallment;
use Illuminate\Support\Collection;

/**
 * Which installment each confirmed payment settled (#38). Nothing is stored: it is worked out from
 * the schedule in force and the enrolment's successful payments, by the same rule the overdue
 * report uses ({@see InstallmentSchedule}). Payments are applied oldest first, each filling the
 * earliest installment that still has something unpaid, so the parts add up to exactly what
 * `InstallmentSchedule::allocate()` reports as paid for each installment.
 *
 * A payment that is not successful settles nothing. A payment in another currency than the
 * schedule's is skipped, never converted. Money beyond the end of the schedule is not attributed.
 */
final class PaymentInstallments
{
    /**
     * @param  iterable<Payment>  $payments  the payments about to be shown
     * @return array<string, list<array{installment_id: string, sequence: int, due_on: string, amount_minor: int, currency: string}>> keyed by payment id
     */
    public function settledBy(iterable $payments): array
    {
        $shown = Collection::make($payments)->filter(fn (Payment $payment) => $payment->status === Payment::SUCCESSFUL);
        $result = Collection::make($payments)->mapWithKeys(fn (Payment $payment) => [(string) $payment->id => []])->all();

        if ($shown->isEmpty()) {
            return $result;
        }

        $students = $shown->pluck('student_id')->unique()->all();
        $courses = $shown->pluck('course_id')->unique()->all();

        $enrolments = Enrollment::query()->whereIn('student_id', $students)->whereIn('course_id', $courses)->get(['id', 'student_id', 'course_id']);
        $schedules = StudentInstallment::query()
            ->whereIn('enrollment_id', $enrolments->pluck('id')->all())
            ->whereNull('superseded_at')
            ->orderBy('sequence')
            ->get()
            ->groupBy('enrollment_id');
        $allPayments = Payment::query()
            ->withRefunded()
            ->whereIn('student_id', $students)->whereIn('course_id', $courses)
            ->where('status', Payment::SUCCESSFUL)
            ->get()
            ->groupBy(fn (Payment $payment) => $payment->student_id . '|' . $payment->course_id);

        foreach ($enrolments as $enrolment) {
            $schedule = $schedules[$enrolment->id] ?? null;
            if (! $schedule || $schedule->isEmpty()) {
                continue;
            }

            $currency = strtoupper((string) $schedule->first()->currency);
            $ordered = ($allPayments[$enrolment->student_id . '|' . $enrolment->course_id] ?? Collection::make())
                ->filter(fn (Payment $payment) => strtoupper((string) ($payment->currency ?: $currency)) === $currency)
                ->sort(fn (Payment $a, Payment $b) => [($a->verified_at ?? $a->created_at)?->getTimestamp(), (string) $a->id] <=> [($b->verified_at ?? $b->created_at)?->getTimestamp(), (string) $b->id]);

            $room = $schedule->map(fn (StudentInstallment $row) => ['row' => $row, 'left' => (int) $row->amount_minor])->values()->all();
            $at = 0;

            foreach ($ordered as $payment) {
                $remaining = $payment->netMinor();
                $parts = [];

                while ($remaining > 0 && $at < count($room)) {
                    $take = min($remaining, $room[$at]['left']);
                    if ($take > 0) {
                        $row = $room[$at]['row'];
                        $parts[] = [
                            'installment_id' => (string) $row->id,
                            'sequence' => (int) $row->sequence,
                            'due_on' => $row->due_on->toDateString(),
                            'amount_minor' => $take,
                            'currency' => $currency,
                        ];
                        $room[$at]['left'] -= $take;
                        $remaining -= $take;
                    }
                    if ($room[$at]['left'] <= 0) {
                        $at++;
                    }
                }

                if (array_key_exists((string) $payment->id, $result)) {
                    $result[(string) $payment->id] = $parts;
                }
            }
        }

        return $result;
    }
}
