<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseInstructor;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use App\Models\SecurityAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Instructors author quizzes for the courses they teach (#72): question types, the availability
 * window, duration, marks and attempt limit, publication, and the rule for editing a quiz that
 * students have already attempted.
 */
class QuizAuthoringTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $instructor;

    private User $student;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->instructor = $this->makeUser('instructor');
        $this->student = $this->makeUser();
        $this->course = $this->makeCourse($this->instructor);
    }

    private function as(User $user): static
    {
        return $this->withBearer($user);
    }

    private function createQuiz(array $extra = [], ?Course $course = null, ?User $as = null): string
    {
        return $this->as($as ?? $this->instructor)
            ->postJson('/api/courses/' . ($course ?? $this->course)->id . '/quizzes', ['title' => 'Week one quiz'] + $extra)
            ->assertCreated()
            ->json('data.id');
    }

    private function addQuestion(string $quiz, array $question): array
    {
        return $this->as($this->instructor)->postJson("/api/quizzes/{$quiz}/questions", $question)->assertCreated()->json('data');
    }

    private function choice(float $marks = 2): array
    {
        return [
            'type' => 'multiple_choice', 'prompt' => 'Which tag makes a link?', 'marks' => $marks,
            'options' => [['label' => '<a>', 'is_correct' => true], ['label' => '<p>'], ['label' => '<div>']],
        ];
    }

    private function essay(float $marks = 5): array
    {
        return ['type' => 'essay', 'prompt' => 'Explain the box model.', 'marks' => $marks, 'model_answer' => 'Content, padding, border, margin.'];
    }

    /** A quiz with one auto-marked and one human-assessed question. */
    private function completeQuiz(array $extra = []): string
    {
        $quiz = $this->createQuiz($extra);
        $this->addQuestion($quiz, $this->choice());
        $this->addQuestion($quiz, $this->essay());

        return $quiz;
    }

    private function attempt(string $quizId, ?User $student = null): QuizAttempt
    {
        return QuizAttempt::query()->create([
            'quiz_id' => $quizId,
            'student_id' => ($student ?? $this->student)->id,
            'attempt_no' => 1,
            'started_at' => now(),
            'status' => QuizAttempt::STATUS_SUBMITTED,
        ]);
    }

    public function test_an_instructor_creates_a_quiz_with_an_auto_marked_and_a_human_assessed_question(): void
    {
        $quiz = $this->createQuiz();
        $auto = $this->addQuestion($quiz, $this->choice(2));
        $manual = $this->addQuestion($quiz, $this->essay(5));

        $this->assertSame('auto', collect($manual['questions'])->firstWhere('type', 'multiple_choice')['marking']);

        $detail = $this->as($this->instructor)->getJson("/api/quizzes/{$quiz}")->assertOk()->json('data');
        $this->assertSame('draft', $detail['status']);
        $this->assertEquals(7, $detail['total_marks']);

        $byType = collect($detail['questions'])->keyBy('type');
        $this->assertSame(['auto', false], [$byType['multiple_choice']['marking'], $byType['multiple_choice']['needs_human_marking']]);
        $this->assertSame(['manual', true], [$byType['essay']['marking'], $byType['essay']['needs_human_marking']]);
        $this->assertSame([true, false, false], array_column($byType['multiple_choice']['options'], 'is_correct'));
        $this->assertSame('Content, padding, border, margin.', $byType['essay']['model_answer']);
        $this->assertNotEmpty($auto['questions']);
    }

    public function test_availability_duration_marks_and_attempt_limit_are_saved(): void
    {
        $opens = now()->addDay()->startOfMinute();
        $closes = now()->addDays(3)->startOfMinute();
        $quiz = $this->createQuiz([
            'opens_at' => $opens->toIso8601String(), 'closes_at' => $closes->toIso8601String(),
            'duration_minutes' => 45, 'max_attempts' => 3, 'attempt_scoring' => 'latest',
            'pass_marks' => 4, 'shuffle_questions' => true, 'results_release' => 'after_close',
        ]);
        $this->addQuestion($quiz, $this->choice(3));
        $this->addQuestion($quiz, $this->essay(5));

        $stored = Quiz::query()->findOrFail($quiz);
        $this->assertTrue($stored->opens_at->equalTo($opens));
        $this->assertTrue($stored->closes_at->equalTo($closes));
        $this->assertSame(45, $stored->duration_minutes);
        $this->assertSame(3, $stored->max_attempts);
        $this->assertSame('latest', $stored->attempt_scoring);
        $this->assertSame('8.00', $stored->total_marks);
        $this->assertSame('4.00', $stored->pass_marks);
        $this->assertTrue($stored->shuffle_questions);
        $this->assertSame('after_close', $stored->results_release);

        // The stored limits are what the model enforces for students.
        $this->assertFalse($stored->canStartAttempt($this->student), 'Not open before opens_at.');
        $started = $opens->copy()->addMinute();
        $this->assertTrue($stored->attemptExpiry($started)->equalTo($started->copy()->addMinutes(45)), 'The time limit sets the expiry.');
        $this->assertTrue($stored->attemptExpiry($closes->copy()->subMinutes(10))->equalTo($closes), 'The closing time cuts an attempt short.');
    }

    public function test_closing_before_opening_and_out_of_range_settings_are_refused(): void
    {
        $url = "/api/courses/{$this->course->id}/quizzes";
        $this->as($this->instructor)->postJson($url, ['title' => 'x', 'opens_at' => '2027-01-10 10:00', 'closes_at' => '2027-01-10 09:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('closes_at');
        $this->as($this->instructor)->postJson($url, ['title' => 'x', 'duration_minutes' => 0])->assertUnprocessable()->assertJsonValidationErrors('duration_minutes');
        $this->as($this->instructor)->postJson($url, ['title' => 'x', 'max_attempts' => 0])->assertUnprocessable()->assertJsonValidationErrors('max_attempts');
        $this->as($this->instructor)->postJson($url, ['title' => 'x', 'attempt_scoring' => 'average'])->assertUnprocessable()->assertJsonValidationErrors('attempt_scoring');
        $this->as($this->instructor)->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('title');

        $this->assertSame(0, Quiz::query()->count());

        $quiz = $this->createQuiz(['opens_at' => '2027-01-10 10:00']);
        $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}", ['closes_at' => '2027-01-09 10:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('closes_at');
    }

    public function test_an_instructor_cannot_create_a_quiz_on_a_course_they_are_not_assigned_to(): void
    {
        $other = $this->makeCourse($this->makeUser('instructor'));

        $this->as($this->instructor)->postJson("/api/courses/{$other->id}/quizzes", ['title' => 'Sneaky'])->assertForbidden();
        $this->assertSame(0, Quiz::query()->count());

        // An assignment that has ended, or has not started, gives no access either.
        foreach ([[-30, -1], [1, null]] as [$starts, $ends]) {
            CourseInstructor::query()->create([
                'course_id' => $other->id, 'instructor_id' => $this->instructor->id,
                'starts_on' => now()->addDays($starts)->toDateString(),
                'ends_on' => $ends === null ? null : now()->addDays($ends)->toDateString(),
            ]);
            $this->as($this->instructor)->postJson("/api/courses/{$other->id}/quizzes", ['title' => 'Sneaky'])->assertForbidden();
            CourseInstructor::query()->where('course_id', $other->id)->delete();
        }

        $this->assertSame(0, Quiz::query()->count());
    }

    public function test_another_instructors_quiz_cannot_be_read_or_changed(): void
    {
        $quiz = $this->completeQuiz();
        $outsider = $this->makeUser('instructor');
        $questionId = Quiz::query()->findOrFail($quiz)->questions()->value('id');
        $before = json_encode(Quiz::query()->with('questions.options')->get());

        $calls = [
            ['GET', "/api/quizzes/{$quiz}"],
            ['PUT', "/api/quizzes/{$quiz}", ['title' => 'Taken']],
            ['DELETE', "/api/quizzes/{$quiz}"],
            ['POST', "/api/quizzes/{$quiz}/publish"],
            ['POST', "/api/quizzes/{$quiz}/unpublish"],
            ['POST', "/api/quizzes/{$quiz}/questions", $this->essay()],
            ['PUT', "/api/quizzes/{$quiz}/questions/{$questionId}", ['prompt' => 'Taken', 'marks' => 1]],
            ['DELETE', "/api/quizzes/{$quiz}/questions/{$questionId}"],
            ['PUT', "/api/quizzes/{$quiz}/questions/order", ['ids' => [$questionId]]],
            ['GET', "/api/courses/{$this->course->id}/quizzes"],
        ];

        foreach ($calls as $call) {
            $this->as($outsider)->json($call[0], $call[1], $call[2] ?? [])->assertForbidden();
        }

        $this->assertSame($before, json_encode(Quiz::query()->with('questions.options')->get()));
    }

    #[DataProvider('studentCalls')]
    public function test_a_student_cannot_reach_a_draft_or_a_published_quiz_by_any_route(string $method, string $path): void
    {
        $draft = $this->completeQuiz();
        $published = $this->completeQuiz(['title' => 'Published']);
        $this->as($this->instructor)->postJson("/api/quizzes/{$published}/publish")->assertOk();
        $question = Quiz::query()->findOrFail($draft)->questions()->value('id');

        foreach ([$draft, $published] as $quiz) {
            $url = str_replace(['{quiz}', '{question}', '{course}'], [$quiz, $question, $this->course->id], $path);
            $this->as($this->student)->json($method, $url, ['title' => 'x'])->assertForbidden();
        }

        $this->assertSame('draft', Quiz::query()->findOrFail($draft)->status);
        $this->assertSame(2, Quiz::query()->count());
    }

    public static function studentCalls(): array
    {
        return [
            'list' => ['GET', '/api/courses/{course}/quizzes'],
            'create' => ['POST', '/api/courses/{course}/quizzes'],
            'read' => ['GET', '/api/quizzes/{quiz}'],
            'update' => ['PUT', '/api/quizzes/{quiz}'],
            'delete' => ['DELETE', '/api/quizzes/{quiz}'],
            'publish' => ['POST', '/api/quizzes/{quiz}/publish'],
            'add question' => ['POST', '/api/quizzes/{quiz}/questions'],
            'edit question' => ['PUT', '/api/quizzes/{quiz}/questions/{question}'],
        ];
    }

    public function test_only_published_quizzes_are_visible_to_the_student_side(): void
    {
        $draft = $this->completeQuiz(['title' => 'Draft']);
        $live = $this->completeQuiz(['title' => 'Live']);
        $this->as($this->instructor)->postJson("/api/quizzes/{$live}/publish")->assertOk();

        $this->assertSame([$live], Quiz::query()->published()->pluck('id')->all());
        $this->assertFalse(Quiz::query()->findOrFail($draft)->isOpen());
        $this->assertTrue(Quiz::query()->findOrFail($live)->isOpen());
        $this->assertTrue(Quiz::query()->findOrFail($live)->canStartAttempt($this->student));
        $this->assertFalse(Quiz::query()->findOrFail($draft)->canStartAttempt($this->student));

        $this->as($this->instructor)->postJson("/api/quizzes/{$live}/unpublish")->assertOk()->assertJsonPath('data.status', 'draft');
        $this->assertSame([], Quiz::query()->published()->pluck('id')->all());
    }

    public function test_publishing_needs_a_complete_quiz(): void
    {
        $quiz = $this->createQuiz();
        $this->as($this->instructor)->postJson("/api/quizzes/{$quiz}/publish")->assertUnprocessable()->assertJsonValidationErrors('quiz');

        $this->addQuestion($quiz, $this->choice(2));
        $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}", ['pass_marks' => 50])->assertOk();
        $this->as($this->instructor)->postJson("/api/quizzes/{$quiz}/publish")->assertUnprocessable()->assertJsonValidationErrors('quiz');

        $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}", ['pass_marks' => 1, 'closes_at' => now()->subHour()->toIso8601String()])->assertOk();
        $this->as($this->instructor)->postJson("/api/quizzes/{$quiz}/publish")->assertUnprocessable()->assertJsonValidationErrors('quiz');

        $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}", ['closes_at' => null])->assertOk();
        $this->as($this->instructor)->postJson("/api/quizzes/{$quiz}/publish")->assertOk()
            ->assertJsonPath('data.status', 'published')->assertJsonPath('data.total_marks', 2);
        $this->assertNotNull(Quiz::query()->findOrFail($quiz)->published_at);
    }

    public function test_a_published_quiz_cannot_be_left_without_questions_or_with_an_impossible_pass_mark(): void
    {
        $quiz = $this->createQuiz();
        $only = $this->addQuestion($quiz, $this->choice(4))['questions'][0]['id'];
        $this->as($this->instructor)->postJson("/api/quizzes/{$quiz}/publish")->assertOk();

        $this->as($this->instructor)->deleteJson("/api/quizzes/{$quiz}/questions/{$only}")->assertUnprocessable();
        $this->assertSame(1, Quiz::query()->findOrFail($quiz)->questions()->count());

        $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}", ['pass_marks' => 9])->assertUnprocessable();
        $this->assertNull(Quiz::query()->findOrFail($quiz)->pass_marks);

        // Closing a published quiz in the past is how an instructor stops it; that stays allowed.
        $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}", ['closes_at' => now()->subMinute()->toIso8601String()])->assertOk();
        $this->assertFalse(Quiz::query()->findOrFail($quiz)->isOpen());
    }

    public function test_question_rules_by_type(): void
    {
        $quiz = $this->createQuiz();
        $url = "/api/quizzes/{$quiz}/questions";
        $post = fn (array $question) => $this->as($this->instructor)->postJson($url, $question + ['prompt' => 'Q?', 'marks' => 1]);

        $post(['type' => 'multiple_choice', 'options' => [['label' => 'a', 'is_correct' => true], ['label' => 'b', 'is_correct' => true]]])
            ->assertUnprocessable()->assertJsonValidationErrors('options');
        $post(['type' => 'multiple_choice', 'options' => [['label' => 'a', 'is_correct' => true]]])->assertUnprocessable()->assertJsonValidationErrors('options');
        $post(['type' => 'multiple_choice', 'options' => [['label' => 'a', 'is_correct' => true], ['label' => 'A']]])->assertUnprocessable()->assertJsonValidationErrors('options');
        $post(['type' => 'multiple_response', 'options' => [['label' => 'a'], ['label' => 'b']]])->assertUnprocessable()->assertJsonValidationErrors('options');
        $post(['type' => 'true_false'])->assertUnprocessable()->assertJsonValidationErrors('correct_answer');
        $post(['type' => 'poem'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $post(['type' => 'essay', 'marks' => 0])->assertUnprocessable()->assertJsonValidationErrors('marks');
        $this->assertSame(0, QuizQuestion::query()->count());

        $response = $post(['type' => 'multiple_response', 'options' => [['label' => 'a', 'is_correct' => true], ['label' => 'b', 'is_correct' => true], ['label' => 'c']]])->assertCreated();
        $this->assertSame('auto', $response->json('data.questions.0.marking'));

        $tf = collect($post(['type' => 'true_false', 'correct_answer' => false])->assertCreated()->json('data.questions'))->firstWhere('type', 'true_false');
        $this->assertSame([['True', false], ['False', true]], array_map(fn ($o) => [$o['label'], $o['is_correct']], $tf['options']));
        $this->assertFalse($tf['correct_answer']);
    }

    public function test_short_answers_are_human_assessed_unless_accepted_answers_are_listed(): void
    {
        $quiz = $this->createQuiz();
        $plain = collect($this->addQuestion($quiz, ['type' => 'short_answer', 'prompt' => 'Define CSS', 'marks' => 2])['questions'])->last();
        $this->assertSame(['manual', true, []], [$plain['marking'], $plain['needs_human_marking'], $plain['accepted_answers']]);

        $listed = collect($this->addQuestion($quiz, [
            'type' => 'short_answer', 'prompt' => 'Capital of Ghana?', 'marks' => 1, 'accepted_answers' => ['Accra', ' accra ', 'ACCRA'],
        ])['questions'])->last();
        $this->assertSame(['auto', false, ['Accra', 'accra', 'ACCRA'], false], [$listed['marking'], $listed['needs_human_marking'], $listed['accepted_answers'], $listed['case_sensitive']]);
    }

    public function test_a_question_can_be_edited_reordered_and_removed_while_there_are_no_attempts(): void
    {
        $quiz = $this->createQuiz();
        $first = $this->addQuestion($quiz, $this->choice(2))['questions'][0]['id'];
        $second = collect($this->addQuestion($quiz, $this->essay(5))['questions'])->last()['id'];

        $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}/questions/{$first}", [
            'prompt' => 'Reworded', 'marks' => 4,
            'options' => [['label' => 'x'], ['label' => 'y', 'is_correct' => true]],
        ])->assertOk()->assertJsonPath('data.total_marks', 9);

        $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}/questions/{$first}", ['type' => 'essay', 'prompt' => 'Q', 'marks' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('type');

        $order = $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}/questions/order", ['ids' => [$second, $first]])->assertOk()->json('data.questions');
        $this->assertSame([$second, $first], array_column($order, 'id'));
        $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}/questions/order", ['ids' => [$second]])->assertUnprocessable()->assertJsonValidationErrors('ids');

        $this->as($this->instructor)->deleteJson("/api/quizzes/{$quiz}/questions/{$second}")->assertOk()->assertJsonPath('data.total_marks', 4);
        $this->assertSame(0, \App\Models\QuizQuestionOption::query()->where('question_id', $second)->count());
        $this->as($this->instructor)->deleteJson("/api/quizzes/{$quiz}/questions/" . \Illuminate\Support\Str::uuid())->assertNotFound();
    }

    public function test_a_module_must_belong_to_the_quizs_course(): void
    {
        $own = (string) $this->course->modules()->create(['title' => 'Week one', 'order_index' => 1])->id;
        $foreign = (string) $this->makeCourse($this->makeUser('instructor'))->modules()->create(['title' => 'Elsewhere', 'order_index' => 1])->id;

        $this->as($this->instructor)->postJson("/api/courses/{$this->course->id}/quizzes", ['title' => 'x', 'module_id' => $foreign])
            ->assertUnprocessable()->assertJsonValidationErrors('module_id');
        $this->assertSame($own, $this->as($this->instructor)->postJson("/api/courses/{$this->course->id}/quizzes", ['title' => 'x', 'module_id' => $own])->assertCreated()->json('data.module_id'));
    }

    // ------------------------------------------------------------- the edit rule

    public function test_a_quiz_with_attempts_refuses_every_change_that_could_alter_a_mark(): void
    {
        $quiz = $this->completeQuiz(['max_attempts' => 2, 'pass_marks' => 3]);
        $this->as($this->instructor)->postJson("/api/quizzes/{$quiz}/publish")->assertOk();
        $this->attempt($quiz);
        $stored = Quiz::query()->with('questions.options')->findOrFail($quiz);
        $choice = $stored->questions->firstWhere('type', 'multiple_choice');
        $before = json_encode(Quiz::query()->with('questions.options')->findOrFail($quiz));

        $detail = $this->as($this->instructor)->getJson("/api/quizzes/{$quiz}")->assertOk();
        $detail->assertJsonPath('data.locked', true)->assertJsonPath('data.attempts_count', 1);

        $refused = [
            ['PUT', "/api/quizzes/{$quiz}", ['pass_marks' => 1]],
            ['PUT', "/api/quizzes/{$quiz}", ['attempt_scoring' => 'latest']],
            ['PUT', "/api/quizzes/{$quiz}", ['max_attempts' => 1]],
            ['POST', "/api/quizzes/{$quiz}/unpublish"],
            ['POST', "/api/quizzes/{$quiz}/questions", $this->essay()],
            ['DELETE', "/api/quizzes/{$quiz}/questions/{$choice->id}"],
            ['PUT', "/api/quizzes/{$quiz}/questions/{$choice->id}", ['marks' => 10]],
            ['PUT', "/api/quizzes/{$quiz}/questions/{$choice->id}", ['options' => [['label' => 'z', 'is_correct' => true], ['label' => 'q']]]],
            ['PUT', "/api/quizzes/{$quiz}/questions/{$choice->id}", ['type' => 'essay']],
        ];

        foreach ($refused as $call) {
            $this->as($this->instructor)->json($call[0], $call[1], $call[2] ?? [])->assertUnprocessable();
        }

        $this->assertSame($before, json_encode(Quiz::query()->with('questions.options')->findOrFail($quiz)), 'A refused change altered the quiz.');
        $this->assertSame(1, QuizAttempt::query()->where('quiz_id', $quiz)->count());
    }

    public function test_a_quiz_with_attempts_still_allows_non_scoring_edits(): void
    {
        $quiz = $this->completeQuiz(['max_attempts' => 2]);
        $this->as($this->instructor)->postJson("/api/quizzes/{$quiz}/publish")->assertOk();
        $this->attempt($quiz);
        $questions = Quiz::query()->findOrFail($quiz)->questions()->get();
        $choice = $questions->firstWhere('type', 'multiple_choice');
        $essay = $questions->firstWhere('type', 'essay');
        $closes = now()->addWeek()->startOfMinute();

        $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}", [
            'title' => 'Renamed', 'instructions' => 'Read carefully', 'closes_at' => $closes->toIso8601String(),
            'duration_minutes' => 90, 'max_attempts' => 3, 'results_release' => 'immediate', 'shuffle_questions' => true,
        ])->assertOk()->assertJsonPath('data.title', 'Renamed')->assertJsonPath('data.max_attempts', 3)->assertJsonPath('data.locked', true);

        $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}/questions/{$choice->id}", ['prompt' => 'Which tag creates a hyperlink?'])->assertOk();
        $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}/questions/{$essay->id}", ['model_answer' => 'Updated model answer'])->assertOk();
        $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}/questions/order", ['ids' => [$essay->id, $choice->id]])->assertOk();

        $choice->refresh();
        $this->assertSame('Which tag creates a hyperlink?', $choice->prompt);
        $this->assertSame('2.00', $choice->marks);
        $this->assertSame(1, $choice->options()->where('is_correct', true)->count());
        $this->assertSame('7.00', Quiz::query()->findOrFail($quiz)->total_marks);
    }

    public function test_deleting_deletes_an_unattempted_quiz_and_archives_an_attempted_one(): void
    {
        $unused = $this->completeQuiz();
        $this->as($this->instructor)->deleteJson("/api/quizzes/{$unused}")->assertOk()->assertJsonPath('data.outcome', 'deleted');
        $this->assertNull(Quiz::query()->find($unused));
        $this->assertSame(0, QuizQuestion::query()->count());

        $used = $this->completeQuiz();
        $this->as($this->instructor)->postJson("/api/quizzes/{$used}/publish")->assertOk();
        $this->attempt($used);

        $this->as($this->instructor)->deleteJson("/api/quizzes/{$used}")->assertOk()->assertJsonPath('data.outcome', 'archived');
        $this->assertSame('archived', Quiz::query()->findOrFail($used)->status);
        $this->assertSame(1, QuizAttempt::query()->count());
        $this->assertSame(2, QuizQuestion::query()->where('quiz_id', $used)->count());

        $this->as($this->instructor)->getJson("/api/courses/{$this->course->id}/quizzes")->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->instructor)->putJson("/api/quizzes/{$used}", ['title' => 'Revived'])->assertUnprocessable();
        $this->as($this->instructor)->postJson("/api/quizzes/{$used}/publish")->assertUnprocessable();
        $this->assertFalse(Quiz::query()->findOrFail($used)->isOpen());
    }

    public function test_the_listing_shows_drafts_and_counts_and_leaves_other_courses_out(): void
    {
        $draft = $this->completeQuiz(['title' => 'Draft one']);
        $other = $this->makeCourse($this->instructor);
        $this->createQuiz(['title' => 'Elsewhere'], $other);

        $list = $this->as($this->instructor)->getJson("/api/courses/{$this->course->id}/quizzes")->assertOk()->json('data');

        $this->assertCount(1, $list);
        $this->assertSame([$draft, 'draft', 2, 0, false], [$list[0]['id'], $list[0]['status'], $list[0]['questions_count'], $list[0]['attempts_count'], $list[0]['locked']]);
        $this->assertArrayNotHasKey('questions', $list[0]);
    }

    public function test_an_administrator_can_author_a_quiz_on_any_course(): void
    {
        $admin = $this->makeUser('admin');
        $quiz = $this->createQuiz([], null, $admin);

        $this->as($admin)->postJson("/api/quizzes/{$quiz}/questions", $this->essay())->assertCreated();
        $this->assertSame($admin->id, Quiz::query()->findOrFail($quiz)->created_by);
    }

    public function test_every_change_is_audited(): void
    {
        $quiz = $this->completeQuiz();
        $this->as($this->instructor)->putJson("/api/quizzes/{$quiz}", ['title' => 'Renamed'])->assertOk();
        $this->as($this->instructor)->postJson("/api/quizzes/{$quiz}/publish")->assertOk();

        $events = SecurityAuditLog::query()->pluck('event')->all();
        foreach (['quiz.created', 'quiz.question.added', 'quiz.updated', 'quiz.published'] as $event) {
            $this->assertContains($event, $events);
        }
    }
}
