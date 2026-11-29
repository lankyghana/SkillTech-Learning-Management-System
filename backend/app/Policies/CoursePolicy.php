<?php

namespace App\Policies;

use App\Models\Course;
use App\Models\User;

class CoursePolicy
{
    /**
     * Whether the user runs this course: any administrator, or its assigned instructor.
     */
    public function teach(User $user, Course $course): bool
    {
        return $user->isAdmin()
            || ($user->isInstructor() && (string) $course->instructor_id === (string) $user->id);
    }
}
