<?php

namespace App\Http\Resources\Admin;

use App\Models\CourseSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CourseSession */
class SessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var CourseSession $session */
        $session = $this->resource;
        $course = $session->relationLoaded('course') ? $session->course : null;

        return [
            'id' => (string) $session->id,
            'course_id' => (string) $session->course_id,
            'course' => $course ? ['id' => (string) $course->id, 'title' => $course->title] : null,
            'title' => $session->title,
            'description' => $session->description,
            'meeting_link' => $session->meeting_link,
            'scheduled_at' => $session->scheduled_at?->toIso8601String(),
            'ends_at' => $session->scheduled_at?->copy()->addMinutes((int) $session->duration_minutes)->toIso8601String(),
            'duration_minutes' => (int) $session->duration_minutes,
            'status' => $session->status,
            'created_at' => $session->created_at?->toIso8601String(),
            'updated_at' => $session->updated_at?->toIso8601String(),
        ];
    }
}
