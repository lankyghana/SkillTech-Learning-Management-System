<?php

namespace App\Support;

use App\Models\User;

/**
 * Which roles an account may give to another (#31). The rule is data (config/rbac.php,
 * `role_grants` and `role_rank`), not a check scattered through the controllers, so it can be read,
 * tested and changed in one place.
 *
 * Two limits apply together: the role must be one the actor's own role is listed as granting, and
 * it may never outrank the actor. A student or an instructor grants nothing. An administrator
 * grants every role; granting "admin" is additionally by invitation (AdminInvitations).
 */
final class RoleGrants
{
    /** @return list<string> the roles accounts holding this role may give to others */
    public static function grantableBy(string $role): array
    {
        $rank = (array) config('rbac.role_rank', []);
        $own = (int) ($rank[$role] ?? 0);

        return array_values(array_filter(
            (array) config("rbac.role_grants.{$role}", []),
            fn (string $granted) => (int) ($rank[$granted] ?? PHP_INT_MAX) <= $own,
        ));
    }

    public static function mayGrant(User $actor, string $role): bool
    {
        return in_array($role, self::grantableBy((string) $actor->role), true);
    }

    /**
     * Refuses, and so rolls back the change that is in progress, when the actor may not give the role.
     * The refusal is recorded against the actor by AccountProtection::change().
     */
    public static function assertMayGrant(User $actor, string $role, ?User $subject = null): void
    {
        if (! self::mayGrant($actor, $role)) {
            throw new AccountChangeRefused(
                403,
                "Your role cannot give the role \"{$role}\".",
                'ROLE_GRANT_NOT_ALLOWED',
                $subject,
            );
        }
    }
}
