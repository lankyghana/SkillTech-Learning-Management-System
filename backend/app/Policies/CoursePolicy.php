<?php

namespace App\Policies;

use App\Models\Course;
use App\Models\User;
use App\Support\InstructorScope;

class CoursePolicy
{
    public function create(User $user): bool
    {
        return $user->isInstructor() || $user->isAdmin();
    }

    /**
     * Whether the user runs this course: any administrator, or an instructor with a current
     * assignment to it (#37). An ended or not-yet-started assignment gives no access.
     */
    public function teach(User $user, Course $course): bool
    {
        return $user->isAdmin() || InstructorScope::teaches($user, $course);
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
