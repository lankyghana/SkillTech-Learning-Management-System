<?php

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rules for account changes made through user management.
 *
 * A protected administrator is a stored administrator whose address is listed in
 * ADMIN_EMAILS (config/admin.php). Through the API such an account cannot be deleted,
 * deactivated, demoted or given another address, only its holder can change its password,
 * and no account can become one. These changes are made on the server. Administrators who
 * are not listed are managed normally, except that one active administrator must remain.
 */
class AccountProtection
{
    /**
     * Apply an account change on behalf of an administrator. The administrator rows stay
     * locked until the change is committed, so two administrators cannot remove each other
     * at the same moment. Any refusal inside the change rolls all of it back and is recorded.
     */
    public static function change(User $actor, Closure $change): mixed
    {
        try {
            return DB::transaction(function () use ($actor, $change) {
                // Checked again under the lock: the actor may have lost the role since signing in.
                if (! self::lockedActiveAdmins()->contains(fn (User $admin) => $admin->is($actor))) {
                    throw new AccountChangeRefused(403, 'Unauthorized', 'NOT_AN_ADMIN');
                }

                $result = $change();

                if (self::lockedActiveAdmins()->isEmpty()) {
                    throw new AccountChangeRefused(409, 'This change would leave the platform without an active administrator.', 'LAST_ADMIN');
                }

                return $result;
            });
        } catch (AccountChangeRefused $e) {
            // Written after the rollback, so that the record is kept.
            self::recordRefusal($actor, $e->subject, (string) $e->reason);

            throw $e;
        }
    }

    public static function recordRefusal(User $actor, ?User $subject, string $reason): void
    {
        AuditTrail::recordRefusal('admin.change_refused', $actor, $subject, ['reason' => $reason]);
    }

    /**
     * Must be called inside a transaction.
     *
     * @return Collection<int, User>
     */
    public static function lockedActiveAdmins(): Collection
    {
        return User::query()
            ->where('role', 'admin')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->reject(fn (User $admin) => $admin->isAccountRestricted());
    }

    /** A listed address can only be given to an account on the server. */
    public static function assertAddressAssignable(string $email, ?User $target = null): void
    {
        if (in_array(strtolower(trim($email)), User::adminEmailAllowlist(), true)) {
            throw new AccountChangeRefused(403, 'This email address is reserved for a protected administrator and cannot be assigned here.', 'PROTECTED_EMAIL', $target);
        }
    }

    /** An account holding a listed address cannot be promoted here: anyone can register an address. */
    public static function assertRoleAssignable(User $target, string $role): void
    {
        if ($role === 'admin' && ! $target->isAdmin() && $target->isEnvAdmin()) {
            throw new AccountChangeRefused(403, 'An account with a protected administrator address can only be made an administrator on the server.', 'PROTECTED_EMAIL', $target);
        }
    }

    /** @param array<string, mixed> $changes validated attributes about to be applied to the account */
    public static function assertUpdateAllowed(User $actor, User $target, array $changes): void
    {
        $newEmail = isset($changes['email']) && strcasecmp($changes['email'], (string) $target->email) !== 0
            ? $changes['email']
            : null;

        if ($target->isProtectedAdmin()) {
            if ($newEmail !== null) {
                throw new AccountChangeRefused(403, 'The email address of a protected administrator cannot be changed.', 'PROTECTED_ADMIN', $target);
            }

            if (isset($changes['password']) && ! $target->is($actor)) {
                throw new AccountChangeRefused(403, 'Only the account holder can change the password of a protected administrator.', 'PROTECTED_ADMIN', $target);
            }

            return;
        }

        if ($newEmail !== null) {
            self::assertAddressAssignable($newEmail, $target);
        }

        if (isset($changes['role'])) {
            self::assertRoleAssignable($target, $changes['role']);
        }
    }

    public static function assertDeletable(User $target): void
    {
        if ($target->isProtectedAdmin()) {
            throw new AccountChangeRefused(403, 'This administrator account is protected and cannot be deleted.', 'PROTECTED_ADMIN', $target);
        }
    }

    public static function assertDeactivatable(User $target): void
    {
        if ($target->isProtectedAdmin()) {
            throw new AccountChangeRefused(400, 'This administrator account is protected and cannot be deactivated.', 'PROTECTED_ADMIN', $target);
        }
    }
}
