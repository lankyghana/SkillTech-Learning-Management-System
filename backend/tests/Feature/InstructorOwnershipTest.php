<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class InstructorOwnershipTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private $owner;

    private $intruder;

    private $course;

    private $assignment;

    private $submission;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->makeUser('instructor');
        $this->intruder = $this->makeUser('instructor');
        $this->course = $this->makeCourse($this->owner);
        $this->assignment = $this->makeAssignment($this->course, $this->owner);
        $this->submission = $this->makeSubmission($this->assignment, $this->makeUser());
    }

    public function test_other_instructor_cannot_read_assignment_or_submissions(): void
    {
        $id = $this->assignment->id;

        $this->withBearer($this->intruder)->getJson("/api/assignments/{$id}")->assertForbidden();
        $this->withBearer($this->intruder)->getJson("/api/assignments/{$id}/submissions")
            ->assertForbidden()
            ->assertDontSee('Private student work');
    }

    public function test_listing_only_returns_the_instructors_own_courses(): void
    {
        $this->withBearer($this->intruder)->getJson('/api/assignments')->assertOk()->assertExactJson([]);
        $this->withBearer($this->intruder)->getJson("/api/assignments?course_id={$this->course->id}")
            ->assertOk()->assertExactJson([]);

        $this->withBearer($this->owner)->getJson('/api/assignments')
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $this->assignment->id);
    }

    public function test_other_instructor_cannot_grade(): void
    {
        $this->withBearer($this->intruder)
            ->postJson("/api/submissions/{$this->submission->id}/grade", ['score' => 1])
            ->assertForbidden();

        $this->assertDatabaseCount('grades', 0);
    }

    public function test_other_instructor_cannot_overwrite_an_existing_grade(): void
    {
        $url = "/api/submissions/{$this->submission->id}/grade";
        $this->withBearer($this->owner)->postJson($url, ['score' => 90])->assertOk();

        $this->withBearer($this->intruder)->postJson($url, ['score' => 0])->assertForbidden();

        $this->assertDatabaseHas('grades', ['score' => 90, 'graded_by' => $this->owner->id]);
    }

    public function test_instructor_cannot_create_or_move_assignments_into_another_course(): void
    {
        $this->withBearer($this->intruder)
            ->postJson('/api/assignments', ['title' => 'Injected', 'course_id' => (string) $this->course->id])
            ->assertForbidden();
        $this->assertDatabaseMissing('assignments', ['title' => 'Injected']);

        $own = $this->makeAssignment($this->makeCourse($this->intruder), $this->intruder);
        $this->withBearer($this->intruder)
            ->putJson("/api/assignments/{$own->id}", ['course_id' => (string) $this->course->id])
            ->assertForbidden();
        $this->assertDatabaseMissing('assignments', ['id' => $own->id, 'course_id' => $this->course->id]);
    }

    public function test_instructor_loses_access_after_the_course_is_reassigned(): void
    {
        // Reassignment is done with assignments (#37): the owner's ends, the new instructor's starts.
        $this->course->instructorAssignments()->where('instructor_id', $this->owner->id)
            ->update(['ends_on' => now()->subDay()->toDateString()]);
        $this->course->instructorAssignments()->create([
            'instructor_id' => $this->intruder->id,
            'starts_on' => now()->toDateString(),
        ]);
        $id = $this->assignment->id;

        $this->withBearer($this->owner)->getJson("/api/assignments/{$id}/submissions")->assertForbidden();
        $this->withBearer($this->owner)->putJson("/api/assignments/{$id}", ['title' => 'x'])->assertForbidden();
        $this->withBearer($this->owner)->deleteJson("/api/assignments/{$id}")->assertForbidden();

        // The new instructor takes over, including work someone else created.
        $this->withBearer($this->intruder)->getJson("/api/assignments/{$id}/submissions")->assertOk();
        $this->withBearer($this->intruder)->putJson("/api/assignments/{$id}", ['title' => 'x'])->assertOk();
    }

    public function test_course_instructor_can_edit_and_delete_an_assignment_created_by_an_administrator(): void
    {
        $assignment = $this->makeAssignment($this->course, $this->makeUser('admin'));
        $url = "/api/assignments/{$assignment->id}";

        $this->withBearer($this->intruder)->putJson($url, ['title' => 'x'])->assertForbidden();
        $this->withBearer($this->intruder)->deleteJson($url)->assertForbidden();

        $this->withBearer($this->owner)->putJson($url, ['title' => 'Taken over'])->assertOk();
        $this->withBearer($this->owner)->deleteJson($url)->assertOk();
        $this->assertDatabaseMissing('assignments', ['id' => $assignment->id]);
    }

    public function test_assignment_without_a_course_is_private_to_its_creator(): void
    {
        $orphan = $this->makeAssignment(null, $this->owner);

        $this->withBearer($this->owner)->getJson("/api/assignments/{$orphan->id}")->assertOk();
        $this->withBearer($this->intruder)->getJson("/api/assignments/{$orphan->id}")->assertForbidden();
        $this->withBearer($this->owner)->postJson('/api/assignments', ['title' => 'No course'])->assertCreated();
    }

    public function test_owner_and_admin_keep_full_access(): void
    {
        foreach ([$this->owner, $this->makeUser('admin')] as $user) {
            $this->withBearer($user)->getJson("/api/assignments/{$this->assignment->id}")->assertOk();
            $this->withBearer($user)->getJson("/api/assignments/{$this->assignment->id}/submissions")
                ->assertOk()->assertSee('Private student work');
            $this->withBearer($user)->postJson("/api/submissions/{$this->submission->id}/grade", ['score' => 75])
                ->assertOk();
            $this->withBearer($user)->putJson("/api/assignments/{$this->assignment->id}", ['title' => 'Renamed'])
                ->assertOk();
        }
    }

    public function test_students_cannot_use_instructor_endpoints(): void
    {
        $student = $this->makeUser();

        $this->withBearer($student)->getJson("/api/assignments/{$this->assignment->id}/submissions")->assertForbidden();
        $this->withBearer($student)->postJson("/api/submissions/{$this->submission->id}/grade", ['score' => 100])->assertForbidden();
    }
}
