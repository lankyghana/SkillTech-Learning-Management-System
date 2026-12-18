<?php

namespace App\Services\Admin;

use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\User;
use App\Services\InstallmentOverdue;
use App\Services\Payments\PaymentAllocator;
use App\Support\Admin\Refused;
use App\Support\AuditTrail;
use App\Support\Payments\PaidAmount;
use App\Support\Payments\StudentPaymentLock;
use Illuminate\Support\Facades\DB;

/**
 * Records a refund an administrator has already made in the payment provider's dashboard (#44).
 * Nothing is sent to the provider. The payment row is not changed: what the student has paid
 * becomes the payment less its refunds, and the enrolment's paid amount, balance, payment status
 * and installment allocations are worked out again from that, by the same rules confirmation uses.
 */
final class PaymentRefunds
{
    /**
     * @return array{refund: PaymentRefund, payment: Payment, enrollment: ?array<string, mixed>}
     *
     * @throws Refused when the payment is not successful or the amount is more than is left
     */
    public function record(User $actor, string $paymentId, int $amountMinor, string $reason, ?string $providerReference): array
    {
        // Whose payment, read before the transaction: the student's lock must be its first statement.
        $studentId = Payment::query()->whereKey($paymentId)->value('student_id')
            ?? abort(404);

        [$refund, $enrollmentId] = DB::transaction(function () use ($actor, $paymentId, $studentId, $amountMinor, $reason, $providerReference) {
            $student = StudentPaymentLock::acquire($studentId);

            /** @var Payment $payment */
            $payment = Payment::query()->withRefunded()->whereKey($paymentId)->lockForUpdate()->firstOrFail();

            if ($payment->status !== Payment::SUCCESSFUL) {
                throw new Refused(409, 'PAYMENT_NOT_SUCCESSFUL', 'Only a confirmed payment can be refunded.', ['status' => $payment->status]);
            }

            $refundable = $payment->netMinor();
            if ($amountMinor > $refundable) {
                throw new Refused(422, 'REFUND_TOO_LARGE', 'The refund is more than is left of this payment.', [
                    'amount_minor' => $payment->amountMinor(),
                    'refunded_minor' => $payment->refundedMinor(),
                    'refundable_minor' => $refundable,
                ]);
            }

            $refund = PaymentRefund::query()->create([
                'payment_id' => $payment->id,
                'amount_minor' => $amountMinor,
                'currency' => strtoupper((string) $payment->currency),
                'reason' => $reason,
                'provider_reference' => $providerReference,
                'refunded_by' => $actor->id,
                'refunded_at' => now(),
            ]);

            $enrollment = $this->recalculateEnrollment($payment);

            AuditTrail::log(
                'payment.refund_recorded',
                $actor,
                'payment',
                $payment->id,
                before: ['refunded_minor' => $payment->refundedMinor()] + ($enrollment['before'] ?? []),
                after: ['refunded_minor' => $payment->refundedMinor() + $amountMinor] + ($enrollment['after'] ?? []),
                reason: $reason,
                context: [
                    'refund_id' => (string) $refund->id,
                    'amount_minor' => $amountMinor,
                    'currency' => $refund->currency,
                    'provider_reference' => $providerReference,
                ],
                subject: $student,
            );

            return [$refund, $enrollment['id'] ?? null];
        }, 3);

        if ($enrollmentId !== null) {
            // The refunded money leaves the installments it paid, newest payment first (#44).
            app(PaymentAllocator::class)->sync($enrollmentId, $actor);
            // An installment the refund leaves unpaid can be overdue again. Reported, never undoes the refund.
            rescue(fn () => app(InstallmentOverdue::class)->sync($enrollmentId));
        }

        $payment = Payment::query()->withRefunded()->findOrFail($paymentId);
        $enrollment = $enrollmentId === null ? null : (array) DB::table('enrollments')->where('id', $enrollmentId)
            ->first(['id', 'total_price', 'amount_paid', 'balance_due', 'payment_status']);

        return ['refund' => $refund, 'payment' => $payment, 'enrollment' => $enrollment];
    }

    /**
     * The enrolment's paid amount, balance and payment status from its payments less refunds.
     * Its agreed total is never changed. Runs under the student's lock.
     *
     * @return ?array{id: string, before: array<string, mixed>, after: array<string, mixed>}
     */
    private function recalculateEnrollment(Payment $payment): ?array
    {
        $id = DB::table('enrollments')
            ->where('student_id', $payment->student_id)
            ->where('course_id', $payment->course_id)
            ->value('id');
        if ($id === null) {
            return null;
        }

        $row = DB::table('enrollments')->where('id', $id)->lockForUpdate()->first();
        $course = $payment->course()->firstOrFail();
        $total = (float) $row->total_price;
        $paid = PaidAmount::forCourse($payment->student_id, $course, $payment->currency);

        $after = ['amount_paid' => $paid];
        // An enrolment with no agreed price keeps its balance and status, as confirmation does.
        if ($total > 0) {
            $balance = max(0.0, round($total - $paid, 2));
            $after += ['balance_due' => $balance, 'payment_status' => $balance <= 0.0 ? 'paid' : 'pending'];
        }

        DB::table('enrollments')->where('id', $id)->update($after + ['updated_at' => now()]);

        return [
            'id' => (string) $id,
            'before' => array_intersect_key((array) $row, $after),
            'after' => $after,
        ];
    }
}
