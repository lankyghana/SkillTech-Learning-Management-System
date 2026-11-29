<?php

namespace App\Http\Middleware;

use App\Support\AuditTrail;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
            throw new AuthorizationException();
        }

        if (! in_array((string) $user->role, $allowedRoles, true)) {
            if ($permission === 'admin.manage' && $request->is('api/users', 'api/users/*')) {
                AuditTrail::recordRefusal('admin.access_refused', $user, null, ['actor_role' => (string) $user->role]);
            }

            throw new AuthorizationException();
        }

        return $next($request);
    }
}
