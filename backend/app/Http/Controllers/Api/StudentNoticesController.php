<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The notices placed on the signed-in student's account and visible now (#62, STU-12). A notice
 * leaves this list when an administrator unpublishes, resolves or archives it, or when it expires.
 * `?state=resolved` lists the ones an administrator has resolved instead: the student's history.
 * An archived notice is never shown to the student.
 *
 * It does not depend on access to any course, so a student with a paused course can still read
 * why (critical payment rule). The query starts from the signed-in account: there is no id to
 * ask for, so another account's notices cannot be requested.
 */
class StudentNoticesController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $state = $request->validate(['state' => ['sometimes', Rule::in(['active', 'resolved'])]])['state'] ?? 'active';
        $resolved = $state === 'resolved';

        $notices = Notice::query()
            ->where('audience', Notice::AUDIENCE_STUDENT)
            ->where('user_id', $request->user()->id)
            ->inPhase($resolved ? Notice::RESOLVED : Notice::LIVE)
            ->orderByDesc($resolved ? 'unpublished_at' : 'publish_at')
            ->orderByDesc('id')
            ->get();

        // The fields are listed, so who wrote it and its lifecycle stay with the administrators.
        return response()->json([
            'data' => $notices->map(fn (Notice $notice) => [
                'id' => (string) $notice->id,
                'title' => $notice->title,
                'body' => $notice->body,
                'category' => $notice->category,
                // When the student could first see it, which for a scheduled notice is later than
                // when it was published.
                'published_at' => ($notice->publish_at ?? $notice->published_at)?->toIso8601String(),
                'expires_at' => $notice->expires_at?->toIso8601String(),
            ] + ($resolved ? ['resolved_at' => $notice->unpublished_at?->toIso8601String()] : []))->values(),
        ]);
    }
}
