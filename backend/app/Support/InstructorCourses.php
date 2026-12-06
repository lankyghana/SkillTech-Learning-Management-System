<?php

namespace App\Support;

use App\Models\Course;
use App\Models\CourseInstructor;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The instructor's current courses as the portal shows them (#66, #65): the courses InstructorScope
 * resolves, each with the instructor's own assignment and the module and student counts. Shared
 * by the course list and the dashboard so both always show the same numbers.
 */
final class InstructorCourses
{
    /** Courses with their counts. Students are active enrolments, as in the enrolment records. */
    public static function query(): Builder
    {
        return Course::query()->withCount([
            'modules',
            'enrollments as students_count' => fn (Builder $query) => $query->where('status', Enrollment::STATUS_ACTIVE),
        ]);
    }

    /** Every course the instructor teaches today, ordered by title, as presented arrays. */
    public static function for(User $user): Collection
    {
        $courses = self::query()
            ->whereIn('id', InstructorScope::courseIds($user))
            ->orderBy('title')
            ->get();

        $assignments = CourseInstructor::query()
            ->where('instructor_id', $user->getKey())
            ->whereIn('course_id', $courses->modelKeys())
            ->current()
            ->get()
            ->keyBy('course_id');

        return $courses->map(fn (Course $course) => self::present($course, $assignments->get($course->getKey())))->values();
    }

    public static function present(Course $course, ?CourseInstructor $assignment, bool $detailed = false): array
    {
        return [
            'id' => (string) $course->getKey(),
            'title' => $course->title,
            'slug' => $course->slug,
            'short_description' => $course->short_description,
            'thumbnail_url' => $course->thumbnail_url,
            'status' => $course->status ?? ($course->published ? 'published' : 'draft'),
            'start_date' => $course->start_date?->toIso8601String(),
            'end_date' => $course->end_date?->toIso8601String(),
            'modules_count' => (int) $course->modules_count,
            'students_count' => (int) $course->students_count,
            'assignment' => $assignment ? [
                'role' => $assignment->role,
                'starts_on' => $assignment->starts_on?->toDateString(),
                'ends_on' => $assignment->ends_on?->toDateString(),
            ] : null,
            ...($detailed ? [
                'description' => $course->description,
                'price' => $course->price,
                'currency' => $course->currency,
                'max_students' => $course->max_students,
            ] : []),
        ];
    }
}
