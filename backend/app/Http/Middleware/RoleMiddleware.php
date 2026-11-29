<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    /**
     * @param  array<int, string>  $roles
     */
    public function handle(Request $request, Closure $next, ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $userRole = (string) ($user->role ?? '');
        $allowed = collect($roles)
            ->flatMap(fn ($r) => explode(',', (string) $r))
            ->map(fn ($r) => trim((string) $r))
            ->filter()
            ->values()
            ->all();

        foreach ($allowed as $role) {
            if (! in_array($role, config('rbac.roles', []), true)) {
                throw new InvalidArgumentException("Unknown RBAC role [{$role}].");
            }
        }

        if (! in_array($userRole, $allowed, true)) {
            throw new AuthorizationException();
        }

        return $next($request);
    }
}
