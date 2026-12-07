<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Creates a sign-in session only if the account, read again with its row locked, is still what the
 * caller checked.
 *
 * Deactivation, deletion, password reset and demotion change that row and delete the account's
 * sessions. Without the lock a sign-in that had already passed its checks could create a session
 * just after they were deleted, and it would work again once the account was reactivated.
 */
class SignInSession
{
    /** @return string|null the new bearer token, or null when the account changed since it was read */
    public static function issue(User $checked): ?string
    {
        return DB::transaction(function () use ($checked) {
            $current = User::query()->lockForUpdate()->find($checked->getKey());

            if (! $current
                || $current->isAccountRestricted()
                || $current->role !== $checked->role
                || $current->password !== $checked->password) {
                return null;
            }

            return $current->createToken('auth_token')->plainTextToken;
        });
    }
}
