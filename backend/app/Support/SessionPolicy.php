<?php

namespace App\Support;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * How long a sign-in lasts (config/security.php). Applied on every request through Sanctum,
 * so it also covers tokens issued before these limits existed.
 */
class SessionPolicy
{
    private const DEFAULTS = [
        'default' => ['idle_minutes' => 10080, 'lifetime_minutes' => 43200],
        'admin' => ['idle_minutes' => 120, 'lifetime_minutes' => 720],
    ];

    public static function allows(PersonalAccessToken $token): bool
    {
        $user = $token->tokenable;
        $kind = $user instanceof User && $user->isAdmin() ? 'admin' : 'default';
        $createdAt = $token->created_at;

        if ($createdAt === null) {
            return false;
        }

        return $createdAt->gt(now()->subMinutes(self::minutes($kind, 'lifetime_minutes')))
            && ($token->last_used_at ?? $createdAt)->gt(now()->subMinutes(self::minutes($kind, 'idle_minutes')));
    }

    private static function minutes(string $kind, string $limit): int
    {
        $configured = (int) config("security.sessions.{$kind}.{$limit}");

        return $configured > 0 ? $configured : self::DEFAULTS[$kind][$limit];
    }
}
