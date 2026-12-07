<?php

namespace App\Support;

use Illuminate\Cache\RateLimiter;

/**
 * The framework's rate limiter, able to survive MySQL ending its counter insert as a deadlock.
 *
 * With the database cache, two requests that create the same counter at the same moment both run
 * "insert ignore". Each takes a shared lock for the duplicate-key check and then needs the other's
 * to be gone, so MySQL rolls one statement back. Every API request is counted, so without a retry
 * that request fails with a server error.
 *
 * The rolled-back insert wrote nothing, and by the time it is tried again the counter exists. The
 * request is still counted, so the retry does not loosen a limit.
 */
class RetryingRateLimiter extends RateLimiter
{
    public function increment($key, $decaySeconds = 60, $amount = 1)
    {
        return RetryOnDeadlock::run(fn () => parent::increment($key, $decaySeconds, $amount));
    }
}
