<?php

namespace App\Policies;

use App\Models\Course;
use App\Models\User;

class CoursePolicy
{
    public function create(User $user): bool
    {
        return $user->isInstructor() || $user->isAdmin();
    }

    /**
     * Whether the user runs this course: any administrator, or its assigned instructor.
     */
    public function teach(User $user, Course $course): bool
    {
        return $user->isAdmin()
            || ($user->isInstructor() && (string) $course->instructor_id === (string) $user->id);
    }

    public function update(User $user, Course $course): bool
    {
        return $this->teach($user, $course);
    }

    /**
     * Only administrators delete courses. An instructor archives their own course instead.
     */
    public function delete(User $user, Course $course): bool
    {
        return $user->isAdmin();
    }
}
