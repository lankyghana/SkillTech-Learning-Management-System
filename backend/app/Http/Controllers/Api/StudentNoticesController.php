<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The notices placed on the signed-in student's account and visible now (#62, STU-12). A notice
 * leaves this list when an administrator unpublishes or archives it, or when it expires.
 *
 * It does not depend on access to any course, so a student with a paused course can still read
 * why (critical payment rule). The query starts from the signed-in account: there is no id to
 * ask for, so another account's notices cannot be requested.
 */
class StudentNoticesController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $notices = Notice::query()
            ->where('audience', Notice::AUDIENCE_STUDENT)
            ->where('user_id', $request->user()->id)
            ->inPhase(Notice::LIVE)
            ->orderByDesc('publish_at')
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
            ])->values(),
        ]);
    }
}
