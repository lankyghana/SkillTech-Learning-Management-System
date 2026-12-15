<?php

namespace App\Services;

use RuntimeException;

/** An assessment step that cannot be done now (#73). */
final class QuizAssessmentRefused extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }
}
