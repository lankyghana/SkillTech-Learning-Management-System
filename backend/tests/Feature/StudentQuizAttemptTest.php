<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Students take quizzes under the server's clock (#58): the availability window, the time limit
 * and the attempt limit are enforced at the API, an interrupted attempt keeps its answers and its
 * clock, and one student never sees another's attempt. Time is frozen and moved by hand, so every
 * boundary is tested exactly.
 */
class StudentQuizAttemptTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const T0 = '2027-03-01 10:00:00';

    private User $student;

    private Course $course;

    private Quiz $quiz;

    /** @var array<string, QuizQuestion> */
    private array $q = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::T0);

        $this->course = $this->makeCourse(null, ['start_date' => '2027-01-01']);
        $this->student = $this->makeUser();
        $this->makeEnrollment($this->student, $this->course);
        $this->quiz = $this->makeQuiz();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeQuiz(array $overrides = [], ?Course $course = null): Quiz
    {
        $quiz = Quiz::query()->create($overrides + [
            'course_id' => ($course ?? $this->course)->id,
            'created_by' => $this->course->instructor_id,
            'title' => 'Week one quiz',
            'status' => Quiz::STATUS_PUBLISHED,
            'duration_minutes' => 30,
            'max_attempts' => 1,
        ]);

        $choice = QuizQuestion::query()->create(['quiz_id' => $quiz->id, 'type' => 'multiple_choice', 'prompt' => 'Which tag makes a link?', 'marks' => 2, 'order_index' => 1]);
        foreach ([['<a>', true], ['<p>', false], ['<div>', false]] as $i => [$label, $correct]) {
            $choice->options()->create(['label' => $label, 'is_correct' => $correct, 'order_index' => $i + 1]);
        }
        $tf = QuizQuestion::query()->create(['quiz_id' => $quiz->id, 'type' => 'true_false', 'prompt' => 'CSS is a language.', 'marks' => 1, 'order_index' => 2]);
        $tf->options()->create(['label' => 'True', 'is_correct' => true, 'order_index' => 1]);
        $tf->options()->create(['label' => 'False', 'is_correct' => false, 'order_index' => 2]);
        $short = QuizQuestion::query()->create([
            'quiz_id' => $quiz->id, 'type' => 'short_answer', 'marking' => 'auto', 'prompt' => 'Capital of Ghana?', 'marks' => 1, 'order_index' => 3,
            'settings' => ['accepted_answers' => ['Accra'], 'case_sensitive' => false],
        ]);
        $essay = QuizQuestion::query()->create(['quiz_id' => $quiz->id, 'type' => 'essay', 'prompt' => 'Explain the box model.', 'marks' => 5, 'order_index' => 4, 'model_answer' => 'SECRET-MODEL-ANSWER']);
        $quiz->recalculateTotalMarks();

        $this->q = ['choice' => $choice, 'tf' => $tf, 'short' => $short, 'essay' => $essay];

        return $quiz->refresh();
    }

    private function as(User $user): static
    {
        return $this->withBearer($user);
    }

    private function start(?Quiz $quiz = null, ?User $as = null)
    {
        return $this->as($as ?? $this->student)->postJson('/api/student/quizzes/' . ($quiz ?? $this->quiz)->id . '/attempts');
    }

    private function begin(?Quiz $quiz = null): string
    {
        return $this->start($quiz)->assertSuccessful()->json('data.id');
    }

    private function save(string $attempt, array $answers, ?User $as = null)
    {
        return $this->as($as ?? $this->student)->putJson("/api/student/quiz-attempts/{$attempt}/answers", ['answers' => $answers]);
    }

    private function submit(string $attempt, array $answers = [], ?User $as = null)
    {
        return $this->as($as ?? $this->student)->postJson("/api/student/quiz-attempts/{$attempt}/submit", $answers === [] ? [] : ['answers' => $answers]);
    }

    private function option(string $question, string $label): string
    {
        return (string) $this->q[$question]->options()->where('label', $label)->value('id');
    }

    private function choose(string $question, string $label): array
    {
        return ['question_id' => (string) $this->q[$question]->id, 'selected_option_ids' => [$this->option($question, $label)]];
    }

    private function text(string $question, string $text): array
    {
        return ['question_id' => (string) $this->q[$question]->id, 'answer_text' => $text];
    }

    private function at(string $to): void
    {
        Carbon::setTestNow(Carbon::parse(self::T0)->modify($to));
    }

    // ------------------------------------------------------ availability window

    public function test_starting_before_the_window_opens_or_at_or_after_it_closes_is_refused(): void
    {
        $this->quiz->update(['opens_at' => '2027-03-01 11:00:00', 'closes_at' => '2027-03-01 12:00:00']);

        $this->start()->assertForbidden()->assertJsonPath('code', 'QUIZ_NOT_OPEN');
        $this->at('+59 minutes 59 seconds');
        $this->start()->assertForbidden()->assertJsonPath('code', 'QUIZ_NOT_OPEN');
        $this->assertSame(0, QuizAttempt::query()->count());

        // Opening is inclusive.
        $this->at('+1 hour');
        $this->start()->assertCreated();
        QuizAttempt::query()->delete();

        // The last second is still open; closing is exclusive.
        $this->at('+1 hour 59 minutes 59 seconds');
        $this->start()->assertCreated();
        QuizAttempt::query()->delete();

        $this->at('+2 hours');
        $this->start()->assertForbidden()->assertJsonPath('code', 'QUIZ_CLOSED');
        $this->at('+1 day');
        $this->start()->assertForbidden()->assertJsonPath('code', 'QUIZ_CLOSED');
        $this->assertSame(0, QuizAttempt::query()->count());
    }

    public function test_the_list_and_details_say_what_the_window_allows(): void
    {
        $this->quiz->update(['opens_at' => '2027-03-02 09:00:00']);

        $row = $this->as($this->student)->getJson('/api/student/quizzes')->assertOk()->json('data.0');
        $this->assertSame(['upcoming', false, 'QUIZ_NOT_OPEN'], [$row['availability'], $row['can_start'], $row['blocked']['code']]);

        $this->at('+1 day');
        $row = $this->as($this->student)->getJson("/api/student/quizzes/{$this->quiz->id}")->assertOk()->json('data');
        $this->assertSame(['open', true, null, 1, 0], [$row['availability'], $row['can_start'], $row['blocked'], $row['attempts_remaining'], $row['attempts_used']]);
        $this->assertSame('Week one quiz', $row['title']);
    }

    // ------------------------------------------------------------ attempt limit

    public function test_the_attempt_limit_is_enforced_at_the_api(): void
    {
        $this->quiz->update(['max_attempts' => 2]);

        $first = $this->begin();
        $this->submit($first)->assertOk();
        $second = $this->begin();
        $this->assertNotSame($first, $second);
        $this->submit($second)->assertOk();

        $this->start()->assertForbidden()->assertJsonPath('code', 'ATTEMPTS_EXHAUSTED')->assertJsonPath('attempts_used', 2)->assertJsonPath('max_attempts', 2);
        $this->assertSame(2, QuizAttempt::query()->count());
        $this->assertSame([1, 2], QuizAttempt::query()->orderBy('attempt_no')->pluck('attempt_no')->all());

        $row = $this->as($this->student)->getJson('/api/student/quizzes')->json('data.0');
        $this->assertSame([false, 0, 'ATTEMPTS_EXHAUSTED'], [$row['can_start'], $row['attempts_remaining'], $row['blocked']['code']]);

        // The instructor raising the limit (#72) gives the extra attempt.
        $this->quiz->update(['max_attempts' => 3]);
        $this->start()->assertCreated()->assertJsonPath('data.attempt_no', 3);
    }

    public function test_an_abandoned_attempt_still_counts_against_the_limit(): void
    {
        $this->begin();
        $this->at('+31 minutes');

        $this->start()->assertForbidden()->assertJsonPath('code', 'ATTEMPTS_EXHAUSTED');
        $this->assertSame(1, QuizAttempt::query()->count());
        $this->assertNotSame('in_progress', QuizAttempt::query()->first()->status, 'The abandoned attempt was submitted when its time ran out.');
    }

    public function test_starting_twice_resumes_the_same_attempt(): void
    {
        $id = $this->begin();
        $this->start()->assertOk()->assertJsonPath('data.id', $id);

        $this->assertSame(1, QuizAttempt::query()->count());
    }

    // ------------------------------------------------------------- time limit

    public function test_the_time_limit_is_set_by_the_server_and_answers_stop_at_expiry(): void
    {
        $started = $this->start()->assertCreated();
        $id = $started->json('data.id');
        $this->assertSame(Carbon::parse(self::T0)->addMinutes(30)->toIso8601String(), $started->json('data.expires_at'));
        $this->assertSame(1800, $started->json('data.seconds_remaining'));

        $this->save($id, [$this->choose('choice', '<a>')])->assertOk();

        // One second before the deadline an answer is still accepted.
        $this->at('+29 minutes 59 seconds');
        $this->save($id, [$this->choose('tf', 'True')])->assertOk()->assertJsonPath('data.seconds_remaining', 1);

        // At the deadline nothing more is accepted and the attempt is submitted as saved.
        $this->at('+30 minutes');
        $this->save($id, [$this->text('short', 'Accra')])->assertStatus(409)->assertJsonPath('code', 'ATTEMPT_EXPIRED');

        $attempt = QuizAttempt::query()->findOrFail($id);
        $this->assertSame('graded', $attempt->status, 'The essay was left empty, so nothing is waiting for an instructor.');
        $this->assertTrue($attempt->submitted_at->equalTo(Carbon::parse(self::T0)->addMinutes(30)));
        $this->assertSame('3.00', $attempt->auto_score);
        $this->assertSame('3.00', $attempt->score);
        $this->assertSame(1, $attempt->answers()->whereNull('selected_option_ids')->whereNull('answer_text')->where('question_id', $this->q['short']->id)->count());

        $this->as($this->student)->getJson("/api/student/quiz-attempts/{$id}")->assertOk()->assertJsonPath('data.timed_out', true)->assertJsonMissingPath('data.questions');
    }

    public function test_the_client_clock_decides_nothing(): void
    {
        $id = $this->begin();
        $this->at('+100 seconds');

        $response = $this->as($this->student)
            ->withHeaders(['Date' => 'Mon, 01 Jan 2001 00:00:00 GMT'])
            ->getJson("/api/student/quiz-attempts/{$id}")
            ->assertOk();

        $this->assertSame(1700, $response->json('data.seconds_remaining'));
        $this->assertSame(Carbon::now()->toIso8601String(), $response->json('data.server_time'));
    }

    public function test_the_closing_time_cuts_an_attempt_short(): void
    {
        $this->quiz->update(['duration_minutes' => 60, 'closes_at' => '2027-03-01 10:10:00']);

        $started = $this->start()->assertCreated();
        $this->assertSame(Carbon::parse('2027-03-01 10:10:00')->toIso8601String(), $started->json('data.expires_at'));
        $this->assertSame(600, $started->json('data.seconds_remaining'));

        $this->at('+10 minutes');
        $this->save($started->json('data.id'), [$this->choose('choice', '<a>')])->assertStatus(409);
    }

    public function test_a_quiz_with_no_time_limit_has_no_timer(): void
    {
        $this->quiz->update(['duration_minutes' => null]);

        $started = $this->start()->assertCreated();
        $this->assertNull($started->json('data.expires_at'));
        $this->assertNull($started->json('data.seconds_remaining'));

        $this->at('+3 days');
        $this->save($started->json('data.id'), [$this->choose('choice', '<a>')])->assertOk();
    }

    public function test_an_expired_attempt_is_submitted_by_the_next_request_that_touches_it(): void
    {
        $id = $this->begin();
        $this->save($id, [$this->choose('choice', '<a>')])->assertOk();
        $this->at('+31 minutes');

        $this->as($this->student)->getJson("/api/student/quiz-attempts/{$id}")->assertOk()
            ->assertJsonPath('data.status', 'graded')->assertJsonPath('data.timed_out', true);

        $this->assertSame('2.00', QuizAttempt::query()->findOrFail($id)->auto_score);
    }

    public function test_the_list_submits_expired_attempts(): void
    {
        $id = $this->begin();
        $this->at('+31 minutes');

        $row = $this->as($this->student)->getJson('/api/student/quizzes')->assertOk()->json('data.0');

        $this->assertNull($row['in_progress_attempt_id']);
        $this->assertNotSame('in_progress', QuizAttempt::query()->findOrFail($id)->status);
    }

    public function test_the_scheduled_command_submits_abandoned_attempts_without_any_request(): void
    {
        $other = $this->makeUser();
        $this->makeEnrollment($other, $this->course);
        $mine = $this->begin();
        $this->as($other)->postJson("/api/student/quizzes/{$this->quiz->id}/attempts")->assertCreated();
        $this->save($mine, [$this->choose('tf', 'True')])->assertOk();

        $this->at('+29 minutes');
        Artisan::call('quizzes:finalize-expired');
        $this->assertSame(2, QuizAttempt::query()->where('status', 'in_progress')->count(), 'Not yet expired.');

        $this->at('+30 minutes');
        Artisan::call('quizzes:finalize-expired');

        $this->assertSame(0, QuizAttempt::query()->where('status', 'in_progress')->count());
        $this->assertSame('1.00', QuizAttempt::query()->findOrFail($mine)->auto_score);
    }

    public function test_one_scheduled_run_submits_every_expired_attempt_across_pages(): void
    {
        // More than one page (the command works 100 at a time), with ids rising while the
        // deadlines fall, so paging by id must not depend on the deadline order.
        $rows = [];
        for ($i = 1; $i <= 150; $i++) {
            $rows[] = [
                'id' => sprintf('00000000-0000-4000-8000-%012d', $i),
                'quiz_id' => $this->quiz->id,
                'student_id' => $this->student->id,
                'attempt_no' => $i,
                'started_at' => Carbon::parse(self::T0)->subHours(2),
                'expires_at' => Carbon::parse(self::T0)->subMinutes($i),
                'status' => QuizAttempt::STATUS_IN_PROGRESS,
                'created_at' => Carbon::parse(self::T0),
                'updated_at' => Carbon::parse(self::T0),
            ];
        }
        QuizAttempt::query()->insert($rows);

        Artisan::call('quizzes:finalize-expired');

        $this->assertSame(0, QuizAttempt::query()->where('status', QuizAttempt::STATUS_IN_PROGRESS)->count());
        $this->assertSame(150, QuizAttempt::query()->whereNotNull('submitted_at')->count());
    }

    // ------------------------------------------------------ interruption and refresh

    public function test_answers_survive_a_refresh_and_a_restart(): void
    {
        $id = $this->begin();
        $this->save($id, [$this->choose('choice', '<a>'), $this->text('essay', 'Content, padding, border, margin.')])->assertOk();
        $this->at('+10 minutes');
        $this->save($id, [$this->choose('choice', '<p>')])->assertOk();

        foreach ([$this->as($this->student)->getJson("/api/student/quiz-attempts/{$id}"), $this->start()] as $response) {
            $response->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.seconds_remaining', 1200);
            $answers = $response->json('data.answers');
            $this->assertSame([$this->option('choice', '<p>')], $answers[$this->q['choice']->id]['selected_option_ids'], 'The latest answer replaces the earlier one.');
            $this->assertSame('Content, padding, border, margin.', $answers[$this->q['essay']->id]['answer_text']);
        }

        $this->assertSame(1, QuizAttempt::query()->count());
    }

    public function test_the_question_order_is_stable_across_refreshes_when_shuffled(): void
    {
        $this->quiz->update(['shuffle_questions' => true]);
        $id = $this->begin();

        $order = fn () => array_column($this->as($this->student)->getJson("/api/student/quiz-attempts/{$id}")->json('data.questions'), 'id');

        $this->assertSame($order(), $order());
        $this->assertEqualsCanonicalizing(array_map(fn ($q) => (string) $q->id, array_values($this->q)), $order());
    }

    // ----------------------------------------------------------------- privacy

    public function test_a_student_cannot_see_or_change_another_students_attempt(): void
    {
        $other = $this->makeUser();
        $this->makeEnrollment($other, $this->course);
        $id = $this->begin();
        $this->save($id, [$this->text('essay', 'PRIVATE-ANSWER')])->assertOk();

        $this->as($other)->getJson("/api/student/quiz-attempts/{$id}")->assertNotFound()->assertDontSee('PRIVATE-ANSWER');
        $this->save($id, [$this->text('essay', 'Overwritten')], $other)->assertNotFound();
        $this->submit($id, [], $other)->assertNotFound();

        $attempt = QuizAttempt::query()->findOrFail($id);
        $this->assertSame('in_progress', $attempt->status);
        $this->assertSame('PRIVATE-ANSWER', $attempt->answers()->first()->answer_text);

        $mine = $this->as($other)->getJson("/api/student/quizzes/{$this->quiz->id}")->assertOk()->json('data');
        $this->assertSame([], $mine['attempts'], 'Another student’s attempts are not listed.');
    }

    public function test_a_quiz_that_is_a_draft_archived_or_in_another_course_is_not_found(): void
    {
        $draft = $this->makeQuiz(['title' => 'Draft', 'status' => Quiz::STATUS_DRAFT]);
        $archived = $this->makeQuiz(['title' => 'Archived', 'status' => Quiz::STATUS_ARCHIVED]);
        $elsewhere = $this->makeQuiz(['title' => 'Elsewhere'], $this->makeCourse(null, ['start_date' => '2027-01-01']));

        foreach ([$draft, $archived, $elsewhere] as $quiz) {
            $this->as($this->student)->getJson("/api/student/quizzes/{$quiz->id}")->assertNotFound();
            $this->start($quiz)->assertNotFound();
        }

        $titles = array_column($this->as($this->student)->getJson('/api/student/quizzes')->json('data'), 'title');
        $this->assertSame(['Week one quiz'], $titles);
        $this->assertSame(0, QuizAttempt::query()->count());
    }

    public function test_a_student_who_is_not_enrolled_or_was_withdrawn_cannot_take_the_quiz(): void
    {
        $stranger = $this->makeUser();
        $this->start(null, $stranger)->assertNotFound();
        $this->as($stranger)->getJson('/api/student/quizzes')->assertOk()->assertJsonCount(0, 'data');

        $withdrawn = $this->makeUser();
        $this->makeEnrollment($withdrawn, $this->course, ['status' => 'withdrawn']);
        $this->start(null, $withdrawn)->assertNotFound();
        $this->as($withdrawn)->getJson('/api/student/quizzes')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(0, QuizAttempt::query()->count());
    }

    public function test_a_paused_course_blocks_starting_and_says_why(): void
    {
        $restricted = $this->makeUser();
        $this->makeEnrollment($restricted, $this->course, ['access_locked' => true]);

        $this->start(null, $restricted)->assertForbidden()->assertJsonPath('code', 'ACCESS_RESTRICTED');
        $row = $this->as($restricted)->getJson('/api/student/quizzes')->assertOk()->json('data.0');
        $this->assertSame([false, 'ACCESS_RESTRICTED'], [$row['can_start'], $row['blocked']['code']]);
        $this->assertSame(0, QuizAttempt::query()->count());
    }

    public function test_instructors_and_administrators_have_no_student_quiz_routes(): void
    {
        foreach ([$this->course->instructor, $this->makeUser('admin')] as $user) {
            $this->as($user)->getJson('/api/student/quizzes')->assertForbidden();
            $this->start(null, $user)->assertForbidden();
        }
    }

    public function test_nothing_that_gives_the_answers_away_is_ever_sent(): void
    {
        $id = $this->begin();
        $responses = [
            $this->as($this->student)->getJson("/api/student/quiz-attempts/{$id}"),
            $this->as($this->student)->getJson("/api/student/quizzes/{$this->quiz->id}"),
            $this->as($this->student)->getJson('/api/student/quizzes'),
            $this->save($id, [$this->choose('choice', '<a>')]),
            $this->submit($id),
        ];

        foreach ($responses as $response) {
            $response->assertOk()
                ->assertDontSee('is_correct')->assertDontSee('accepted_answers')->assertDontSee('model_answer')
                ->assertDontSee('SECRET-MODEL-ANSWER')->assertDontSee('Accra');
        }
    }

    // ----------------------------------------------------- answers and submission

    public function test_answers_are_checked_against_the_questions(): void
    {
        $id = $this->begin();
        $foreignOption = $this->option('tf', 'True');

        $this->save($id, [['question_id' => (string) $this->q['choice']->id, 'selected_option_ids' => [$foreignOption]]])->assertUnprocessable();
        $this->save($id, [['question_id' => (string) $this->q['choice']->id, 'selected_option_ids' => [$this->option('choice', '<a>'), $this->option('choice', '<p>')]]])->assertUnprocessable();
        $this->save($id, [['question_id' => (string) $this->q['choice']->id, 'answer_text' => 'words']])->assertUnprocessable();
        $this->save($id, [['question_id' => (string) $this->q['essay']->id, 'selected_option_ids' => [$foreignOption]]])->assertUnprocessable();
        $this->save($id, [['question_id' => (string) \Illuminate\Support\Str::uuid(), 'answer_text' => 'x']])->assertUnprocessable();
        $this->save($id, [])->assertUnprocessable();

        $this->assertSame(0, QuizAttempt::query()->findOrFail($id)->answers()->count());
    }

    public function test_submitting_marks_what_the_system_can_mark_and_leaves_the_rest_for_an_instructor(): void
    {
        $id = $this->begin();

        $this->submit($id, [
            $this->choose('choice', '<a>'),
            $this->choose('tf', 'False'),
            $this->text('short', '  aCCra '),
            $this->text('essay', 'The box model has four parts.'),
        ])->assertOk()->assertJsonPath('data.status', 'awaiting_review')->assertJsonPath('data.timed_out', false)->assertJsonPath('data.result', null);

        $attempt = QuizAttempt::query()->findOrFail($id);
        $this->assertSame('3.00', $attempt->auto_score);
        $this->assertNull($attempt->score);
        $this->assertSame(1, $attempt->answersAwaitingReview()->count());

        $byQuestion = $attempt->answers()->get()->keyBy('question_id');
        $this->assertSame([true, '2.00'], [$byQuestion[$this->q['choice']->id]->is_correct, $byQuestion[$this->q['choice']->id]->marks_awarded]);
        $this->assertSame([false, '0.00'], [$byQuestion[$this->q['tf']->id]->is_correct, $byQuestion[$this->q['tf']->id]->marks_awarded]);
        $this->assertTrue($byQuestion[$this->q['short']->id]->is_correct);
        $this->assertNull($byQuestion[$this->q['essay']->id]->marked_at);
    }

    public function test_unanswered_questions_score_zero_and_an_attempt_with_nothing_to_read_is_graded(): void
    {
        $this->quiz->update(['results_release' => Quiz::RELEASE_IMMEDIATE, 'pass_marks' => 2]);
        $id = $this->begin();

        $this->submit($id, [$this->choose('choice', '<a>')])->assertOk()
            ->assertJsonPath('data.status', 'graded')
            ->assertJsonPath('data.result.score', 2)->assertJsonPath('data.result.total_marks', 9)->assertJsonPath('data.result.passed', true);

        $attempt = QuizAttempt::query()->findOrFail($id);
        $this->assertSame('2.00', $attempt->score);
        $this->assertSame(4, $attempt->answers()->count(), 'Every question has an answer row.');
        $this->assertSame(0, $attempt->answersAwaitingReview()->count());
    }

    public function test_a_score_is_withheld_until_the_results_are_released(): void
    {
        $id = $this->begin();
        $this->submit($id, [$this->choose('choice', '<a>')])->assertOk()->assertJsonPath('data.status', 'graded')->assertJsonPath('data.result', null);

        $this->quiz->forceFill(['results_release' => Quiz::RELEASE_MANUAL, 'results_released_at' => now()])->save();
        $this->as($this->student)->getJson("/api/student/quiz-attempts/{$id}")->assertJsonPath('data.result.score', 2);
    }

    public function test_submitting_again_and_saving_after_submission_change_nothing(): void
    {
        $id = $this->begin();
        $this->submit($id, [$this->choose('choice', '<a>')])->assertOk();
        $before = QuizAttempt::query()->findOrFail($id)->only(['status', 'auto_score', 'submitted_at']);

        $this->at('+5 minutes');
        $this->submit($id, [$this->choose('choice', '<p>')])->assertOk();
        $this->save($id, [$this->choose('choice', '<p>')])->assertStatus(409)->assertJsonPath('code', 'ATTEMPT_ENDED');

        $this->assertEquals($before, QuizAttempt::query()->findOrFail($id)->only(['status', 'auto_score', 'submitted_at']));
        $this->assertSame([$this->option('choice', '<a>')], QuizAttempt::query()->findOrFail($id)->answers()->where('question_id', $this->q['choice']->id)->first()->selected_option_ids);
    }

    public function test_a_submit_after_the_deadline_does_not_save_the_answers_it_carries(): void
    {
        $id = $this->begin();
        $this->save($id, [$this->choose('choice', '<p>')])->assertOk();
        $this->at('+31 minutes');

        $this->submit($id, [$this->choose('choice', '<a>')])->assertOk()->assertJsonPath('data.timed_out', true);

        $this->assertSame('0.00', QuizAttempt::query()->findOrFail($id)->auto_score, 'The late answer was ignored.');
    }
}
