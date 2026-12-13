<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Grade;
use App\Models\GradeRevision;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use App\Models\QuizQuestionOption;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The assessment data model (#19): assignment publication, quizzes, and grade release.
 */
class AssessmentModelTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $instructor;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->instructor = $this->makeUser('instructor');
        $this->student = $this->makeUser();
    }

    private function makeQuiz(array $overrides = []): Quiz
    {
        return Quiz::create(array_merge([
            'course_id' => $this->makeCourse($this->instructor)->id,
            'created_by' => $this->instructor->id,
            'title' => 'Quiz',
            'status' => Quiz::STATUS_PUBLISHED,
        ], $overrides));
    }

    private function makeAttempt(Quiz $quiz, int $number = 1): QuizAttempt
    {
        return QuizAttempt::create([
            'quiz_id' => $quiz->id, 'student_id' => $this->student->id,
            'attempt_no' => $number, 'started_at' => now(),
        ]);
    }

    private function makeSubmissionGrade(array $overrides = []): Grade
    {
        $assignment = $this->makeAssignment($this->makeCourse($this->instructor), $this->instructor);
        $submission = $this->makeSubmission($assignment, $this->student);

        return Grade::create(array_merge([
            'submission_id' => $submission->id, 'score' => 70, 'max_score' => 100, 'graded_by' => $this->instructor->id,
        ], $overrides));
    }

    // Assignments

    public function test_a_new_assignment_is_a_draft_students_cannot_submit_to(): void
    {
        $assignment = $this->makeAssignment($this->makeCourse($this->instructor), $this->instructor, ['status' => Assignment::STATUS_DRAFT])->refresh();

        $this->assertSame(Assignment::STATUS_DRAFT, $assignment->status);
        $this->assertFalse($assignment->acceptsSubmissions());
        $this->assertSame(0, Assignment::published()->count());
    }

    public function test_a_published_assignment_respects_its_opening_time_and_deadline(): void
    {
        $assignment = $this->makeAssignment($this->makeCourse($this->instructor), $this->instructor, [
            'status' => Assignment::STATUS_PUBLISHED,
            'opens_at' => now()->addDay(),
            'due_at' => now()->addDays(2),
        ]);
        $this->assertFalse($assignment->acceptsSubmissions(), 'not open yet');
        $this->assertTrue($assignment->acceptsSubmissions(now()->addDay()->addMinute()));

        $assignment->forceFill(['opens_at' => null, 'due_at' => now()->subHour(), 'allow_late' => false]);
        $this->assertFalse($assignment->acceptsSubmissions(), 'late work is refused');

        $assignment->allow_late = true;
        $this->assertTrue($assignment->acceptsSubmissions(), 'late work is allowed');
    }

    // Quizzes: availability window, attempt limit and time limit

    public function test_the_availability_window_is_enforced_from_the_stored_configuration(): void
    {
        $quiz = $this->makeQuiz(['opens_at' => now()->addHour(), 'closes_at' => now()->addHours(2)]);

        $this->assertFalse($quiz->isOpen());
        $this->assertTrue($quiz->isOpen(now()->addMinutes(90)));
        $this->assertFalse($quiz->isOpen(now()->addHours(3)));

        $draft = $this->makeQuiz(['status' => Quiz::STATUS_DRAFT]);
        $this->assertFalse($draft->isOpen(), 'a draft is never open');
    }

    public function test_the_attempt_limit_is_enforced(): void
    {
        $quiz = $this->makeQuiz(['max_attempts' => 2]);

        $this->assertTrue($quiz->canStartAttempt($this->student));
        $this->makeAttempt($quiz, 1);
        $this->assertTrue($quiz->canStartAttempt($this->student));
        $this->makeAttempt($quiz, 2);

        $this->assertSame(2, $quiz->attemptsUsedBy($this->student));
        $this->assertFalse($quiz->canStartAttempt($this->student));
        $this->assertTrue($quiz->canStartAttempt($this->makeUser()), 'the limit is per student');
    }

    public function test_the_database_refuses_a_repeated_attempt_number(): void
    {
        $quiz = $this->makeQuiz();
        $this->makeAttempt($quiz, 1);

        $this->expectException(QueryException::class);
        $this->makeAttempt($quiz, 1);
    }

    public function test_an_attempt_ends_at_the_time_limit_or_the_closing_time_whichever_is_first(): void
    {
        $start = now()->startOfMinute();

        $this->assertNull($this->makeQuiz()->attemptExpiry($start));
        $this->assertTrue($this->makeQuiz(['duration_minutes' => 30])->attemptExpiry($start)->equalTo($start->copy()->addMinutes(30)));

        $closing = $start->copy()->addMinutes(10);
        $quiz = $this->makeQuiz(['duration_minutes' => 30, 'closes_at' => $closing]);
        $this->assertTrue($quiz->attemptExpiry($start)->equalTo($closing), 'closing time cuts the attempt short');

        $this->assertTrue($this->makeQuiz(['closes_at' => $closing])->attemptExpiry($start)->equalTo($closing));
    }

    public function test_an_attempt_knows_when_it_has_expired(): void
    {
        $attempt = $this->makeAttempt($this->makeQuiz());
        $attempt->forceFill(['expires_at' => now()->addMinutes(5)]);

        $this->assertFalse($attempt->isExpired());
        $this->assertTrue($attempt->isExpired(now()->addMinutes(6)));
    }

    // Quizzes: results release

    public function test_results_release_follows_the_quizzes_setting(): void
    {
        $this->assertTrue($this->makeQuiz(['results_release' => Quiz::RELEASE_IMMEDIATE])->resultsReleased());

        $afterClose = $this->makeQuiz(['results_release' => Quiz::RELEASE_AFTER_CLOSE, 'closes_at' => now()->addHour()]);
        $this->assertFalse($afterClose->resultsReleased());
        $this->assertTrue($afterClose->resultsReleased(now()->addHours(2)));

        $this->assertFalse(
            $this->makeQuiz(['results_release' => Quiz::RELEASE_AFTER_CLOSE])->resultsReleased(),
            'a quiz that never closes never releases after close'
        );

        $manual = $this->makeQuiz(['results_release' => Quiz::RELEASE_MANUAL]);
        $this->assertFalse($manual->resultsReleased());
        $manual->forceFill(['results_released_at' => now()]);
        $this->assertTrue($manual->resultsReleased());
    }

    // Questions

    public function test_human_assessed_questions_are_distinguishable_from_auto_marked_ones(): void
    {
        $quiz = $this->makeQuiz();
        $make = fn (string $type) => QuizQuestion::create(['quiz_id' => $quiz->id, 'type' => $type, 'prompt' => 'Q']);

        $this->assertFalse($make(QuizQuestion::TYPE_MULTIPLE_CHOICE)->needsHumanMarking());
        $this->assertFalse($make(QuizQuestion::TYPE_TRUE_FALSE)->needsHumanMarking());
        $this->assertTrue($make(QuizQuestion::TYPE_SHORT_ANSWER)->needsHumanMarking());
        $this->assertTrue($make(QuizQuestion::TYPE_ESSAY)->needsHumanMarking());
    }

    public function test_total_marks_are_recalculated_from_the_questions(): void
    {
        $quiz = $this->makeQuiz();
        foreach ([2, 3.5] as $marks) {
            QuizQuestion::create(['quiz_id' => $quiz->id, 'type' => QuizQuestion::TYPE_ESSAY, 'prompt' => 'Q', 'marks' => $marks]);
        }

        $quiz->recalculateTotalMarks();

        $this->assertEquals(5.5, $quiz->fresh()->total_marks);
    }

    public function test_answers_are_not_exposed_when_questions_are_serialised(): void
    {
        $quiz = $this->makeQuiz();
        $question = QuizQuestion::create([
            'quiz_id' => $quiz->id, 'type' => QuizQuestion::TYPE_MULTIPLE_CHOICE,
            'prompt' => 'Q', 'model_answer' => 'The secret reasoning',
        ]);
        QuizQuestionOption::create(['question_id' => $question->id, 'label' => 'A', 'is_correct' => true]);

        $json = $question->load('options')->toArray();

        $this->assertArrayNotHasKey('model_answer', $json);
        $this->assertArrayNotHasKey('is_correct', $json['options'][0]);
    }

    public function test_a_quiz_that_has_been_attempted_cannot_be_deleted(): void
    {
        $quiz = $this->makeQuiz();
        $this->makeAttempt($quiz);

        $this->expectException(QueryException::class);
        $quiz->delete();
    }

    // Grades

    public function test_a_grade_belongs_to_exactly_one_submission_or_quiz_attempt(): void
    {
        $attempt = $this->makeAttempt($this->makeQuiz());
        $grade = $this->makeSubmissionGrade();

        $quizGrade = Grade::create(['quiz_attempt_id' => $attempt->id, 'score' => 5, 'max_score' => 10, 'graded_by' => $this->instructor->id]);
        $this->assertNull($quizGrade->submission_id);
        $this->assertTrue($attempt->grade->is($quizGrade));

        try {
            Grade::create(['score' => 1, 'max_score' => 10]);
            $this->fail('A grade with no owner should be refused.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        $this->expectException(LogicException::class);
        $grade->quiz_attempt_id = $attempt->id;
        $grade->save();
    }

    public function test_students_see_only_released_grades(): void
    {
        $unreleased = $this->makeSubmissionGrade();
        $released = $this->makeSubmissionGrade(['released_at' => now()]);

        $this->assertFalse($unreleased->isReleased());
        $this->assertSame([$released->id], Grade::released()->pluck('id')->all());
    }

    public function test_releasing_a_grade_records_when_and_by_whom(): void
    {
        $grade = $this->makeSubmissionGrade();

        $grade->release($this->instructor);

        $grade->refresh();
        $this->assertTrue($grade->isReleased());
        $this->assertSame($this->instructor->id, $grade->released_by);
    }

    // Grade history

    public function test_every_change_to_marks_feedback_or_release_is_kept(): void
    {
        $grade = $this->makeSubmissionGrade();
        $this->assertSame(1, $grade->revisions()->count(), 'creating a grade records its first version');

        $grade->update(['score' => 85, 'feedback' => 'Better']);
        $grade->release($this->instructor);

        $revisions = $grade->revisions()->get();
        $this->assertCount(3, $revisions);
        $this->assertEquals([70, 85, 85], $revisions->pluck('score')->map(fn ($score) => (float) $score)->all());
        $this->assertNull($revisions[1]->released_at);
        $this->assertNotNull($revisions[2]->released_at);
    }

    public function test_a_save_that_changes_nothing_adds_no_revision(): void
    {
        $grade = $this->makeSubmissionGrade();

        $grade->save();
        $grade->update(['graded_by' => $grade->graded_by]);

        $this->assertSame(1, $grade->revisions()->count());
    }

    public function test_a_grade_created_without_a_maximum_keeps_the_databases_default_in_its_history(): void
    {
        $assignment = $this->makeAssignment($this->makeCourse($this->instructor), $this->instructor);
        $submission = $this->makeSubmission($assignment, $this->student);

        $grade = Grade::create(['submission_id' => $submission->id, 'score' => 55, 'graded_by' => $this->instructor->id]);

        $this->assertEquals(100, $grade->revisions()->firstOrFail()->max_score);
    }

    public function test_grade_revisions_cannot_be_edited_or_deleted(): void
    {
        $revision = $this->makeSubmissionGrade()->revisions()->first();

        $this->assertThrows(fn () => $revision->update(['score' => 100]), LogicException::class);
        $this->assertThrows(fn () => $revision->delete(), LogicException::class);
        $this->assertSame(1, GradeRevision::count());
    }
}
