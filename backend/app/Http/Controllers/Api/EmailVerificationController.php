<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\EmailKey;
use App\Support\EmailVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

use function Illuminate\Support\defer;

use Illuminate\Support\Facades\Log;

/**
 * Both routes are public: a newly registered student has no session until the first payment.
 */
class EmailVerificationController extends Controller
{
    private const SENT = 'If an unverified account exists for that address, a verification link has been sent to it.';

    public function send(Request $request): JsonResponse
    {
        if (! EmailVerification::available()) {
            Log::error('Email verification is unavailable: configure mail delivery and an https FRONTEND_URL, and run the migrations.');

            return response()->json([
                'message' => 'Email verification is not available at the moment. Please try again later.',
                'code' => 'EMAIL_VERIFICATION_UNAVAILABLE',
            ], 503);
        }

        /** @var User|null $user */
        $user = $request->user('sanctum');

        // A signed-in owner can be told what really happened. Any address in the body is ignored.
        if ($user) {
            return $this->sendToOwner($user);
        }

        $email = $request->validate(['email' => 'required|string|email|max:255'])['email'];

        // Done after the response, and the same answer for every address, so that neither says
        // anything about an account.
        defer(function () use ($email) {
            $found = User::query()->where('email', $email)->first();

            if ($found && EmailKey::matches($email, (string) $found->email)
                && $found->email_verified_at === null && ! $found->isAccountRestricted()) {
                EmailVerification::send($found);
            }
        });

        return response()->json(['message' => self::SENT]);
    }

    public function verify(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|string|email|max:255',
            'token' => 'required|string|max:255',
        ]);

        $outcome = EmailVerification::available()
            ? EmailVerification::verify($validated['email'], $validated['token'])
            : EmailVerification::INVALID;

        return match ($outcome) {
            EmailVerification::VERIFIED => response()->json(['message' => 'Your email address is verified.', 'code' => 'EMAIL_VERIFIED']),
            EmailVerification::ALREADY_VERIFIED => response()->json(['message' => 'Your email address was already verified.', 'code' => 'ALREADY_VERIFIED']),
            default => response()->json([
                'message' => 'This verification link is invalid, has expired or was already used. Request a new one if your address is not verified yet.',
                'code' => 'INVALID_VERIFICATION_LINK',
            ], 422),
        };
    }

    private function sendToOwner(User $user): JsonResponse
    {
        if ($user->isAccountRestricted()) {
            return response()->json([
                'message' => 'This account is restricted. Please contact an administrator.',
                'code' => 'ACCOUNT_RESTRICTED',
            ], 403);
        }

        if ($user->email_verified_at !== null) {
            return response()->json(['message' => 'Your email address is already verified.', 'code' => 'ALREADY_VERIFIED']);
        }

        if (! EmailVerification::send($user)) {
            return response()->json([
                'message' => 'The verification email could not be sent. Please try again later.',
                'code' => 'EMAIL_NOT_SENT',
            ], 502);
        }

        return response()->json(['message' => 'A verification link has been sent to your email address.', 'code' => 'VERIFICATION_SENT']);
    }
}
