<?php

namespace App\Support\Admin;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An administrator action that the rules do not allow. Thrown inside a transaction it rolls the
 * transaction back; it renders as `{ message, code, ...details }` with the given status.
 */
class Refused extends RuntimeException
{
    /** @param  array<string, mixed>  $details */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(
            ['message' => $this->getMessage(), 'code' => $this->errorCode] + $this->details,
            $this->status,
        );
    }
}
