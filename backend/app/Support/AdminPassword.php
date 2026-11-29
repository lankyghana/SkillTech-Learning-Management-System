<?php

namespace App\Support;

/**
 * Refuses guessable administrator passwords. The server-side paths (app:bootstrap-admin and
 * AdminUserSeeder) use problem(), which exempts local development and tests. Passwords
 * chosen through the application use weakness(), which always applies.
 */
class AdminPassword
{
    private const MINIMUM_LENGTH = 12;

    private const MINIMUM_DISTINCT_CHARACTERS = 5;

    /** Parts of the defaults and examples that have appeared in this repository. */
    private const PREDICTABLE_WORDS = ['password', 'changeme'];

    /** @return string|null why the password is refused, or null when it is acceptable */
    public static function problem(string $password, string $email): ?string
    {
        return app()->environment('local', 'testing') ? null : self::weakness($password, $email);
    }

    /** @return string|null why the password is too weak for an administrator, or null */
    public static function weakness(#[\SensitiveParameter] string $password, string $email): ?string
    {
        if (mb_strlen($password) < self::MINIMUM_LENGTH) {
            return 'The administrator password must be at least ' . self::MINIMUM_LENGTH . ' characters long.';
        }

        foreach (self::PREDICTABLE_WORDS as $word) {
            if (stripos($password, $word) !== false) {
                return "The administrator password must not contain \"{$word}\".";
            }
        }

        if (strcasecmp($password, $email) === 0) {
            return 'The administrator password must not be the email address.';
        }

        if (count(array_unique(mb_str_split($password))) < self::MINIMUM_DISTINCT_CHARACTERS) {
            return 'The administrator password repeats too few characters.';
        }

        return null;
    }
}
