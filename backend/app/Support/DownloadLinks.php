<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * Short-lived links to private files. A plain browser link or image tag cannot send a bearer
 * token, so the link carries a signature naming the user it was issued to. It only identifies
 * that user: every download endpoint still checks their entitlement at the time of the request.
 */
class DownloadLinks
{
    /** How long an issued link stays usable. */
    public const MINUTES = 10;

    public static function make(string $route, array $parameters, User $user): string
    {
        // Signed without the host so that it survives proxies in front of the API.
        return url(URL::temporarySignedRoute(
            $route,
            now()->addMinutes(self::MINUTES),
            $parameters + ['user' => $user->id],
            false,
        ));
    }

    /**
     * Who a download request acts for: the user a valid signed link was issued to, otherwise
     * the owner of the bearer token.
     */
    public static function viewer(Request $request): ?User
    {
        return $request->hasValidRelativeSignature()
            ? User::find($request->query('user'))
            : $request->user('sanctum');
    }

    public static function refuseAnonymous(Request $request): JsonResponse
    {
        if (! $request->query->has('signature')) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return response()->json([
            'message' => 'This download link has expired or is not valid. Reload the page and try again.',
            'code' => 'DOWNLOAD_LINK_INVALID',
        ], 403);
    }
}
