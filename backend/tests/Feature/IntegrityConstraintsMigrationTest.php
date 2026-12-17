<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Failing-path tests for the #11 integrity migration (2026_12_17_000001). Each new rule is shown
 * refusing a bad row. The CHECK rules exist only on MySQL / MariaDB, so those tests are skipped on
 * SQLite; run them with the rehearsal script (phpunit.mysql.xml) against XAMPP.
 * It does not use RefreshDatabase: the migration is rolled back and re-applied inside tests.
 */
class IntegrityConstraintsMigrationTest extends TestCase
{
    use CreatesPlatformData;

    private const PATH = 'database/migrations/2026_12_17_000001_enforce_assessment_and_payment_integrity.php';

    private User $instructor;

    private User $student;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));

        $this->instructor = $this->makeUser('instructor');
        $this->student = $this->makeUser();
        $this->course = $this->makeCourse($this->instructor);
    }

    private function deleteRule(string $table, string $column): string
    {
        return collect(Schema::getForeignKeys($table))->first(fn (array $key) => $key['columns'] === [$column])['on_delete'];
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $index) => $index['name'] === $name);
    }

    private function assertRefused(callable $write, string $why): void
    {
        try {
            $write();
            $this->fail("The database should have refused this row: {$why}.");
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    private function requireChecks(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('CHECK rules are added on MySQL / MariaDB only.');
        }
    }

    private function gradeForNewSubmission(): string
    {
        $assignment = $this->makeAssignment($this->course, $this->instructor);

        return (string) $this->makeSubmission($assignment, $this->student)->id;
    }

    private function insertGrade(array $values): void
    {
        DB::table('grades')->insert(array_merge([
            'id' => (string) Str::uuid(), 'score' => 50, 'max_score' => 100, 'graded_by' => $this->instructor->id,
        ], $values));
    }

    private function insertQuiz(array $values = []): string
    {
        $id = (string) Str::uuid();
        DB::table('quizzes')->insert(array_merge([
            'id' => $id, 'course_id' => (string) $this->course->id, 'created_by' => $this->instructor->id,
            'title' => 'Quiz', 'max_attempts' => 1,
        ], $values));

        return $id;
    }

    private function insertPlan(array $values = []): string
    {
        $id = (string) Str::uuid();
        DB::table('installment_plans')->insert(array_merge([
            'id' => $id, 'course_id' => (string) $this->course->id, 'name' => 'Plan', 'currency' => 'GHS',
            'total_minor' => 10000, 'installment_count' => 2,
        ], $values));

        return $id;
    }

    public function test_a_course_with_assignments_can_no_longer_be_deleted(): void
    {
        $this->assertSame('restrict', $this->deleteRule('assignments', 'course_id'));
        $assignment = $this->makeAssignment($this->course, $this->instructor);

        $this->assertRefused(fn () => DB::table('courses')->where('id', $this->course->id)->delete(), 'course still has assignments');

        $this->assertSame((string) $this->course->id, (string) DB::table('assignments')->where('id', $assignment->id)->value('course_id'));
    }

    public function test_a_submission_cannot_get_a_second_grade(): void
    {
        $submission = $this->gradeForNewSubmission();
        $this->insertGrade(['submission_id' => $submission]);

        $this->assertRefused(fn () => $this->insertGrade(['submission_id' => $submission]), 'second grade for one submission');
        $this->assertSame(1, DB::table('grades')->where('submission_id', $submission)->count());
    }

    public function test_it_stops_on_existing_duplicate_grades_and_changes_nothing(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::PATH, '--force' => true]));
        $this->assertSame('set null', $this->deleteRule('assignments', 'course_id'));

        $submission = $this->gradeForNewSubmission();
        $this->insertGrade(['submission_id' => $submission]);
        $this->insertGrade(['submission_id' => $submission]);

        try {
            Artisan::call('migrate', ['--path' => self::PATH, '--force' => true]);
            $this->fail('The migration should have stopped on the duplicate grades.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('1 submission(s) have more than one grade', $exception->getMessage());
        }

        $this->assertSame('set null', $this->deleteRule('assignments', 'course_id'));
        $this->assertFalse($this->hasIndex('grades', 'grades_submission_unique'));
        $this->assertSame(2, DB::table('grades')->where('submission_id', $submission)->count());
    }

    public function test_it_rolls_back_and_can_be_reapplied(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::PATH, '--force' => true]));
        $this->assertSame('set null', $this->deleteRule('assignments', 'course_id'));
        $this->assertFalse($this->hasIndex('grades', 'grades_submission_unique'));

        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::PATH, '--force' => true]));
        $this->assertSame('restrict', $this->deleteRule('assignments', 'course_id'));
        $this->assertTrue($this->hasIndex('grades', 'grades_submission_unique'));
    }

    public function test_quiz_rules_refuse_bad_rows(): void
    {
        $this->requireChecks();

        $this->assertRefused(fn () => $this->insertQuiz(['max_attempts' => 0]), 'zero attempts allowed');
        $this->assertRefused(fn () => $this->insertQuiz(['duration_minutes' => 0]), 'zero-minute time limit');
        $this->assertRefused(fn () => $this->insertQuiz(['opens_at' => '2026-12-20 10:00:00', 'closes_at' => '2026-12-20 09:00:00']), 'closes before it opens');

        $quiz = $this->insertQuiz();
        $attempt = fn (int $no) => DB::table('quiz_attempts')->insert([
            'id' => (string) Str::uuid(), 'quiz_id' => $quiz, 'student_id' => $this->student->id,
            'attempt_no' => $no, 'started_at' => now(),
        ]);
        $attempt(1); // a valid row goes in, so only the rule below can refuse the next one
        $this->assertRefused(fn () => $attempt(0), 'attempt number 0');
    }

    public function test_grade_rules_refuse_bad_rows(): void
    {
        $this->requireChecks();

        $this->insertGrade(['submission_id' => $this->gradeForNewSubmission(), 'score' => 100]);
        $this->assertRefused(fn () => $this->insertGrade(['submission_id' => $this->gradeForNewSubmission(), 'score' => -1]), 'negative score');
        $this->assertRefused(fn () => $this->insertGrade(['submission_id' => $this->gradeForNewSubmission(), 'score' => 101]), 'score above the maximum');
        $this->assertRefused(fn () => $this->insertGrade(['submission_id' => $this->gradeForNewSubmission(), 'max_score' => 0, 'score' => 0]), 'zero maximum');
        $this->assertRefused(fn () => $this->insertGrade(['submission_id' => null]), 'grade with no submission or quiz attempt');
    }

    public function test_money_rules_refuse_bad_rows(): void
    {
        $this->requireChecks();

        $this->assertRefused(fn () => $this->insertPlan(['total_minor' => 0]), 'plan worth nothing');
        $this->assertRefused(fn () => $this->insertPlan(['installment_count' => 0]), 'plan with no installments');

        $plan = $this->insertPlan();
        $item = fn (int $sequence, int $amount) => DB::table('installment_plan_items')->insert([
            'id' => (string) Str::uuid(), 'plan_id' => $plan, 'sequence' => $sequence, 'amount_minor' => $amount, 'due_on' => '2027-01-01',
        ]);
        $item(1, 5000);
        $this->assertRefused(fn () => $item(2, 0), 'installment worth nothing');

        $enrollment = $this->makeEnrollment($this->student, $this->course);
        $installment = function (int $amount) use ($enrollment, $plan): string {
            $id = (string) Str::uuid();
            DB::table('student_installments')->insert([
                'id' => $id, 'enrollment_id' => $enrollment, 'plan_id' => $plan, 'plan_version' => 1,
                'sequence' => 1, 'amount_minor' => $amount, 'currency' => 'GHS', 'due_on' => '2027-01-01', 'grace_ends_on' => '2027-01-08',
            ]);

            return $id;
        };
        $installmentId = $installment(5000);
        $this->assertRefused(fn () => $installment(0), 'student installment worth nothing');

        $payment = $this->makePayment($this->student, $this->course, ['status' => 'successful']);
        $this->assertRefused(fn () => DB::table('payments')->where('id', $payment->id)->update(['amount' => -5]), 'negative payment');

        $allocate = fn (int $amount) => DB::table('payment_allocations')->insert([
            'id' => (string) Str::uuid(), 'payment_id' => $payment->id, 'student_installment_id' => $installmentId,
            'amount_minor' => $amount, 'currency' => 'GHS', 'created_at' => now(),
        ]);
        $allocate(5000);
        $allocate(-5000); // a reversal is allowed
        $this->assertRefused(fn () => $allocate(0), 'allocation of nothing');
    }
}
