<?php

namespace App\Policies;

use App\Models\Assignment;
use App\Models\User;
use App\Support\InstructorScope;

class AssignmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isInstructor() || $user->isAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isInstructor() || $user->isAdmin();
    }

    /**
     * Read the assignment itself.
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

        // Only an instructor currently assigned to the course (#37).
        return InstructorScope::teaches($user, (string) $assignment->course_id);
    }

    /**
     * Read and grade students' work: any administrator, or an instructor currently assigned to
     * the course. Work on an assignment without a course is in no instructor's scope, whoever
     * created it (#78).
     */
    public function grade(User $user, Assignment $assignment): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $assignment->course_id !== null
            && InstructorScope::teaches($user, (string) $assignment->course_id);
    }

    /**
     * Whoever may read an assignment may also change it: any administrator, or the course's
     * currently assigned instructor. Without a course, that is the instructor who created it.
     */
    public function update(User $user, Assignment $assignment): bool
    {
        return $this->view($user, $assignment);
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
