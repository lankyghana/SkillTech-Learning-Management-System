<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\InstallmentPlan;
use App\Models\StudentInstallment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * What the student's fees screen reads (#61): the enrolment's fee, payments and balance, and the
 * installment schedule from #43. The screen has to show the stored schedule exactly, show the
 * server's balance, call an installment overdue only after its grace period, never show another
 * student's money, and stay reachable and able to start a payment while the account is restricted
 * (the critical payment rule).
 */
class StudentFeesScreenTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const NOW = '2027-02-10 09:00:00';

    private User $student;

    private Course $course;

    private string $enrollment;

    /** @var list<StudentInstallment> */
    private array $rows = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
        $this->configurePaystack();

        $this->course = $this->makeCourse(null, ['title' => 'Data Analysis', 'price' => 1000, 'start_date' => '2027-01-01']);
        $this->student = $this->makeUser();
        $this->enrollment = $this->makeEnrollment($this->student, $this->course, [
            'payment_status' => 'partial', 'total_price' => 1000, 'amount_paid' => 100, 'balance_due' => 900, 'payment_deadline' => '2027-03-31 00:00:00',
        ]);

        $plan = InstallmentPlan::query()->create([
            'course_id' => $this->course->id, 'name' => 'Three parts', 'currency' => 'GHS', 'total_minor' => 100000,
            'installment_count' => 3, 'grace_days' => 5, 'status' => InstallmentPlan::ACTIVE,
        ]);

        foreach ([[1, 40000, '2027-01-05', '2027-01-10'], [2, 30000, '2027-02-08', '2027-02-13'], [3, 30000, '2027-03-08', '2027-03-13']] as [$sequence, $amount, $due, $grace]) {
            $this->rows[] = StudentInstallment::query()->create([
                'enrollment_id' => $this->enrollment, 'plan_id' => $plan->id, 'plan_version' => 1, 'sequence' => $sequence,
                'amount_minor' => $amount, 'currency' => 'GHS', 'due_on' => $due, 'grace_ends_on' => $grace,
            ]);
        }

        $this->makePayment($this->student, $this->course, ['status' => 'successful', 'amount' => 100.0, 'amount_minor' => 10000]);
        // A payment that has not been confirmed is not money paid.
        $this->makePayment($this->student, $this->course, ['status' => 'pending', 'amount' => 500.0, 'amount_minor' => 50000]);
        $this->makePayment($this->student, $this->course, ['status' => 'failed', 'amount' => 300.0, 'amount_minor' => 30000]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function schedule(?User $as = null, ?string $enrollment = null)
    {
        return $this->withBearer($as ?? $this->student)->getJson('/api/student/enrollments/' . ($enrollment ?? $this->enrollment) . '/installments');
    }

    public function test_the_schedule_is_the_stored_schedule_exactly(): void
    {
        $data = $this->schedule()->assertOk()->json('data');

        $this->assertSame(count($this->rows), count($data['installments']));
        foreach ($this->rows as $index => $stored) {
            $shown = $data['installments'][$index];
            $this->assertSame(
                [(string) $stored->id, $stored->sequence, $stored->amount_minor, 'GHS', $stored->due_on->toDateString(), $stored->grace_ends_on->toDateString()],
                [$shown['id'], $shown['sequence'], $shown['amount_minor'], $shown['currency'], $shown['due_on'], $shown['grace_ends_on']],
                "Installment {$stored->sequence} differs from what is stored.",
            );
        }

        $this->assertSame(100000, array_sum(array_column($data['installments'], 'amount_minor')), 'The installments add up to the fee.');
    }

    public function test_paid_amounts_come_from_confirmed_payments_oldest_installment_first(): void
    {
        $installments = $this->schedule()->json('data.installments');

        $this->assertSame([10000, 0, 0], array_column($installments, 'paid_minor'), 'Only the successful payment counts.');
        $this->assertSame([30000, 30000, 30000], array_column($installments, 'outstanding_minor'));
    }

    public function test_the_balance_is_the_servers_and_every_screen_source_agrees(): void
    {
        $schedule = $this->schedule()->assertOk()->json('data');
        $summary = $this->withBearer($this->student)->getJson("/api/courses/{$this->course->id}/balance-summary")->assertOk();
        $stored = DB::table('enrollments')->where('id', $this->enrollment)->first();

        $this->assertSame((int) round($stored->balance_due * 100), $schedule['balance_minor']);
        $this->assertSame((int) round($stored->amount_paid * 100), $schedule['paid_minor']);
        $this->assertSame((int) round($stored->total_price * 100), $schedule['total_minor']);
        $this->assertSame(90000, $schedule['balance_minor']);
        $this->assertEquals($stored->balance_due, $summary->json('balance_due'));
        $this->assertEquals($stored->total_price, $summary->json('total_price'));
        $this->assertSame('GHS', $schedule['currency']);
        $this->assertSame('2027-03-31', substr((string) $summary->json('payment_deadline'), 0, 10));
    }

    public function test_an_installment_is_overdue_only_after_its_grace_period(): void
    {
        $statuses = fn () => array_column($this->schedule()->json('data.installments'), 'status');

        // 2027-02-10: the first is past its grace (ended 01-10), the second is past its due date but inside its grace.
        $this->assertSame(['overdue', 'due', 'upcoming'], $statuses());

        // The last day of grace is still not overdue.
        Carbon::setTestNow('2027-02-13 23:00:00');
        $this->assertSame(['overdue', 'due', 'upcoming'], $statuses());

        Carbon::setTestNow('2027-02-14 00:01:00');
        $this->assertSame(['overdue', 'overdue', 'upcoming'], $statuses());

        // The day before the due date is still upcoming; the due date itself is due.
        Carbon::setTestNow('2027-03-07 12:00:00');
        $this->assertSame('upcoming', $this->schedule()->json('data.installments.2.status'));
        Carbon::setTestNow('2027-03-08 00:01:00');
        $this->assertSame('due', $this->schedule()->json('data.installments.2.status'));
    }

    public function test_a_fully_paid_installment_is_paid_whatever_its_dates(): void
    {
        $this->makePayment($this->student, $this->course, ['status' => 'successful', 'amount' => 300.0, 'amount_minor' => 30000]);

        $installments = $this->schedule()->json('data.installments');

        $this->assertSame(['paid', 'due', 'upcoming'], array_column($installments, 'status'));
        $this->assertSame([40000, 0, 0], array_column($installments, 'paid_minor'));
    }

    public function test_an_enrolment_without_a_schedule_says_so_and_still_has_its_balance_and_deadline(): void
    {
        StudentInstallment::query()->delete();

        $schedule = $this->schedule()->assertOk()->json('data');
        $summary = $this->withBearer($this->student)->getJson("/api/courses/{$this->course->id}/balance-summary")->assertOk();

        $this->assertSame([], $schedule['installments']);
        $this->assertSame(90000, $schedule['balance_minor']);
        $this->assertNotNull($summary->json('payment_deadline'));
    }

    public function test_the_payment_list_is_the_students_own_with_each_status(): void
    {
        $other = $this->makeUser();
        $this->makeEnrollment($other, $this->course);
        $theirs = $this->makePayment($other, $this->course, ['status' => 'successful', 'amount' => 777.0, 'amount_minor' => 77700]);

        $payments = $this->withBearer($this->student)->getJson('/api/student/payments')->assertOk();

        $this->assertEqualsCanonicalizing(['successful', 'pending', 'failed'], array_column($payments->json(), 'status'));
        $this->assertCount(3, $payments->json());
        // Compared by field: a substring such as "777" can turn up inside a random id.
        $this->assertNotContains(777, array_map('intval', array_column($payments->json(), 'amount')));
        $this->assertNotContains((string) $theirs->id, array_column($payments->json(), 'id'));
    }

    public function test_a_student_cannot_see_another_students_schedule_or_balance(): void
    {
        $other = $this->makeUser();
        $otherEnrollment = $this->makeEnrollment($other, $this->course, ['total_price' => 555, 'balance_due' => 555, 'amount_paid' => 0]);

        $this->schedule($other, $otherEnrollment)->assertOk();
        $this->schedule($other, $this->enrollment)->assertNotFound()->assertDontSee('40000');
        $this->schedule($this->student, $otherEnrollment)->assertNotFound();

        $stranger = $this->makeUser();
        $this->makeEnrollment($stranger, $this->makeCourse(null, ['start_date' => '2027-01-01']));
        $this->withBearer($stranger)->getJson("/api/courses/{$this->course->id}/balance-summary")->assertNotFound()->assertDontSee('900');

        $list = $this->withBearer($other)->getJson('/api/student/enrollments')->assertOk();
        $this->assertSame([$otherEnrollment], array_column($list->json(), 'id'));
    }

    public function test_a_withdrawn_enrolment_is_not_shown(): void
    {
        DB::table('enrollments')->where('id', $this->enrollment)->update(['status' => 'withdrawn']);

        $this->schedule()->assertStatus(404);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function restrictedStates(): array
    {
        return [
            'manually restricted' => [['access_locked' => true, 'payment_deadline' => '2027-03-31 00:00:00']],
            'overdue balance' => [['access_locked' => false, 'payment_deadline' => '2027-02-09 00:00:00']],
            'both' => [['access_locked' => true, 'payment_deadline' => '2027-02-09 00:00:00']],
        ];
    }

    /** The critical payment rule: a restricted student can load the screen's data and start a payment. */
    #[DataProvider('restrictedStates')]
    public function test_a_restricted_student_can_load_the_screen_and_start_a_payment(array $state): void
    {
        DB::table('enrollments')->where('id', $this->enrollment)->update($state);
        Http::fake(['https://api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.example/restricted']], 200)]);

        // Learning content is paused...
        $this->withBearer($this->student)->getJson("/api/student/courses/{$this->course->id}/dashboard")->assertForbidden();

        // ...but everything the fees screen needs still loads, with the same numbers.
        $this->withBearer($this->student)->getJson('/api/student/enrollments')->assertOk()->assertJsonCount(1);
        $schedule = $this->schedule()->assertOk();
        $this->assertSame(90000, $schedule->json('data.balance_minor'));
        $this->assertCount(3, $schedule->json('data.installments'));
        $this->withBearer($this->student)->getJson('/api/student/payments')->assertOk()->assertJsonCount(3);
        $this->withBearer($this->student)->getJson('/api/student/restrictions')->assertOk()->assertJsonPath('data.restrictions.0.course_id', (string) $this->course->id);
        $summary = $this->withBearer($this->student)->getJson("/api/courses/{$this->course->id}/balance-summary")->assertOk();
        $this->assertTrue($summary->json('access_locked'));

        // And a payment can be started from it.
        $this->withBearer($this->student)
            ->postJson('/api/payments/initiate', ['course_id' => (string) $this->course->id, 'payment_type' => 'balance'], ['Origin' => 'http://localhost:5173'])
            ->assertOk()
            ->assertJsonFragment(['payment_url' => 'https://checkout.paystack.example/restricted']);

        $this->assertDatabaseHas('payments', ['student_id' => $this->student->id, 'payment_type' => 'balance', 'status' => 'pending', 'amount' => 900.0]);
    }
}
