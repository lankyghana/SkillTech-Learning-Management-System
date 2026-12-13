<?php

namespace App\Services;

use RuntimeException;

/** A lifecycle change an assignment cannot make from where it is now (#69). */
final class AssignmentTransitionRefused extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }
}
