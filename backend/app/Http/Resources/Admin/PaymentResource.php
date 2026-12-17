<?php

namespace App\Http\Resources\Admin;

use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment as administrators see it. Fields are named here, never copied from the row: the
 * provider's response, the verification token and the checkout link are not part of any output.
 *
 * @mixin Payment
 */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Payment $payment */
        $payment = $this->resource;
        $student = $payment->relationLoaded('student') ? $payment->student : null;
        $course = $payment->relationLoaded('course') ? $payment->course : null;
        $review = $payment->relationLoaded('latestReview') ? $payment->latestReview : null;

        // Which installment(s) this payment settled, when the caller worked it out (PaymentInstallments).
        $settles = $payment->relationLoaded('settles') ? $payment->getRelation('settles') : null;

        return [
            'id' => (string) $payment->id,
            'reference' => $payment->reference ?: $payment->paystack_reference,
            'student_id' => $payment->student_id,
            'course_id' => (string) $payment->course_id,
            'student' => $student ? [
                'id' => $student->id,
                'name' => $student->full_name ?: $student->name,
                'email' => $student->email,
            ] : null,
            'course' => $course ? ['id' => (string) $course->id, 'title' => $course->title] : null,
            'amount' => $payment->amountMinor() / 100,
            'amount_minor' => $payment->amountMinor(),
            'currency' => $payment->currency,
            // Refunds recorded against it (#44); the amount above is what the provider confirmed.
            'refunded_minor' => $payment->refundedMinor(),
            'net_minor' => $payment->netMinor(),
            'status' => $payment->status,
            'payment_method' => $payment->payment_method,
            'gateway' => $payment->gateway,
            'payment_type' => $payment->payment_type,
            'created_at' => $payment->created_at?->toIso8601String(),
            // Set by server-side verification only. Payments confirmed before this field existed
            // carry their last update time, which is approximate.
            'verified_at' => $payment->verified_at?->toIso8601String(),
            'latest_review' => $review ? [
                'decision' => $review->decision,
                'note' => $review->note,
                'created_at' => $review->created_at?->toIso8601String(),
            ] : null,
        ] + ($settles === null ? [] : ['installments' => $settles->values()->all()]);
    }
}
