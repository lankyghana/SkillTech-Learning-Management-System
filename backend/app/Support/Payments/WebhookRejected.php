<?php

namespace App\Support\Payments;

use RuntimeException;

/** A notification that is not acted on. The message and status are what the sender is told. */
class WebhookRejected extends RuntimeException
{
    private function __construct(
        string $message,
        public readonly int $status,
        public readonly bool $badSignature = false,
    ) {
        parent::__construct($message);
    }

    public static function notConfigured(string $message): self
    {
        return new self($message, 400);
    }

    public static function badSignature(): self
    {
        return new self('Invalid signature', 401, true);
    }

    public static function badPayload(string $message = 'Invalid payload'): self
    {
        return new self($message, 400);
    }
}
