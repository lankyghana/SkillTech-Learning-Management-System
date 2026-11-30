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

    /**
     * Whoever may grade the assignment's work. The rule lives in AssignmentPolicy.
     */
    public function grade(User $user, Submission $submission): bool
    {
        $assignment = $submission->assignment;

        return $assignment !== null && $user->can('grade', $assignment);
    }
}
