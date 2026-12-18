<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Quiz;
use App\Models\QuizQuestion;
use App\Models\QuizQuestionOption;
use App\Support\AuditTrail;
use App\Support\CourseMembers;
use App\Support\Notifications\NotificationType;
use App\Support\Notifications\Notifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Quiz authoring (#72), done by the people who teach the course: an administrator or an
 * instructor with a current assignment (CoursePolicy::teach). A quiz can only be created on such
 * a course.
 *
 * Publication: a quiz starts as a draft. Nothing here is reachable by a student (every route
 * needs `teaching.manage`), so a draft cannot be opened by direct link; the student side (#58)
 * must read only Quiz::published().
 *
 * Total marks are the sum of the question marks, kept in step on every question change.
 *
 * THE EDIT RULE once a quiz has any attempt (docs/QUIZ_AUTHORING.md): nothing that would change a
 * mark already given or recorded may change. Locked: adding, removing or re-marking questions,
 * their type, options, correct answers and accepted answers, the pass mark and how attempts are
 * scored; the attempt limit can only go up. Still editable: title, instructions, window,
 * duration, results release, shuffling, question and model-answer wording, and question order.
 * A quiz with attempts is never deleted or sent back to draft: deleting it archives it.
 */
class QuizAuthoringController extends Controller
{
    /** Question fields that decide marks. Refused once the quiz has attempts. */
    private const SCORING_FIELDS = ['type', 'marks', 'options', 'correct_answer', 'accepted_answers', 'case_sensitive'];

    public function index(Request $request, string $courseId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);

        $quizzes = Quiz::query()
            ->where('course_id', $course->id)
            ->where('status', '!=', Quiz::STATUS_ARCHIVED)
            ->withCount(['questions', 'attempts'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Quiz $quiz) => $this->present($quiz))
            ->values();

        return response()->json(['data' => $quizzes]);
    }

    public function store(Request $request, string $courseId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);
        $data = $this->validatedConfiguration($request, $course);

        $quiz = new Quiz($data);
        $quiz->course_id = (string) $course->id;
        $quiz->created_by = $request->user()->getKey();
        $quiz->status = Quiz::STATUS_DRAFT;
        $quiz->save();

        AuditTrail::log('quiz.created', $request->user(), 'quiz', (string) $quiz->id, after: $this->snapshot($quiz));

        return response()->json(['data' => $this->detail($quiz)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->detail($this->taughtQuiz($request, $id))]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $quiz = $this->taughtQuiz($request, $id);
        $this->assertNotArchived($quiz);

        $data = $this->validatedConfiguration($request, $quiz->course, $quiz);

        return $this->change($quiz, $request, 'quiz.updated', function (Quiz $quiz) use ($data) {
            $this->assertConfigurationAllowed($quiz, $data);
            $quiz->fill($data)->save();
            $this->assertStillValid($quiz->refresh());
        });
    }

    /** Draft and attempt-less quizzes are deleted; one with attempts is archived, never erased. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $quiz = $this->taughtQuiz($request, $id);
        $outcome = 'deleted';

        DB::transaction(function () use ($quiz, $request, &$outcome) {
            $quiz = Quiz::query()->lockForUpdate()->findOrFail($quiz->id);
            $before = $this->snapshot($quiz);

            if ($quiz->attempts()->exists()) {
                $outcome = 'archived';
                $quiz->forceFill(['status' => Quiz::STATUS_ARCHIVED])->save();
                AuditTrail::log('quiz.archived', $request->user(), 'quiz', (string) $quiz->id, before: $before, after: $this->snapshot($quiz));

                return;
            }

            $questionIds = $quiz->questions()->pluck('id');
            QuizQuestionOption::query()->whereIn('question_id', $questionIds)->delete();
            $quiz->questions()->delete();
            $quiz->delete();
            AuditTrail::log('quiz.deleted', $request->user(), 'quiz', (string) $quiz->id, before: $before);
        });

        return response()->json(['data' => ['outcome' => $outcome]]);
    }

    /** Make the quiz visible to students, once it is complete and its window is still ahead. */
    public function publish(Request $request, string $id): JsonResponse
    {
        $quiz = $this->taughtQuiz($request, $id);
        $this->assertNotArchived($quiz);

        return $this->change($quiz, $request, 'quiz.published', function (Quiz $quiz) {
            if ($quiz->status === Quiz::STATUS_PUBLISHED) {
                return;
            }

            $quiz->recalculateTotalMarks();
            $this->assertPublishable($quiz->refresh(), forNewPublication: true);
            $firstPublication = $quiz->published_at === null;
            $quiz->forceFill(['status' => Quiz::STATUS_PUBLISHED, 'published_at' => $quiz->published_at ?? now()])->save();

            // Students are told once, when the quiz is first published (#60): publishing it again
            // after taking it back to draft does not repeat it. Sent only if this transaction commits.
            if ($firstPublication) {
                $this->tellStudents($quiz);
            }
        });
    }

    private function tellStudents(Quiz $quiz): void
    {
        $window = match (true) {
            $quiz->opens_at !== null && $quiz->opens_at->isFuture() => 'Opens ' . $quiz->opens_at->toDayDateTimeString() . '.',
            $quiz->closes_at !== null => 'Closes ' . $quiz->closes_at->toDayDateTimeString() . '.',
            default => null,
        };

        Notifier::send(
            CourseMembers::students((string) $quiz->course_id)->get(),
            NotificationType::QuizPublished,
            'New quiz: ' . $quiz->title,
            $window,
            subject: $quiz,
            link: '/dashboard/quizzes/' . $quiz->id,
        );
    }

    /** Back to draft, hidden from students again. Refused once anyone has attempted the quiz. */
    public function unpublish(Request $request, string $id): JsonResponse
    {
        $quiz = $this->taughtQuiz($request, $id);
        $this->assertNotArchived($quiz);

        return $this->change($quiz, $request, 'quiz.unpublished', function (Quiz $quiz) {
            if ($quiz->status !== Quiz::STATUS_PUBLISHED) {
                return;
            }

            if ($quiz->attempts()->exists()) {
                throw ValidationException::withMessages(['status' => ['Students have already attempted this quiz, so it cannot go back to draft. Set a closing time to stop new attempts.']]);
            }

            $quiz->forceFill(['status' => Quiz::STATUS_DRAFT])->save();
        });
    }

    public function storeQuestion(Request $request, string $id): JsonResponse
    {
        $quiz = $this->taughtQuiz($request, $id);
        $this->assertNotArchived($quiz);
        $data = $this->validatedQuestion($request);

        return $this->change($quiz, $request, 'quiz.question.added', function (Quiz $quiz) use ($data) {
            $this->assertNoAttempts($quiz, 'Questions cannot be added once students have attempted the quiz.');

            $question = new QuizQuestion;
            $question->quiz_id = (string) $quiz->id;
            $question->order_index = (int) $quiz->questions()->max('order_index') + 1;
            $this->fillQuestion($question, $data);
            $question->save();
            $this->replaceOptions($question, $data['options']);
            $quiz->recalculateTotalMarks();
            $this->assertStillValid($quiz->refresh());
        }, status: 201);
    }

    public function updateQuestion(Request $request, string $id, string $questionId): JsonResponse
    {
        $quiz = $this->taughtQuiz($request, $id);
        $this->assertNotArchived($quiz);
        $question = $this->question($quiz, $questionId);
        $locked = $quiz->attempts()->exists();
        $wording = $data = [];

        if ($locked) {
            $touched = array_values(array_filter(self::SCORING_FIELDS, fn (string $field) => $request->has($field)));
            if ($touched !== []) {
                throw ValidationException::withMessages(array_fill_keys($touched, ['This quiz has attempts, so how its questions are marked cannot change. Only the wording can be corrected.']));
            }
            $wording = $request->validate([
                'prompt' => 'sometimes|required|string|max:5000',
                'model_answer' => 'sometimes|nullable|string|max:5000',
            ]);
        } else {
            $data = $this->validatedQuestion($request, $question);
        }

        return $this->change($quiz, $request, 'quiz.question.updated', function (Quiz $quiz) use ($question, $locked, $wording, $data) {
            $question = QuizQuestion::query()->findOrFail($question->id);

            if ($locked) {
                $question->fill($wording)->save();

                return;
            }

            $this->fillQuestion($question, $data);
            $question->save();
            $this->replaceOptions($question, $data['options']);
            $quiz->recalculateTotalMarks();
            $this->assertStillValid($quiz->refresh());
        });
    }

    public function destroyQuestion(Request $request, string $id, string $questionId): JsonResponse
    {
        $quiz = $this->taughtQuiz($request, $id);
        $this->assertNotArchived($quiz);
        $question = $this->question($quiz, $questionId);

        return $this->change($quiz, $request, 'quiz.question.removed', function (Quiz $quiz) use ($question) {
            $this->assertNoAttempts($quiz, 'Questions cannot be removed once students have attempted the quiz.');

            QuizQuestionOption::query()->where('question_id', $question->id)->delete();
            QuizQuestion::query()->whereKey($question->id)->delete();
            $quiz->recalculateTotalMarks();
            $this->assertStillValid($quiz->refresh());
        });
    }

    /** Put the questions in the given order. Every question must be listed once. */
    public function reorderQuestions(Request $request, string $id): JsonResponse
    {
        $quiz = $this->taughtQuiz($request, $id);
        $this->assertNotArchived($quiz);
        $ids = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'required|string|distinct',
        ])['ids'];

        return $this->change($quiz, $request, 'quiz.question.reordered', function (Quiz $quiz) use ($ids) {
            $existing = $quiz->questions()->pluck('id')->map(fn ($key) => (string) $key)->sort()->values()->all();
            $given = collect($ids)->map(fn ($key) => (string) $key)->sort()->values()->all();

            if ($existing !== $given) {
                throw ValidationException::withMessages(['ids' => ['List every question of this quiz exactly once.']]);
            }

            foreach (array_values($ids) as $index => $questionId) {
                QuizQuestion::query()->whereKey($questionId)->update(['order_index' => $index + 1]);
            }
        });
    }

    // ---------------------------------------------------------------- access

    private function taughtCourse(Request $request, string $courseId): Course
    {
        $course = Course::query()->findOrFail($courseId);

        if ($request->user()->cannot('teach', $course)) {
            throw new AuthorizationException('You are not assigned to teach this course.');
        }

        return $course;
    }

    private function taughtQuiz(Request $request, string $id): Quiz
    {
        $quiz = Quiz::query()->findOrFail($id);

        if ($request->user()->cannot('teach', $quiz->course)) {
            throw new AuthorizationException('You are not assigned to teach this course.');
        }

        return $quiz;
    }

    private function question(Quiz $quiz, string $questionId): QuizQuestion
    {
        $question = QuizQuestion::query()->where('quiz_id', $quiz->id)->whereKey($questionId)->first();
        abort_if(! $question, 404, 'Question not found.');

        return $question;
    }

    private function assertNotArchived(Quiz $quiz): void
    {
        if ($quiz->status === Quiz::STATUS_ARCHIVED) {
            throw ValidationException::withMessages(['status' => ['This quiz is archived and can no longer be changed.']]);
        }
    }

    private function assertNoAttempts(Quiz $quiz, string $message): void
    {
        if ($quiz->attempts()->exists()) {
            throw ValidationException::withMessages(['quiz' => [$message]]);
        }
    }

    // ------------------------------------------------------ the shared change

    /**
     * Runs a change on the quiz inside one transaction with the quiz row locked, so a change and
     * an attempt starting cannot interleave, records the audit entry, and answers with the
     * refreshed quiz.
     */
    private function change(Quiz $quiz, Request $request, string $event, callable $apply, int $status = 200): JsonResponse
    {
        $fresh = DB::transaction(function () use ($quiz, $request, $event, $apply) {
            $locked = Quiz::query()->lockForUpdate()->findOrFail($quiz->id);
            $before = $this->snapshot($locked);

            $apply($locked);

            $locked = $locked->refresh();
            AuditTrail::log($event, $request->user(), 'quiz', (string) $locked->id, before: $before, after: $this->snapshot($locked));

            return $locked;
        });

        return response()->json(['data' => $this->detail($fresh)], $status);
    }

    // ------------------------------------------------------------ validation

    /** @return array<string, mixed> */
    private function validatedConfiguration(Request $request, Course $course, ?Quiz $existing = null): array
    {
        $required = $existing ? 'sometimes|required' : 'required';
        $data = $request->validate([
            'title' => "{$required}|string|max:255",
            'instructions' => 'sometimes|nullable|string|max:10000',
            'module_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('course_modules', 'id')->where('course_id', $course->id)->whereNull('deleted_at')],
            'opens_at' => 'sometimes|nullable|date',
            'closes_at' => 'sometimes|nullable|date',
            'duration_minutes' => 'sometimes|nullable|integer|min:1|max:1440',
            'max_attempts' => 'sometimes|required|integer|min:1|max:20',
            'attempt_scoring' => ['sometimes', 'required', Rule::in(Quiz::ATTEMPT_SCORINGS)],
            'pass_marks' => 'sometimes|nullable|numeric|min:0|max:9999.99',
            'shuffle_questions' => 'sometimes|boolean',
            'results_release' => ['sometimes', 'required', Rule::in(Quiz::RESULTS_RELEASES)],
        ], [
            'module_id.exists' => 'Choose a module of this course.',
        ]);

        $opens = array_key_exists('opens_at', $data) ? $data['opens_at'] : $existing?->opens_at;
        $closes = array_key_exists('closes_at', $data) ? $data['closes_at'] : $existing?->closes_at;

        if ($opens !== null && $closes !== null && ! Carbon::parse($closes)->gt(Carbon::parse($opens))) {
            throw ValidationException::withMessages(['closes_at' => ['The quiz must close after it opens.']]);
        }

        return $data;
    }

    /** What may change once the quiz has attempts (see the edit rule above). */
    private function assertConfigurationAllowed(Quiz $quiz, array $data): void
    {
        if (! $quiz->attempts()->exists()) {
            return;
        }

        $errors = [];
        if (array_key_exists('pass_marks', $data) && $this->differs($data['pass_marks'], $quiz->pass_marks)) {
            $errors['pass_marks'] = ['The pass mark cannot change once students have attempted the quiz.'];
        }
        if (array_key_exists('attempt_scoring', $data) && $data['attempt_scoring'] !== $quiz->attempt_scoring) {
            $errors['attempt_scoring'] = ['How attempts are scored cannot change once students have attempted the quiz.'];
        }
        if (array_key_exists('max_attempts', $data) && (int) $data['max_attempts'] < $quiz->max_attempts) {
            $errors['max_attempts'] = ['The attempt limit can be raised but not lowered once students have attempted the quiz.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function differs(mixed $new, mixed $current): bool
    {
        if ($new === null || $current === null) {
            return $new !== $current;
        }

        return abs((float) $new - (float) $current) > 0.001;
    }

    /**
     * What a quiz needs to be shown to students: questions that can be answered and marked, a
     * pass mark within the total, and a window that has not already ended.
     */
    private function problems(Quiz $quiz, bool $forNewPublication): array
    {
        $problems = [];
        $questions = $quiz->questions()->with('options')->get();

        if ($questions->isEmpty()) {
            $problems[] = 'Add at least one question.';
        }
        if ((float) $quiz->total_marks <= 0 && $questions->isNotEmpty()) {
            $problems[] = 'The questions must carry marks.';
        }
        if ($quiz->pass_marks !== null && (float) $quiz->pass_marks > (float) $quiz->total_marks) {
            $problems[] = 'The pass mark is more than the total marks (' . $quiz->total_marks . ').';
        }
        if ($forNewPublication && $quiz->closes_at !== null && $quiz->closes_at->lte(now())) {
            $problems[] = 'The closing time has already passed.';
        }

        return $problems;
    }

    private function assertPublishable(Quiz $quiz, bool $forNewPublication): void
    {
        if ($problems = $this->problems($quiz, $forNewPublication)) {
            throw ValidationException::withMessages(['quiz' => $problems]);
        }
    }

    /** A published quiz must stay publishable after every question change. */
    private function assertStillValid(Quiz $quiz): void
    {
        if ($quiz->status === Quiz::STATUS_PUBLISHED) {
            $this->assertPublishable($quiz, forNewPublication: false);
        }
    }

    /** @return array<string, mixed> */
    private function validatedQuestion(Request $request, ?QuizQuestion $existing = null): array
    {
        $type = $existing?->type ?? $request->input('type');

        $data = $request->validate([
            'type' => [$existing ? 'sometimes' : 'required', Rule::in(QuizQuestion::TYPES)],
            'prompt' => 'required|string|max:5000',
            'marks' => 'required|numeric|min:0.01|max:1000',
            'model_answer' => 'nullable|string|max:5000',
            'options' => 'sometimes|nullable|array|max:10',
            'options.*.label' => 'required|string|max:500',
            'options.*.is_correct' => 'sometimes|boolean',
            'correct_answer' => 'sometimes|boolean',
            'accepted_answers' => 'sometimes|nullable|array|max:20',
            'accepted_answers.*' => 'required|string|max:255',
            'case_sensitive' => 'sometimes|boolean',
        ]);

        if ($existing && isset($data['type']) && $data['type'] !== $existing->type) {
            throw ValidationException::withMessages(['type' => ['The type of a question cannot be changed. Remove it and add a new one.']]);
        }

        $data['type'] = $type;
        $data['options'] = $this->choices($type, $data);
        $data['accepted_answers'] = $type === QuizQuestion::TYPE_SHORT_ANSWER
            ? array_values(array_unique(array_map('trim', $data['accepted_answers'] ?? [])))
            : [];
        $data['accepted_answers'] = array_values(array_filter($data['accepted_answers'], fn (string $answer) => $answer !== ''));

        return $data;
    }

    /**
     * The options a question ends up with. True/false gets its two fixed options from
     * correct_answer; choice questions need enough options with the right number correct;
     * short answers and essays have none.
     *
     * @return list<array{label: string, is_correct: bool}>
     */
    private function choices(string $type, array $data): array
    {
        if ($type === QuizQuestion::TYPE_TRUE_FALSE) {
            if (! array_key_exists('correct_answer', $data)) {
                throw ValidationException::withMessages(['correct_answer' => ['Say whether the correct answer is true or false.']]);
            }

            return [
                ['label' => 'True', 'is_correct' => (bool) $data['correct_answer']],
                ['label' => 'False', 'is_correct' => ! $data['correct_answer']],
            ];
        }

        if (! in_array($type, [QuizQuestion::TYPE_MULTIPLE_CHOICE, QuizQuestion::TYPE_MULTIPLE_RESPONSE], true)) {
            return [];
        }

        $options = array_map(
            fn (array $option) => ['label' => trim($option['label']), 'is_correct' => (bool) ($option['is_correct'] ?? false)],
            $data['options'] ?? [],
        );
        $labels = array_map(fn (array $option) => mb_strtolower($option['label']), $options);
        $correct = count(array_filter($options, fn (array $option) => $option['is_correct']));

        if (count($options) < 2) {
            throw ValidationException::withMessages(['options' => ['Give at least two options.']]);
        }
        if (in_array('', $labels, true) || count(array_unique($labels)) !== count($labels)) {
            throw ValidationException::withMessages(['options' => ['Every option needs its own, different text.']]);
        }
        if ($type === QuizQuestion::TYPE_MULTIPLE_CHOICE && $correct !== 1) {
            throw ValidationException::withMessages(['options' => ['Mark exactly one option as correct.']]);
        }
        if ($type === QuizQuestion::TYPE_MULTIPLE_RESPONSE && $correct < 1) {
            throw ValidationException::withMessages(['options' => ['Mark at least one option as correct.']]);
        }

        return $options;
    }

    private function fillQuestion(QuizQuestion $question, array $data): void
    {
        $settings = [];
        if ($data['type'] === QuizQuestion::TYPE_SHORT_ANSWER && $data['accepted_answers'] !== []) {
            $settings = ['accepted_answers' => $data['accepted_answers'], 'case_sensitive' => (bool) ($data['case_sensitive'] ?? false)];
        }

        $question->type = $data['type'];
        // Short answers are marked by the system only when the instructor lists accepted answers.
        $question->marking = $data['type'] === QuizQuestion::TYPE_SHORT_ANSWER && $settings !== []
            ? QuizQuestion::MARKING_AUTO
            : QuizQuestion::DEFAULT_MARKING[$data['type']];
        $question->prompt = $data['prompt'];
        $question->marks = $data['marks'];
        $question->model_answer = $data['model_answer'] ?? null;
        $question->settings = $settings ?: null;
    }

    /** @param list<array{label: string, is_correct: bool}> $options */
    private function replaceOptions(QuizQuestion $question, array $options): void
    {
        QuizQuestionOption::query()->where('question_id', $question->id)->delete();

        foreach (array_values($options) as $index => $option) {
            $row = new QuizQuestionOption($option + ['order_index' => $index + 1]);
            $row->question_id = (string) $question->id;
            $row->save();
        }
    }

    // ----------------------------------------------------------- presentation

    /** @return array<string, mixed> */
    private function present(Quiz $quiz): array
    {
        $attempts = $quiz->attempts_count ?? $quiz->attempts()->count();

        return [
            'id' => (string) $quiz->id,
            'course_id' => (string) $quiz->course_id,
            'module_id' => $quiz->module_id ? (string) $quiz->module_id : null,
            'title' => $quiz->title,
            'instructions' => $quiz->instructions,
            'status' => $quiz->status,
            'opens_at' => $quiz->opens_at?->toIso8601String(),
            'closes_at' => $quiz->closes_at?->toIso8601String(),
            'duration_minutes' => $quiz->duration_minutes,
            'max_attempts' => (int) $quiz->max_attempts,
            'attempt_scoring' => $quiz->attempt_scoring,
            'total_marks' => (float) $quiz->total_marks,
            'pass_marks' => $quiz->pass_marks !== null ? (float) $quiz->pass_marks : null,
            'shuffle_questions' => (bool) $quiz->shuffle_questions,
            'results_release' => $quiz->results_release,
            'published_at' => $quiz->published_at?->toIso8601String(),
            'questions_count' => $quiz->questions_count ?? $quiz->questions()->count(),
            'attempts_count' => (int) $attempts,
            // True once attempts exist: scoring fields are frozen (see the edit rule).
            'locked' => $attempts > 0,
            'updated_at' => $quiz->updated_at?->toIso8601String(),
        ];
    }

    /** The quiz with its questions, answer options, correct answers and model answers: for instructors only. */
    private function detail(Quiz $quiz): array
    {
        $quiz->load('questions.options');

        return $this->present($quiz->loadCount(['questions', 'attempts'])) + [
            'questions' => $quiz->questions->map(fn (QuizQuestion $question) => [
                'id' => (string) $question->id,
                'type' => $question->type,
                'marking' => $question->marking,
                'needs_human_marking' => $question->needsHumanMarking(),
                'prompt' => $question->prompt,
                'marks' => (float) $question->marks,
                'order_index' => (int) $question->order_index,
                'model_answer' => $question->model_answer,
                'correct_answer' => $question->type === QuizQuestion::TYPE_TRUE_FALSE
                    ? (bool) $question->options->firstWhere('label', 'True')?->is_correct
                    : null,
                'accepted_answers' => $question->settings['accepted_answers'] ?? [],
                'case_sensitive' => (bool) ($question->settings['case_sensitive'] ?? false),
                'options' => $question->options->map(fn (QuizQuestionOption $option) => [
                    'id' => (string) $option->id,
                    'label' => $option->label,
                    'is_correct' => (bool) $option->is_correct,
                    'order_index' => (int) $option->order_index,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function snapshot(Quiz $quiz): array
    {
        return [
            'id' => (string) $quiz->id,
            'course_id' => (string) $quiz->course_id,
            'title' => $quiz->title,
            'status' => $quiz->status,
            'opens_at' => $quiz->opens_at?->toIso8601String(),
            'closes_at' => $quiz->closes_at?->toIso8601String(),
            'duration_minutes' => $quiz->duration_minutes,
            'max_attempts' => (int) $quiz->max_attempts,
            'total_marks' => (float) $quiz->total_marks,
            'pass_marks' => $quiz->pass_marks !== null ? (float) $quiz->pass_marks : null,
            'questions' => $quiz->questions()->count(),
        ];
    }
}
