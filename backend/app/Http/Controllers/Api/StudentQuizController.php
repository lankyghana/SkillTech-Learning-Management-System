<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use App\Models\User;
use App\Services\QuizAttempts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A student taking quizzes (#58): list, details, start or resume an attempt, save answers, submit.
 * Everything is the signed-in student's own: another student's attempt is a 404, and so is a draft,
 * archived or other course's quiz. Rules and timing are in App\Services\QuizAttempts and
 * docs/QUIZ_PARTICIPATION.md.
 *
 * Nothing here ever sends is_correct, accepted answers or model answers. Scores appear only on a
 * graded attempt, and only once the quiz's results are released (#59 shows the full result).
 */
class StudentQuizController extends Controller
{
    public function __construct(private readonly QuizAttempts $attempts) {}

    public function index(Request $request): JsonResponse
    {
        $student = $request->user();
        $this->attempts->finalizeExpired($student);

        $quizzes = $this->attempts->quizzesFor($student)
            ->with('course')->withCount('questions')
            ->orderByRaw('closes_at is null')->orderBy('closes_at')->orderBy('title')
            ->get();

        $mine = QuizAttempt::query()->where('student_id', $student->getKey())->whereIn('quiz_id', $quizzes->pluck('id'))->orderBy('attempt_no')->get()->groupBy('quiz_id');
        $blocks = [];

        return response()->json(['data' => $quizzes->map(function (Quiz $quiz) use ($student, $mine, &$blocks) {
            $blocks[$quiz->course_id] ??= $this->attempts->courseBlock($student, $quiz->course);

            return $this->presentQuiz($quiz, $mine->get($quiz->id, collect()), $blocks[$quiz->course_id]);
        })->values()]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $student = $request->user();
        $quiz = $this->attempts->visibleQuiz($student, $id);
        $this->attempts->finalizeExpired($student, $quiz);
        $quiz->load('course')->loadCount('questions');
        $mine = $quiz->attempts()->where('student_id', $student->getKey())->orderBy('attempt_no')->get();

        return response()->json(['data' => $this->presentQuiz($quiz, $mine, $this->attempts->courseBlock($student, $quiz->course), detailed: true)]);
    }

    /** Starts an attempt, or resumes the one in progress (200). A new attempt is 201. */
    public function start(Request $request, string $id): JsonResponse
    {
        $student = $request->user();
        $quiz = $this->attempts->visibleQuiz($student, $id);

        if ($block = $this->attempts->courseBlock($student, $quiz->course)) {
            return response()->json($block['payload'], $block['status']);
        }

        [$attempt, $created] = $this->attempts->start($student, $quiz);

        return response()->json(['data' => $this->presentAttempt($attempt)], $created ? 201 : 200);
    }

    /** The attempt as it stands: questions and saved answers while in progress, so a refresh loses nothing. */
    public function attempt(Request $request, string $id): JsonResponse
    {
        $attempt = $this->attempts->finalizeIfExpired($this->own($request, $id));

        return response()->json(['data' => $this->presentAttempt($attempt)]);
    }

    public function saveAnswers(Request $request, string $id): JsonResponse
    {
        $attempt = $this->own($request, $id);
        $attempt = $this->attempts->saveAnswers($attempt, $this->validatedAnswers($request, required: true));

        return response()->json(['data' => $this->timing($attempt) + ['saved_at' => now()->toIso8601String()]]);
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $attempt = $this->attempts->submit($this->own($request, $id), $this->validatedAnswers($request, required: false));

        return response()->json(['data' => $this->presentAttempt($attempt)]);
    }

    // ---------------------------------------------------------------- helpers

    private function own(Request $request, string $id): QuizAttempt
    {
        return QuizAttempt::query()->where('student_id', $request->user()->getKey())->with('quiz')->findOrFail($id);
    }

    /** @return array<int, array<string, mixed>> */
    private function validatedAnswers(Request $request, bool $required): array
    {
        return $request->validate([
            'answers' => ($required ? 'required' : 'sometimes') . '|array|max:500',
            'answers.*.question_id' => 'required|uuid',
            'answers.*.selected_option_ids' => 'sometimes|nullable|array|max:10',
            'answers.*.selected_option_ids.*' => 'uuid',
            'answers.*.answer_text' => 'sometimes|nullable|string|max:20000',
        ])['answers'] ?? [];
    }

    /** @return array<string, mixed> */
    private function timing(QuizAttempt $attempt): array
    {
        $now = now();

        return [
            'expires_at' => $attempt->expires_at?->toIso8601String(),
            'server_time' => $now->toIso8601String(),
            // The client counts down from this and never from its own clock.
            'seconds_remaining' => $attempt->status === QuizAttempt::STATUS_IN_PROGRESS && $attempt->expires_at !== null
                ? max(0, $attempt->expires_at->getTimestamp() - $now->getTimestamp())
                : null,
        ];
    }

    /** @return array<string, mixed> */
    private function presentAttempt(QuizAttempt $attempt): array
    {
        $attempt->loadMissing('quiz');
        $quiz = $attempt->quiz;
        $inProgress = $attempt->status === QuizAttempt::STATUS_IN_PROGRESS;

        $data = [
            'id' => (string) $attempt->id,
            'attempt_no' => (int) $attempt->attempt_no,
            'status' => $attempt->status,
            'started_at' => $attempt->started_at->toIso8601String(),
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'timed_out' => $this->timedOut($attempt),
            'quiz' => [
                'id' => (string) $quiz->id,
                'course_id' => (string) $quiz->course_id,
                'title' => $quiz->title,
                'instructions' => $quiz->instructions,
                'duration_minutes' => $quiz->duration_minutes,
                'total_marks' => (float) $quiz->total_marks,
            ],
            'result' => $this->result($attempt),
        ] + $this->timing($attempt);

        if (! $inProgress) {
            return $data;
        }

        $questions = $quiz->questions()->with('options')->get();
        if ($quiz->shuffle_questions) {
            // Stable for this attempt, so a refresh does not reshuffle.
            $questions = $questions->sortBy(fn (QuizQuestion $question) => crc32($attempt->id . $question->id))->values();
        }

        return $data + [
            'questions' => $questions->map(fn (QuizQuestion $question) => [
                'id' => (string) $question->id,
                'type' => $question->type,
                'prompt' => $question->prompt,
                'marks' => (float) $question->marks,
                'options' => $question->options->map(fn ($option) => ['id' => (string) $option->id, 'label' => $option->label])->values()->all(),
            ])->values()->all(),
            'answers' => $attempt->answers()->get()->mapWithKeys(fn ($answer) => [(string) $answer->question_id => [
                'selected_option_ids' => $answer->selected_option_ids ?? [],
                'answer_text' => $answer->answer_text,
            ]])->all(),
        ];
    }

    private function timedOut(QuizAttempt $attempt): bool
    {
        return $attempt->submitted_at !== null && $attempt->expires_at !== null && $attempt->submitted_at->gte($attempt->expires_at);
    }

    /** The score, only on a graded attempt of a quiz whose results are released. */
    private function result(QuizAttempt $attempt): ?array
    {
        if ($attempt->status !== QuizAttempt::STATUS_GRADED || ! $attempt->quiz->resultsReleased()) {
            return null;
        }

        $quiz = $attempt->quiz;

        return [
            'score' => (float) $attempt->score,
            'total_marks' => (float) $quiz->total_marks,
            'passed' => $quiz->pass_marks === null ? null : (float) $attempt->score >= (float) $quiz->pass_marks,
        ];
    }

    /** @param  \Illuminate\Support\Collection<int, QuizAttempt>  $mine */
    private function presentQuiz(Quiz $quiz, $mine, ?array $block, bool $detailed = false): array
    {
        $state = QuizAttempts::windowState($quiz);
        $used = $mine->count();
        $current = $mine->firstWhere('status', QuizAttempt::STATUS_IN_PROGRESS);
        $remaining = max(0, (int) $quiz->max_attempts - $used);
        $reason = match (true) {
            $block !== null => ['code' => $block['payload']['code'] ?? 'ACCESS_RESTRICTED', 'message' => $block['payload']['message'] ?? 'You cannot open this course right now.'],
            $current !== null => null,
            $state === QuizAttempts::UPCOMING => ['code' => 'QUIZ_NOT_OPEN', 'message' => 'This quiz has not opened yet.'],
            $state === QuizAttempts::CLOSED => ['code' => 'QUIZ_CLOSED', 'message' => 'This quiz has closed.'],
            $remaining === 0 => ['code' => 'ATTEMPTS_EXHAUSTED', 'message' => 'You have used all your attempts at this quiz.'],
            default => null,
        };

        $data = [
            'id' => (string) $quiz->id,
            'course_id' => (string) $quiz->course_id,
            'course_title' => $quiz->course?->title,
            'title' => $quiz->title,
            'availability' => $state,
            'opens_at' => $quiz->opens_at?->toIso8601String(),
            'closes_at' => $quiz->closes_at?->toIso8601String(),
            'duration_minutes' => $quiz->duration_minutes,
            'max_attempts' => (int) $quiz->max_attempts,
            'attempts_used' => $used,
            'attempts_remaining' => $remaining,
            'total_marks' => (float) $quiz->total_marks,
            'questions_count' => (int) ($quiz->questions_count ?? 0),
            'in_progress_attempt_id' => $current ? (string) $current->id : null,
            'can_start' => $reason === null,
            'blocked' => $reason,
        ];

        if (! $detailed) {
            return $data;
        }

        return $data + [
            'instructions' => $quiz->instructions,
            'attempts' => $mine->map(fn (QuizAttempt $attempt) => [
                'id' => (string) $attempt->id,
                'attempt_no' => (int) $attempt->attempt_no,
                'status' => $attempt->status,
                'started_at' => $attempt->started_at->toIso8601String(),
                'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                'timed_out' => $this->timedOut($attempt),
                'result' => $this->result($attempt->setRelation('quiz', $quiz)),
            ])->values()->all(),
        ];
    }
}
