<?php

namespace App\Support\Payments;

use RuntimeException;

/**
 * The provider could not be asked about a transaction (network error or error response).
 * The payment's outcome is unknown, so its status must not change.
 */
class GatewayUnavailableException extends RuntimeException
{
}
