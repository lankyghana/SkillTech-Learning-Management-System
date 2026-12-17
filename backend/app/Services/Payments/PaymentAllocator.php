<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\StudentInstallment;
use App\Models\User;
use App\Support\Payments\StudentPaymentLock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps payment_allocations, the stored record of which installment each payment paid, in step
 * with the allocation rule (#44):
 *
 *   Successful payments of the enrolment's student for its course, in the schedule's currency,
 *   oldest first (verified_at, else created_at, then id), each less any refund recorded against
 *   it, fill the current installments in sequence order. Money beyond the last installment is not
 *   allocated: it is the enrolment's credit (an overpayment), shown separately.
 *
 * This is the same rule InstallmentSchedule::allocate() and PaymentInstallments apply when they
 * work the split out on the fly, so the stored record and the screens agree.
 *
 * sync() compares what the rule gives with what is stored and appends the difference: a positive
 * row for money newly allocated, a negative row (reverses_id set) for money taken back, because a
 * refund was recorded or the schedule was replaced. Rows are never edited or deleted. Running it
 * again changes nothing, so it is safe after every confirmation, refund or schedule change.
 */
final class PaymentAllocator
{
    /** @return int the number of allocation rows written */
    public function sync(string $enrollmentId, ?User $actor = null): int
    {
        if (! Schema::hasTable('payment_allocations')) {
            return 0;
        }

        // Allocations only exist against installments: an enrolment that never had a schedule has none to keep.
        if (! DB::table('student_installments')->where('enrollment_id', $enrollmentId)->exists()) {
            return 0;
        }

        // Read outside the transaction: the student's lock must be its first statement (StudentPaymentLock).
        $studentId = DB::table('enrollments')->where('id', $enrollmentId)->value('student_id');
        if ($studentId === null) {
            return 0;
        }

        // Under the student's payment lock, so two syncs for one student never both append the same difference.
        return DB::transaction(function () use ($enrollmentId, $studentId, $actor) {
            StudentPaymentLock::acquire($studentId);

            return $this->syncLocked($enrollmentId, $actor);
        });
    }

    private function syncLocked(string $enrollmentId, ?User $actor): int
    {
        $enrolment = DB::table('enrollments')->where('id', $enrollmentId)->first(['id', 'student_id', 'course_id']);

        $current = StudentInstallment::query()
            ->where('enrollment_id', $enrollmentId)
            ->whereNull('superseded_at')
            ->orderBy('sequence')
            ->get();
        $currency = strtoupper((string) ($current->first()->currency ?? ''));

        $target = $current->isEmpty() ? [] : $this->target($current, $this->payments($enrolment, $currency));
        $stored = $this->stored($enrollmentId);

        $written = 0;
        foreach (array_unique(array_merge(array_keys($target), array_keys($stored))) as $key) {
            $difference = ($target[$key] ?? 0) - ($stored[$key]['amount'] ?? 0);
            if ($difference === 0) {
                continue;
            }

            [$paymentId, $installmentId] = explode('|', $key, 2);
            PaymentAllocation::query()->create([
                'payment_id' => $paymentId,
                'student_installment_id' => $installmentId,
                'amount_minor' => $difference,
                'currency' => $stored[$key]['currency'] ?? $currency,
                'source' => $difference > 0 ? PaymentAllocation::SOURCE_PAYMENT : PaymentAllocation::SOURCE_CORRECTION,
                'reverses_id' => $difference < 0 ? ($stored[$key]['last_positive'] ?? null) : null,
                'allocated_by' => $actor?->getKey(),
            ]);
            $written++;
        }

        return $written;
    }

    /** @return Collection<int, Payment> */
    private function payments(object $enrolment, string $currency): Collection
    {
        return Payment::query()
            ->withRefunded()
            ->where('student_id', $enrolment->student_id)
            ->where('course_id', $enrolment->course_id)
            ->where('status', Payment::SUCCESSFUL)
            ->get()
            // A payment recorded without a currency predates currencies and was in the schedule's.
            ->filter(fn (Payment $payment) => strtoupper((string) ($payment->currency ?: $currency)) === $currency)
            ->sort(fn (Payment $a, Payment $b) => [($a->verified_at ?? $a->created_at)?->getTimestamp(), (string) $a->id]
                <=> [($b->verified_at ?? $b->created_at)?->getTimestamp(), (string) $b->id])
            ->values();
    }

    /**
     * @param  Collection<int, StudentInstallment>  $installments
     * @param  Collection<int, Payment>  $payments
     * @return array<string, int> "payment|installment" => amount in minor units
     */
    private function target(Collection $installments, Collection $payments): array
    {
        $room = $installments->map(fn (StudentInstallment $row) => ['id' => (string) $row->id, 'left' => (int) $row->amount_minor])->all();
        $at = 0;
        $target = [];

        foreach ($payments as $payment) {
            $remaining = $payment->netMinor();
            while ($remaining > 0 && $at < count($room)) {
                $take = min($remaining, $room[$at]['left']);
                if ($take > 0) {
                    $key = $payment->id . '|' . $room[$at]['id'];
                    $target[$key] = ($target[$key] ?? 0) + $take;
                    $room[$at]['left'] -= $take;
                    $remaining -= $take;
                }
                if ($room[$at]['left'] <= 0) {
                    $at++;
                }
            }
        }

        return $target;
    }

    /**
     * What is stored now for this enrolment's installments, current or replaced.
     *
     * @return array<string, array{amount: int, currency: string, last_positive: ?string}>
     */
    private function stored(string $enrollmentId): array
    {
        $rows = DB::table('payment_allocations')
            ->join('student_installments', 'student_installments.id', '=', 'payment_allocations.student_installment_id')
            ->where('student_installments.enrollment_id', $enrollmentId)
            ->orderBy('payment_allocations.created_at')
            ->orderBy('payment_allocations.id')
            ->get(['payment_allocations.id', 'payment_allocations.payment_id', 'payment_allocations.student_installment_id', 'payment_allocations.amount_minor', 'payment_allocations.currency']);

        $stored = [];
        foreach ($rows as $row) {
            $key = $row->payment_id . '|' . $row->student_installment_id;
            $stored[$key] ??= ['amount' => 0, 'currency' => (string) $row->currency, 'last_positive' => null];
            $stored[$key]['amount'] += (int) $row->amount_minor;
            if ((int) $row->amount_minor > 0) {
                $stored[$key]['last_positive'] = (string) $row->id;
            }
        }

        return $stored;
    }
}
