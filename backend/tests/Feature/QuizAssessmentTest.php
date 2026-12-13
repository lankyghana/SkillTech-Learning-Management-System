<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseInstructor;
use App\Models\Grade;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use App\Models\SecurityAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Instructors review quiz attempts, mark what the system cannot, and release results (#73).
 */
class QuizAssessmentTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $instructor;

    private User $student;

    private Course $course;

    private Quiz $quiz;

    /** @var array<string, QuizQuestion> */
    private array $q = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->instructor = $this->makeUser('instructor');
        $this->course = $this->makeCourse($this->instructor, ['start_date' => now()->subMonth()]);
        $this->student = $this->makeUser();
        $this->makeEnrollment($this->student, $this->course, ['status' => 'active']);
        $this->quiz = $this->makeQuiz();
    }

    private function makeQuiz(string $release = Quiz::RELEASE_MANUAL): Quiz
    {
        $quiz = Quiz::query()->create([
            'course_id' => $this->course->id, 'created_by' => $this->instructor->id, 'title' => 'Mixed quiz',
            'status' => Quiz::STATUS_PUBLISHED, 'max_attempts' => 3, 'results_release' => $release,
        ]);

        $choice = QuizQuestion::query()->create(['quiz_id' => $quiz->id, 'type' => 'multiple_choice', 'prompt' => 'Pick the right one', 'marks' => 2, 'order_index' => 1]);
        foreach ([['Right', true], ['Wrong', false]] as $i => [$label, $correct]) {
            $choice->options()->create(['label' => $label, 'is_correct' => $correct, 'order_index' => $i + 1]);
        }
        $essay = QuizQuestion::query()->create(['quiz_id' => $quiz->id, 'type' => 'essay', 'prompt' => 'Explain at length', 'marks' => 5, 'order_index' => 2]);
        $second = QuizQuestion::query()->create(['quiz_id' => $quiz->id, 'type' => 'essay', 'prompt' => 'Give an example', 'marks' => 3, 'order_index' => 3]);
        $quiz->recalculateTotalMarks();

        $this->q = ['choice' => $choice, 'essay' => $essay, 'second' => $second];

        return $quiz->refresh();
    }

    /** A student takes the quiz through the real endpoints; $right is whether they pick the correct option. */
    private function take(?User $student = null, bool $right = true, ?Quiz $quiz = null, bool $essays = true): string
    {
        $student ??= $this->student;
        $quiz ??= $this->quiz;
        $id = $this->withBearer($student)->postJson("/api/student/quizzes/{$quiz->id}/attempts")->assertSuccessful()->json('data.id');
        $questions = $quiz->questions()->with('options')->get()->keyBy('type');
        $choice = $questions['multiple_choice'];
        $picked = $choice->options->firstWhere('is_correct', $right)->id;

        $answers = [['question_id' => (string) $choice->id, 'selected_option_ids' => [(string) $picked]]];
        if ($essays) {
            foreach ($quiz->questions()->where('type', 'essay')->get() as $essay) {
                $answers[] = ['question_id' => (string) $essay->id, 'answer_text' => 'My thoughts on ' . $essay->prompt];
            }
        }
        $this->withBearer($student)->postJson("/api/student/quiz-attempts/{$id}/submit", ['answers' => $answers])->assertOk();

        return $id;
    }

    private function mark(string $attempt, array $marks, ?User $by = null)
    {
        return $this->withBearer($by ?? $this->instructor)->postJson("/api/quiz-attempts/{$attempt}/marks", ['marks' => $marks]);
    }

    private function line(string $question, float $marks, ?string $feedback = null): array
    {
        return ['question_id' => (string) $this->q[$question]->id, 'marks_awarded' => $marks, 'feedback' => $feedback];
    }

    private function studentResult(string $attempt): mixed
    {
        return $this->withBearer($this->student)->getJson("/api/student/quiz-attempts/{$attempt}")->assertOk()->json('data.result');
    }

    // Listing

    public function test_attempts_are_listed_with_their_auto_scores_and_outstanding_marking_flagged(): void
    {
        $other = $this->makeUser();
        $this->makeEnrollment($other, $this->course, ['status' => 'active']);
        $waiting = $this->take();
        $alsoWaiting = $this->take($other, right: false);

        $response = $this->withBearer($this->instructor)->getJson("/api/quizzes/{$this->quiz->id}/attempts")->assertOk();

        $rows = collect($response->json('data'))->keyBy('id');
        $this->assertEquals(10, $response->json('quiz.total_marks'));
        $this->assertSame(2, $response->json('awaiting_review'));
        $this->assertSame('awaiting_review', $rows[$waiting]['status']);
        $this->assertEquals(2, $rows[$waiting]['auto_score']);
        $this->assertEquals(0, $rows[$alsoWaiting]['auto_score']);
        $this->assertSame(2, $rows[$waiting]['needs_marking']);
        $this->assertNull($rows[$waiting]['score'], 'no final score while marking is outstanding');
        $this->assertSame(['id', 'name', 'email'], array_keys($rows[$waiting]['student']));

        $this->withBearer($this->instructor)->getJson("/api/quizzes/{$this->quiz->id}/attempts?status=graded")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_an_attempt_can_be_opened_with_every_answer_and_the_key(): void
    {
        $attempt = $this->take();

        $detail = $this->withBearer($this->instructor)->getJson("/api/quiz-attempts/{$attempt}")->assertOk()->json('data');

        $this->assertCount(3, $detail['questions']);
        $essay = collect($detail['questions'])->firstWhere('prompt', 'Explain at length');
        $this->assertSame('My thoughts on Explain at length', $essay['answer_text']);
        $this->assertTrue($essay['needs_marking']);
        $choice = collect($detail['questions'])->firstWhere('type', 'multiple_choice');
        $this->assertTrue($choice['is_correct']);
        $this->assertTrue(collect($choice['options'])->firstWhere('label', 'Right')['is_correct'], 'the instructor sees the key');
    }

    // Marking

    public function test_marking_the_last_question_totals_auto_and_human_marks_and_writes_the_grade(): void
    {
        $attempt = $this->take();

        $this->mark($attempt, [$this->line('essay', 4, 'Clear and complete')])->assertOk()->assertJsonPath('data.status', 'awaiting_review')->assertJsonPath('data.score', null);
        $this->assertDatabaseCount('grades', 0);

        $response = $this->mark($attempt, [$this->line('second', 2.5, 'Fine example')])->assertOk();

        $response->assertJsonPath('data.status', 'graded')->assertJsonPath('data.score', 8.5);
        $this->assertEquals(2, $response->json('data.auto_score'));
        $stored = QuizAttempt::query()->findOrFail($attempt);
        $this->assertSame('graded', $stored->status);
        $this->assertEquals(8.5, $stored->score);

        $grade = Grade::query()->where('quiz_attempt_id', $attempt)->firstOrFail();
        $this->assertEquals(8.5, $grade->score);
        $this->assertEquals(10, $grade->max_score);
        $this->assertSame($this->instructor->id, (int) $grade->graded_by);
        $this->assertNull($grade->submission_id);

        $essay = collect($response->json('data.questions'))->firstWhere('prompt', 'Explain at length');
        $this->assertEquals(4, $essay['marks_awarded']);
        $this->assertSame('Clear and complete', $essay['feedback']);
        $this->assertFalse($essay['needs_marking']);
    }

    public function test_marks_outside_a_questions_range_or_for_the_wrong_question_are_refused_and_nothing_is_saved(): void
    {
        $attempt = $this->take();
        $questions = $this->q;
        $foreign = QuizQuestion::query()->create(['quiz_id' => $this->makeQuiz()->id, 'type' => 'essay', 'prompt' => 'Elsewhere', 'marks' => 5]);
        $this->q = $questions;

        foreach ([
            [$this->line('essay', 5.01)],
            [$this->line('essay', -1)],
            [$this->line('second', 3.5)],
            [$this->line('choice', 1)],                       // the system marks this one
            [['question_id' => (string) $foreign->id, 'marks_awarded' => 1]],
            [['question_id' => (string) Str::uuid(), 'marks_awarded' => 1]],
            [$this->line('essay', 4), $this->line('second', 99)], // one good, one bad: neither is kept
            [$this->line('essay', 4), $this->line('essay', 3)],   // the same question twice
        ] as $marks) {
            $this->mark($attempt, $marks)->assertUnprocessable();
        }
        $this->mark($attempt, [])->assertUnprocessable();
        $this->mark($attempt, [['question_id' => (string) $this->q['essay']->id, 'marks_awarded' => 'lots']])->assertUnprocessable();

        $this->assertSame(0, DB::table('quiz_attempt_answers')->whereNotNull('marked_at')->where('attempt_id', $attempt)->where('question_id', $this->q['essay']->id)->count());
        $this->assertSame('awaiting_review', QuizAttempt::query()->findOrFail($attempt)->status);

        // The limits themselves are allowed.
        $this->mark($attempt, [$this->line('essay', 5), $this->line('second', 0)])->assertOk()->assertJsonPath('data.score', 7);
    }

    public function test_an_attempt_still_being_taken_cannot_be_marked(): void
    {
        $id = $this->withBearer($this->student)->postJson("/api/student/quizzes/{$this->quiz->id}/attempts")->assertCreated()->json('data.id');

        $this->mark($id, [$this->line('essay', 1)])->assertStatus(409)->assertJsonPath('code', 'ATTEMPT_IN_PROGRESS');
    }

    public function test_a_correction_after_grading_updates_the_score_and_keeps_every_version(): void
    {
        $attempt = $this->take();
        $this->mark($attempt, [$this->line('essay', 3), $this->line('second', 3)])->assertOk()->assertJsonPath('data.score', 8);
        $this->mark($attempt, [$this->line('essay', 5)])->assertOk()->assertJsonPath('data.score', 10)->assertJsonPath('data.status', 'graded');

        $grade = Grade::query()->where('quiz_attempt_id', $attempt)->firstOrFail();
        $this->assertEquals(10, $grade->score);
        $this->assertSame(['8.00', '10.00'], $grade->revisions->map(fn ($r) => (string) $r->score)->all());
        $this->assertSame(2, SecurityAuditLog::query()->where('event', 'quiz.attempt_marked')->count());
    }

    // Release

    public function test_a_result_is_invisible_to_the_student_until_the_instructor_releases_it(): void
    {
        $attempt = $this->take();
        $this->mark($attempt, [$this->line('essay', 4, 'Good'), $this->line('second', 3)])->assertOk();

        $this->assertNull($this->studentResult($attempt));
        $this->withBearer($this->student)->getJson('/api/student/results')->assertOk()->assertExactJson([]);
        $this->assertSame(0, DB::table('notifications')->where('type', 'grade.released')->count());

        $this->withBearer($this->instructor)->postJson("/api/quizzes/{$this->quiz->id}/results/release")
            ->assertOk()->assertJsonPath('data.released', true)->assertJsonPath('data.students', 1);

        $this->assertEquals(9, $this->studentResult($attempt)['score']);
        $this->withBearer($this->student)->getJson('/api/student/results')->assertOk()
            ->assertJsonPath('0.results.0.type', 'quiz')->assertJsonPath('0.results.0.score', '9.00')
            ->assertJsonPath('0.results.0.questions.1.feedback', 'Good');
        $this->assertSame(1, DB::table('notifications')->where('type', 'grade.released')->where('notifiable_id', $this->student->id)->count());
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'quiz.results_released')->count());

        // Releasing twice does nothing more.
        $this->withBearer($this->instructor)->postJson("/api/quizzes/{$this->quiz->id}/results/release")->assertOk()->assertJsonPath('data.released', false);
        $this->assertSame(1, DB::table('notifications')->where('type', 'grade.released')->count());
    }

    public function test_work_marked_after_the_release_is_visible_at_once_and_the_student_is_told(): void
    {
        $attempt = $this->take();
        $this->withBearer($this->instructor)->postJson("/api/quizzes/{$this->quiz->id}/results/release")->assertOk()->assertJsonPath('data.awaiting_review', 1);
        $this->assertNull($this->studentResult($attempt), 'not final yet');

        $this->mark($attempt, [$this->line('essay', 5), $this->line('second', 3)])->assertOk();

        $this->assertEquals(10, $this->studentResult($attempt)['score']);
        $this->assertSame(1, DB::table('notifications')->where('type', 'grade.released')->where('data->title', 'Your quiz result is ready')->count());

        $this->mark($attempt, [$this->line('second', 1)])->assertOk();
        $this->assertSame(1, DB::table('notifications')->where('data->title', 'Your quiz result was updated')->count());
    }

    public function test_a_quiz_that_releases_by_itself_has_nothing_to_release(): void
    {
        $quiz = $this->makeQuiz(Quiz::RELEASE_IMMEDIATE);

        $this->withBearer($this->instructor)->postJson("/api/quizzes/{$quiz->id}/results/release")
            ->assertStatus(409)->assertJsonPath('code', 'RESULTS_RELEASE_AUTOMATIC');

        $attempt = $this->take(quiz: $quiz);
        $this->assertNull($this->studentResult($attempt), 'marking is still outstanding');
        $this->mark($attempt, [['question_id' => (string) $quiz->questions()->where('prompt', 'Explain at length')->value('id'), 'marks_awarded' => 5],
            ['question_id' => (string) $quiz->questions()->where('prompt', 'Give an example')->value('id'), 'marks_awarded' => 3]])->assertOk();
        $this->assertEquals(10, $this->studentResult($attempt)['score']);
    }

    public function test_an_attempt_that_needs_no_marking_gets_its_final_score_and_grade_at_once(): void
    {
        $quiz = Quiz::query()->create([
            'course_id' => $this->course->id, 'created_by' => $this->instructor->id, 'title' => 'Auto only',
            'status' => 'published', 'results_release' => Quiz::RELEASE_IMMEDIATE,
        ]);
        $choice = QuizQuestion::query()->create(['quiz_id' => $quiz->id, 'type' => 'multiple_choice', 'prompt' => 'Pick', 'marks' => 4]);
        $choice->options()->create(['label' => 'Yes', 'is_correct' => true, 'order_index' => 1]);
        $choice->options()->create(['label' => 'No', 'is_correct' => false, 'order_index' => 2]);
        $quiz->recalculateTotalMarks();

        $attempt = $this->take(quiz: $quiz->refresh(), essays: false);

        $this->assertEquals(4, $this->studentResult($attempt)['score']);
        $grade = Grade::query()->where('quiz_attempt_id', $attempt)->firstOrFail();
        $this->assertEquals(4, $grade->score);
        $this->assertSame($this->instructor->id, (int) $grade->graded_by, 'credited to the quiz author');
        $this->withBearer($this->student)->getJson('/api/student/results')->assertOk()->assertJsonPath('0.results.0.score', '4.00');
        $this->assertSame(0, DB::table('notifications')->where('type', 'quiz.awaiting_review')->count());
    }

    // Who is told, and who may do any of it

    public function test_the_courses_instructors_are_told_when_an_attempt_needs_marking_and_nobody_else(): void
    {
        $assistant = $this->makeUser('instructor');
        CourseInstructor::query()->create(['course_id' => $this->course->id, 'instructor_id' => $assistant->id, 'starts_on' => now()->subDay()->toDateString()]);
        $outsider = $this->makeUser('instructor');
        $ended = $this->makeUser('instructor');
        CourseInstructor::query()->create(['course_id' => $this->course->id, 'instructor_id' => $ended->id, 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->subDay()->toDateString()]);

        $this->take();

        $told = DB::table('notifications')->where('type', 'quiz.awaiting_review')->pluck('notifiable_id')->map(fn ($v) => (int) $v)->all();
        $this->assertEqualsCanonicalizing([$this->instructor->id, $assistant->id], $told);
        $this->assertNotContains($outsider->id, $told);
        $this->assertNotContains($ended->id, $told);
    }

    public function test_only_the_courses_instructors_and_admins_may_review_mark_or_release(): void
    {
        $attempt = $this->take();
        $outsider = $this->makeUser('instructor');

        foreach ([$outsider, $this->student] as $user) {
            $this->withBearer($user)->getJson("/api/quizzes/{$this->quiz->id}/attempts")->assertForbidden();
            $this->withBearer($user)->getJson("/api/quiz-attempts/{$attempt}")->assertForbidden();
            $this->mark($attempt, [$this->line('essay', 5)], $user)->assertForbidden();
            $this->withBearer($user)->postJson("/api/quizzes/{$this->quiz->id}/results/release")->assertForbidden();
        }
        $this->asGuest()->getJson("/api/quiz-attempts/{$attempt}")->assertUnauthorized();

        $this->assertNull(QuizAttempt::query()->findOrFail($attempt)->score);
        $this->assertNull(Quiz::query()->findOrFail($this->quiz->id)->results_released_at);
        $this->assertDatabaseCount('grades', 0);

        $this->withBearer($this->makeUser('admin'))->getJson("/api/quiz-attempts/{$attempt}")->assertOk();
    }

    public function test_the_attempts_of_another_quiz_in_an_unassigned_course_are_not_reachable_through_an_assigned_one(): void
    {
        $outsider = $this->makeUser('instructor');
        $theirs = $this->makeCourse($outsider);
        $attempt = $this->take();

        // The attempt belongs to a quiz of the first course, whatever course the caller teaches.
        $this->withBearer($outsider)->getJson("/api/quiz-attempts/{$attempt}")->assertForbidden();
        $this->assertSame($outsider->id, $theirs->instructor_id);
    }
}
