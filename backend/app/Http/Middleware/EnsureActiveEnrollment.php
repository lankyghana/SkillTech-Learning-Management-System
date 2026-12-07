<?php

namespace App\Http\Middleware;

use App\Support\AdminRefusals;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveEnrollment
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Applies to every role: a restricted account cannot keep using an older session.
        if ($user && method_exists($user, 'isAccountRestricted') && $user->isAccountRestricted()) {
            // This check runs before the permission check, so it records for administrative routes.
            AdminRefusals::onAdminRoute($request, $user, AdminRefusals::ACCOUNT_RESTRICTED);

            return response()->json([
                'message' => 'This account is restricted. Please contact an administrator.',
                'code' => 'ACCOUNT_RESTRICTED',
            ], 403);
        }

        if ($user && method_exists($user, 'isStudent') && $user->isStudent()) {
            $status = (string) ($user->status ?? 'active');
            $hasActive = (bool) ($user->has_active_enrollment ?? false);

            if ($status !== 'active' || ! $hasActive) {
                AdminRefusals::onAdminRoute($request, $user, AdminRefusals::ENROLLMENT_INCOMPLETE);

                return response()->json([
                    'message' => 'Continue your enrollment to access this page.',
                    'next_step' => 'select-course',
                ], 403);
            }
        }

        return $next($request);
    }
}
