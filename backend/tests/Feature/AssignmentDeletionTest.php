<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Grade;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class AssignmentDeletionTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $instructor;

    private Assignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->instructor = $this->makeUser('instructor');
        $this->assignment = $this->makeAssignment($this->makeCourse($this->instructor), $this->instructor);
    }

    private function submitAndGrade(): string
    {
        $submission = $this->makeSubmission($this->assignment, $this->makeUser());
        Grade::create([
            'submission_id' => $submission->id,
            'score' => 88,
            'feedback' => 'Well done',
            'graded_by' => $this->instructor->id,
        ]);
        DB::table('submission_files')->insert([
            'id' => (string) Str::uuid(),
            'submission_id' => $submission->id,
            'storage_path' => 'submissions/work.pdf',
            'original_name' => 'work.pdf',
        ]);

        return (string) $submission->id;
    }

    public function test_an_assignment_with_graded_work_cannot_be_deleted(): void
    {
        $submissionId = $this->submitAndGrade();

        foreach ([$this->instructor, $this->makeUser('admin')] as $user) {
            $this->withBearer($user)->deleteJson("/api/assignments/{$this->assignment->id}")
                ->assertStatus(409)
                ->assertJsonPath('code', 'ASSIGNMENT_HAS_SUBMISSIONS')
                ->assertJsonPath('records.submissions', 1)
                ->assertJsonPath('records.grades', 1)
                ->assertJsonPath('records.files', 1);
        }

        $this->assertDatabaseHas('assignments', ['id' => $this->assignment->id]);
        $this->assertDatabaseHas('submissions', ['id' => $submissionId, 'body' => 'Private student work']);
        $this->assertDatabaseHas('grades', ['submission_id' => $submissionId, 'feedback' => 'Well done']);
        $this->assertDatabaseHas('submission_files', ['submission_id' => $submissionId]);

        // The history is still readable afterwards.
        $this->withBearer($this->instructor)->getJson("/api/assignments/{$this->assignment->id}/submissions")
            ->assertOk()
            ->assertJsonPath('0.grade.feedback', 'Well done');
    }

    public function test_an_ungraded_submission_also_blocks_deletion(): void
    {
        $this->makeSubmission($this->assignment, $this->makeUser());

        $this->withBearer($this->instructor)->deleteJson("/api/assignments/{$this->assignment->id}")
            ->assertStatus(409)
            ->assertJsonPath('records.grades', 0);

        $this->assertDatabaseCount('submissions', 1);
    }

    public function test_the_course_instructor_and_an_administrator_can_delete_an_assignment_without_submissions(): void
    {
        $second = $this->makeAssignment($this->assignment->course, $this->instructor);

        $this->withBearer($this->instructor)->deleteJson("/api/assignments/{$this->assignment->id}")->assertOk();
        $this->withBearer($this->makeUser('admin'))->deleteJson("/api/assignments/{$second->id}")->assertOk();

        $this->assertDatabaseCount('assignments', 0);
    }

    public function test_unauthorized_users_are_refused_without_learning_about_records(): void
    {
        $this->submitAndGrade();

        foreach (['student', 'instructor'] as $role) {
            $this->withBearer($this->makeUser($role))->deleteJson("/api/assignments/{$this->assignment->id}")
                ->assertForbidden()
                ->assertJsonMissingPath('records');
        }

        $this->asGuest()->deleteJson("/api/assignments/{$this->assignment->id}")->assertUnauthorized();
        $this->assertDatabaseCount('assignments', 1);
    }
}
