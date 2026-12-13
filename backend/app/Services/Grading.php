<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\Grade;
use App\Models\Submission;
use App\Models\User;
use App\Support\Notifications\NotificationType;
use App\Support\Notifications\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Marking assignment work, and the deliberate step of letting students see the result (#71).
 *
 * Marks are always out of the assignment's own maximum. A grade is invisible to its student until
 * it is released; once released, an amendment is what the student sees at once, and the earlier
 * versions stay in grade_revisions (written by the Grade model on every change).
 */
final class Grading
{
    /**
     * Award marks and feedback, and optionally release them in the same step.
     *
     * @throws ValidationException when the marks are negative or above the assignment's maximum
     */
    public function grade(Submission $submission, float|int|string $score, ?string $feedback, bool $release, User $by): Grade
    {
        return DB::transaction(function () use ($submission, $score, $feedback, $release, $by) {
            // Waits for any resubmission in progress, and makes later ones see this grade.
            Submission::query()->whereKey($submission->id)->lockForUpdate()->first();

            $assignment = Assignment::query()->findOrFail($submission->assignment_id);
            $max = (float) $assignment->max_marks;

            if ((float) $score < 0 || (float) $score > $max) {
                throw ValidationException::withMessages([
                    'score' => ["The marks must be between 0 and {$this->plain($max)}, the maximum for this assignment."],
                ]);
            }

            $existing = Grade::query()->where('submission_id', (string) $submission->id)->first();
            $wasReleased = $existing?->isReleased() === true;

            $changes = [
                'score' => $score,
                'max_score' => $max,
                'feedback' => $feedback,
                'graded_by' => $by->id,
            ];

            // Releasing together with the marks is one revision, not two.
            if ($release && ! $wasReleased) {
                $changes += ['released_at' => now(), 'released_by' => $by->id];
            }

            $grade = Grade::updateOrCreate(['submission_id' => (string) $submission->id], $changes);

            // Read before touch(), which replaces what wasChanged() reports.
            $amended = $wasReleased && $grade->wasChanged(['score', 'max_score', 'feedback']);

            // Records a review even when the values are unchanged, so it no longer reads as outdated.
            $grade->touch();

            if ($release && ! $wasReleased) {
                $this->tell($submission, $assignment, 'Your grade is ready');
            } elseif ($amended) {
                $this->tell($submission, $assignment, 'Your grade was updated');
            }

            return $grade;
        });
    }

    /** Make one grade visible to its student. Releasing it again changes nothing. */
    public function release(Submission $submission, User $by): Grade
    {
        return DB::transaction(function () use ($submission, $by) {
            Submission::query()->whereKey($submission->id)->lockForUpdate()->first();

            $grade = Grade::query()->where('submission_id', (string) $submission->id)->lockForUpdate()->first();

            if ($grade === null) {
                throw ValidationException::withMessages(['grade' => ['This work has not been graded yet, so there is nothing to release.']]);
            }

            if (! $grade->isReleased()) {
                $grade->release($by);
                $this->tell($submission, $submission->assignment, 'Your grade is ready');
            }

            return $grade;
        });
    }

    /**
     * Release every graded, unreleased submission of an assignment.
     *
     * @return int how many grades were released
     */
    public function releaseAll(Assignment $assignment, User $by): int
    {
        return DB::transaction(function () use ($assignment, $by) {
            $released = 0;

            Grade::query()
                ->whereNull('released_at')
                ->whereIn('submission_id', $assignment->submissions()->select('id'))
                ->with('submission')
                ->lockForUpdate()
                ->get()
                ->each(function (Grade $grade) use ($assignment, $by, &$released) {
                    $grade->release($by);
                    $this->tell($grade->submission, $assignment, 'Your grade is ready');
                    $released++;
                });

            return $released;
        });
    }

    private function tell(Submission $submission, Assignment $assignment, string $title): void
    {
        $student = User::query()->find($submission->user_id);

        if ($student !== null) {
            Notifier::send($student, NotificationType::GradeReleased, $title, $assignment->title, subject: $submission, link: '/dashboard/results');
        }
    }

    private function plain(float $number): string
    {
        return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');
    }
}
