<?php

namespace App\Support;

use App\Models\User;
use App\Support\Audit\Redactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Records refused administrative requests (#41), in one place for every refusal that is about who
 * is asking: the permission check, the account state check and the sign-in check. A route is
 * administrative when it carries `permission:admin.manage`, so a new one is covered by being put
 * behind that permission. Business-rule refusals made to an administrator (a protected account,
 * the last administrator) are recorded separately as `admin.change_refused`.
 *
 * Only identifiers of the request are kept: never the body, the query string or a header value
 * other than a well-formed X-Request-ID. Recording never changes the response.
 */
class AdminRefusals
{
    public const EVENT = 'admin.access_refused';

    public const MISSING_PERMISSION = 'MISSING_PERMISSION';

    public const ACCOUNT_RESTRICTED = 'ACCOUNT_RESTRICTED';

    public const ENROLLMENT_INCOMPLETE = 'ENROLLMENT_INCOMPLETE';

    public const ADMIN_ONLY_FIELDS = 'ADMIN_ONLY_FIELDS';

    public const UNAUTHENTICATED = 'UNAUTHENTICATED';

    private const PERMISSION = 'admin.manage';

    /**
     * Signed-out requests are not rate limited before they are refused, and an audit entry cannot be
     * removed, so only this many per address per hour are written.
     */
    private const ANONYMOUS_PER_HOUR = 10;

    /** For the middleware: does nothing unless the route is administrative. */
    public static function onAdminRoute(Request $request, ?User $actor, string $reason): void
    {
        try {
            if (! in_array('permission:' . self::PERMISSION, $request->route()?->gatherMiddleware() ?? [], true)) {
                return;
            }
        } catch (Throwable $e) {
            report($e);

            return;
        }

        self::record($request, $actor, $reason);
    }

    /**
     * @param  array<string, mixed>  $details  other safe facts, for example the names of refused fields
     */
    public static function record(Request $request, ?User $actor, string $reason, array $details = []): void
    {
        try {
            if ($actor === null && ! RateLimiter::attempt(
                'admin-refusal:' . $request->ip(),
                self::ANONYMOUS_PER_HOUR,
                static fn () => true,
                3600,
            )) {
                return;
            }

            $requestId = (string) $request->headers->get('X-Request-ID', '');
            $route = $request->route();

            AuditTrail::recordRefusal(self::EVENT, $actor, null, array_filter([
                'actor_role' => $actor?->role,
                'permission' => self::PERMISSION,
                'reason' => $reason,
                'route' => $route?->uri(),
                'action' => $route ? class_basename($route->getActionName()) : null,
                'path' => Redactor::text($request->path(), 200),
                'request_id' => preg_match('/^[A-Za-z0-9._-]{1,64}$/', $requestId) ? Redactor::text($requestId) : null,
            ] + $details, fn ($value) => $value !== null));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
