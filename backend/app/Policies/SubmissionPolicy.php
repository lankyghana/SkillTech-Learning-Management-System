<?php

namespace App\Policies;

use App\Models\Submission;
use App\Models\User;

class SubmissionPolicy
{
    public function view(User $user, Submission $submission): bool
    {
        return $user->isAdmin()
            || ($user->isStudent() && (int) $submission->user_id === (int) $user->id)
            || $this->grade($user, $submission);
    }

    public function grade(User $user, Submission $submission): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if (! $user->isInstructor()) {
            return false;
        }

        $assignment = $submission->assignment;
        if (! $assignment) {
            return false;
        }

        if ($assignment->course_id) {
            return (int) $assignment->course?->instructor_id === (int) $user->id;
        }

        return (int) $assignment->created_by === (int) $user->id;
    }
}
