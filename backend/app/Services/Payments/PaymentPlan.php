<?php

namespace App\Services\Payments;

use App\Models\Course;
use App\Models\EnrollmentIntent;
use App\Models\User;
use App\Services\Discounts\DiscountApplication;

/**
 * Whether a payment may start, and for how much: the result of PaymentPlanner (#99).
 *
 * It is worked out twice, once before the provider is asked and once when the payment is recorded,
 * and the two must agree on {@see terms()} or the payer is told their balance changed.
 */
final class PaymentPlan
{
    public function __construct(
        public readonly User $user,
        public readonly ?EnrollmentIntent $intent,
        public readonly Course $course,
        public readonly float $amount,
        public readonly int $amountMinor,
        public readonly int $agreedTotalMinor,
        public readonly string $currency,
        public readonly string $gateway,
        public readonly string $frontendUrl,
        public readonly ?DiscountApplication $discount = null,
    ) {}

    /**
     * What was priced. The total as well as the amount: an enrolment fee is the same whatever the
     * course costs.
     *
     * @return array<string, mixed>
     */
    public function terms(): array
    {
        return [
            'amount_minor' => $this->amountMinor,
            'currency' => $this->currency,
            'gateway' => $this->gateway,
            'agreed_total_minor' => $this->agreedTotalMinor,
        ] + ($this->discount ? [
            // A different code or discount between the two plannings means the price changed.
            'discount_code_id' => (string) $this->discount->code->getKey(),
            'discount_minor' => $this->discount->discountMinor,
        ] : []);
    }
}
