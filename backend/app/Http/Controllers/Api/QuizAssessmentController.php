<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizAttemptAnswer;
use App\Models\QuizQuestion;
use App\Services\QuizAssessment;
use App\Services\QuizAssessmentRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Reviewing quiz attempts, marking the questions that need a person, and releasing results (#73).
 * Done by the people who teach the course (CoursePolicy::teach): an administrator or an
 * instructor with a current assignment. A student is never shown any of this: they see their own
 * result through the student quiz routes, once it is released.
 *
 * Only names and emails identify a student here. Nothing about their payments is part of it.
 */
class QuizAssessmentController extends Controller
{
    public function __construct(private readonly QuizAssessment $assessment) {}

    /** Every attempt on a quiz, with what is still waiting for an instructor. */
    public function index(Request $request, string $id): JsonResponse
    {
        $quiz = $this->taughtQuiz($request, $id);

        $request->validate(['status' => ['sometimes', Rule::in(QuizAttempt::STATUSES)]]);

        $attempts = $quiz->attempts()
            ->with('student:id,name,email')
            ->withCount(['answers as unmarked_count' => fn ($answers) => $answers
                ->whereNull('marked_at')
                ->whereHas('question', fn ($question) => $question->where('marking', QuizQuestion::MARKING_MANUAL))])
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->orderByRaw("case when status = 'awaiting_review' then 0 else 1 end")
            ->orderBy('submitted_at')
            ->get();

        return response()->json([
            'data' => $attempts->map(fn (QuizAttempt $attempt) => $this->summary($attempt, $quiz))->values(),
            'quiz' => [
                'id' => (string) $quiz->id,
                'title' => $quiz->title,
                'total_marks' => (float) $quiz->total_marks,
                'results_release' => $quiz->results_release,
                'results_released' => $quiz->resultsReleased(),
                'results_released_at' => $quiz->results_released_at?->toIso8601String(),
            ],
            'awaiting_review' => $attempts->where('status', QuizAttempt::STATUS_AWAITING_REVIEW)->count(),
        ]);
    }

    /** One attempt with every answer, for marking. Correct answers are shown: this is the instructor's own quiz. */
    public function show(Request $request, string $id): JsonResponse
    {
        $attempt = $this->taughtAttempt($request, $id);

        return response()->json(['data' => $this->detail($attempt)]);
    }

    /** Marks and comments on the questions that need a person. The attempt's total follows from them. */
    public function mark(Request $request, string $id): JsonResponse
    {
        $attempt = $this->taughtAttempt($request, $id);

        $validated = $request->validate([
            'marks' => 'required|array|min:1|max:200',
            'marks.*.question_id' => 'required|uuid|distinct',
            'marks.*.marks_awarded' => 'required|numeric',
            'marks.*.feedback' => 'nullable|string|max:5000',
        ]);

        try {
            $attempt = $this->assessment->mark((string) $attempt->id, $validated['marks'], $request->user());
        } catch (QuizAssessmentRefused $refused) {
            return response()->json(['message' => $refused->getMessage(), 'code' => $refused->reason], 409);
        }

        return response()->json(['data' => $this->detail($attempt->load(['quiz', 'student:id,name,email']))]);
    }

    /** Let students see their results, for a quiz that is set to be released by its instructor. */
    public function release(Request $request, string $id): JsonResponse
    {
        $quiz = $this->taughtQuiz($request, $id);

        try {
            $result = $this->assessment->releaseResults((string) $quiz->id, $request->user());
        } catch (QuizAssessmentRefused $refused) {
            return response()->json(['message' => $refused->getMessage(), 'code' => $refused->reason], 409);
        }

        return response()->json(['data' => $result]);
    }

    // ---------------------------------------------------------------- helpers

    private function taughtQuiz(Request $request, string $id): Quiz
    {
        $quiz = Quiz::query()->with('course')->findOrFail($id);

        if ($request->user()->cannot('teach', $quiz->course)) {
            throw new AuthorizationException('You are not assigned to teach this course.');
        }

        return $quiz;
    }

    private function taughtAttempt(Request $request, string $id): QuizAttempt
    {
        $attempt = QuizAttempt::query()->with(['quiz.course', 'student:id,name,email'])->findOrFail($id);

        if ($request->user()->cannot('teach', $attempt->quiz->course)) {
            throw new AuthorizationException('You are not assigned to teach this course.');
        }

        return $attempt;
    }

    /** @return array<string, mixed> */
    private function summary(QuizAttempt $attempt, Quiz $quiz): array
    {
        return [
            'id' => (string) $attempt->id,
            'attempt_no' => (int) $attempt->attempt_no,
            'status' => $attempt->status,
            'student' => ['id' => $attempt->student->id, 'name' => $attempt->student->name, 'email' => $attempt->student->email],
            'started_at' => $attempt->started_at?->toIso8601String(),
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'auto_score' => $attempt->auto_score !== null ? (float) $attempt->auto_score : null,
            'score' => $attempt->score !== null ? (float) $attempt->score : null,
            'total_marks' => (float) $quiz->total_marks,
            'needs_marking' => (int) $attempt->unmarked_count,
        ];
    }

    /** @return array<string, mixed> */
    private function detail(QuizAttempt $attempt): array
    {
        $quiz = $attempt->quiz;
        $answers = $attempt->answers()->get()->keyBy('question_id');
        $questions = $quiz->questions()->with('options')->get();

        $rows = $questions->map(function (QuizQuestion $question) use ($answers) {
            /** @var QuizAttemptAnswer|null $answer */
            $answer = $answers->get($question->id);
            $manual = $question->marking === QuizQuestion::MARKING_MANUAL;

            return [
                'question_id' => (string) $question->id,
                'type' => $question->type,
                'prompt' => $question->prompt,
                'marks' => (float) $question->marks,
                'marking' => $question->marking,
                'options' => $question->options->map(fn ($option) => [
                    'id' => (string) $option->id, 'label' => $option->label, 'is_correct' => (bool) $option->is_correct,
                ])->values()->all(),
                'selected_option_ids' => $answer?->selected_option_ids ?? [],
                'answer_text' => $answer?->answer_text,
                'is_correct' => $answer?->is_correct,
                'marks_awarded' => $answer?->marks_awarded !== null ? (float) $answer->marks_awarded : null,
                'feedback' => $answer?->feedback,
                'marked_at' => $answer?->marked_at?->toIso8601String(),
                'needs_marking' => $manual && $answer !== null && $answer->marked_at === null,
            ];
        })->values();

        return [
            'id' => (string) $attempt->id,
            'attempt_no' => (int) $attempt->attempt_no,
            'status' => $attempt->status,
            'student' => ['id' => $attempt->student->id, 'name' => $attempt->student->name, 'email' => $attempt->student->email],
            'quiz' => ['id' => (string) $quiz->id, 'title' => $quiz->title, 'total_marks' => (float) $quiz->total_marks],
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'auto_score' => $attempt->auto_score !== null ? (float) $attempt->auto_score : null,
            'score' => $attempt->score !== null ? (float) $attempt->score : null,
            'questions' => $rows,
        ];
    }
}
