<?php

namespace Tests\Feature;

use App\Models\Grade;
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
 * Exercises database/migrations-proposed on a throwaway in-memory SQLite database. It does not
 * use RefreshDatabase: SQLite behaves differently inside the transaction that trait opens.
 */
class ProposedRetentionMigrationTest extends TestCase
{
    use CreatesPlatformData;

    private const PATH = 'database/migrations-proposed';

    private const TABLES = [
        'users', 'courses', 'enrollments', 'payments', 'certificates', 'assignments',
        'submissions', 'submission_files', 'grades', 'announcements', 'messages',
    ];

    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->seedHistory();
    }

    private function seedHistory(): void
    {
        $instructor = $this->makeUser('instructor');
        $student = $this->makeUser();
        $course = $this->makeCourse($instructor);
        $payment = $this->makePayment($student, $course, ['status' => 'successful']);
        $enrollment = $this->makeEnrollment($student, $course, ['payment_id' => $payment->id]);
        $assignment = $this->makeAssignment($course, $instructor);
        $submission = $this->makeSubmission($assignment, $student);
        Grade::create(['submission_id' => $submission->id, 'score' => 90, 'graded_by' => $instructor->id]);

        DB::table('submission_files')->insert([
            'id' => (string) Str::uuid(), 'submission_id' => $submission->id,
            'storage_path' => 'submissions/work.pdf', 'original_name' => 'work.pdf',
        ]);
        DB::table('certificates')->insert([
            'id' => (string) Str::uuid(), 'student_id' => $student->id, 'course_id' => (string) $course->id,
        ]);
        DB::table('announcements')->insert([
            'id' => (string) Str::uuid(), 'course_id' => (string) $course->id,
            'author_id' => $instructor->id, 'title' => 'Notice', 'content' => 'Body',
        ]);
        DB::table('messages')->insert([
            'id' => (string) Str::uuid(), 'sender_id' => $instructor->id, 'course_id' => (string) $course->id,
            'recipient_id' => $student->id, 'subject' => 'Hi', 'content' => 'Body',
        ]);

        $this->ids = [
            'instructor' => $instructor->id,
            'student' => $student->id,
            'course' => (string) $course->id,
            'payment' => $payment->id,
            'enrollment' => $enrollment,
            'assignment' => $assignment->id,
            'submission' => $submission->id,
        ];
    }

    private function snapshot(): array
    {
        return collect(self::TABLES)
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])
            ->all();
    }

    private function deleteRule(string $table, string $column): string
    {
        return collect(Schema::getForeignKeys($table))->first(fn (array $key) => $key['columns'] === [$column])['on_delete'];
    }

    private function migrateProposal(): int
    {
        return Artisan::call('migrate', ['--path' => self::PATH, '--force' => true]);
    }

    private function assertDeletionBlocked(string $table, string|int $id): void
    {
        try {
            DB::table($table)->where('id', $id)->delete();
            $this->fail("Deleting from {$table} should have been refused.");
        } catch (QueryException $exception) {
            $this->assertStringContainsString('FOREIGN KEY', $exception->getMessage());
        }
    }

    public function test_the_proposal_is_not_applied_by_a_normal_migrate(): void
    {
        $this->assertSame('cascade', $this->deleteRule('payments', 'student_id'));
    }

    public function test_applying_it_keeps_every_row_constraint_and_index(): void
    {
        $before = $this->snapshot();

        $this->assertSame(0, $this->migrateProposal());

        $this->assertSame($before, $this->snapshot());
        $this->assertSame('restrict', $this->deleteRule('payments', 'student_id'));
        $this->assertSame('restrict', $this->deleteRule('enrollments', 'payment_id'));
        $this->assertSame('set null', $this->deleteRule('assignments', 'course_id'));
        $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));

        // The payment status check survives the table rebuild.
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('CHECK constraint failed');
        DB::table('payments')->where('id', $this->ids['payment'])->update(['status' => 'invented']);
    }

    public function test_unique_indexes_survive(): void
    {
        $this->migrateProposal();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('UNIQUE constraint failed');
        $this->makeEnrollment(User::find($this->ids['student']), \App\Models\Course::find($this->ids['course']));
    }

    public function test_direct_deletes_can_no_longer_destroy_history(): void
    {
        $this->migrateProposal();
        $before = $this->snapshot();

        $this->assertDeletionBlocked('users', $this->ids['student']);
        $this->assertDeletionBlocked('users', $this->ids['instructor']);
        $this->assertDeletionBlocked('courses', $this->ids['course']);
        $this->assertDeletionBlocked('payments', $this->ids['payment']);
        $this->assertDeletionBlocked('assignments', $this->ids['assignment']);
        $this->assertDeletionBlocked('submissions', $this->ids['submission']);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_deleting_a_course_keeps_messages_and_is_refused_while_it_has_announcements(): void
    {
        $this->migrateProposal();
        $admin = $this->makeUser('admin');

        $announced = $this->makeCourse();
        DB::table('announcements')->insert([
            'id' => (string) Str::uuid(), 'course_id' => (string) $announced->id,
            'author_id' => $admin->id, 'title' => 'Notice', 'content' => 'Body',
        ]);
        $this->assertDeletionBlocked('courses', $announced->id);

        $discussed = $this->makeCourse();
        $messageId = (string) Str::uuid();
        DB::table('messages')->insert([
            'id' => $messageId, 'course_id' => (string) $discussed->id, 'sender_id' => $admin->id,
            'recipient_id' => $this->ids['student'], 'subject' => 'Kept', 'content' => 'Body',
        ]);
        // A course's instructor assignments are deleted with it, as CourseController@destroy does (#37).
        DB::table('course_instructors')->where('course_id', $discussed->id)->delete();
        DB::table('courses')->where('id', $discussed->id)->delete();

        $this->assertDatabaseHas('messages', ['id' => $messageId, 'course_id' => null, 'subject' => 'Kept']);
    }

    public function test_the_application_can_still_delete_records_without_history(): void
    {
        $this->migrateProposal();
        $admin = $this->makeUser('admin');
        $instructor = $this->makeUser('instructor');
        $course = $this->makeCourse($instructor);
        $assignment = $this->makeAssignment($course, $instructor);

        $this->withBearer($admin)->deleteJson("/api/assignments/{$assignment->id}")->assertOk();
        $this->withBearer($admin)->deleteJson("/api/courses/{$course->id}")->assertOk();
        $this->withBearer($admin)->deleteJson("/api/users/{$instructor->id}")->assertOk();
        $this->withBearer($admin)->deleteJson("/api/users/{$this->ids['student']}")->assertStatus(409);
    }

    public function test_it_rolls_back_without_losing_rows_and_can_be_reapplied(): void
    {
        $before = $this->snapshot();
        $this->migrateProposal();

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => self::PATH, '--force' => true]));

        $this->assertSame($before, $this->snapshot());
        $this->assertSame('cascade', $this->deleteRule('payments', 'student_id'));
        $this->assertSame('set null', $this->deleteRule('enrollments', 'payment_id'));
        $this->assertSame(0, $this->migrateProposal());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_orphaned_rows_stop_it_before_anything_changes(): void
    {
        DB::statement('PRAGMA foreign_keys = 0');
        DB::table('grades')->update(['graded_by' => 999999]);
        DB::statement('PRAGMA foreign_keys = 1');
        $before = $this->snapshot();

        try {
            $this->migrateProposal();
            $this->fail('The migration should have stopped.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('grades.graded_by', $exception->getMessage());
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertSame('cascade', $this->deleteRule('payments', 'student_id'));
    }

    public function test_it_refuses_to_run_inside_a_transaction_on_sqlite(): void
    {
        $before = $this->snapshot();
        DB::beginTransaction();

        try {
            $this->migrateProposal();
            $this->fail('The migration should have refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('outside a transaction', $exception->getMessage());
        } finally {
            DB::rollBack();
        }

        $this->assertSame($before, $this->snapshot());
    }
}
