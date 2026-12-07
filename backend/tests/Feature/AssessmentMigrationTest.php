<?php

namespace Tests\Feature;

use App\Models\Grade;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The four #19 migrations on history that already exists: rolling them back and applying them
 * again must keep every assignment and grade, and must leave existing grades released so that
 * students keep seeing what they see today. It does not use RefreshDatabase: SQLite behaves
 * differently inside the transaction that trait opens.
 */
class AssessmentMigrationTest extends TestCase
{
    use CreatesPlatformData;

    /** The first migration added by #19. */
    private const FIRST = '2026_12_07_000001';

    private string $assignmentId;

    private string $gradeId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));

        $instructor = $this->makeUser('instructor');
        $student = $this->makeUser();
        $assignment = $this->makeAssignment($this->makeCourse($instructor), $instructor);
        $submission = $this->makeSubmission($assignment, $student);

        $this->assignmentId = $assignment->id;
        $this->gradeId = Grade::create([
            'submission_id' => $submission->id, 'score' => 80, 'max_score' => 100, 'graded_by' => $instructor->id,
        ])->id;
    }

    /** Rolling back to before #19 takes every migration added after it as well. */
    private function steps(): int
    {
        return count(array_filter(glob(database_path('migrations/*.php')), fn (string $file) => basename($file) >= self::FIRST));
    }

    private function rollBack(): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => $this->steps(), '--force' => true]));
    }

    private function migrateAgain(): void
    {
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
    }

    public function test_rolling_back_and_reapplying_keeps_the_rows(): void
    {
        $this->rollBack();

        $this->assertFalse(Schema::hasTable('quizzes'));
        $this->assertFalse(Schema::hasColumn('grades', 'released_at'));
        $this->assertFalse(Schema::hasColumn('assignments', 'status'));
        $this->assertSame(1, DB::table('grades')->count());
        $this->assertSame(1, DB::table('assignments')->count());

        $this->migrateAgain();

        $this->assertTrue(Schema::hasTable('quiz_attempt_answers'));
        $this->assertSame(1, DB::table('grades')->where('id', $this->gradeId)->count());
        $this->assertSame(1, DB::table('assignments')->where('id', $this->assignmentId)->count());
    }

    public function test_existing_grades_and_assignments_are_released_and_published(): void
    {
        $this->rollBack();
        $this->migrateAgain();

        $this->assertNotNull(DB::table('grades')->where('id', $this->gradeId)->value('released_at'));
        $assignment = DB::table('assignments')->where('id', $this->assignmentId)->first();
        $this->assertSame('published', $assignment->status);
        $this->assertNotNull($assignment->published_at);
    }

    public function test_history_without_timestamps_is_still_released_and_published(): void
    {
        $this->rollBack();
        // Rows written without Eloquent can have no timestamps at all.
        DB::table('grades')->update(['created_at' => null, 'updated_at' => null]);
        DB::table('assignments')->update(['created_at' => null, 'updated_at' => null]);

        $this->migrateAgain();

        $this->assertNotNull(
            DB::table('grades')->where('id', $this->gradeId)->value('released_at'),
            'A grade with no updated_at must still be released, or its student stops seeing it.'
        );
        $this->assertNotNull(DB::table('assignments')->where('id', $this->assignmentId)->value('published_at'));
    }

    public function test_the_grades_rollback_refuses_while_a_quiz_grade_exists(): void
    {
        DB::table('grades')->where('id', $this->gradeId)->update(['submission_id' => null]);

        try {
            Artisan::call('migrate:rollback', ['--step' => $this->steps(), '--force' => true]);
            $this->fail('The rollback should have stopped at the quiz grade.');
        } catch (\RuntimeException|QueryException $exception) {
            $this->assertStringContainsString('quiz grade', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('grades', 'quiz_attempt_id'));
    }
}
