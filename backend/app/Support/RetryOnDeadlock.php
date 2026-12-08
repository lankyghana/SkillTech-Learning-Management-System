<?php

namespace App\Support;

use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runs a cache statement again when the database ended it as a deadlock, at most three times in all.
 *
 * Inside a transaction nothing is retried: the deadlock has undone the caller's work too, so only the
 * caller can try again.
 */
class RetryOnDeadlock
{
    use DetectsConcurrencyErrors;

    private const ATTEMPTS = 3;

    public static function run(Closure $statement): mixed
    {
        $detector = new self;

        return retry(
            self::ATTEMPTS,
            $statement,
            fn (int $attempt) => random_int(1, 5) * $attempt,
            fn (Throwable $e) => $e instanceof QueryException
                && DB::transactionLevel() === 0
                && $detector->causedByConcurrencyError($e),
        );
    }
}
