<?php

namespace App\Services\Payments;

use Illuminate\Http\JsonResponse;

/**
 * A payment request that was refused, as the status and body the client receives (#99).
 *
 * The payment services return one instead of throwing. That is deliberate: a refusal found inside
 * a transaction must leave the transaction committed as it stood, which an exception would not.
 */
final class PaymentRefusal
{
    /** @param array<string, mixed> $body */
    private function __construct(
        public readonly int $status,
        public readonly array $body,
    ) {}

    /** @param array<string, mixed> $body */
    public static function of(int $status, array $body): self
    {
        return new self($status, $body);
    }

    /** The signed-in account is not the one the enrolment or payment belongs to. */
    public static function accountMismatch(): self
    {
        return new self(403, [
            'message' => 'You are signed in to a different account. Sign out to continue.',
            'code' => 'ACCOUNT_MISMATCH',
        ]);
    }

    public function toResponse(): JsonResponse
    {
        return response()->json($this->body, $this->status);
    }
}
