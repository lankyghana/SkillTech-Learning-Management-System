<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AccountLinks;
use App\Support\AdminPassword;
use App\Support\AuditTrail;
use App\Support\EmailKey;
use App\Support\LoginThrottle;
use Illuminate\Http\Request;

use function Illuminate\Support\defer;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Password reset with Laravel's password broker: the token is stored hashed, expires
 * (config/auth.php) and is deleted when used.
 */
class PasswordResetController extends Controller
{
    private const SENT = 'If an account exists for that address, a password reset link has been sent to it.';

    public function sendLink(Request $request)
    {
        $email = $request->validate(['email' => 'required|string|email|max:255'])['email'];

        // The same answer for every address, so it says nothing about any account.
        if (! AccountLinks::available()) {
            Log::error('Password reset is unavailable: configure mail delivery and an https FRONTEND_URL.');

            return response()->json([
                'message' => 'Password reset is not available at the moment. Please contact an administrator.',
                'code' => 'PASSWORD_RESET_UNAVAILABLE',
            ], 503);
        }

        // Done after the response, so that its timing does not show whether the account exists.
        defer(fn () => $this->deliver($email));

        return response()->json(['message' => self::SENT]);
    }

    public function reset(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|string|email|max:255',
            'token' => 'required|string|max:255',
            'password' => ['required', 'string', 'confirmed', 'min:8', 'max:255', 'regex:/[A-Za-z]/', 'regex:/\d/'],
        ]);

        $status = DB::transaction(function () use ($validated) {
            // Two requests with one link are handled one after the other.
            User::query()->where('email', $validated['email'])->lockForUpdate()->first();

            return Password::broker()->reset(
                [
                    'email' => $validated['email'],
                    'token' => $validated['token'],
                    'password' => $validated['password'],
                ],
                function (User $user, string $password) {
                    if ($user->isAccountRestricted()) {
                        $this->refuseLink();
                    }

                    // Thrown before anything changes, so the link can be used again.
                    $problem = $user->isAdmin() ? AdminPassword::weakness($password, (string) $user->email) : null;
                    if ($problem !== null) {
                        throw ValidationException::withMessages(['password' => [$problem]]);
                    }

                    $user->forceFill(['password' => Hash::make($password), 'remember_token' => null])->save();
                    $user->tokens()->delete();

                    if ($user->isAdmin()) {
                        AuditTrail::record('admin.password_reset', $user, $user);
                    }
                },
            );
        });

        if ($status !== Password::PASSWORD_RESET) {
            $this->refuseLink();
        }

        LoginThrottle::forget($validated['email'], (string) $request->ip());

        return response()->json(['message' => 'Your password has been changed. Sign in with the new password.']);
    }

    private function deliver(string $email): void
    {
        try {
            // Only the address as stored, apart from capitals: other spellings the database
            // accepts would each get their own allowance of emails to the same inbox.
            $stored = User::query()->where('email', $email)->value('email');
            if ($stored === null || ! EmailKey::matches($email, (string) $stored)) {
                return;
            }

            Password::broker()->sendResetLink(['email' => $email], function (User $user, #[\SensitiveParameter] string $token) {
                if ($user->isAccountRestricted()) {
                    Password::broker()->deleteToken($user);

                    return;
                }

                $user->sendPasswordResetNotification($token);
            });
        } catch (Throwable $e) {
            // The message of a mail error is not logged, in case it repeats the content.
            Log::error('A password reset email could not be sent.', ['exception' => $e::class]);
        }
    }

    private function refuseLink(): never
    {
        abort(response()->json([
            'message' => 'This password reset link is invalid or has expired. Request a new one.',
            'code' => 'INVALID_RESET_LINK',
        ], 422));
    }
}
