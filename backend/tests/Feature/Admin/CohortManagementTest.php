<?php

namespace Tests\Feature\Admin;

use App\Models\Cohort;
use App\Models\Course;
use App\Models\SecurityAuditLog;
use App\Services\Admin\CohortAdministration;
use App\Support\Admin\Refused;
use Illuminate\Support\Facades\DB;

/** Cohort management (#34): lifecycle, associations, and what must stay untouched. */
class CohortManagementTest extends AdminTestCase
{
    private function cohort(array $overrides = []): string
    {
        return $this->asAdmin()->postJson('/api/admin/cohorts', array_merge([
            'code' => 'C-' . fake()->unique()->numberBetween(1000, 999999),
            'name' => 'January intake',
            'starts_on' => '2027-01-11',
            'ends_on' => '2027-04-30',
        ], $overrides))->assertCreated()->json('data.id');
    }

    private function offering(Course ...$courses): string
    {
        $id = $this->cohort();
        foreach ($courses as $course) {
            $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/courses", ['course_id' => $course->id])->assertCreated();
        }

        return $id;
    }

    private function join(string $cohortId, array $enrollmentIds)
    {
        return $this->asAdmin()->postJson("/api/admin/cohorts/{$cohortId}/enrollments", ['enrollment_ids' => $enrollmentIds, 'reason' => 'Joined this intake']);
    }

    private function event(string $event): SecurityAuditLog
    {
        return SecurityAuditLog::query()->where('event', $event)->latest('id')->firstOrFail();
    }

