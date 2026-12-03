<?php

namespace App\Services\Admin;

use App\Models\Payment;
use App\Models\PaymentReview;
use App\Models\User;
use App\Support\Admin\Refused;
use App\Support\AuditTrail;
use App\Support\Payments\GatewayUnavailableException;
use App\Support\Payments\PaymentSettlement;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The only two things an administrator may do to a payment.
 *
 *  - **Review**: add a note ("reviewed" or "flagged"). The payment row is not touched.
 *  - **Re-verify**: ask the payment provider again about a payment that is not confirmed. The
 *    provider's answer is applied by the same code the webhook and the browser callback use, so
 *    amount and currency checks, row locking and fulfilment are identical. An administrator
 *    cannot mark a payment successful, change an amount, a status, a reference or a currency,
 *    and cannot touch a payment that is already successful.
 */
final class PaymentAdministration
{
    /** What a re-verification found, in words an administrator can act on. */
    private const OUTCOMES = [
        PaymentSettlement::SUCCESSFUL => 'The provider confirmed the payment. It is now successful and the enrolment was updated.',
        PaymentSettlement::PENDING => 'The provider has not completed this payment yet. Nothing was changed.',
        PaymentSettlement::FAILED => 'The provider reports the payment failed. It is now marked failed.',
        PaymentSettlement::AMOUNT_MISMATCH => 'The provider reports a smaller amount than was expected. The payment is marked failed and no access was granted.',
        PaymentSettlement::CURRENCY_MISMATCH => 'The provider reports a different currency than was expected. The payment is marked failed and no access was granted.',
    ];

    public function review(User $actor, string $paymentId, string $decision, ?string $note): PaymentReview
    {
        return DB::transaction(function () use ($actor, $paymentId, $decision, $note) {
            /** @var Payment $payment */
            $payment = Payment::query()->findOrFail($paymentId);

            $review = PaymentReview::query()->create([
                'payment_id' => $payment->id,
                'reviewer_id' => $actor->id,
                'decision' => $decision,
                'note' => $note,
            ]);

            AuditTrail::log(
                'payment.' . $decision,
                $actor,
                'payment',
                $payment->id,
                after: ['decision' => $decision, 'note' => $note],
                context: ['payment_status' => $payment->status, 'amount_minor' => $payment->amountMinor(), 'currency' => $payment->currency],
                subject: User::query()->find($payment->student_id),
            );

            return $review;
        });
    }

    /**
     * @return array{outcome: string, message: string, payment: Payment}
     *
     * @throws Refused when the payment is already successful
     * @throws GatewayUnavailableException the provider could not be asked; nothing changed
     * @throws RuntimeException the gateway is unsupported or not configured
     */
    public function reverify(User $actor, string $paymentId, string $reason): array
    {
        /** @var Payment $payment */
        $payment = Payment::query()->findOrFail($paymentId);

        if ($payment->status === Payment::SUCCESSFUL) {
            throw new Refused(409, 'ALREADY_SUCCESSFUL', 'This payment is already confirmed. A confirmed payment is never changed.', ['status' => $payment->status]);
        }

        $reference = (string) ($payment->reference ?: $payment->paystack_reference);
        if ($reference === '') {
            throw new Refused(422, 'NO_REFERENCE', 'This payment has no provider reference to verify.');
        }

        $subject = User::query()->find($payment->student_id);
        $before = ['status' => $payment->status];

        // Recorded before the provider is asked: the attempt is on record even if the provider is down.
        AuditTrail::log('payment.reverify_requested', $actor, 'payment', $payment->id, before: $before, reason: $reason, subject: $subject);

        // settle() takes the student's lock itself and never holds it during the provider call.
        $outcome = PaymentSettlement::settle($payment, $reference);

        $fresh = Payment::query()->findOrFail($paymentId);

        AuditTrail::log(
            'payment.reverified',
            $actor,
            'payment',
            $payment->id,
            before: $before,
            after: ['status' => $fresh->status],
            reason: $reason,
            context: ['outcome' => $outcome],
            subject: $subject,
        );

        return ['outcome' => $outcome, 'message' => self::OUTCOMES[$outcome] ?? 'Verification finished.', 'payment' => $fresh];
    }
}
