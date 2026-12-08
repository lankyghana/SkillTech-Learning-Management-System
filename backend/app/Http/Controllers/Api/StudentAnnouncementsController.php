<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Services\AnnouncementDelivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The announcements on a student's dashboard (#40). Only what is live and addressed to them. */
class StudentAnnouncementsController extends Controller
{
    private const LIMIT = 20;

    public function __invoke(Request $request, AnnouncementDelivery $delivery): JsonResponse
    {
        $announcements = $delivery->visibleTo($request->user())
            ->with(['course:id,title', 'cohort:id,name'])
            ->limit(self::LIMIT)
            ->get();

        return response()->json([
            'data' => $announcements->map(fn (Announcement $announcement) => [
                'id' => (string) $announcement->id,
                'title' => $announcement->title,
                // Plain text. Clients must show it as text, never as markup.
                'content' => $announcement->content,
                'audience' => $announcement->audience,
                // The course or cohort it was written for, when it was written for one.
                'audience_name' => match ($announcement->audience) {
                    Announcement::AUDIENCE_COHORT => $announcement->cohort?->name,
                    Announcement::AUDIENCE_COURSE => $announcement->course?->title,
                    default => null,
                },
                'published_at' => ($announcement->publish_at ?? $announcement->published_at)?->toIso8601String(),
            ])->values(),
        ]);
    }
}
