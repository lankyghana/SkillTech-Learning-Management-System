<?php

namespace App\Support;

use App\Models\Course;
use App\Models\CourseInstructor;

/**
 * The instructors a student sees on a course's page (#77): those with a current assignment, lead
 * first. Only what the instructor chose to show about themselves: name, photo and biography. No
 * email or phone, whatever the account holds.
 */
final class CourseTeachers
{
    /** @return list<array{id: int, name: string, avatar_url: ?string, bio: ?string, role: string}> */
    public static function for(Course $course): array
    {
        return CourseInstructor::query()
            ->where('course_id', $course->id)
            ->current()
            ->with('instructor:id,name,full_name,avatar_url,bio')
            ->get()
            ->filter(fn (CourseInstructor $assignment) => $assignment->instructor !== null)
            ->sortBy(fn (CourseInstructor $assignment) => [$assignment->role === CourseInstructor::ROLE_LEAD ? 0 : 1, mb_strtolower(self::displayName($assignment))])
            ->map(fn (CourseInstructor $assignment) => [
                'id' => $assignment->instructor->id,
                'name' => self::displayName($assignment),
                'avatar_url' => $assignment->instructor->avatar_url,
                'bio' => ($assignment->instructor->bio ?? '') === '' ? null : $assignment->instructor->bio,
                'role' => $assignment->role ?? CourseInstructor::ROLE_LEAD,
            ])
            ->values()
            ->all();
    }

    /** The name the person goes by, as the admin screens and the student dashboard show it. */
    private static function displayName(CourseInstructor $assignment): string
    {
        return (string) ($assignment->instructor->full_name ?: $assignment->instructor->name);
    }
}
