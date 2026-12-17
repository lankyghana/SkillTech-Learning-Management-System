<?php

namespace Tests\Feature\Admin;

use App\Models\Cohort;
use App\Models\Course;
use App\Support\AuditTrail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GET /api/admin/metrics serves the whole dashboard in one response (#28). The counts are checked
 * against a seeded data set, both as exact numbers and against the database itself.
 */
class AdminDashboardMetricsTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Monday: this month is December, last month November, and this week starts today.
        Carbon::setTestNow('2026-12-07 09:00:00');
    }

    private function dashboard(string $query = '?today=2026-12-07'): array
    {
        return $this->asAdmin()->getJson('/api/admin/metrics' . $query)->assertOk()->json();
    }

    private function cohort(string $status): Cohort
    {
        static $number = 0;
        $number++;

        return Cohort::create(['code' => "C-{$number}", 'name' => "Cohort {$number}", 'starts_on' => '2027-01-11', 'status' => $status]);
    }

    /**
     * Besides the administrator: 5 students, 2 instructors and 1 more admin; 3 published, 2 draft
     * and 1 archived course; 2 active, 1 draft and 1 archived cohort; 5 enrolments of which 3 count.
     */
    private function seedPlatform(): void
    {
        $instructor = $this->makeUser('instructor');
        $this->makeUser('instructor');
        $this->makeUser('admin');
        $students = array_map(fn () => $this->makeUser('student'), range(1, 5));

        $course = fn (string $status, bool $published): Course => $this->makeCourse($instructor, ['status' => $status, 'published' => $published]);
        $published = $course('published', true);
        $course('published', true);
        $course('published', false); // The status alone says published.
        $course('draft', false);
        $course('draft', false);
        $course('archived', false);

        foreach (['active', 'active', 'draft', 'archived'] as $status) {
            $this->cohort($status);
        }

        $this->enrolment($students[0], $published, ['payment_status' => 'paid']);
        $this->enrolment($students[1], $published, ['payment_status' => 'partial']);
        $this->enrolment($students[2], $published);
        $this->enrolment($students[3], $published, ['payment_status' => 'failed']);
        $this->enrolment($students[4], $published, ['status' => 'withdrawn']);
    }

    public function test_counts_match_the_seeded_data_set_and_the_database(): void
    {
        $this->seedPlatform();

        $data = $this->dashboard();
        $counts = $data['counts'];

        $this->assertSame(['total' => 9, 'student' => 5, 'instructor' => 2, 'admin' => 2], $counts['users']);
        $this->assertSame(['total' => 6, 'published' => 3, 'draft' => 2, 'archived' => 1], $counts['courses']);
        $this->assertSame(['total' => 4, 'draft' => 1, 'active' => 2, 'archived' => 1], $counts['cohorts']);
        $this->assertSame(3, $counts['enrollments']);

        $this->assertSame(DB::table('users')->count(), $counts['users']['total']);
        $this->assertSame(DB::table('courses')->count(), $counts['courses']['total']);
        $this->assertSame(DB::table('cohorts')->count(), $counts['cohorts']['total']);
        $this->assertSame(
            DB::table('enrollments')->where('payment_status', '!=', 'failed')->where('status', '!=', 'withdrawn')->count(),
            $counts['enrollments'],
        );

        // The older fields say the same thing as the new ones.
        $this->assertSame(5, $data['metrics']['total_students']);
        $this->assertSame(3, $data['metrics']['total_courses']);
        $this->assertSame(3, $data['metrics']['total_enrollments']);
    }

    public function test_an_empty_platform_reports_zeros_not_missing_figures(): void
    {
        $data = $this->dashboard();

        $this->assertSame(['total' => 1, 'student' => 0, 'instructor' => 0, 'admin' => 1], $data['counts']['users']);
        $this->assertSame(['total' => 0, 'published' => 0, 'draft' => 0, 'archived' => 0], $data['counts']['courses']);
        $this->assertSame(['total' => 0, 'draft' => 0, 'active' => 0, 'archived' => 0], $data['counts']['cohorts']);
        $this->assertSame(0, $data['counts']['enrollments']);
        $this->assertSame([], $data['collections']['this_month']['totals']);
        $this->assertSame([], $data['outstanding']);
        $this->assertSame(['total' => 0, 'truncated' => false], $data['attention']['overdue_installments']);
        $this->assertSame(['total' => 0], $data['attention']['reconciliation']);
    }

    public function test_collections_use_the_same_periods_and_totals_as_the_payments_list(): void
    {
        $course = $this->priced();
        $pay = fn (float $amount, string $on, array $more = []) => $this->paid($this->makeUser('student'), $course, $amount, ['created_at' => $on] + $more);

        $pay(100, '2026-12-07 08:00:00');
        $pay(40, '2026-12-01 00:00:00');
        $pay(7, '2026-12-02 10:00:00', ['currency' => 'USD']);
        $pay(30, '2026-11-07 23:59:59');
        $pay(500, '2026-11-08 00:00:00'); // After the same day last month.
        $pay(9, '2026-10-26 12:00:00'); // The first of the seven weeks.
        $pay(1000, '2026-10-25 12:00:00'); // Before it.
        $pay(999, '2026-12-03 12:00:00', ['status' => 'pending']);

        $collections = $this->dashboard()['collections'];

        $this->assertSame(['2026-12-01', '2026-12-31'], [$collections['this_month']['from'], $collections['this_month']['to']]);
        $this->assertSame(['2026-11-01', '2026-11-07'], [$collections['last_month']['from'], $collections['last_month']['to']]);
        $this->assertSame(
            [['currency' => 'GHS', 'successful_minor' => 14000], ['currency' => 'USD', 'successful_minor' => 700]],
            $collections['this_month']['totals'],
        );
        $this->assertSame([['currency' => 'GHS', 'successful_minor' => 3000]], $collections['last_month']['totals']);
        $this->assertSame(
            ['2026-10-26', '2026-11-02', '2026-11-09', '2026-11-16', '2026-11-23', '2026-11-30', '2026-12-07'],
            array_column($collections['weeks'], 'from'),
        );
        $this->assertSame([['currency' => 'GHS', 'successful_minor' => 900]], $collections['weeks'][0]['totals']);
        $this->assertSame([['currency' => 'GHS', 'successful_minor' => 10000]], $collections['weeks'][6]['totals']);

        foreach ([$collections['this_month'], $collections['last_month'], ...$collections['weeks']] as $period) {
            $listed = $this->asAdmin()
                ->getJson("/api/admin/payments?from={$period['from']}&to={$period['to']}&status=successful")
                ->assertOk()->json('totals');

            $this->assertSame(
                array_map(fn (array $row) => [$row['currency'], $row['successful_minor']], $listed),
                array_map(fn (array $row) => [$row['currency'], $row['successful_minor']], $period['totals']),
                "Totals from {$period['from']} to {$period['to']}",
            );
        }
    }

    public function test_money_owed_records_to_check_and_activity_come_in_the_same_response(): void
    {
        $course = $this->priced();
        $this->enrolment($this->makeUser('student'), $course, ['payment_deadline' => now()->subDay()]);
        // Settled with no enrolment behind it: one record to check.
        $this->paid($this->makeUser('student'), $course, 100);
        foreach (['notice.published', 'user.suspended', 'payment.reviewed', 'notice.archived', 'user.reactivated'] as $event) {
            AuditTrail::record($event, $this->admin, null);
        }

        $data = $this->dashboard();

        $this->assertSame(
            [['currency' => 'GHS', 'enrolments' => 1, 'outstanding_minor' => 100000, 'overdue_enrolments' => 1, 'overdue_minor' => 100000, 'credit_enrolments' => 0, 'credit_minor' => 0]],
            $data['outstanding'],
        );
        $this->assertSame(
            $this->asAdmin()->getJson('/api/admin/payments/outstanding')->json('data'),
            $data['outstanding'],
        );
        $this->assertSame(['total' => 1], $data['attention']['reconciliation']);
        $this->assertCount(4, $data['recent_activity']);
        $this->assertSame(
            $this->asAdmin()->getJson('/api/admin/audit-logs?per_page=4')->json('data'),
            $data['recent_activity'],
        );
    }

    public function test_a_part_that_cannot_be_read_is_null_and_the_rest_still_loads(): void
    {
        Schema::disableForeignKeyConstraints();
        Schema::drop('cohorts');
        Schema::enableForeignKeyConstraints();

        $data = $this->dashboard();

        $this->assertNull($data['counts']['cohorts']);
        $this->assertSame(1, $data['counts']['users']['admin']);
        $this->assertNotNull($data['collections']);
    }

    public function test_today_must_be_a_date_and_defaults_to_the_server_date(): void
    {
        $this->asAdmin()->getJson('/api/admin/metrics?today=last-week')->assertStatus(422)->assertJsonValidationErrors('today');

        $this->assertSame('2026-12-01', $this->dashboard('')['collections']['this_month']['from']);
    }

    public function test_only_an_administrator_can_load_it(): void
    {
        $this->asGuest()->getJson('/api/admin/metrics')->assertUnauthorized();

        foreach (['student', 'instructor'] as $role) {
            $this->withBearer($this->makeUser($role))->getJson('/api/admin/metrics')
                ->assertForbidden()
                ->assertJsonMissingPath('counts');
        }
    }
}
