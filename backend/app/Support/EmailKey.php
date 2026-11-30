<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * The identity of an email address for rate limiting. Capitals, spaces, invisible characters and
 * common accented spellings share one key.
 *
 * A database collation treats far more spellings as equal than this can reproduce, so a limit
 * only holds if an address also has to match the stored one before it acts on that account.
 */
class EmailKey
{
    public static function for(string $email): string
    {
        // Lower case first, so that two addresses that matches() accepts always share a key.
        $normalised = preg_replace('/[^\x21-\x7e]/', '', Str::lower(Str::ascii(Str::lower($email))));

        return hash('sha256', (string) $normalised);
    }

    /** Whether two addresses are the same apart from capitals and surrounding spaces. */
    public static function matches(string $given, string $stored): bool
    {
        return Str::lower(trim($given)) === Str::lower(trim($stored));
    }
}
