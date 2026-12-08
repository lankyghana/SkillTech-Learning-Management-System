<?php

namespace App\Support\Payments;

/**
 * A provider notification in the platform's own terms.
 *
 * It carries a reference and nothing else. The amount, currency and status are always taken from
 * the provider by PaymentSettlement, never from the notification.
 */
final class WebhookEvent
{
    private function __construct(public readonly ?string $reference) {}

    /** The provider says this payment succeeded. It is still verified before anything changes. */
    public static function paymentSucceeded(string $reference): self
    {
        return new self($reference);
    }

    /** An authentic notification that needs no action. */
    public static function ignored(): self
    {
        return new self(null);
    }
}
