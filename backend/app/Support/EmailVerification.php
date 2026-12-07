<?php

namespace App\Support;

use App\Mail\VerifyEmailAddress;
use App\Models\User;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Proof that an account's owner can read its email address (#3).
 *
 * Tokens use Laravel's token repository on their own table (config/auth.php), so they are stored
 * hashed, expire, are replaced by a newer one and are deleted when used. They are not password
 * reset tokens and neither kind works as the other.
 *
 * Verifying sets users.email_verified_at and nothing else: no role, status or enrolment changes.
 * No operation requires a verified address; see docs/AUTHENTICATION.md for why.
 */
class EmailVerification
{
    public const VERIFIED = 'verified';

    public const ALREADY_VERIFIED = 'already_verified';

    public const INVALID = 'invalid';

    /** Needs private email delivery (AccountLinks) and the token table. */
    public static function available(): bool
    {
        return AccountLinks::available() && self::hasTable();
    }

    /**
     * Sent at once rather than queued, so the link is never stored in the jobs table.
     *
     * @return bool false when the email could not be sent; the account is unaffected
     */
    public static function send(User $user): bool
    {
        try {
            $token = self::broker()->createToken($user);
            $minutes = (int) config('auth.passwords.email_verification.expire');

            Mail::to($user->email)->send(new VerifyEmailAddress(
                AccountLinks::to('verify-email', ['token' => $token, 'email' => (string) $user->email]),
                now()->addMinutes($minutes)->toDayDateTimeString() . ' ' . config('app.timezone'),
            ));

            return true;
        } catch (Throwable $e) {
            // The message of a mail error is not logged, in case it repeats the content.
            Log::error('A verification email could not be sent.', ['user_id' => $user->id, 'exception' => $e::class]);

            return false;
        }
    }

    /** @return string one of the constants above; the reason for a refusal is deliberately not disclosed */
    public static function verify(string $email, #[\SensitiveParameter] string $token): string
    {
        return DB::transaction(function () use ($email, $token) {
            // Two requests with one link are handled one after the other.
            $user = User::query()->where('email', $email)->lockForUpdate()->first();

            if (! $user
                || ! EmailKey::matches($email, (string) $user->email)
                || $user->isAccountRestricted()
                || ! self::broker()->tokenExists($user, $token)) {
                return self::INVALID;
            }

            self::broker()->deleteToken($user);

            if ($user->email_verified_at !== null) {
                return self::ALREADY_VERIFIED;
            }

            $user->forceFill(['email_verified_at' => now()])->save();

            return self::VERIFIED;
        });
    }

    /** Withdraws any unused link: the account was closed, deleted or is about to change address. */
    public static function forget(User $user): void
    {
        if (self::hasTable()) {
            self::broker()->deleteToken($user);
        }
    }

    private static function hasTable(): bool
    {
        return Schema::hasTable((string) config('auth.passwords.email_verification.table'));
    }

    private static function broker(): PasswordBroker
    {
        return Password::broker('email_verification');
    }
}
