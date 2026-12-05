<?php

namespace App\Support;

use App\Models\Course;
use App\Models\CourseInstructor;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which courses an instructor may work on (#37, access boundary): exactly the courses they hold a
 * current assignment for in `course_instructors`. An assignment is current from its `starts_on`
 * day up to and including its `ends_on` day (open-ended when `ends_on` is empty), so ending or
 * re-dating an assignment changes access at once, without a redeploy.
 *
 * Every instructor permission check asks this class, never `courses.instructor_id`, which only
 * records who created the course.
 */
final class InstructorScope
{
    /** Whether the user is an instructor with a current assignment to the course. */
    public static function teaches(Authenticatable $user, Course|string $course): bool
    {
        if (! $user instanceof User || ! $user->isInstructor()) {
            return false;
        }

        $courseId = $course instanceof Course ? (string) $course->getKey() : $course;

        return CourseInstructor::query()
            ->where('course_id', $courseId)
            ->where('instructor_id', $user->getKey())
            ->current()
            ->exists();
    }

    /**
     * Sub-query of the ids of the courses the instructor is currently assigned to, for
     * `whereIn('course_id', ...)` filters.
     */
    public static function courseIds(Authenticatable $user): Builder
    {
        return CourseInstructor::query()
            ->select('course_id')
            ->where('instructor_id', $user->getAuthIdentifier())
            ->current();
    }
}
