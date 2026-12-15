<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Support\InstructorScope;
use App\Support\Notifications\NotificationType;
use Closure;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The signed-in account's own notifications, for every portal (#7). Every action starts from
 * own(), so another account's notification is simply not found.
 */
class NotificationController extends Controller
{
    private const PER_PAGE = 20;

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'unread' => 'sometimes|boolean',
            'per_page' => 'sometimes|integer|min:1|max:50',
            'cursor' => ['sometimes', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail) {
                // The framework's decoder errors on a made-up cursor, so its shape is checked first.
                $decoded = is_string($value) ? json_decode((string) base64_decode(strtr($value, '-_', '+/')), true) : null;

                if (! is_string($decoded['created_at'] ?? null) || ! is_string($decoded['id'] ?? null) || ! isset($decoded['_pointsToNextItems'])) {
                    $fail('The cursor is not valid.');
                }
            }],
        ]);

        $query = $this->own($request)
            // A cursor, not page numbers: dismissing an item must not make the next page skip one.
            ->reorder()->orderByDesc('created_at')->orderByDesc('id');

        if ($request->boolean('unread')) {
            $query->whereNull('read_at');
        }

        $page = $query->cursorPaginate((int) ($filters['per_page'] ?? self::PER_PAGE));

        return response()->json([
            'data' => NotificationResource::collection($page->items())->resolve($request),
            'meta' => ['next_cursor' => $page->nextCursor()?->encode()],
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json(['data' => ['unread' => $this->own($request)->whereNull('read_at')->count()]]);
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        $notification = $this->own($request)->findOrFail($id);
        // Keeps the first time it was read.
        $notification->markAsRead();

        return response()->json(['data' => NotificationResource::make($notification)->resolve($request)]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $updated = $this->own($request)->reorder()->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['updated' => $updated]]);
    }

    /** Dismiss: the notification is removed. The record it was about is untouched. */
    public function destroy(Request $request, string $id): Response
    {
        $this->own($request)->findOrFail($id)->delete();

        return response()->noContent();
    }

    /**
     * Also narrowed to what the current role may receive, so an account that changed role (a
     * former administrator, say) no longer reads what was addressed to the old one.
     */
    private function own(Request $request): MorphMany
    {
        $user = $request->user();
        $query = $user->notifications()->whereIn('type', NotificationType::valuesFor((string) $user->role));

        // An instructor reads course activity only for courses they still teach (#76): what was
        // raised while they taught a course is not shown once the assignment has ended.
        if ($user->isInstructor()) {
            $query->where(fn ($visible) => $visible
                ->whereNotIn('type', NotificationType::courseScoped())
                ->orWhereIn('data->course_id', InstructorScope::courseIds($user)));
        }

        return $query;
    }
}
