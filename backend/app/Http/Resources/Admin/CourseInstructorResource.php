<?php

namespace App\Http\Resources\Admin;

use App\Models\CourseInstructor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CourseInstructor */
class CourseInstructorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var CourseInstructor $assignment */
        $assignment = $this->resource;
        $instructor = $assignment->relationLoaded('instructor') ? $assignment->instructor : null;
        $assignedBy = $assignment->relationLoaded('assignedBy') ? $assignment->assignedBy : null;

        return [
            'id' => (string) $assignment->id,
            'course_id' => (string) $assignment->course_id,
            'instructor' => $instructor ? [
                'id' => $instructor->id,
                'name' => $instructor->full_name ?: $instructor->name,
                'email' => $instructor->email,
                'avatar_url' => $instructor->avatar_url,
            ] : null,
            'role' => $assignment->role,
            'starts_on' => $assignment->starts_on?->toDateString(),
            'ends_on' => $assignment->ends_on?->toDateString(),
            // upcoming, current, ended or cancelled, as of today.
            'status' => $assignment->status(),
            'assigned_by' => $assignedBy ? ['id' => $assignedBy->id, 'name' => $assignedBy->name] : null,
            'created_at' => $assignment->created_at?->toIso8601String(),
            'updated_at' => $assignment->updated_at?->toIso8601String(),
        ];
    }
}
