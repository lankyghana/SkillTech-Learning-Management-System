<?php

namespace App\Services;

use App\Models\Grade;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizAttemptAnswer;
use App\Models\QuizQuestion;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\Notifications\NotificationType;
use App\Support\Notifications\Notifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Human assessment of quiz attempts and the release of quiz results (#73).
 *
 * Auto-marked questions score themselves when the attempt ends (QuizMarking). The questions that
 * need a person (essays, short answers without accepted answers) wait with no `marked_at`. Once
 * every one of them is marked, the attempt's score is the sum of every answer's marks, the attempt
 * is `graded`, and its Grade row (quiz_attempt_id) is written. Marking again later corrects the
 * score; the Grade model keeps each version.
 *
 * Whether a student sees the result is the quiz's own rule (Quiz::resultsReleased): immediately,
 * after it closes, or when the instructor releases it. The Grade of a quiz attempt is therefore
 * written already "released": the quiz decides when it shows.
 */
final class QuizAssessment
{
    /**
     * Save marks and comments for manual questions of one attempt.
     *
     * @param  list<array{question_id: string, marks_awarded: float|int|string, feedback?: ?string}>  $marks
     *
     * @throws ValidationException for a question that is not the attempt's manual question, or marks outside its range
     */
    public function mark(string $attemptId, array $marks, User $by): QuizAttempt
    {
        return DB::transaction(function () use ($attemptId, $marks, $by) {
            $attempt = QuizAttempt::query()->lockForUpdate()->findOrFail($attemptId);

            if ($attempt->status === QuizAttempt::STATUS_IN_PROGRESS) {
                throw new QuizAssessmentRefused('The student is still taking this quiz. Mark it once it has been submitted.', 'ATTEMPT_IN_PROGRESS');
            }

            $before = ['status' => $attempt->status, 'score' => $attempt->score !== null ? (float) $attempt->score : null];
            $questions = $attempt->quiz->questions()->get()->keyBy('id');
            $answers = $attempt->answers()->get()->keyBy('question_id');
            $errors = [];

            foreach ($marks as $index => $mark) {
                /** @var QuizQuestion|null $question */
                $question = $questions->get($mark['question_id']);

                if ($question === null || $question->marking !== QuizQuestion::MARKING_MANUAL) {
                    $errors["marks.{$index}.question_id"] = ['This is not a question that needs marking by an instructor.'];

                    continue;
                }

                $awarded = round((float) $mark['marks_awarded'], 2);

                if ($awarded < 0 || $awarded > (float) $question->marks) {
                    $errors["marks.{$index}.marks_awarded"] = ["Marks for this question must be between 0 and {$this->plain((float) $question->marks)}."];

                    continue;
                }

                /** @var QuizAttemptAnswer $answer */
                $answer = $answers->get($question->id) ?? new QuizAttemptAnswer([
                    'attempt_id' => (string) $attempt->id, 'question_id' => (string) $question->id, 'saved_at' => now(),
                ]);
                $answer->forceFill([
                    'marks_awarded' => $awarded,
                    'is_correct' => $awarded >= (float) $question->marks,
                    'feedback' => $mark['feedback'] ?? null,
                    'marked_by' => $by->id,
                    'marked_at' => now(),
                ])->save();
                $answers->put($question->id, $answer);
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $this->settle($attempt, $answers->values(), $questions->values(), $by);

            $attempt->refresh();
            AuditTrail::log(
                'quiz.attempt_marked', $by, 'quiz_attempt', (string) $attempt->id,
                before: $before,
                after: ['status' => $attempt->status, 'score' => $attempt->score !== null ? (float) $attempt->score : null, 'questions_marked' => count($marks)],
                subject: $attempt->student,
            );

            return $attempt;
        });
    }

    /**
     * Give a finished attempt its final score and Grade when nothing is left to mark.
     * Callers hold the attempt's row lock.
     *
     * @param  Collection<int, QuizAttemptAnswer>  $answers
     * @param  Collection<int, QuizQuestion>  $questions
     */
    public function settle(QuizAttempt $attempt, $answers, $questions, ?User $by = null): void
    {
        $manualIds = $questions->where('marking', QuizQuestion::MARKING_MANUAL)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $waiting = $answers->filter(fn (QuizAttemptAnswer $answer) => in_array((string) $answer->question_id, $manualIds, true) && $answer->marked_at === null)->count();

        if ($waiting > 0) {
            $attempt->forceFill(['score' => null, 'status' => QuizAttempt::STATUS_AWAITING_REVIEW])->save();

            return;
        }

        $total = round((float) $answers->sum(fn (QuizAttemptAnswer $answer) => (float) $answer->marks_awarded), 2);
        $wasGraded = $attempt->status === QuizAttempt::STATUS_GRADED;
        $changed = $attempt->score === null || (float) $attempt->score !== $total;

        $attempt->forceFill(['score' => $total, 'status' => QuizAttempt::STATUS_GRADED])->save();

        $grade = $this->recordGrade($attempt, $by);

        // Told once a result is final and visible; told again if a released score is corrected.
        if ($attempt->quiz->resultsReleased() && (! $wasGraded || ($changed && $grade->wasChanged('score')))) {
            $this->tell($attempt, $wasGraded ? 'Your quiz result was updated' : 'Your quiz result is ready');
        }
    }

    /**
     * The Grade row that carries a graded attempt into the student's results. An attempt marked
     * entirely by the system is credited to the quiz's author, whose answer key marked it.
     */
    public function recordGrade(QuizAttempt $attempt, ?User $by = null): Grade
    {
        $quiz = $attempt->quiz;
        $existing = Grade::query()->where('quiz_attempt_id', (string) $attempt->id)->first();

        return Grade::updateOrCreate(
            ['quiz_attempt_id' => (string) $attempt->id],
            [
                'score' => $attempt->score,
                'max_score' => $quiz->total_marks,
                'graded_by' => $by?->id ?? $existing?->graded_by ?? $quiz->created_by,
                'released_at' => $existing?->released_at ?? now(),
            ],
        );
    }

    /**
     * Release the results of a quiz set to "released by the instructor".
     *
     * @return array{released: bool, students: int, awaiting_review: int}
     *
     * @throws QuizAssessmentRefused when the quiz releases its results by itself
     */
    public function releaseResults(string $quizId, User $by): array
    {
        return DB::transaction(function () use ($quizId, $by) {
            $quiz = Quiz::query()->lockForUpdate()->findOrFail($quizId);

            if ($quiz->results_release !== Quiz::RELEASE_MANUAL) {
                throw new QuizAssessmentRefused('This quiz releases its results by itself, so there is nothing to release.', 'RESULTS_RELEASE_AUTOMATIC');
            }

            $waiting = $quiz->attempts()->where('status', QuizAttempt::STATUS_AWAITING_REVIEW)->count();

            if ($quiz->results_released_at !== null) {
                return ['released' => false, 'students' => 0, 'awaiting_review' => $waiting];
            }

            $quiz->forceFill(['results_released_at' => now()])->save();

            $attempts = $quiz->attempts()->where('status', QuizAttempt::STATUS_GRADED)->get();
            foreach ($attempts as $attempt) {
                $this->tell($attempt->setRelation('quiz', $quiz), 'Your quiz result is ready');
            }

            AuditTrail::log('quiz.results_released', $by, 'quiz', (string) $quiz->id, after: [
                'results_released_at' => $quiz->results_released_at->toIso8601String(), 'attempts' => $attempts->count(),
            ]);

            return ['released' => true, 'students' => $attempts->pluck('student_id')->unique()->count(), 'awaiting_review' => $waiting];
        });
    }

    private function tell(QuizAttempt $attempt, string $title): void
    {
        $student = User::query()->find($attempt->student_id);

        if ($student !== null) {
            Notifier::send($student, NotificationType::GradeReleased, $title, $attempt->quiz->title, subject: $attempt, link: '/dashboard/results');
        }
    }

    private function plain(float $number): string
    {
        return rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');
    }
}
