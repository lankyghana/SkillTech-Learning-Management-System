<?php

namespace App\Services\Discounts;

/** Why a discount code cannot be used. The message is safe to show to the student. */
final class DiscountRefusal
{
    public const INVALID = 'DISCOUNT_INVALID';

    public const EXPIRED = 'DISCOUNT_EXPIRED';

    public const EXHAUSTED = 'DISCOUNT_EXHAUSTED';

    public const NOT_FOR_COURSE = 'DISCOUNT_NOT_FOR_COURSE';

    public const NOT_APPLICABLE = 'DISCOUNT_NOT_APPLICABLE';

    public const CURRENCY_MISMATCH = 'DISCOUNT_CURRENCY_MISMATCH';

    public const ALREADY_USED = 'DISCOUNT_ALREADY_USED';

    public const FULL_PAYMENT_ONLY = 'DISCOUNT_FULL_PAYMENT_ONLY';

    public const COVERS_TOTAL = 'DISCOUNT_COVERS_TOTAL';

    public const NOT_FULL = 'DISCOUNT_NOT_FULL';

    public function __construct(public readonly string $code, public readonly string $message) {}

    /** Unknown, switched off and not yet started all read the same, so codes cannot be probed. */
    public static function invalid(): self
    {
        return new self(self::INVALID, 'This discount code is not valid.');
    }

    /** @return array{message: string, code: string} */
    public function body(): array
    {
        return ['message' => $this->message, 'code' => $this->code];
    }
}
