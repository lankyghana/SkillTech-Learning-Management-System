<?php

namespace App\Http\Resources\Admin;

use App\Models\Notice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Notice */
class NoticeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Notice $notice */
        $notice = $this->resource;
        $student = $notice->relationLoaded('student') ? $notice->student : null;
        $course = $notice->relationLoaded('course') ? $notice->course : null;
        $author = $notice->relationLoaded('author') ? $notice->author : null;

        return [
            'id' => (string) $notice->id,
            'title' => $notice->title,
            'body' => $notice->body,
            'category' => $notice->category,
            'audience' => $notice->audience,
            'student' => $student ? ['id' => $student->id, 'name' => $student->full_name ?: $student->name, 'email' => $student->email] : null,
            'course' => $course ? ['id' => (string) $course->id, 'title' => $course->title] : null,
            'status' => $notice->status,
            // What recipients would experience now: draft, scheduled, live, expired, unpublished, resolved, archived.
            'phase' => $notice->phase(),
            'publish_at' => $notice->publish_at?->toIso8601String(),
            'expires_at' => $notice->expires_at?->toIso8601String(),
            'published_at' => $notice->published_at?->toIso8601String(),
            'unpublished_at' => $notice->unpublished_at?->toIso8601String(),
            'resolved_at' => $notice->status === Notice::RESOLVED ? $notice->unpublished_at?->toIso8601String() : null,
            // True when the notice is kept for the record and can only be archived, never deleted.
            'protected' => $notice->isProtected(),
            'created_by' => $author ? ['id' => $author->id, 'name' => $author->name] : null,
            'created_at' => $notice->created_at?->toIso8601String(),
            'updated_at' => $notice->updated_at?->toIso8601String(),
        ];
    }
}
