<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Api\CourseController;
use App\Models\Course;
use App\Models\SecurityAuditLog;
use Illuminate\Support\Facades\DB;

/**
 * Administrative course management (#35, ADM-11): authority over every course, explicit
 * publication, and what publishing and unpublishing do for students. Rules: docs/COURSE_MANAGEMENT.md.
 */
class AdminCourseManagementTest extends AdminTestCase
{
    private function draft(array $overrides = []): Course
    {
        return $this->priced(array_merge(['status' => 'draft', 'published' => false], $overrides));
    }

    private function entries(string $event): int
    {
        return SecurityAuditLog::query()->where('event', $event)->count();
    }

    /** @return list<string> the ids of the courses the catalogue shows to this caller */
    private function catalogue(?object $as = null): array
    {
        $request = $as ? $this->withBearer($as) : $this->asGuest();

        return array_map('strval', array_column($request->getJson('/api/courses')->assertOk()->json(), 'id'));
    }

    public function test_there_is_no_featured_courses_endpoint(): void
    {
        // It queried a column that no migration creates and nothing ever called it (#185). The
        // catalogue picks its own highlighted course, so the path now reads as an unknown course.
        $this->asGuest()->getJson('/api/courses/featured')->assertNotFound();
        $this->assertFalse(method_exists(CourseController::class, 'featured'));
    }

    // ---- Authority over every course ------------------------------------------------------

