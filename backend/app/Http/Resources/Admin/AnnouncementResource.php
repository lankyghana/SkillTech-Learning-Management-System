<?php

namespace App\Http\Resources\Admin;

use App\Models\Announcement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Announcement */
class AnnouncementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Announcement $announcement */
        $announcement = $this->resource;
        $course = $announcement->relationLoaded('course') ? $announcement->course : null;
        $author = $announcement->relationLoaded('author') ? $announcement->author : null;
        $cohort = $announcement->relationLoaded('cohort') ? $announcement->cohort : null;

        return [
            'id' => (string) $announcement->id,
            'title' => $announcement->title,
            'content' => $announcement->content,
            'audience' => $announcement->audience,
            'course' => $course ? ['id' => (string) $course->id, 'title' => $course->title] : null,
            'cohort' => $cohort ? ['id' => (string) $cohort->id, 'code' => $cohort->code, 'name' => $cohort->name] : null,
            'status' => $announcement->status,
            // Whether the wording, audience and start can still all be changed.
            'was_live' => $announcement->wasEverLive(),
            // What recipients would experience now: draft, scheduled, live, expired, unpublished, archived.
            'phase' => $announcement->phase(),
            'publish_at' => $announcement->publish_at?->toIso8601String(),
            'expires_at' => $announcement->expires_at?->toIso8601String(),
            'published_at' => $announcement->published_at?->toIso8601String(),
            'unpublished_at' => $announcement->unpublished_at?->toIso8601String(),
            'author' => $author ? ['id' => $author->id, 'name' => $author->name] : null,
            'created_at' => $announcement->created_at?->toIso8601String(),
            'updated_at' => $announcement->updated_at?->toIso8601String(),
        ];
    }
}
