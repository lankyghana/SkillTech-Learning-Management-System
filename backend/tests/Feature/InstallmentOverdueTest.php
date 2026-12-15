<?php

namespace Tests\Feature;

use App\Models\StudentInstallment;
use App\Models\User;
use App\Services\InstallmentOverdue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Admin\AdminTestCase;

/**
 * The scheduled overdue determination (#46).
 *
 * The plan: 400, 300 and 300, due 6 January, 5 February and 7 March 2027, with 5 days of grace.
 * So installment 1 is due on 6 January, last in grace on 11 January and overdue from 12 January.
 */
class InstallmentOverdueTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-07 09:00:00'));
    }

    /** A student enrolled on a course with the plan above, unless the grace period is given. */
    private function scheduled(int $grace = 5, ?array $items = null): array
    {
        $course = $this->priced(['title' => 'Data Analysis ' . Str::random(6), 'start_date' => Carbon::parse('2027-06-01')]);
        $planId = $this->asAdmin()->postJson('/api/admin/installment-plans', [
            'course_id' => (string) $course->id,
            'name' => 'Plan ' . Str::random(6),
            'grace_days' => $grace,
            'items' => $items ?? [
                ['amount_minor' => 40000, 'due_on' => '2027-01-06'],
                ['amount_minor' => 30000, 'due_on' => '2027-02-05'],
                ['amount_minor' => 30000, 'due_on' => '2027-03-07'],
            ],
        ])->assertCreated()->json('data.id');
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$planId}/activate")->assertOk();

        $student = $this->makeUser('student');
        $enrollmentId = $this->asAdmin()->postJson('/api/enrollments', [
            'student_id' => $student->id, 'course_id' => (string) $course->id, 'reason' => 'Registered at the office',
        ])->assertCreated()->json('data.id');

        return [$student, $enrollmentId, $course];
    }

    /** Runs the scheduled command on a given morning. */
    private function runOn(string $day): void
    {
        $this->travelTo(Carbon::parse("{$day} 00:05:00"));
        $this->artisan('installments:detect-overdue')->assertSuccessful();
    }

    /** @return list<string> the stored state of the enrolment's installments, in order */
    private function stored(string $enrollmentId): array
    {
        return StudentInstallment::query()->where('enrollment_id', $enrollmentId)->whereNull('superseded_at')
            ->orderBy('sequence')->pluck('status')->all();
    }

    /** What the job must never create: notices, notifications and restrictions. */
    private function sideEffects(): array
    {
        return [
            'notices' => DB::table('notices')->count(),
            'notifications' => DB::table('notifications')->count(),
            'reminders' => DB::table('payment_reminders')->count(),
            'restrictions' => DB::table('restrictions')->count(),
            'locked' => DB::table('enrollments')->where('access_locked', true)->count(),
        ];
    }

    public function test_an_installment_inside_its_due_date_and_grace_period_is_not_overdue(): void
    {
        [, $enrollmentId] = $this->scheduled();

        $this->runOn('2027-01-05'); // the day before the due date
        $this->assertSame(['upcoming', 'upcoming', 'upcoming'], $this->stored($enrollmentId));

        $this->runOn('2027-01-06'); // the due date itself
        $this->assertSame(['due', 'upcoming', 'upcoming'], $this->stored($enrollmentId));

        $this->runOn('2027-01-11'); // the last day of grace
        $this->assertSame(['due', 'upcoming', 'upcoming'], $this->stored($enrollmentId));
    }

    public function test_it_becomes_overdue_the_first_day_after_grace_and_stays_so(): void
    {
        [, $enrollmentId] = $this->scheduled();

        $this->runOn('2027-01-12');
        $this->assertSame(['overdue', 'upcoming', 'upcoming'], $this->stored($enrollmentId));

        $this->runOn('2027-02-20'); // the second installment is now past its grace too
        $this->assertSame(['overdue', 'overdue', 'upcoming'], $this->stored($enrollmentId));
    }

    public function test_the_grace_period_is_the_one_configured_not_a_fixed_number(): void
    {
        [, $none] = $this->scheduled(0);
        [, $long] = $this->scheduled(30);

        $this->runOn('2027-01-06');
        $this->assertSame('due', $this->stored($none)[0]);

        $this->runOn('2027-01-07'); // no grace: overdue the day after the due date
        $this->assertSame('overdue', $this->stored($none)[0]);
        $this->assertSame('due', $this->stored($long)[0]);

        $this->runOn('2027-02-05'); // 30 days of grace end on 5 February
        $this->assertSame('due', $this->stored($long)[0]);
        $this->runOn('2027-02-06');
        $this->assertSame('overdue', $this->stored($long)[0]);
    }

    public function test_a_paid_installment_is_never_overdue_whatever_the_date(): void
    {
        [$student, $enrollmentId, $course] = $this->scheduled();
        $this->paid($student, $course, 400);

        $this->runOn('2027-01-06');
        $this->runOn('2027-01-12');
        $this->runOn('2028-06-01');

        $this->assertSame(['paid', 'overdue', 'overdue'], $this->stored($enrollmentId));
    }

    public function test_a_part_payment_does_not_make_an_installment_paid(): void
    {
        [$student, $enrollmentId, $course] = $this->scheduled();
        $this->paid($student, $course, 399.99);

        $this->runOn('2027-01-12');

        $this->assertSame(['overdue', 'upcoming', 'upcoming'], $this->stored($enrollmentId));
    }

    public function test_only_successful_payments_count(): void
    {
        [$student, $enrollmentId, $course] = $this->scheduled();
        $this->paid($student, $course, 400, ['status' => 'failed']);
        $this->paid($student, $course, 400, ['status' => 'pending']);

        $this->runOn('2027-01-12');

        $this->assertSame('overdue', $this->stored($enrollmentId)[0]);
    }

    public function test_running_twice_changes_nothing_and_creates_no_notice_or_restriction(): void
    {
        [, $enrollmentId] = $this->scheduled();
        $this->travelTo(Carbon::parse('2027-01-12 00:05:00'));
        $before = $this->sideEffects();

        $first = app(InstallmentOverdue::class)->run();
        $afterFirst = StudentInstallment::query()->where('enrollment_id', $enrollmentId)->pluck('updated_at', 'id')->map->toDateTimeString()->all();
        $this->travel(2)->hours();
        $second = app(InstallmentOverdue::class)->run();

        $this->assertSame(1, $first['became_overdue']);
        $this->assertSame(1, $first['changed']);
        $this->assertSame(1, $second['overdue']);
        $this->assertSame(0, $second['changed']);
        $this->assertSame(0, $second['became_overdue']);
        $this->assertSame($afterFirst, StudentInstallment::query()->where('enrollment_id', $enrollmentId)->pluck('updated_at', 'id')->map->toDateTimeString()->all());
        $this->assertSame($before, $this->sideEffects());
        $this->assertSame(['overdue', 'upcoming', 'upcoming'], $this->stored($enrollmentId));
    }

    public function test_the_job_and_the_reminders_together_send_one_notice_however_often_they_run(): void
    {
        [$student] = $this->scheduled();

        foreach ([1, 2] as $_) {
            $this->runOn('2027-01-12');
            $this->travelTo(Carbon::parse('2027-01-12 07:00:00'));
            $this->artisan('payments:send-reminders')->assertSuccessful();
        }

        $this->assertSame(1, $student->notifications()->count());
        $this->assertSame(1, DB::table('notices')->where('user_id', $student->id)->count());
        $this->assertSame(0, DB::table('restrictions')->count());
    }

    public function test_a_dry_run_reports_and_writes_nothing(): void
    {
        [, $enrollmentId] = $this->scheduled();
        $this->travelTo(Carbon::parse('2027-01-12 00:05:00'));

        $this->artisan('installments:detect-overdue', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run, nothing changed. Checked 1 enrolment(s): 1 installment(s) would become overdue')
            ->assertSuccessful();

        $this->assertSame(['upcoming', 'upcoming', 'upcoming'], $this->stored($enrollmentId));
    }

    public function test_a_confirmed_payment_clears_the_overdue_state_at_once(): void
    {
        [$student, $enrollmentId, $course] = $this->scheduled();
        $this->runOn('2027-01-12');
        $this->assertSame('overdue', $this->stored($enrollmentId)[0]);

        $payment = $this->makePayment($student, $course, ['amount' => 400, 'amount_minor' => 40000, 'payment_type' => 'balance']);
        $this->fakeVerify('success', 40000);
        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->assertSame(['paid', 'upcoming', 'upcoming'], $this->stored($enrollmentId));
    }

    public function test_a_waived_installment_and_a_withdrawn_enrolment_are_left_alone(): void
    {
        [, $waivedId] = $this->scheduled();
        StudentInstallment::query()->where('enrollment_id', $waivedId)->where('sequence', 1)->update(['status' => 'waived']);
        [, $withdrawnId] = $this->scheduled();
        DB::table('enrollments')->where('id', $withdrawnId)->update(['status' => 'withdrawn']);

        $this->runOn('2027-01-12');

        $this->assertSame(['waived', 'upcoming', 'upcoming'], $this->stored($waivedId));
        $this->assertSame(['upcoming', 'upcoming', 'upcoming'], $this->stored($withdrawnId));
    }

    public function test_a_schedule_that_was_replaced_is_not_looked_at(): void
    {
        [, $enrollmentId] = $this->scheduled();
        StudentInstallment::query()->where('enrollment_id', $enrollmentId)->where('sequence', 1)
            ->update(['superseded_at' => now(), 'status' => 'superseded']);

        $this->runOn('2027-01-12');

        $this->assertSame('superseded', StudentInstallment::query()->where('enrollment_id', $enrollmentId)->where('sequence', 1)->value('status'));
    }

    public function test_the_student_sees_the_overdue_state_on_the_schedule_and_on_the_record(): void
    {
        [$student, $enrollmentId] = $this->scheduled();
        $this->runOn('2027-01-15');

        $schedule = $this->withBearer($student)->getJson("/api/student/enrollments/{$enrollmentId}/installments")->assertOk();
        $schedule->assertJsonPath('data.installments.0.status', 'overdue')
            ->assertJsonPath('data.installments.0.overdue', true)
            ->assertJsonPath('data.installments.0.days_overdue', 4)
            ->assertJsonPath('data.installments.1.overdue', false)
            ->assertJsonPath('data.installments.1.days_overdue', 0)
            ->assertJsonPath('data.overdue.installments', 1)
            ->assertJsonPath('data.overdue.outstanding_minor', 40000);

        $this->withBearer($student)->getJson('/api/student/enrollments')->assertOk()
            ->assertJsonPath('0.overdue_installments', 1);
    }

    public function test_a_student_with_nothing_overdue_is_told_so(): void
    {
        [$student, $enrollmentId] = $this->scheduled();
        $this->runOn('2027-01-11');

        $this->withBearer($student)->getJson("/api/student/enrollments/{$enrollmentId}/installments")->assertOk()
            ->assertJsonPath('data.overdue.installments', 0)
            ->assertJsonPath('data.overdue.outstanding_minor', 0);
        $this->withBearer($student)->getJson('/api/student/enrollments')->assertOk()
            ->assertJsonPath('0.overdue_installments', 0);
    }

    public function test_the_admin_overview_counts_match_the_detection(): void
    {
        [$a, $first, $course] = $this->scheduled();
        [, $second] = $this->scheduled();
        [$c, $third, $thirdCourse] = $this->scheduled();
        $this->paid($a, $course, 400); // the first student's first installment is paid
        $this->paid($c, $thirdCourse, 1000); // the third has paid everything
        $this->travelTo(Carbon::parse('2027-02-11 00:05:00'));

        $result = app(InstallmentOverdue::class)->run();

        // The first student: installment 2 only (1 is paid). The second: 1 and 2. The third: none.
        $this->assertSame(3, $result['overdue']);
        $this->assertSame(3, InstallmentOverdue::overdueCount());
        $this->assertSame(3, $this->asAdmin()->getJson('/api/admin/payments/overdue-installments')->assertOk()->json('total'));
        $this->assertSame(3, $this->asAdmin()->getJson('/api/admin/metrics')->assertOk()->json('attention.overdue_installments.total'));

        $list = $this->asAdmin()->getJson('/api/enrollments?installments=overdue')->assertOk();
        $this->assertEqualsCanonicalizing([$first, $second], array_column($list->json('data'), 'id'));
        $counts = collect($this->asAdmin()->getJson('/api/enrollments')->assertOk()->json('data'))->pluck('overdue_installments', 'id');
        $this->assertEquals([$first => 1, $second => 2, $third => 0], $counts->only([$first, $second, $third])->all());

        $this->asAdmin()->getJson("/api/enrollments/{$second}")->assertOk()
            ->assertJsonPath('data.overdue_installments', 2)
            ->assertJsonPath('data.installments.0.overdue', true);
        $this->asAdmin()->getJson("/api/enrollments/{$second}/installments")->assertOk()
            ->assertJsonPath('data.0.overdue', true)
            ->assertJsonPath('data.2.overdue', false);
    }

    public function test_the_command_reports_what_it_did(): void
    {
        $this->scheduled();
        $this->travelTo(Carbon::parse('2027-01-12 00:05:00'));

        $this->artisan('installments:detect-overdue')
            ->expectsOutputToContain('Checked 1 enrolment(s): 1 installment(s) became overdue, 0 stopped being overdue. Overdue in total: 1. Failed enrolments: 0.')
            ->assertSuccessful();

        // A second run on the same day finds nothing new.
        $this->artisan('installments:detect-overdue')
            ->expectsOutputToContain('0 installment(s) became overdue')
            ->assertSuccessful();
    }

    public function test_a_student_cannot_see_another_students_overdue_state(): void
    {
        [, $enrollmentId] = $this->scheduled();
        $other = $this->makeUser('student');
        $this->runOn('2027-01-12');

        $this->withBearer($other)->getJson("/api/student/enrollments/{$enrollmentId}/installments")->assertNotFound();
        $this->withBearer($other)->getJson('/api/student/enrollments')->assertOk()->assertJson([]);
    }

    public function test_only_staff_with_enrolment_access_can_filter_by_overdue(): void
    {
        $student = $this->makeUser('student');

        $this->withBearer($student)->getJson('/api/enrollments?installments=overdue')->assertForbidden();
        $this->asAdmin()->getJson('/api/enrollments?installments=soon')->assertUnprocessable();
    }
}
