<?php

namespace App\Http\Middleware;

use App\Support\AdminRefusals;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

class PermissionMiddleware
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $permissions = config('rbac.permissions', []);
        $allowedRoles = $permissions[$permission] ?? null;
        if (! is_array($allowedRoles)) {
            throw new InvalidArgumentException("Unknown RBAC permission [{$permission}].");
        }

        $user = $request->user();
        if (! $user) {
            throw new AuthorizationException;
        }

        if (! in_array((string) $user->role, $allowedRoles, true)) {
            AdminRefusals::onAdminRoute($request, $user, AdminRefusals::MISSING_PERMISSION);

            throw new AuthorizationException;
        }

        return $next($request);
    }
}
