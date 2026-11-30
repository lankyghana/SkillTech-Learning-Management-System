<?php

namespace App\Support;

use App\Mail\AdminActivation;
use App\Models\AdminInvitation;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The only way to make an existing account an administrator through the application. An
 * administrator invites the account; whoever controls its email address opens the single-use,
 * time-limited link and sets a new password; only then is the role granted.
 */
class AdminInvitations
{
    public static function assertDeliverable(): void
    {
        if (! AccountLinks::available()) {
            throw new HttpResponseException(response()->json([
                'message' => 'Administrator activation needs email delivery and FRONTEND_URL to be configured on the server. Until then, use php artisan app:bootstrap-admin on the server.',
                'code' => 'MAIL_UNAVAILABLE',
            ], 503));
        }
    }

    /**
     * Replace any open invitation with a new one. Call inside the account change transaction,
     * then pass the result to deliver() after it commits.
     *
     * @return array{invitation: AdminInvitation, token: string}
     */
    public static function issue(User $inviter, User $invitee): array
    {
        if ($invitee->isAccountRestricted()) {
            throw new AccountChangeRefused(409, 'Reactivate this account before inviting it to be an administrator.', 'ACCOUNT_RESTRICTED', $invitee);
        }

        self::revoke($invitee, $inviter);

        $token = Str::random(64);

        $invitation = AdminInvitation::create([
            'user_id' => $invitee->id,
            'email' => $invitee->email,
            'token_hash' => self::hash($token),
            'invited_by' => $inviter->id,
            'expires_at' => now()->addMinutes(self::lifetimeMinutes()),
        ]);

        AuditTrail::record('admin.invited', $inviter, $invitee, ['invitation_id' => $invitation->id]);

        return ['invitation' => $invitation, 'token' => $token];
    }

    /**
     * Sent at once rather than queued, so the link is never stored in the jobs table.
     *
     * @param  array{invitation: AdminInvitation, token: string}  $issued
     */
    public static function deliver(#[\SensitiveParameter] array $issued): bool
    {
        $invitation = $issued['invitation'];

        try {
            Mail::to($invitation->email)->send(new AdminActivation(
                AccountLinks::to('activate-admin', ['token' => $issued['token']]),
                $invitation->expires_at->toDayDateTimeString() . ' ' . config('app.timezone'),
            ));

            return true;
        } catch (Throwable $e) {
            // The message of a mail error is not logged, in case it repeats the content.
            Log::error('An administrator activation email could not be sent.', [
                'invitation_id' => $invitation->id,
                'exception' => $e::class,
            ]);
            $invitation->forceFill(['revoked_at' => now()])->save();
            AuditTrail::recordRefusal('admin.invitation_not_delivered', null, User::find($invitation->user_id), [
                'invitation_id' => $invitation->id,
            ]);

            return false;
        }
    }

    /** Withdraw every open invitation of an account. */
    public static function revoke(User $invitee, ?User $actor, string $source = 'api'): int
    {
        $open = AdminInvitation::query()->open()->where('user_id', $invitee->id)->lockForUpdate()->get();

        foreach ($open as $invitation) {
            $invitation->forceFill(['revoked_at' => now()])->save();
            AuditTrail::record('admin.invitation_revoked', $actor, $invitee, ['invitation_id' => $invitation->id], $source);
        }

        return $open->count();
    }

    /**
     * Grant the role to the holder of a valid link, replacing the account's password.
     *
     * @return bool false when the link cannot be used; the reason is deliberately not disclosed
     *
     * @throws ValidationException the new password is not acceptable; the link stays usable
     */
    public static function accept(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): bool
    {
        $found = AdminInvitation::query()->where('token_hash', self::hash($token))->first();

        if (! $found) {
            return false;
        }

        return DB::transaction(function () use ($found, $password) {
            // The same lock order as account changes: administrators, account, invitation.
            $admins = AccountProtection::lockedActiveAdmins();
            $user = User::query()->lockForUpdate()->find($found->user_id);
            $invitation = AdminInvitation::query()->lockForUpdate()->find($found->id);

            $usable = $user
                && $invitation?->isUsable()
                // Whoever invited must still be allowed to grant the role.
                && $admins->contains(fn (User $admin) => $admin->id === $invitation->invited_by)
                && ! $user->isAccountRestricted()
                && ! $user->isAdmin()
                && ! $user->isEnvAdmin()
                && strcasecmp((string) $user->email, $invitation->email) === 0;

            if (! $usable) {
                return false;
            }

            $problem = AdminPassword::weakness($password, (string) $user->email);

            // A password someone else may know must not carry over to the new role.
            if ($problem === null && Hash::check($password, (string) $user->password)) {
                $problem = 'Choose a password that this account has not been using.';
            }

            if ($problem !== null) {
                throw ValidationException::withMessages(['password' => [$problem]]);
            }

            $previousRole = $user->role;

            $user->forceFill([
                'password' => Hash::make($password),
                'remember_token' => null,
                'role' => 'admin',
                'status' => 'active',
                'has_active_enrollment' => true,
                'email_verified_at' => now(),
            ])->save();

            $user->tokens()->delete();
            Password::broker()->deleteToken($user);
            $invitation->forceFill(['accepted_at' => now()])->save();

            AuditTrail::record('admin.activated', $user, $user, [
                'invitation_id' => $invitation->id,
                'invited_by' => $invitation->invited_by,
                'previous_role' => $previousRole,
            ]);

            return true;
        });
    }

    private static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    private static function lifetimeMinutes(): int
    {
        $minutes = (int) config('security.admin_invitation_minutes');

        return $minutes > 0 ? $minutes : 1440;
    }
}
