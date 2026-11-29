<?php

namespace App\Policies;

use App\Models\Assignment;
use App\Models\User;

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

    public function view(User $user, Assignment $assignment): bool
    {
        return $user->isAdmin() || $this->isAssignedInstructor($user, $assignment);
    }

    public function update(User $user, Assignment $assignment): bool
    {
        return $this->view($user, $assignment);
    }

    public function delete(User $user, Assignment $assignment): bool
    {
        return $this->view($user, $assignment);
    }

    private function isAssignedInstructor(User $user, Assignment $assignment): bool
    {
        if (! $user->isInstructor()) {
            return false;
        }

        if ($assignment->course_id) {
            return (int) $assignment->course?->instructor_id === (int) $user->id;
        }

        return (int) $assignment->created_by === (int) $user->id;
    }
}