    /** The enrolment and payment rows as stored, apart from what joining a cohort may change. */
    private function records(): array
    {
        return [
            DB::table('enrollments')->orderBy('id')->get()->map(fn ($row) => array_diff_key((array) $row, ['cohort_id' => 0, 'updated_at' => 0]))->all(),
            DB::table('payments')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            DB::table('student_installments')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }

    public function test_a_new_cohort_is_a_draft_with_its_code_in_upper_case_and_is_audited(): void
    {
        $response = $this->asAdmin()->postJson('/api/admin/cohorts', [
            'code' => ' 2027-jan-web ', 'name' => 'January web', 'description' => 'Evening intake', 'starts_on' => '2027-01-11',
        ])->assertCreated();

        $response->assertJsonPath('data.code', '2027-JAN-WEB')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.ends_on', null)
            ->assertJsonPath('data.courses', [])
            ->assertJsonPath('data.enrollments_count', 0);

        $log = $this->event('cohort.created');
        $this->assertSame([$this->admin->id, $response->json('data.id')], [$log->actor_id, $log->target_id]);
        $this->assertSame('2027-JAN-WEB', $log->context['after']['code']);
    }

    public function test_invalid_cohorts_are_refused(): void
    {
        $this->asAdmin()->postJson('/api/admin/cohorts', [])->assertUnprocessable()->assertJsonValidationErrors(['code', 'name', 'starts_on']);
        $this->asAdmin()->postJson('/api/admin/cohorts', [
            'code' => 'has a space', 'name' => str_repeat('n', 256), 'starts_on' => '11/01/2027', 'status' => 'active', 'archived_at' => '2027-01-01',
        ])->assertUnprocessable()->assertJsonValidationErrors(['code', 'name', 'starts_on', 'status', 'archived_at']);
        $this->asAdmin()->postJson('/api/admin/cohorts', ['code' => 'A', 'name' => 'A', 'starts_on' => '2027-02-01', 'ends_on' => '2027-01-31'])
            ->assertUnprocessable()->assertJsonValidationErrors(['ends_on']);

        $this->assertDatabaseCount('cohorts', 0);
    }

    public function test_a_code_can_be_used_by_one_cohort_only_however_it_is_typed(): void
    {
        $first = $this->cohort(['code' => 'WEB-1']);
        $second = $this->cohort(['code' => 'WEB-2']);

        $this->asAdmin()->postJson('/api/admin/cohorts', ['code' => 'web-1', 'name' => 'Copy', 'starts_on' => '2027-01-11'])
            ->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->asAdmin()->putJson("/api/admin/cohorts/{$second}", ['code' => 'Web-1'])->assertUnprocessable();
        // Keeping its own code is not a duplicate.
        $this->asAdmin()->putJson("/api/admin/cohorts/{$first}", ['code' => 'WEB-1', 'name' => 'Renamed'])->assertOk();
        $this->assertDatabaseCount('cohorts', 2);

        // Two requests can both pass the check above; the unique index then decides.
        try {
            app(CohortAdministration::class)->create($this->admin, ['code' => 'WEB-1', 'name' => 'Race', 'starts_on' => '2027-01-11']);
            $this->fail('A taken code was stored twice.');
        } catch (Refused $e) {
            $this->assertSame([409, 'DUPLICATE_COHORT_CODE'], [$e->status, $e->errorCode]);
        }
    }

    public function test_an_edit_changes_what_was_sent_and_records_only_that(): void
    {
        $id = $this->cohort(['code' => 'WEB-1']);

        $this->asAdmin()->putJson("/api/admin/cohorts/{$id}", ['name' => 'Spring intake', 'ends_on' => null])
            ->assertOk()
            ->assertJsonPath('data.name', 'Spring intake')
            ->assertJsonPath('data.ends_on', null)
            ->assertJsonPath('data.code', 'WEB-1')
            ->assertJsonPath('data.starts_on', '2027-01-11');

        $log = $this->event('cohort.updated');
        $this->assertSame(['name' => 'January intake', 'ends_on' => '2027-04-30'], $log->context['before']);
        $this->assertSame('Spring intake', $log->context['after']['name']);

        // The same values again change nothing and add no entry.
        $this->asAdmin()->putJson("/api/admin/cohorts/{$id}", ['name' => 'Spring intake'])->assertOk();
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'cohort.updated')->count());
    }

    public function test_one_date_sent_alone_is_checked_against_the_stored_one(): void
    {
        $id = $this->cohort();

        $this->asAdmin()->putJson("/api/admin/cohorts/{$id}", ['ends_on' => '2027-01-01'])
            ->assertUnprocessable()->assertJsonPath('code', 'INVALID_COHORT_PERIOD');
        $this->asAdmin()->putJson("/api/admin/cohorts/{$id}", ['starts_on' => '2027-05-01'])
            ->assertUnprocessable()->assertJsonPath('code', 'INVALID_COHORT_PERIOD');

        $this->assertSame(['2027-01-11', '2027-04-30'], [
            Cohort::query()->findOrFail($id)->starts_on->toDateString(), Cohort::query()->findOrFail($id)->ends_on->toDateString(),
        ]);
    }

    public function test_a_draft_is_activated_once_and_archived_with_a_reason(): void
    {
        $id = $this->cohort();

        $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/activate")->assertOk()->assertJsonPath('data.status', 'active');
        $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/activate")->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE');
        $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/archive")->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/archive", ['reason' => 'Intake finished'])
            ->assertOk()->assertJsonPath('data.status', 'archived');
        $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/archive", ['reason' => 'Again'])->assertStatus(409);

        $this->assertNotNull(Cohort::query()->findOrFail($id)->archived_at);
        $this->assertSame('active', $this->event('cohort.activated')->context['after']['status']);
        $this->assertSame('Intake finished', $this->event('cohort.archived')->reason);

        // A draft that will never run can be archived directly.
        $draft = $this->cohort();
        $this->asAdmin()->postJson("/api/admin/cohorts/{$draft}/archive", ['reason' => 'Cancelled'])->assertOk();
    }

    public function test_archived_cohorts_leave_the_default_list_but_can_still_be_read(): void
    {
        $draft = $this->cohort(['code' => 'DRAFT-1', 'name' => 'Draft one']);
        $active = $this->cohort(['code' => 'LIVE-1', 'name' => 'Live one']);
        $archived = $this->cohort(['code' => 'OLD-1', 'name' => 'Old one']);
        $this->asAdmin()->postJson("/api/admin/cohorts/{$active}/activate")->assertOk();
        $this->asAdmin()->postJson("/api/admin/cohorts/{$archived}/archive", ['reason' => 'Finished'])->assertOk();

        $ids = fn (string $query) => collect($this->asAdmin()->getJson("/api/admin/cohorts{$query}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $sorted = fn (string ...$expected) => collect($expected)->sort()->values()->all();

        $this->assertSame($sorted($draft, $active), $ids(''));
        $this->assertSame([$active], $ids('?status=active'));
        $this->assertSame([$draft], $ids('?status=draft'));
        $this->assertSame([$archived], $ids('?status=archived'));
        $this->assertSame($sorted($draft, $active, $archived), $ids('?status=all'));
        $this->assertSame([$archived], $ids('?status=all&search=old-1'));
        $this->assertSame([$active], $ids('?search=Live'));
        $this->assertSame([], $ids('?search=%25'));
        $this->asAdmin()->getJson('/api/admin/cohorts?status=deleted')->assertUnprocessable();
        $this->asAdmin()->getJson("/api/admin/cohorts/{$archived}")->assertOk()->assertJsonPath('data.code', 'OLD-1');
    }

    public function test_an_archived_cohort_keeps_everything_and_cannot_be_changed(): void
    {
        $course = $this->priced();
        $student = $this->makeUser();
        $enrolment = $this->enrolment($student, $course, ['amount_paid' => 400, 'balance_due' => 600]);
        $this->paid($student, $course, 400);
        $id = $this->offering($course);
        $this->join($id, [$enrolment])->assertCreated();
        $before = $this->records();

        $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/archive", ['reason' => 'Intake finished'])->assertOk();

        $other = $this->priced();
        $refused = [
            $this->asAdmin()->putJson("/api/admin/cohorts/{$id}", ['name' => 'Rewritten']),
            $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/courses", ['course_id' => $other->id]),
            $this->asAdmin()->deleteJson("/api/admin/cohorts/{$id}/courses/{$course->id}"),
            $this->join($id, [$this->enrolment($this->makeUser(), $course)]),
            $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/enrollments/{$enrolment}/remove", ['reason' => 'Tidy up']),
        ];
        foreach ($refused as $response) {
            $response->assertStatus(409)->assertJsonPath('code', 'COHORT_ARCHIVED');
        }
        $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/activate")->assertStatus(409);
        // There is no way to delete a cohort.
        $this->asAdmin()->deleteJson("/api/admin/cohorts/{$id}")->assertStatus(405);

        $this->asAdmin()->getJson("/api/admin/cohorts/{$id}")->assertOk()
            ->assertJsonPath('data.enrollments_count', 1)->assertJsonPath('data.courses.0.id', $course->id);
        $this->assertDatabaseHas('enrollments', ['id' => $enrolment, 'cohort_id' => $id]);
        // The one added to try joining the archived cohort is new; the member's rows are as they were.
        $member = fn (array $records) => collect($records[0])->firstWhere('id', $enrolment);
        $this->assertSame($member($before), $member($this->records()));
        $this->assertSame($before[1], $this->records()[1]);
    }

    public function test_courses_are_added_once_and_removed_only_while_no_enrolment_needs_them(): void
    {
        $course = $this->priced();
        $unused = $this->priced();
        $id = $this->offering($course, $unused);
        $this->assertSame([$unused->id, $unused->title], [
            $this->event('cohort.course_added')->context['course_id'], $this->event('cohort.course_added')->context['course_title'],
        ]);

        $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/courses", ['course_id' => $course->id])
            ->assertStatus(409)->assertJsonPath('code', 'ALREADY_IN_COHORT');
        $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/courses", ['course_id' => '00000000-0000-0000-0000-000000000000'])->assertUnprocessable();
        $this->assertSame(2, DB::table('cohort_course')->where('cohort_id', $id)->count());

        // A withdrawn enrolment is still history of this cohort.
        $this->join($id, [$this->enrolment($this->makeUser(), $course, ['status' => 'withdrawn'])])->assertCreated();
        $this->asAdmin()->deleteJson("/api/admin/cohorts/{$id}/courses/{$course->id}")
            ->assertStatus(409)->assertJsonPath('code', 'COHORT_COURSE_HAS_ENROLLMENTS')->assertJsonPath('enrollments_count', 1);

        $this->asAdmin()->deleteJson("/api/admin/cohorts/{$id}/courses/{$unused->id}")->assertOk()->assertJsonPath('data.courses_count', 1);
        $this->asAdmin()->deleteJson("/api/admin/cohorts/{$id}/courses/{$unused->id}")->assertNotFound()->assertJsonPath('code', 'NOT_IN_COHORT');
        $this->assertSame($unused->id, $this->event('cohort.course_removed')->context['course_id']);
        $this->assertDatabaseHas('courses', ['id' => $unused->id]);
    }

    public function test_enrolments_join_and_leave_without_anything_else_changing(): void
    {
        $course = $this->priced();
        $first = $this->makeUser();
        $second = $this->makeUser();
        $a = $this->enrolment($first, $course, ['amount_paid' => 400, 'balance_due' => 600]);
        $b = $this->enrolment($second, $course, ['status' => 'completed', 'completed_at' => now()]);
        $this->paid($first, $course, 400);
        $id = $this->offering($course);
        $before = $this->records();

        $this->join($id, [$a, $b])->assertCreated()->assertJsonPath('added', 2);

        $this->assertSame(2, DB::table('enrollments')->where('cohort_id', $id)->count());
        $this->assertSame($before, $this->records());
        $this->asAdmin()->getJson("/api/admin/cohorts/{$id}")->assertOk()
            ->assertJsonPath('data.enrollments_count', 2)->assertJsonPath('data.courses.0.enrollments_count', 2);
        $log = SecurityAuditLog::query()->where('event', 'enrollment.cohort_changed')->where('target_id', $a)->sole();
        $this->assertSame([$first->id, 'Joined this intake', $id], [$log->subject_id, $log->reason, $log->context['after']['cohort_id']]);

        $this->asAdmin()->getJson("/api/enrollments?cohort_id={$id}")->assertOk()
            ->assertJsonPath('total', 2)->assertJsonPath('data.0.cohort.id', $id);
        $this->asAdmin()->getJson('/api/enrollments?cohort_id=none')->assertOk()->assertJsonPath('total', 0);
        $this->asAdmin()->getJson('/api/enrollments?cohort_id=nonsense')->assertUnprocessable();

        $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/enrollments/{$a}/remove")->assertUnprocessable();
        $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/enrollments/{$a}/remove", ['reason' => 'Wrong intake'])->assertOk();
        $this->asAdmin()->postJson("/api/admin/cohorts/{$id}/enrollments/{$a}/remove", ['reason' => 'Wrong intake'])->assertNotFound();

        $this->assertDatabaseHas('enrollments', ['id' => $a, 'cohort_id' => null]);
        $this->assertDatabaseHas('enrollments', ['id' => $b, 'cohort_id' => $id]);
        $this->assertSame($before, $this->records());
        $this->asAdmin()->getJson('/api/enrollments?cohort_id=none')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.cohort', null);
    }

    public function test_an_enrolment_that_cannot_join_stops_the_whole_request(): void
    {
        $offered = $this->priced();
        $notOffered = $this->priced();
        $good = $this->enrolment($this->makeUser(), $offered);
        $wrongCourse = $this->enrolment($this->makeUser(), $notOffered);
        $taken = $this->enrolment($this->makeUser(), $offered);
        $id = $this->offering($offered);
        $elsewhere = $this->offering($offered);
        $this->join($elsewhere, [$taken])->assertCreated();

        $this->join($id, [$good, $wrongCourse])->assertUnprocessable()->assertJsonPath('code', 'COURSE_NOT_IN_COHORT')->assertJsonPath('enrollment_id', $wrongCourse);
        $this->join($id, [$good, $taken])->assertStatus(409)->assertJsonPath('code', 'ENROLLMENT_IN_ANOTHER_COHORT');
        $this->join($elsewhere, [$taken])->assertStatus(409)->assertJsonPath('code', 'ALREADY_IN_COHORT');
        $this->join($id, [$good, '00000000-0000-0000-0000-000000000000'])->assertUnprocessable()->assertJsonPath('code', 'ENROLLMENT_NOT_FOUND');
        $this->join($id, [$good, $good])->assertUnprocessable();
        $this->join($id, [])->assertUnprocessable();

        $this->assertDatabaseHas('enrollments', ['id' => $good, 'cohort_id' => null]);
        $this->assertDatabaseHas('enrollments', ['id' => $taken, 'cohort_id' => $elsewhere]);
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'enrollment.cohort_changed')->count());
    }

    public function test_only_administrators_can_see_or_change_cohorts(): void
    {
        $course = $this->priced();
        $id = $this->offering($course);
        $enrolment = $this->enrolment($this->makeUser(), $course);
        $requests = [
            ['getJson', '/api/admin/cohorts', []],
            ['getJson', "/api/admin/cohorts/{$id}", []],
            ['postJson', '/api/admin/cohorts', ['code' => 'X-1', 'name' => 'X', 'starts_on' => '2027-01-11']],
            ['putJson', "/api/admin/cohorts/{$id}", ['name' => 'Taken over']],
            ['postJson', "/api/admin/cohorts/{$id}/activate", []],
            ['postJson', "/api/admin/cohorts/{$id}/archive", ['reason' => 'No right to']],
            ['deleteJson', "/api/admin/cohorts/{$id}/courses/{$course->id}", []],
            ['postJson', "/api/admin/cohorts/{$id}/enrollments", ['enrollment_ids' => [$enrolment], 'reason' => 'No right to']],
        ];
        $audited = SecurityAuditLog::query()->where('event', 'like', 'cohort.%')->count();

        foreach (['student', 'instructor'] as $role) {
            $user = $this->makeUser($role);
            foreach ($requests as [$method, $url, $body]) {
                $this->withBearer($user)->{$method}($url, $body)->assertForbidden();
            }
        }
        foreach ($requests as [$method, $url, $body]) {
            $this->asGuest()->{$method}($url, $body)->assertUnauthorized();
        }

        $this->assertDatabaseCount('cohorts', 1);
        $this->assertDatabaseHas('cohorts', ['id' => $id, 'status' => 'draft', 'name' => 'January intake']);
        $this->assertDatabaseHas('enrollments', ['id' => $enrolment, 'cohort_id' => null]);
        $this->assertSame($audited, SecurityAuditLog::query()->where('event', 'like', 'cohort.%')->count());
    }
}