    public function test_an_administrator_manages_a_course_they_are_not_assigned_to(): void
    {
        $owner = $this->makeUser('instructor');
        $course = $this->draft(['instructor_id' => $owner->id, 'title' => 'Original']);
        $this->assertNotSame($this->admin->id, (int) $course->instructor_id, 'The administrator did not create it.');
        $this->assertSame(0, $course->instructorAssignments()->where('instructor_id', $this->admin->id)->count(), 'Nor are they assigned to it.');

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['title' => 'Renamed by admin', 'price_minor' => 250000])->assertOk();
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'published'])->assertOk();
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'draft'])->assertOk();
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'archived'])->assertOk();

        $this->assertSame(['Renamed by admin', 2500.0, 'archived', false], [
            $course->fresh()->title, (float) $course->fresh()->price, $course->fresh()->status, (bool) $course->fresh()->published,
        ]);
    }

    public function test_an_administrator_reads_every_course_whatever_its_state(): void
    {
        $draft = $this->draft();
        $archived = $this->priced(['status' => 'archived', 'published' => false]);
        $live = $this->priced();

        $ids = array_map('strval', array_column($this->asAdmin()->getJson('/api/admin/courses')->assertOk()->json(), 'id'));
        $this->assertEqualsCanonicalizing([(string) $draft->id, (string) $archived->id, (string) $live->id], $ids);

        $only = $this->asAdmin()->getJson('/api/admin/courses?status=draft')->assertOk()->json();
        $this->assertSame([(string) $draft->id], array_map('strval', array_column($only, 'id')));

        $this->asAdmin()->getJson("/api/admin/courses/{$draft->id}")->assertOk()->assertJsonPath('status', 'draft');
    }

    public function test_an_administrator_creates_a_course_published_or_as_a_draft(): void
    {
        $body = ['title' => 'Admin made', 'description' => 'Text', 'start_date' => now()->addWeek()->toDateString(), 'price_minor' => 10000];

        $draft = $this->asAdmin()->postJson('/api/courses', $body)->assertCreated();
        $live = $this->asAdmin()->postJson('/api/courses', array_merge($body, ['title' => 'Admin live', 'status' => 'published']))->assertCreated();

        $this->assertSame(['draft', false], [$draft->json('status'), $draft->json('published')]);
        $this->assertSame(['published', true], [$live->json('status'), $live->json('published')]);
    }

    public function test_only_an_administrator_may_publish_or_delete(): void
    {
        $instructor = $this->makeUser('instructor');
        $course = $this->draft(['instructor_id' => $instructor->id]);

        $this->withBearer($instructor)->putJson("/api/courses/{$course->id}", ['published' => true])
            ->assertForbidden()->assertJsonPath('code', 'ADMIN_ONLY_FIELDS');
        $this->withBearer($instructor)->deleteJson("/api/courses/{$course->id}")->assertForbidden();

        $this->assertFalse((bool) $course->fresh()->published);
    }

    // ---- Publication is explicit ----------------------------------------------------------

    public function test_status_and_published_that_disagree_are_refused_and_nothing_changes(): void
    {
        $course = $this->draft();

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'draft', 'published' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'archived', 'published' => true])->assertUnprocessable();
        $this->asAdmin()->postJson('/api/courses', [
            'title' => 'Mixed', 'description' => 'Text', 'start_date' => now()->addWeek()->toDateString(),
            'status' => 'draft', 'published' => true,
        ])->assertUnprocessable();

        $this->assertSame(['draft', false], [$course->fresh()->status, (bool) $course->fresh()->published]);
        $this->assertSame(0, Course::query()->where('title', 'Mixed')->count());
    }

    public function test_status_and_published_that_agree_are_accepted(): void
    {
        $course = $this->draft();

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'published', 'published' => true])->assertOk();
        $this->assertTrue((bool) $course->fresh()->published);

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'archived', 'published' => false])->assertOk();
        $this->assertSame('archived', $course->fresh()->status);
    }

    public function test_either_field_alone_still_keeps_both_in_step(): void
    {
        $course = $this->draft();

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['published' => true])->assertOk();
        $this->assertSame(['published', true], [$course->fresh()->status, (bool) $course->fresh()->published]);

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'draft'])->assertOk();
        $this->assertSame(['draft', false], [$course->fresh()->status, (bool) $course->fresh()->published]);
    }

    // ---- What publishing does for students ------------------------------------------------

    public function test_publishing_puts_a_course_in_the_catalogue_and_unpublishing_takes_it_out(): void
    {
        $student = $this->makeUser('student');
        $course = $this->draft();
        $id = (string) $course->id;

        $this->assertNotContains($id, $this->catalogue());
        $this->assertNotContains($id, $this->catalogue($student));
        $slug = (string) $course->fresh()->slug;
        $this->asGuest()->getJson("/api/courses/{$slug}")->assertNotFound();
        $this->withBearer($student)->getJson("/api/courses/{$slug}")->assertNotFound();

        $this->asAdmin()->putJson("/api/courses/{$id}", ['status' => 'published'])->assertOk();

        $this->assertContains($id, $this->catalogue());
        $this->assertContains($id, $this->catalogue($student));
        $this->asGuest()->getJson("/api/courses/{$slug}")->assertOk();

        $this->asAdmin()->putJson("/api/courses/{$id}", ['status' => 'draft'])->assertOk();

        $this->assertNotContains($id, $this->catalogue());
        $this->assertNotContains($id, $this->catalogue($student));
        $this->asGuest()->getJson("/api/courses/{$slug}")->assertNotFound();
        $this->assertNotContains($id, array_column($this->asGuest()->getJson('/api/courses?enrollable=true')->json(), 'id'));
    }

    public function test_an_archived_course_is_not_in_the_catalogue_either(): void
    {
        $course = $this->priced();
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'archived'])->assertOk();

        $this->assertNotContains((string) $course->id, $this->catalogue());
    }

    public function test_unpublishing_keeps_every_enrolment_payment_and_the_enrolled_students_access(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced(['start_date' => now()->subDay()]);
        $enrollmentId = $this->enrolment($student, $course);
        $this->paid($student, $course, 400);

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'draft'])->assertOk();

        $this->assertSame(1, DB::table('enrollments')->where('id', $enrollmentId)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('payments')->where('course_id', $course->id)->where('status', 'successful')->count());

        // The student keeps what they enrolled in and can still read what they owe and have paid.
        $mine = $this->withBearer($student)->getJson('/api/student/courses')->assertOk()->json();
        $this->assertSame([(string) $course->id], array_map('strval', array_column($mine, 'id')));
        $this->withBearer($student)->getJson("/api/student/courses/{$course->id}/dashboard")->assertOk();
        $this->withBearer($student)->getJson('/api/student/payments')->assertOk();
        $this->assertNotContains((string) $course->id, $this->catalogue($student), 'But it is no longer offered.');
    }

    public function test_an_unpublished_course_cannot_be_bought_or_enrolled_in(): void
    {
        $student = $this->makeUser('student');
        $course = $this->draft();

        $this->asAdmin()->postJson('/api/enrollments', [
            'student_id' => $student->id, 'course_id' => (string) $course->id, 'reason' => 'Registered at the office',
        ])->assertUnprocessable()->assertJsonPath('code', 'COURSE_NOT_AVAILABLE');
        $this->assertSame(0, DB::table('enrollments')->where('course_id', $course->id)->count());
    }

    /**
     * Current behaviour, pinned and documented (docs/COURSE_MANAGEMENT.md): while a course is
     * unpublished nothing can be paid for it, even by a student who is enrolled. Whether that should
     * change is an open decision; if it does, this test is the one to change.
     */
    public function test_an_unpublished_course_cannot_be_paid_for_by_a_student_who_is_enrolled_in_it(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced(['start_date' => now()->subDay()]);
        $this->enrolment($student, $course);
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'draft'])->assertOk();

        $this->withBearer($student)->postJson('/api/payments/initiate', ['course_id' => (string) $course->id, 'payment_type' => 'balance'])
            ->assertUnprocessable()->assertJsonPath('message', 'Course is not available for enrollment.');
        $this->assertSame(0, DB::table('payments')->where('course_id', $course->id)->count());
    }

    public function test_publishing_again_after_unpublishing_restores_the_catalogue_entry_and_enrolments_are_untouched(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $this->enrolment($student, $course);

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'draft'])->assertOk();
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'published'])->assertOk();

        $this->assertContains((string) $course->id, $this->catalogue());
        $this->assertSame(1, DB::table('enrollments')->where('course_id', $course->id)->count());
    }

    // ---- The start-date override ----------------------------------------------------------

    public function test_an_administrator_can_set_a_start_date_in_the_past_and_edit_a_course_that_has_started(): void
    {
        $course = $this->priced(['start_date' => now()->subWeek()]);
        $earlier = now()->subMonth()->startOfDay();

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['start_date' => $earlier->toDateString()])->assertOk();

        $this->assertSame($earlier->toDateString(), $course->fresh()->start_date->toDateString());
    }

    public function test_an_assigned_instructor_cannot_use_the_override(): void
    {
        $instructor = $this->makeUser('instructor');
        $started = $this->priced(['instructor_id' => $instructor->id, 'start_date' => now()->subWeek()]);
        $upcoming = $this->priced(['instructor_id' => $instructor->id, 'start_date' => now()->addMonth()]);

        // The start date is a schedule decision: refused outright for an instructor (#67).
        $this->withBearer($instructor)->putJson("/api/courses/{$started->id}", ['start_date' => now()->addMonths(2)->toDateString()])->assertForbidden();
        $this->withBearer($instructor)->putJson("/api/courses/{$upcoming->id}", ['start_date' => now()->subDay()->toDateString()])->assertForbidden();
    }

    public function test_creating_a_course_still_needs_a_future_start_date_for_everyone(): void
    {
        $this->asAdmin()->postJson('/api/courses', [
            'title' => 'Backdated', 'description' => 'Text', 'start_date' => now()->subDay()->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('start_date');
    }

    // ---- Audit ----------------------------------------------------------------------------

    public function test_each_management_action_on_someone_elses_course_is_recorded_against_the_administrator(): void
    {
        $course = $this->draft(['instructor_id' => $this->makeUser('instructor')->id]);

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['title' => 'Retitled'])->assertOk();
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'published'])->assertOk();
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'draft'])->assertOk();
        $this->asAdmin()->deleteJson("/api/courses/{$course->id}")->assertOk();

        foreach (['course.updated', 'course.published', 'course.unpublished', 'course.deleted'] as $event) {
            $entry = SecurityAuditLog::query()->where('event', $event)->firstOrFail();
            $this->assertSame($this->admin->id, (int) $entry->actor_id, $event);
            $this->assertSame(['course', (string) $course->id], [$entry->target_type, (string) $entry->target_id], $event);
        }
    }

    public function test_a_refused_change_leaves_no_audit_entry(): void
    {
        $course = $this->draft();
        $before = SecurityAuditLog::query()->count();

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['status' => 'draft', 'published' => true])->assertUnprocessable();

        $this->assertSame($before, SecurityAuditLog::query()->count());
    }
}
