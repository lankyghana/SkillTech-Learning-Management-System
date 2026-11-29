<?php

namespace App\Services;

final class EnrollmentAccessDecision
{
    private function __construct(
        public readonly bool $allowed,
        public readonly int $status,
        public readonly array $payload,
    ) {
    }

    public static function allow(): self
    {
        return new self(true, 200, []);
    }

    public static function deny(int $status, array $payload): self
    {
        return new self(false, $status, $payload);
    }
}
