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

    public function update(User $user, Course $course): bool
    {
        return $user->isAdmin() || ($user->isInstructor() && (int) $course->instructor_id === (int) $user->id);
    }

    public function delete(User $user, Course $course): bool
    {
        return $this->update($user, $course);
    }
}
