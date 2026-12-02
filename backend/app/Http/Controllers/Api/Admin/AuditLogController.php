<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListAuditLogsRequest;
use App\Http\Resources\Admin\AuditLogResource;
use App\Models\SecurityAuditLog;
use App\Support\Admin\Listing;
use App\Support\Admin\Refused;
use App\Support\AuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only view of the audit trail. There is no endpoint that writes, changes or removes an
 * entry, for any role.
 */
class AuditLogController extends Controller
{
    public function index(ListAuditLogsRequest $request): JsonResponse
    {
        $query = SecurityAuditLog::query();

        if ($request->filled('event')) {
            $query->where('event', $request->query('event'));
        }
        if ($request->filled('category')) {
            // `_` is a wildcard in LIKE, and category names contain it.
            $query->whereRaw("event LIKE ? ESCAPE '!'", [str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $request->query('category')) . '.%']);
        }
        // Before migration 100007 the table has no target or reason columns, so those filters and
        // searches cannot be answered. Say so rather than ignore them and return the wrong rows.
        $hasTarget = AuditTrail::hasTargetColumns();
        foreach (['target_type', 'target_id'] as $filter) {
            if (! $hasTarget && $request->filled($filter)) {
                throw new Refused(409, 'AUDIT_TARGET_UNAVAILABLE', 'Filtering by target needs the audit log migration to be applied.');
            }
        }
        foreach (['actor_id', 'subject_id', 'target_type', 'target_id', 'source'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->query($filter));
            }
        }
        if ($request->filled('from')) {
            $query->where('created_at', '>=', \Illuminate\Support\Carbon::parse((string) $request->query('from'))->startOfDay());
        }
        if ($request->filled('to')) {
            $query->where('created_at', '<=', \Illuminate\Support\Carbon::parse((string) $request->query('to'))->endOfDay());
        }
        if ($request->filled('q')) {
            Listing::likeAny($query, $hasTarget
                ? ['event', 'actor_email', 'subject_email', 'reason', 'target_id']
                : ['event', 'actor_email', 'subject_email'], (string) $request->query('q'));
        }

        $direction = $request->query('direction', 'desc');
        $query->orderBy($request->query('sort', 'created_at'), $direction)->orderBy('id', $direction);

        return response()->json(Listing::respond($query->paginate(Listing::perPage($request)), AuditLogResource::class));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        // Not a route constraint: an unauthorised caller must be refused before the path is judged.
        abort_unless(ctype_digit($id), 404);

        return (new AuditLogResource(SecurityAuditLog::query()->findOrFail((int) $id)))->response();
    }

    /** The event names that exist, to fill a filter. */
    public function events(Request $request): JsonResponse
    {
        return response()->json(['data' => SecurityAuditLog::query()->distinct()->orderBy('event')->pluck('event')->all()]);
    }
}
