<?php

namespace App\Services\Discounts;

use App\Models\DiscountCode;

/** A code that has been checked against a course and a total: what it takes off, in minor units. */
final class DiscountApplication
{
    public function __construct(
        public readonly DiscountCode $code,
        public readonly int $originalMinor,
        public readonly int $discountMinor,
        public readonly int $finalMinor,
        public readonly string $currency,
    ) {}
}
