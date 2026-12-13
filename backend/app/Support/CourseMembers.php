<?php

namespace App\Support;

use App\Models\CourseInstructor;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who belongs to a course right now: the one place notifications and rosters ask (#69, #74, #76).
 * A student is a member through an active or completed enrolment; an instructor through a current
 * assignment (the same rule as InstructorScope).
 */
final class CourseMembers
{
    /** Enrolments that make their student a member of the course. */
    public const MEMBER_STATUSES = [Enrollment::STATUS_ACTIVE, Enrollment::STATUS_COMPLETED];

    /** @return Builder<User> */
    public static function students(string $courseId): Builder
    {
        return User::query()
            ->where('role', 'student')
            ->whereIn('id', DB::table('enrollments')
                ->where('course_id', $courseId)
                ->whereIn('status', self::MEMBER_STATUSES)
                ->select('student_id'));
    }

    /** @return Builder<User> */
    public static function instructors(string $courseId): Builder
    {
        return User::query()
            ->where('role', 'instructor')
            ->whereIn('id', CourseInstructor::query()
                ->where('course_id', $courseId)
                ->current()
                ->select('instructor_id'));
    }
}
