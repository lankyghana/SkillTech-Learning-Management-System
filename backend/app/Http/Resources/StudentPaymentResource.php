<?php

namespace App\Http\Resources;

use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment as the student who made it sees it (#50). Built from the same records and the same
 * installment split (PaymentInstallments) as the administrators' per-student history (#38), but
 * every field is named here: provider responses, tokens, checkout links and administrators'
 * review notes are never part of it.
 *
 * @mixin Payment
 */
class StudentPaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Payment $payment */
        $payment = $this->resource;
        $course = $payment->relationLoaded('course') ? $payment->course : null;
        $settles = $payment->relationLoaded('settles') ? $payment->getRelation('settles') : collect();

        return [
            'id' => (string) $payment->id,
            'course_id' => (string) $payment->course_id,
            'course_title' => $course?->title,
            // Major units, as before (#61); amount_minor is exact.
            'amount' => $payment->amountMinor() / 100,
            'amount_minor' => $payment->amountMinor(),
            'currency' => $payment->currency,
            'status' => $payment->status,
            'payment_type' => $payment->payment_type,
            'reference' => $payment->reference ?: $payment->paystack_reference,
            'created_at' => $payment->created_at?->toIso8601String(),
            // When the provider confirmed it; null until then.
            'verified_at' => $payment->verified_at?->toIso8601String(),
            // Refunds recorded against it (#44).
            'refunded_minor' => $payment->refundedMinor(),
            // The installment(s) this payment settled, oldest first; empty when it settled none.
            'installments' => collect($settles)->map(fn (array $part) => [
                'sequence' => $part['sequence'],
                'due_on' => $part['due_on'],
                'amount_minor' => $part['amount_minor'],
                'currency' => $part['currency'],
            ])->values()->all(),
        ];
    }
}
