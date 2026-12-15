<?php

namespace Tests\Feature\Admin;

use App\Models\Course;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Issue #38: the payment overview and one student's payment history. Every figure on the overview
 * must reconcile with the transaction records behind it, overdue must follow the schedule's due
 * dates and grace period, and only administrators may see another user's payments.
 */
class PaymentOverviewTest extends AdminTestCase
{
    /** Issue a schedule of `$items` (amount in minor units => days from today the installment falls due). */
    private function schedule(User $student, Course $course, array $items, int $grace = 5): string
    {
        $enrolment = $this->enrolment($student, $course);
        $plan = $this->asAdmin()->postJson('/api/admin/installment-plans', [
            'course_id' => (string) $course->id, 'name' => 'Plan ' . uniqid(), 'grace_days' => $grace,
            'items' => array_map(fn (array $item) => ['amount_minor' => $item[0], 'due_on' => Carbon::today()->addDays($item[1])->toDateString()], $items),
        ])->assertCreated()->json('data.id');
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$plan}/activate")->assertOk();
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", ['plan_id' => $plan, 'reason' => 'Test schedule'])->assertCreated();

        return $enrolment;
    }

    private function overview(): array
    {
        return $this->asAdmin()->getJson('/api/admin/payments/overview')->assertOk()->json('data');
    }

    private function currency(array $overview, string $code): array
    {
        $row = collect($overview['currencies'])->firstWhere('currency', $code);
        $this->assertNotNull($row, "The overview has no entry for {$code}.");

        return $row;
    }

    // ---- Who may see it -----------------------------------------------------------------

    public function test_only_administrators_see_the_overview_or_another_users_payments(): void
    {
        $student = $this->makeUser('student');
        $other = $this->makeUser('student');
        $this->paid($other, $this->priced(), 100);

        foreach ([null, $student, $this->makeUser('instructor')] as $user) {
            $client = $user ? $this->withBearer($user) : $this->asGuest();
            $expected = $user ? 403 : 401;

            $client->getJson('/api/admin/payments/overview')->assertStatus($expected);
            $client->getJson("/api/users/{$other->id}/payments")->assertStatus($expected);
            $client->getJson('/api/admin/payments')->assertStatus($expected);
        }

        // Not even their own through the administrator route: a student reads theirs from the student API.
        $this->withBearer($student)->getJson("/api/users/{$student->id}/payments")->assertForbidden();
        $this->withBearer($student)->getJson('/api/student/payments')->assertOk()->assertJsonCount(0);
    }

    // ---- Reconciliation -----------------------------------------------------------------

    public function test_collected_totals_equal_the_sum_of_the_successful_transactions_in_each_currency(): void
    {
        $ghs = $this->priced();
        $usd = $this->priced(['currency' => 'USD', 'price' => 200, 'price_minor' => 20000]);
        $ama = $this->makeUser('student');
        $kofi = $this->makeUser('student');

        $this->paid($ama, $ghs, 400.50);
        $this->paid($kofi, $ghs, 100.25);
        $this->paid($kofi, $usd, 75, ['currency' => 'USD']);
        $this->makePayment($ama, $ghs, ['amount' => 999, 'amount_minor' => 99900, 'status' => 'pending']);
        $this->makePayment($ama, $ghs, ['amount' => 888, 'amount_minor' => 88800, 'status' => 'failed']);

        $overview = $this->overview();

        // The records behind the figure: every successful payment the list returns.
        $rows = collect($this->asAdmin()->getJson('/api/admin/payments?status=successful&per_page=100')->assertOk()->json('data'));
        foreach (['GHS', 'USD'] as $code) {
            $records = $rows->where('currency', $code);
            $entry = $this->currency($overview, $code);

            $this->assertSame($records->sum('amount_minor'), $entry['collected_minor'], "{$code} collected must equal the sum of its successful transactions.");
            $this->assertSame($records->count(), $entry['collected_count']);
        }
        $this->assertSame(50075, $this->currency($overview, 'GHS')['collected_minor']);
        $this->assertSame(7500, $this->currency($overview, 'USD')['collected_minor']);

        // And the same figure the payments list shows in its own totals.
        $totals = collect($this->asAdmin()->getJson('/api/admin/payments')->json('totals'));
        $this->assertSame($totals->firstWhere('currency', 'GHS')['successful_minor'], $this->currency($overview, 'GHS')['collected_minor']);
    }

    public function test_outstanding_matches_the_outstanding_report_and_leaves_out_withdrawn_enrolments(): void
    {
        $course = $this->priced();
        $this->enrolment($this->makeUser('student'), $course);
        $this->enrolment($this->makeUser('student'), $course, ['balance_due' => 250]);
        $this->enrolment($this->makeUser('student'), $course, ['status' => 'withdrawn', 'withdrawn_at' => now()]);

        $entry = $this->currency($this->overview(), 'GHS');
        $report = $this->asAdmin()->getJson('/api/admin/payments/outstanding')->assertOk()->json('data.0');

        $this->assertSame(125000, $entry['outstanding_minor']);
        $this->assertSame(2, $entry['outstanding_enrolments']);
        $this->assertSame($report['outstanding_minor'], $entry['outstanding_minor']);
        $this->assertSame($report['enrolments'], $entry['outstanding_enrolments']);
    }

    public function test_currencies_are_never_added_together(): void
    {
        $this->paid($this->makeUser('student'), $this->priced(), 100);
        $this->paid($this->makeUser('student'), $this->priced(['currency' => 'USD']), 100, ['currency' => 'USD']);

        $currencies = collect($this->overview()['currencies'])->pluck('currency')->all();

        $this->assertSame(['GHS', 'USD'], $currencies);
    }

    public function test_an_empty_platform_has_an_empty_overview(): void
    {
        $overview = $this->overview();

        $this->assertSame([], $overview['currencies']);
        $this->assertFalse($overview['overdue_truncated']);
        $this->assertSame(Carbon::today()->toDateString(), $overview['as_of']);
    }

    // ---- Overdue follows the due date and grace period ----------------------------------

    public function test_overdue_counts_follow_the_due_date_and_grace_period(): void
    {
        // Grace is 5 days. Due 6 days ago: grace ended yesterday, so overdue. Due 5 days ago: grace ends today, not yet.
        $this->schedule($this->makeUser('student'), $this->priced(), [[50000, -6], [50000, 300]]);
        $this->schedule($this->makeUser('student'), $this->priced(), [[50000, -5], [50000, 300]]);
        $this->schedule($this->makeUser('student'), $this->priced(), [[50000, 10], [50000, 300]]);

        $entry = $this->currency($this->overview(), 'GHS');
        $report = $this->asAdmin()->getJson('/api/admin/payments/overdue-installments')->assertOk();

        $this->assertSame(1, $entry['overdue_installments']);
        $this->assertSame(50000, $entry['overdue_minor']);
        $this->assertSame($report->json('total'), $entry['overdue_installments'], 'The overview count is the overdue report\'s count.');
        $this->assertSame($report->json('totals.0.overdue_minor'), $entry['overdue_minor']);
    }

    public function test_a_longer_grace_period_keeps_an_installment_out_of_the_overdue_count(): void
    {
        $course = $this->priced();
        $this->schedule($this->makeUser('student'), $course, [[50000, -6], [50000, 300]], grace: 10);

        $this->assertSame(0, $this->currency($this->overview(), 'GHS')['overdue_installments']);
    }

    public function test_paying_an_installment_takes_it_out_of_the_overdue_count(): void
    {
        $course = $this->priced();
        $student = $this->makeUser('student');
        $this->schedule($student, $course, [[50000, -30], [50000, 300]]);
        $this->assertSame(1, $this->currency($this->overview(), 'GHS')['overdue_installments']);

        $this->paid($student, $course, 500);

        $this->assertSame(0, $this->currency($this->overview(), 'GHS')['overdue_installments']);
    }

    // ---- One student's history ----------------------------------------------------------

    public function test_a_students_history_lists_every_transaction_with_its_reference_status_and_installment(): void
    {
        $course = $this->priced();
        $student = $this->makeUser('student');
        $other = $this->makeUser('student');
        $this->schedule($student, $course, [[40000, -30], [30000, -10], [30000, 20]]);

        $this->makePayment($student, $course, ['amount' => 250, 'amount_minor' => 25000, 'status' => 'successful', 'reference' => 'REF-FIRST', 'created_at' => now()->subDays(20), 'verified_at' => now()->subDays(20)]);
        $this->makePayment($student, $course, ['amount' => 300, 'amount_minor' => 30000, 'status' => 'successful', 'reference' => 'REF-SECOND', 'created_at' => now()->subDays(5), 'verified_at' => now()->subDays(5)]);
        $this->makePayment($student, $course, ['amount' => 100, 'amount_minor' => 10000, 'status' => 'pending', 'reference' => 'REF-PENDING']);
        $this->makePayment($student, $course, ['amount' => 100, 'amount_minor' => 10000, 'status' => 'failed', 'reference' => 'REF-FAILED']);
        $this->makePayment($other, $course, ['reference' => 'REF-OTHER']);

        $response = $this->asAdmin()->getJson("/api/users/{$student->id}/payments?per_page=50")->assertOk();
        $rows = collect($response->json('data'))->keyBy('reference');

        $this->assertEqualsCanonicalizing(['REF-FIRST', 'REF-SECOND', 'REF-PENDING', 'REF-FAILED'], $rows->keys()->all(), 'Every transaction, and no one else\'s.');
        $this->assertSame(['successful', 'successful', 'pending', 'failed'], [$rows['REF-FIRST']['status'], $rows['REF-SECOND']['status'], $rows['REF-PENDING']['status'], $rows['REF-FAILED']['status']]);
        $this->assertNotNull($rows['REF-FIRST']['created_at']);
        $this->assertSame(25000, $rows['REF-FIRST']['amount_minor']);

        // 250.00 fills part of installment 1 (400.00). The next 300.00 finishes it (150.00) and starts installment 2 (150.00).
        $this->assertSame([[1, 25000]], collect($rows['REF-FIRST']['installments'])->map(fn ($part) => [$part['sequence'], $part['amount_minor']])->all());
        $this->assertSame([[1, 15000], [2, 15000]], collect($rows['REF-SECOND']['installments'])->map(fn ($part) => [$part['sequence'], $part['amount_minor']])->all());
        // A payment that is not confirmed settles nothing.
        $this->assertSame([], $rows['REF-PENDING']['installments']);
        $this->assertSame([], $rows['REF-FAILED']['installments']);
    }

    public function test_what_each_payment_settled_adds_up_to_what_the_schedule_says_is_paid(): void
    {
        $course = $this->priced();
        $student = $this->makeUser('student');
        $enrolment = $this->schedule($student, $course, [[40000, -30], [30000, -10], [30000, 20]]);
        foreach ([[120, 25], [175.50, 15], [60, 8], [90.25, 2]] as [$amount, $daysAgo]) {
            $this->paid($student, $course, $amount, ['created_at' => now()->subDays($daysAgo), 'verified_at' => now()->subDays($daysAgo)]);
        }

        $rows = $this->asAdmin()->getJson("/api/users/{$student->id}/payments?per_page=50")->assertOk()->json('data');
        $settled = [];
        foreach ($rows as $row) {
            foreach ($row['installments'] as $part) {
                $settled[$part['installment_id']] = ($settled[$part['installment_id']] ?? 0) + $part['amount_minor'];
            }
        }

        $schedule = $this->asAdmin()->getJson("/api/enrollments/{$enrolment}/installments")->assertOk()->json('data');
        $this->assertNotEmpty($schedule);
        foreach ($schedule as $installment) {
            $this->assertSame($installment['paid_minor'], $settled[$installment['id']] ?? 0, "Installment {$installment['sequence']}: the payments' parts must equal what the schedule shows as paid.");
        }
        $this->assertSame(array_sum(array_column($rows, 'amount_minor')), array_sum($settled), 'Nothing is lost or counted twice.');
    }

    public function test_a_payment_in_another_currency_and_money_beyond_the_schedule_settle_nothing_extra(): void
    {
        $course = $this->priced();
        $student = $this->makeUser('student');
        $this->schedule($student, $course, [[50000, -3], [50000, 300]]);
        $this->paid($student, $course, 30, ['currency' => 'USD', 'reference' => 'REF-USD', 'verified_at' => now()->subDays(3), 'created_at' => now()->subDays(3)]);
        $this->paid($student, $course, 1200, ['reference' => 'REF-BIG', 'verified_at' => now()->subDay(), 'created_at' => now()->subDay()]);

        $rows = collect($this->asAdmin()->getJson("/api/users/{$student->id}/payments")->assertOk()->json('data'))->keyBy('reference');

        $this->assertSame([], $rows['REF-USD']['installments'], 'A payment in another currency is never applied.');
        $this->assertSame(100000, collect($rows['REF-BIG']['installments'])->sum('amount_minor'), 'Only what the schedule asks for is attributed.');
    }

    public function test_an_enrolment_without_a_schedule_has_no_installments_on_its_payments(): void
    {
        $course = $this->priced();
        $student = $this->makeUser('student');
        $this->enrolment($student, $course);
        $this->paid($student, $course, 500);

        $this->asAdmin()->getJson("/api/users/{$student->id}/payments")->assertOk()->assertJsonPath('data.0.installments', []);
    }

    public function test_the_payment_detail_names_the_installment_it_settled(): void
    {
        $course = $this->priced();
        $student = $this->makeUser('student');
        $this->schedule($student, $course, [[40000, -3], [60000, 20]]);
        $this->paid($student, $course, 500, ['reference' => 'REF-DETAIL']);
        $id = collect($this->asAdmin()->getJson("/api/users/{$student->id}/payments")->json('data'))->firstWhere('reference', 'REF-DETAIL')['id'];

        $parts = $this->asAdmin()->getJson("/api/admin/payments/{$id}")->assertOk()->json('data.installments');

        $this->assertSame([[1, 40000], [2, 10000]], collect($parts)->map(fn ($part) => [$part['sequence'], $part['amount_minor']])->all());
    }

    public function test_viewing_the_overview_and_history_changes_nothing(): void
    {
        $course = $this->priced();
        $student = $this->makeUser('student');
        $this->schedule($student, $course, [[50000, -30], [50000, 300]]);
        $this->paid($student, $course, 300);
        $before = [DB::table('payments')->count(), DB::table('enrollments')->get()->toJson(), DB::table('student_installments')->count(), DB::table('security_audit_logs')->count()];

        $this->overview();
        $this->asAdmin()->getJson("/api/users/{$student->id}/payments")->assertOk();

        $this->assertSame($before, [DB::table('payments')->count(), DB::table('enrollments')->get()->toJson(), DB::table('student_installments')->count(), DB::table('security_audit_logs')->count()]);
    }
}
