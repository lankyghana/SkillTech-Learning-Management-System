<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizAttemptAnswer;
use App\Models\QuizQuestion;
use App\Models\User;
use App\Support\CourseMembers;
use App\Support\EnrollmentStatus;
use App\Support\Notifications\NotificationType;
use App\Support\Notifications\Notifier;
use App\Support\QuizMarking;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A student taking a quiz (#58). The server owns the clock: the window, the time limit and the
 * attempt limit are all checked here against now(), and the client's clock decides nothing.
 *
 * The interrupted-attempt rule (docs/QUIZ_PARTICIPATION.md): an attempt's clock never stops. If the
 * student closes the browser, the saved answers are kept and the same attempt can be reopened until
 * it expires; starting again resumes it rather than using another attempt. When it expires it is
 * submitted with the answers saved so far, by the first request that notices (any read or write of
 * it, or the student's list) or by the scheduled quizzes:finalize-expired command, whichever is first.
 *
 * Starting an attempt, saving answers and finishing all lock the quiz or attempt row, so they
 * cannot interleave with each other or with an instructor's edit (#72).
 */
class QuizAttempts
{
    public const OPEN = 'open';

    public const UPCOMING = 'upcoming';

    public const CLOSED = 'closed';

    public function __construct(private readonly EnrollmentAccessService $access) {}

    /** Where "now" sits against the quiz's availability window. Opening is inclusive, closing is not. */
    public static function windowState(Quiz $quiz, ?CarbonInterface $now = null): string
    {
        $now ??= now();

        if ($quiz->opens_at !== null && $quiz->opens_at->gt($now)) {
            return self::UPCOMING;
        }

        return $quiz->closes_at !== null && $quiz->closes_at->lte($now) ? self::CLOSED : self::OPEN;
    }

    /** Published quizzes of the courses the student is enrolled in (withdrawn enrolments excluded). */
    public function quizzesFor(User $student): Builder
    {
        $courseIds = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->where('student_id', $student->getKey())
            ->pluck('course_id')
            ->filter()
            ->all();

        return Quiz::query()->published()->whereIn('course_id', $courseIds);
    }

    /** A quiz the student may see. A draft, archived or other course's quiz is simply not found. */
    public function visibleQuiz(User $student, string $id): Quiz
    {
        return $this->quizzesFor($student)->findOrFail($id);
    }

    /** Why the course's content is closed to this student (payment, restriction, start date), or null. */
    public function courseBlock(User $student, Course $course): ?array
    {
        $decision = $this->access->decisionFor($student, $course);

        return $decision->allowed ? null : ['status' => $decision->status, 'payload' => $decision->payload];
    }

    /**
     * Starts an attempt, or returns the one already in progress.
     *
     * @return array{0: QuizAttempt, 1: bool} the attempt and whether it was just created
     */
    public function start(User $student, Quiz $quiz): array
    {
        $this->finalizeExpired($student, $quiz);

        try {
            return DB::transaction(fn () => $this->startLocked($student, $quiz));
        } catch (UniqueConstraintViolationException) {
            // A concurrent request started the same attempt number first: that attempt is the one in progress.
            $attempt = QuizAttempt::query()->where('quiz_id', $quiz->id)->where('student_id', $student->getKey())
                ->where('status', QuizAttempt::STATUS_IN_PROGRESS)->first();
            abort_if($attempt === null, 409, 'Please try again.');

            return [$attempt, false];
        }
    }

    private function startLocked(User $student, Quiz $quiz): array
    {
        $locked = Quiz::query()->lockForUpdate()->findOrFail($quiz->id);
        $now = now();

        $current = $locked->attempts()->where('student_id', $student->getKey())->where('status', QuizAttempt::STATUS_IN_PROGRESS)->first();
        if ($current) {
            return [$current, false];
        }

        abort_if($locked->status !== Quiz::STATUS_PUBLISHED, 404);

        $state = self::windowState($locked, $now);
        if ($state === self::UPCOMING) {
            $this->refuse('QUIZ_NOT_OPEN', 'This quiz has not opened yet.', ['opens_at' => $locked->opens_at?->toIso8601String()]);
        }
        if ($state === self::CLOSED) {
            $this->refuse('QUIZ_CLOSED', 'This quiz has closed.', ['closed_at' => $locked->closes_at?->toIso8601String()]);
        }

        $used = $locked->attemptsUsedBy($student);
        if ($used >= $locked->max_attempts) {
            $this->refuse('ATTEMPTS_EXHAUSTED', 'You have used all your attempts at this quiz.', ['attempts_used' => $used, 'max_attempts' => (int) $locked->max_attempts]);
        }

        $enrollment = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->where('student_id', $student->getKey())->where('course_id', $locked->course_id)->value('id');

        $attempt = QuizAttempt::query()->create([
            'quiz_id' => (string) $locked->id,
            'student_id' => $student->getKey(),
            'enrollment_id' => $enrollment,
            'attempt_no' => (int) $locked->attempts()->where('student_id', $student->getKey())->max('attempt_no') + 1,
            'started_at' => $now,
            'expires_at' => $locked->attemptExpiry($now),
            'status' => QuizAttempt::STATUS_IN_PROGRESS,
        ]);

        return [$attempt, true];
    }

    /**
     * Saves answers to an attempt in progress. Refused once time has run out (the attempt is then
     * submitted with what was saved before) or the attempt is over.
     *
     * @param  array<int, array{question_id: string, selected_option_ids?: ?array, answer_text?: ?string}>  $answers
     */
    public function saveAnswers(QuizAttempt $attempt, array $answers): QuizAttempt
    {
        $state = 'saved';

        $result = DB::transaction(function () use ($attempt, $answers, &$state) {
            $locked = $this->lock($attempt);

            if ($locked->status !== QuizAttempt::STATUS_IN_PROGRESS) {
                $state = 'ended';

                return $locked;
            }

            if ($locked->isExpired()) {
                // Time is up: submit what was saved. This commits; the refusal below comes after it.
                $state = 'expired';

                return $this->finalize($locked);
            }

            $this->store($locked, $answers);

            return $locked;
        });

        if ($state === 'ended') {
            $this->refuse('ATTEMPT_ENDED', 'This attempt has already been submitted.', ['attempt_id' => (string) $result->id], 409);
        }
        if ($state === 'expired') {
            $this->refuse('ATTEMPT_EXPIRED', 'Time is up. Your attempt was submitted with the answers you had saved.', ['attempt_id' => (string) $result->id], 409);
        }

        return $result->refresh();
    }

    /** Submits the attempt, saving any final answers first when time allows. Safe to repeat. */
    public function submit(QuizAttempt $attempt, array $answers = []): QuizAttempt
    {
        return DB::transaction(function () use ($attempt, $answers) {
            $locked = $this->lock($attempt);

            if ($locked->status !== QuizAttempt::STATUS_IN_PROGRESS) {
                return $locked;
            }

            if (! $locked->isExpired()) {
                $this->store($locked, $answers);
            }

            return $this->finalize($locked);
        });
    }

    /** Ends the attempt at once if its time is up. Returns it fresh. */
    public function finalizeIfExpired(QuizAttempt $attempt): QuizAttempt
    {
        if ($attempt->status !== QuizAttempt::STATUS_IN_PROGRESS || ! $attempt->isExpired()) {
            return $attempt;
        }

        return DB::transaction(function () use ($attempt) {
            $locked = $this->lock($attempt);

            return $locked->status === QuizAttempt::STATUS_IN_PROGRESS && $locked->isExpired() ? $this->finalize($locked) : $locked;
        });
    }

    /** Submits the student's attempts (optionally on one quiz) whose time has run out. */
    public function finalizeExpired(User $student, ?Quiz $quiz = null): int
    {
        $count = 0;
        QuizAttempt::query()
            ->where('student_id', $student->getKey())
            ->when($quiz, fn (Builder $query) => $query->where('quiz_id', $quiz->id))
            ->where('status', QuizAttempt::STATUS_IN_PROGRESS)
            ->whereNotNull('expires_at')->where('expires_at', '<=', now())
            ->get()
            ->each(function (QuizAttempt $attempt) use (&$count) {
                $this->finalizeIfExpired($attempt);
                $count++;
            });

        return $count;
    }

    /**
     * For the scheduled command: every attempt in the system whose time has run out.
     *
     * No other order is added: chunkById pages by "id after the last one seen", which only holds
     * when the rows are in id order. Ordering by expires_at first left some expired attempts for a
     * later run.
     */
    public function finalizeAllExpired(): int
    {
        $count = 0;
        QuizAttempt::query()
            ->where('status', QuizAttempt::STATUS_IN_PROGRESS)
            ->whereNotNull('expires_at')->where('expires_at', '<=', now())
            ->chunkById(100, function ($attempts) use (&$count) {
                foreach ($attempts as $attempt) {
                    $this->finalizeIfExpired($attempt);
                    $count++;
                }
            });

        return $count;
    }

    // ---------------------------------------------------------------- internals

    private function lock(QuizAttempt $attempt): QuizAttempt
    {
        return QuizAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
    }

    /** Marks and closes an attempt (call with the row locked). submitted_at never runs past expires_at. */
    private function finalize(QuizAttempt $attempt): QuizAttempt
    {
        $now = now();
        $endedAt = $attempt->expires_at !== null && $attempt->expires_at->lte($now) ? $attempt->expires_at : $now;
        $marking = QuizMarking::mark($attempt->load('quiz'), $now);

        $attempt->forceFill([
            'submitted_at' => $endedAt,
            'auto_score' => $marking['auto_score'],
            'score' => null,
            'status' => QuizAttempt::STATUS_AWAITING_REVIEW,
        ])->save();

        if ($marking['pending_manual']) {
            // Someone has to read this one (#73, #76).
            $student = $attempt->student?->name;
            $quiz = $attempt->quiz;
            Notifier::sendGrouped(
                CourseMembers::instructors((string) $quiz->course_id)->get(),
                NotificationType::QuizAwaitingReview,
                $quiz,
                fn (int $count) => $count === 1
                    ? ['Quiz awaiting marking: ' . $quiz->title, ($student ?? 'A student') . ' submitted answers that need marking.']
                    : ["{$count} attempts awaiting marking: " . $quiz->title, "{$count} students submitted answers that need marking."],
                link: '/instructor/quizzes/' . $quiz->id,
                extra: ['course_id' => (string) $quiz->course_id],
            );
        } else {
            // Nothing to wait for: the score is final, and becomes the attempt's Grade (#73).
            app(QuizAssessment::class)->settle($attempt, $attempt->answers()->get(), $attempt->quiz->questions()->get());
        }

        return $attempt;
    }

    /** Stores the answers. Each is checked against the quiz's own questions and options. */
    private function store(QuizAttempt $attempt, array $answers): void
    {
        if ($answers === []) {
            return;
        }

        $questions = QuizQuestion::query()->where('quiz_id', $attempt->quiz_id)->with('options')->get()->keyBy('id');
        $now = now();
        $rows = [];

        foreach (array_values($answers) as $index => $answer) {
            $question = $questions->get($answer['question_id'] ?? null);
            if (! $question) {
                throw ValidationException::withMessages(["answers.{$index}.question_id" => ['That question is not part of this quiz.']]);
            }
            $rows[$question->id] = $this->answerFields($question, $answer, $index);
        }

        foreach ($rows as $questionId => $fields) {
            QuizAttemptAnswer::query()->updateOrCreate(
                ['attempt_id' => (string) $attempt->id, 'question_id' => (string) $questionId],
                $fields + ['saved_at' => $now],
            );
        }
    }

    /** @return array{selected_option_ids: ?array, answer_text: ?string} */
    private function answerFields(QuizQuestion $question, array $answer, int $index): array
    {
        $choice = in_array($question->type, [QuizQuestion::TYPE_MULTIPLE_CHOICE, QuizQuestion::TYPE_MULTIPLE_RESPONSE, QuizQuestion::TYPE_TRUE_FALSE], true);

        if (! $choice) {
            if (! empty($answer['selected_option_ids'])) {
                throw ValidationException::withMessages(["answers.{$index}.selected_option_ids" => ['This question is answered in words, not by choosing options.']]);
            }

            return ['selected_option_ids' => null, 'answer_text' => isset($answer['answer_text']) ? (string) $answer['answer_text'] : null];
        }

        if (! empty($answer['answer_text'])) {
            throw ValidationException::withMessages(["answers.{$index}.answer_text" => ['This question is answered by choosing options.']]);
        }

        $chosen = array_values(array_unique(array_map('strval', $answer['selected_option_ids'] ?? [])));
        $valid = $question->options->pluck('id')->map(fn ($id) => (string) $id)->all();

        if (array_diff($chosen, $valid) !== []) {
            throw ValidationException::withMessages(["answers.{$index}.selected_option_ids" => ['Choose only the options listed for this question.']]);
        }
        if ($question->type !== QuizQuestion::TYPE_MULTIPLE_RESPONSE && count($chosen) > 1) {
            throw ValidationException::withMessages(["answers.{$index}.selected_option_ids" => ['Choose one option for this question.']]);
        }

        return ['selected_option_ids' => $chosen, 'answer_text' => null];
    }

    private function refuse(string $code, string $message, array $extra = [], int $status = 403): never
    {
        throw new HttpResponseException(response()->json(['message' => $message, 'code' => $code] + $extra, $status));
    }
}
