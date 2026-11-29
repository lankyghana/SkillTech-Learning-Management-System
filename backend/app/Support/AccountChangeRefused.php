<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;

/** An account change that the protection rules do not allow. */
class AccountChangeRefused extends HttpResponseException
{
    public function __construct(
        int $status,
        string $message,
        public readonly ?string $reason = null,
        public readonly ?User $subject = null,
    ) {
        parent::__construct(response()->json(
            array_filter(['message' => $message, 'code' => $reason]),
            $status,
        ));
    }
}
