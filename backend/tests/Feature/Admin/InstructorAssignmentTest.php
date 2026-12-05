<?php

namespace Tests\Feature\Admin;

use App\Models\Course;
use App\Models\CourseInstructor;
use App\Models\SecurityAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * #37: administrators assign instructors to courses for a period. Access to a course comes only
 * from a current assignment, so assigning, ending and re-dating take effect immediately.
 */
class InstructorAssignmentTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $admin;

    private User $instructor;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->makeUser('admin');
        $this->instructor = $this->makeUser('instructor', ['name' => 'Efua Darko']);
        // Created by an administrator, so it starts with no instructor assignment.
        $this->course = $this->makeCourse($this->admin);
    }

    private function assign(array $overrides = [], ?Course $course = null)
    {
        return $this->withBearer($this->admin)->postJson('/api/admin/courses/' . ($course ?? $this->course)->id . '/instructors', array_merge([
            'instructor_id' => $this->instructor->id,
            'starts_on' => now()->toDateString(),
        ], $overrides));
    }

    /** Whether the instructor may change the course: the teaching permission (#37). */
    private function canTeach(?User $instructor = null): bool
    {
        $status = $this->withBearer($instructor ?? $this->instructor)
            ->putJson("/api/courses/{$this->course->id}", ['title' => 'Edited ' . uniqid()])
            ->status();

        return $status === 200;
    }

    // Assigning

    public function test_assigning_an_instructor_gives_them_the_course(): void
    {
        $this->assertFalse($this->canTeach(), 'Not assigned yet.');

        $this->assign(['role' => 'lead', 'reason' => 'Covers the September cohort'])
            ->assertCreated()
            ->assertJsonPath('data.instructor.id', $this->instructor->id)
            ->assertJsonPath('data.instructor.name', 'Efua Darko')
            ->assertJsonPath('data.role', 'lead')
            ->assertJsonPath('data.starts_on', now()->toDateString())
            ->assertJsonPath('data.ends_on', null)
            ->assertJsonPath('data.status', 'current')
            ->assertJsonPath('data.assigned_by.id', $this->admin->id);

        $this->assertTrue($this->canTeach());
    }

    public function test_one_course_can_have_several_instructors(): void
    {
        $assistant = $this->makeUser('instructor');

        $this->assign()->assertCreated();
        $this->assign(['instructor_id' => $assistant->id, 'role' => 'assistant'])->assertCreated();

        $this->assertTrue($this->canTeach());
        $this->assertTrue($this->canTeach($assistant));
        $this->assertSame(2, $this->course->currentInstructors()->count());
    }

    public function test_an_unassigned_instructor_is_refused(): void
    {
        $this->assign()->assertCreated();

        $this->assertFalse($this->canTeach($this->makeUser('instructor')));
    }

    // Ending

    public function test_ending_an_assignment_removes_access_at_once(): void
    {
        $id = $this->assign(['starts_on' => now()->subWeek()->toDateString()])->json('data.id');
        $this->assertTrue($this->canTeach());

        $this->withBearer($this->admin)->postJson("/api/admin/course-instructors/{$id}/end", ['reason' => 'Left the programme'])
            ->assertOk()
            ->assertJsonPath('data.status', 'ended')
            ->assertJsonPath('data.ends_on', now()->subDay()->toDateString());

        $this->assertFalse($this->canTeach());
        // Kept as history, never deleted.
        $this->assertDatabaseHas('course_instructors', ['id' => $id]);
    }

    public function test_an_assignment_ended_on_its_first_day_counts_as_cancelled(): void
    {
        // Ending stops access from today, so an assignment that started today covers no full day.
        $id = $this->assign()->json('data.id');

        $this->withBearer($this->admin)->postJson("/api/admin/course-instructors/{$id}/end")
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertFalse($this->canTeach());
    }

    public function test_ending_an_upcoming_assignment_cancels_it(): void
    {
        $id = $this->assign(['starts_on' => now()->addWeek()->toDateString()])->json('data.id');

        $this->withBearer($this->admin)->postJson("/api/admin/course-instructors/{$id}/end")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->travel(8)->days();
        $this->assertFalse($this->canTeach(), 'A cancelled assignment never gives access.');
    }

    public function test_an_ended_assignment_cannot_be_changed_or_ended_again(): void
    {
        $id = $this->assign()->json('data.id');
        $this->withBearer($this->admin)->postJson("/api/admin/course-instructors/{$id}/end")->assertOk();

        $this->withBearer($this->admin)->postJson("/api/admin/course-instructors/{$id}/end")
            ->assertStatus(409)->assertJsonPath('code', 'ASSIGNMENT_ENDED');
        $this->withBearer($this->admin)->putJson("/api/admin/course-instructors/{$id}", ['ends_on' => null])
            ->assertStatus(409)->assertJsonPath('code', 'ASSIGNMENT_ENDED');
    }

    // Periods

    public function test_the_period_is_stored_and_enforced(): void
    {
        $this->assign([
            'starts_on' => now()->addDays(3)->toDateString(),
            'ends_on' => now()->addDays(10)->toDateString(),
        ])->assertCreated()->assertJsonPath('data.status', 'upcoming');

        $this->assertFalse($this->canTeach(), 'Not before the start date.');

        $this->travel(3)->days();
        $this->assertTrue($this->canTeach(), 'From the start date.');

        $this->travel(7)->days();
        $this->assertTrue($this->canTeach(), 'Up to and including the end date.');

        $this->travel(1)->days();
        $this->assertFalse($this->canTeach(), 'Not after the end date.');
    }

    public function test_the_end_date_cannot_be_before_the_start_date(): void
    {
        $this->assign(['starts_on' => '2027-02-10', 'ends_on' => '2027-02-09'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_on');
    }

    public function test_an_instructor_cannot_hold_overlapping_periods_on_one_course(): void
    {
        $this->assign(['starts_on' => '2027-01-01', 'ends_on' => '2027-03-31'])->assertCreated();

        $this->assign(['starts_on' => '2027-03-01'])
            ->assertStatus(409)->assertJsonPath('code', 'ASSIGNMENT_OVERLAP');

        // A later, separate period is fine.
        $this->assign(['starts_on' => '2027-04-01', 'ends_on' => '2027-06-30'])->assertCreated();
    }

    public function test_the_end_of_a_current_assignment_can_be_set_and_cleared(): void
    {
        $id = $this->assign()->json('data.id');
        $endsOn = now()->addMonth()->toDateString();

        $this->withBearer($this->admin)->putJson("/api/admin/course-instructors/{$id}", ['ends_on' => $endsOn, 'role' => 'assistant'])
            ->assertOk()->assertJsonPath('data.ends_on', $endsOn)->assertJsonPath('data.role', 'assistant');
        $this->withBearer($this->admin)->putJson("/api/admin/course-instructors/{$id}", ['ends_on' => null])
            ->assertOk()->assertJsonPath('data.ends_on', null);
    }

    public function test_the_start_of_a_running_assignment_cannot_be_moved(): void
    {
        $id = $this->assign()->json('data.id');

        $this->withBearer($this->admin)->putJson("/api/admin/course-instructors/{$id}", ['starts_on' => now()->addDay()->toDateString()])
            ->assertStatus(409)->assertJsonPath('code', 'ASSIGNMENT_ALREADY_STARTED');
    }

    public function test_an_upcoming_assignment_can_be_moved(): void
    {
        $id = $this->assign(['starts_on' => now()->addWeek()->toDateString()])->json('data.id');
        $starts = now()->addDays(2)->toDateString();

        $this->withBearer($this->admin)->putJson("/api/admin/course-instructors/{$id}", ['starts_on' => $starts])
            ->assertOk()->assertJsonPath('data.starts_on', $starts);
    }

    // Who can be assigned

    public function test_only_instructor_accounts_can_be_assigned(): void
    {
        $this->assign(['instructor_id' => $this->makeUser('student')->id])
            ->assertUnprocessable()->assertJsonPath('code', 'NOT_AN_INSTRUCTOR');
        $this->assign(['instructor_id' => $this->makeUser('admin')->id])
            ->assertUnprocessable()->assertJsonPath('code', 'NOT_AN_INSTRUCTOR');
    }

    public function test_a_restricted_instructor_cannot_be_assigned(): void
    {
        $this->instructor->forceFill(['status' => 'deactivated'])->save();

        $this->assign()->assertStatus(409)->assertJsonPath('code', 'INSTRUCTOR_ACCOUNT_RESTRICTED');
    }

    public function test_the_picker_lists_assignable_instructors_only(): void
    {
        $restricted = $this->makeUser('instructor', ['status' => 'deactivated']);
        $this->makeUser('student');

        $ids = collect($this->withBearer($this->admin)->getJson('/api/admin/instructors')->assertOk()->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($this->instructor->id));
        $this->assertFalse($ids->contains($restricted->id));
        $this->assertSame(1, $ids->count());
    }

    // Audit

    public function test_every_change_is_audited(): void
    {
        $id = $this->assign(['reason' => 'Covers the September cohort', 'starts_on' => now()->subWeek()->toDateString()])->json('data.id');
        $this->withBearer($this->admin)->putJson("/api/admin/course-instructors/{$id}", ['role' => 'assistant']);
        $this->withBearer($this->admin)->postJson("/api/admin/course-instructors/{$id}/end", ['reason' => 'Left the programme']);

        $assigned = SecurityAuditLog::query()->where('event', 'course_instructor.assigned')->firstOrFail();
        $this->assertSame($this->admin->id, $assigned->actor_id);
        $this->assertSame($this->instructor->id, $assigned->subject_id);
        $this->assertSame('course_instructor', $assigned->target_type);
        $this->assertSame($id, $assigned->target_id);
        $this->assertSame('Covers the September cohort', $assigned->reason);
        $this->assertSame((string) $this->course->id, $assigned->context['course_id']);

        $updated = SecurityAuditLog::query()->where('event', 'course_instructor.updated')->firstOrFail();
        $this->assertSame('lead', $updated->context['before']['role']);
        $this->assertSame('assistant', $updated->context['after']['role']);

        $ended = SecurityAuditLog::query()->where('event', 'course_instructor.ended')->firstOrFail();
        $this->assertNull($ended->context['before']['ends_on']);
        $this->assertSame(now()->subDay()->toDateString(), $ended->context['after']['ends_on']);
        $this->assertSame('Left the programme', $ended->reason);
    }

    public function test_a_refused_change_is_not_audited(): void
    {
        $this->assign(['instructor_id' => $this->makeUser('student')->id])->assertUnprocessable();

        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'like', 'course_instructor.%')->count());
    }

    // Listing

    public function test_the_course_lists_past_present_and_future_assignments(): void
    {
        $ended = $this->assign(['starts_on' => now()->subMonths(3)->toDateString(), 'ends_on' => now()->subMonth()->toDateString()])->json('data.id');
        $current = $this->assign(['instructor_id' => $this->makeUser('instructor')->id])->json('data.id');
        $upcoming = $this->assign(['instructor_id' => $this->makeUser('instructor')->id, 'starts_on' => now()->addWeek()->toDateString()])->json('data.id');

        $rows = collect($this->withBearer($this->admin)->getJson("/api/admin/courses/{$this->course->id}/instructors")->assertOk()->json('data'))
            ->keyBy('id');

        $this->assertSame('ended', $rows[$ended]['status']);
        $this->assertSame('current', $rows[$current]['status']);
        $this->assertSame('upcoming', $rows[$upcoming]['status']);
    }

    public function test_the_admin_course_list_shows_current_instructors_and_their_period(): void
    {
        $this->assign(['ends_on' => '2099-12-18']);

        $course = collect($this->withBearer($this->admin)->getJson('/api/admin/courses')->assertOk()->json())
            ->firstWhere('id', (string) $this->course->id);

        $this->assertSame($this->instructor->id, $course['current_instructors'][0]['id']);
        $this->assertSame('2099-12-18', substr($course['current_instructors'][0]['pivot']['ends_on'], 0, 10));
    }

    // Course creation and deletion

    public function test_an_instructor_who_creates_a_course_leads_it(): void
    {
        $course = $this->makeCourse($this->instructor);

        $assignment = CourseInstructor::query()->where('course_id', $course->id)->sole();
        $this->assertSame($this->instructor->id, $assignment->instructor_id);
        $this->assertSame('lead', $assignment->role);
        $this->assertSame('current', $assignment->status());
    }

    public function test_deleting_a_course_removes_its_assignments_and_records_them(): void
    {
        $this->assign();

        $this->withBearer($this->admin)->deleteJson("/api/courses/{$this->course->id}")->assertOk();

        $this->assertDatabaseMissing('course_instructors', ['course_id' => $this->course->id]);
        $log = SecurityAuditLog::query()->where('event', 'course.deleted')->firstOrFail();
        $this->assertSame($this->instructor->id, $log->context['before']['instructor_assignments'][0]['instructor_id']);
    }

    // Who may manage assignments

    public function test_only_administrators_manage_assignments(): void
    {
        $id = $this->assign()->json('data.id');
        $base = "/api/admin/courses/{$this->course->id}/instructors";

        foreach ([$this->instructor, $this->makeUser('student')] as $user) {
            $this->withBearer($user)->getJson('/api/admin/instructors')->assertForbidden();
            $this->withBearer($user)->getJson($base)->assertForbidden();
            $this->withBearer($user)->postJson($base, ['instructor_id' => $user->id, 'starts_on' => now()->toDateString()])->assertForbidden();
            $this->withBearer($user)->putJson("/api/admin/course-instructors/{$id}", ['ends_on' => null])->assertForbidden();
            $this->withBearer($user)->postJson("/api/admin/course-instructors/{$id}/end")->assertForbidden();
        }

        $this->asGuest()->getJson($base)->assertUnauthorized();
        $this->assertSame('current', CourseInstructor::query()->findOrFail($id)->status(), 'Nothing was changed.');
    }

    public function test_the_course_and_instructor_of_an_assignment_cannot_be_changed(): void
    {
        $id = $this->assign()->json('data.id');

        $this->withBearer($this->admin)->putJson("/api/admin/course-instructors/{$id}", ['instructor_id' => $this->makeUser('instructor')->id])
            ->assertUnprocessable()->assertJsonValidationErrors('instructor_id');
    }
}
