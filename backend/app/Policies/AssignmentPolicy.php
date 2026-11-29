<?php

namespace App\Policies;

use App\Models\Assignment;
use App\Models\Course;
use App\Models\User;

class AssignmentPolicy
{
    /**
     * Read the assignment and its submissions.
     */
    public function view(User $user, Assignment $assignment): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if (! $user->isInstructor()) {
            return false;
        }

        // An assignment without a course belongs only to whoever created it.
        if (! $assignment->course_id) {
            return $this->created($user, $assignment);
        }

        // Queried directly: callers may have eager-loaded the course without instructor_id.
        return Course::query()
            ->whereKey($assignment->course_id)
            ->where('instructor_id', $user->id)
            ->exists();
    }

    public function grade(User $user, Assignment $assignment): bool
    {
        return $this->view($user, $assignment);
    }

    /**
     * Instructors change only assignments they created, in a course they still teach.
     */
    public function update(User $user, Assignment $assignment): bool
    {
        return $user->isAdmin()
            || ($this->view($user, $assignment) && $this->created($user, $assignment));
    }

    public function delete(User $user, Assignment $assignment): bool
    {
        return $this->update($user, $assignment);
    }

    private function created(User $user, Assignment $assignment): bool
    {
        return (string) $assignment->created_by === (string) $user->id;
    }
}
