<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\InstallmentPlan;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentReview;
use App\Models\StudentInstallment;
use App\Models\User;
use App\Services\Payments\PaymentAllocator;
use App\Support\Payments\PaymentFulfillment;
use App\Support\Payments\PriceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use LogicException;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * #44: confirmed payments are recorded against installments, the balance is always the agreed
 * total less what is held, money above the total is kept as credit, and refunds made in the
 * provider are recorded and reverse exactly what they took back.
 */
class PaymentAllocationAndRefundTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $student;

    private Course $course;

    private string $enrollment;

    /** @var list<StudentInstallment> 400 + 300 + 300 = GHS 1,000 */
    private array $rows = [];

    private InstallmentPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-10 09:00:00');
        Mail::fake();

        $this->course = $this->makeCourse(null, ['price' => 1000, 'start_date' => '2027-01-01']);
        $this->student = $this->makeUser();
        $this->enrollment = $this->makeEnrollment($this->student, $this->course, [
            'payment_status' => 'pending', 'total_price' => 1000, 'amount_paid' => 0, 'balance_due' => 1000,
        ]);

        $this->plan = InstallmentPlan::query()->create([
            'course_id' => $this->course->id, 'name' => 'Three parts', 'currency' => 'GHS', 'total_minor' => 100000,
            'installment_count' => 3, 'grace_days' => 5, 'status' => InstallmentPlan::ACTIVE,
        ]);
        foreach ([[1, 40000, '2027-01-05'], [2, 30000, '2027-02-08'], [3, 30000, '2027-03-08']] as [$sequence, $amount, $due]) {
            $this->rows[] = StudentInstallment::query()->create([
                'enrollment_id' => $this->enrollment, 'plan_id' => $this->plan->id, 'plan_version' => 1, 'sequence' => $sequence,
                'amount_minor' => $amount, 'currency' => 'GHS', 'due_on' => $due, 'grace_ends_on' => Carbon::parse($due)->addDays(5),
            ]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A payment the provider has confirmed, applied the way settlement applies it. */
    private function confirm(int $minor, int $minutesAgo = 0): Payment
    {
        $payment = $this->makePayment($this->student, $this->course, [
            'amount' => $minor / 100, 'amount_minor' => $minor, 'status' => Payment::SUCCESSFUL,
            'verified_at' => now()->subMinutes($minutesAgo), 'payment_type' => 'installment',
        ]);
        PaymentFulfillment::fulfill($payment, (string) $payment->reference, $this->student, $this->course);

        return $payment;
    }

    /** @return list<int> what is stored as paid on each current installment, in sequence order */
    private function paidPerInstallment(): array
    {
        return array_map(fn (StudentInstallment $row) => (int) PaymentAllocation::query()
            ->where('student_installment_id', $row->id)->sum('amount_minor'), $this->rows);
    }

    private function enrolment(): object
    {
        return DB::table('enrollments')->where('id', $this->enrollment)->first();
    }

    private function refund(Payment $payment, array $body, ?User $as = null)
    {
        return $this->withBearer($as ?? $this->makeUser('admin'))
            ->postJson("/api/admin/payments/{$payment->id}/refunds", $body + ['reason' => 'Student asked for a refund']);
    }

    public function test_payments_fill_installments_oldest_first_including_partial_payments(): void
    {
        $this->confirm(25000, 30);
        $this->assertSame([25000, 0, 0], $this->paidPerInstallment());
        $this->assertSame(750.0, (float) $this->enrolment()->balance_due);

        $this->confirm(50000, 20);
        $this->assertSame([40000, 30000, 5000], $this->paidPerInstallment());
        $this->assertSame(250.0, (float) $this->enrolment()->balance_due);
        $this->assertSame('pending', $this->enrolment()->payment_status);

        $this->confirm(25000, 10);
        $this->assertSame([40000, 30000, 30000], $this->paidPerInstallment());
        $this->assertSame(0.0, (float) $this->enrolment()->balance_due);
        $this->assertSame('paid', $this->enrolment()->payment_status);

        // Every row is positive and says it came from a payment.
        $this->assertSame([PaymentAllocation::SOURCE_PAYMENT], PaymentAllocation::query()->distinct()->pluck('source')->all());
    }

    public function test_confirming_the_same_payment_again_changes_nothing(): void
    {
        $payment = $this->confirm(50000);
        $rows = PaymentAllocation::query()->count();

        PaymentFulfillment::fulfill($payment->fresh(), (string) $payment->reference, $this->student, $this->course);
        app(PaymentAllocator::class)->sync($this->enrollment);

        $this->assertSame($rows, PaymentAllocation::query()->count());
        $this->assertSame([40000, 10000, 0], $this->paidPerInstallment());
        $this->assertSame(500.0, (float) $this->enrolment()->balance_due);
    }

    public function test_payments_that_are_not_confirmed_pay_nothing(): void
    {
        $this->makePayment($this->student, $this->course, ['status' => Payment::PENDING, 'amount' => 500, 'amount_minor' => 50000]);
        $this->makePayment($this->student, $this->course, ['status' => Payment::FAILED, 'amount' => 300, 'amount_minor' => 30000]);

        $this->assertSame(0, app(PaymentAllocator::class)->sync($this->enrollment));
        $this->assertSame([0, 0, 0], $this->paidPerInstallment());

        $this->confirm(10000);
        $this->assertSame([10000, 0, 0], $this->paidPerInstallment());
        $this->assertSame(900.0, (float) $this->enrolment()->balance_due);
    }

    public function test_an_overpayment_is_kept_as_credit_and_flagged_not_lost(): void
    {
        $this->confirm(100000, 10);
        $extra = $this->confirm(20000);

        $this->assertSame([40000, 30000, 30000], $this->paidPerInstallment());
        $this->assertSame(0, (int) PaymentAllocation::query()->where('payment_id', $extra->id)->sum('amount_minor'));
        $this->assertSame(0.0, (float) $this->enrolment()->balance_due);
        $this->assertSame(1200.0, (float) $this->enrolment()->amount_paid);

        $balance = $this->withBearer($this->student)->getJson("/api/courses/{$this->course->id}/balance-summary")->assertOk();
        $balance->assertJsonPath('balance_due', 0)->assertJsonPath('credit', 200);

        $this->assertTrue(PaymentReview::query()->where('payment_id', $extra->id)
            ->where('decision', PaymentReview::FLAGGED)->where('note', 'like', PriceContext::OVERPAID . '%')->exists());

        $outstanding = $this->withBearer($this->makeUser('admin'))->getJson('/api/admin/payments/outstanding')->assertOk()->json('data');
        $this->assertSame(['enrolments' => 1, 'minor' => 20000], ['enrolments' => $outstanding[0]['credit_enrolments'], 'minor' => $outstanding[0]['credit_minor']]);
    }

    public function test_a_refund_raises_the_balance_and_reverses_the_newest_allocations(): void
    {
        $first = $this->confirm(40000, 20);
        $second = $this->confirm(60000, 10);
        $this->assertSame('paid', $this->enrolment()->payment_status);
        $paymentBefore = DB::table('payments')->where('id', $second->id)->first();

        $this->refund($second, ['amount_minor' => 25000, 'provider_reference' => 'RF_123'])
            ->assertCreated()
            ->assertJsonPath('payment.refunded_minor', 25000)
            ->assertJsonPath('payment.net_minor', 35000)
            ->assertJsonPath('enrollment.balance_due', 250)
            ->assertJsonPath('enrollment.payment_status', 'pending');

        // The confirmed payment itself is never changed.
        $this->assertEquals($paymentBefore, DB::table('payments')->where('id', $second->id)->first());

        // The refund leaves the last installment the second payment paid.
        $this->assertSame([40000, 30000, 5000], $this->paidPerInstallment());
        $this->assertSame(40000, (int) PaymentAllocation::query()->where('payment_id', $first->id)->sum('amount_minor'));
        $correction = PaymentAllocation::query()->where('amount_minor', '<', 0)->sole();
        $this->assertSame(PaymentAllocation::SOURCE_CORRECTION, $correction->source);
        $this->assertSame(-25000, $correction->amount_minor);
        $this->assertSame((string) $this->rows[2]->id, (string) $correction->student_installment_id);
        $this->assertNotNull($correction->reverses_id);

        $this->assertDatabaseHas('security_audit_logs', ['event' => 'payment.refund_recorded']);
        $this->withBearer($this->student)->getJson("/api/courses/{$this->course->id}/balance-summary")
            ->assertJsonPath('balance_due', 250)->assertJsonPath('credit', 0);
    }

    public function test_refunding_an_overpayment_removes_the_credit_and_leaves_the_balance_at_zero(): void
    {
        $this->confirm(100000, 10);
        $extra = $this->confirm(20000);

        $this->refund($extra, ['amount_minor' => 20000])->assertCreated()->assertJsonPath('enrollment.balance_due', 0);

        $this->assertSame(1000.0, (float) $this->enrolment()->amount_paid);
        $this->assertSame('paid', $this->enrolment()->payment_status);
        $this->assertSame([40000, 30000, 30000], $this->paidPerInstallment());
        $this->assertSame(0, PaymentAllocation::query()->where('amount_minor', '<', 0)->count());
    }

    public function test_a_refund_cannot_exceed_what_is_left_of_the_payment(): void
    {
        $payment = $this->confirm(30000);

        $this->refund($payment, ['amount_minor' => 20000])->assertCreated();
        $this->refund($payment, ['amount_minor' => 10001])->assertStatus(422)->assertJsonPath('code', 'REFUND_TOO_LARGE');
        $this->refund($payment, ['amount_minor' => 10000])->assertCreated();
        $this->refund($payment, ['amount_minor' => 1])->assertStatus(422);

        $this->assertSame(0.0, (float) $this->enrolment()->amount_paid);
        $this->assertSame(1000.0, (float) $this->enrolment()->balance_due);
        $this->assertSame([0, 0, 0], $this->paidPerInstallment());
    }

    public function test_only_a_confirmed_payment_can_be_refunded(): void
    {
        $pending = $this->makePayment($this->student, $this->course, ['status' => Payment::PENDING, 'amount' => 100, 'amount_minor' => 10000]);

        $this->refund($pending, ['amount_minor' => 100])->assertStatus(409)->assertJsonPath('code', 'PAYMENT_NOT_SUCCESSFUL');
        $this->assertDatabaseCount('payment_refunds', 0);
    }

    public function test_a_refund_request_is_validated(): void
    {
        $payment = $this->confirm(30000);

        $this->refund($payment, ['amount_minor' => 0])->assertStatus(422)->assertJsonValidationErrors('amount_minor');
        $this->refund($payment, ['amount_minor' => -5])->assertStatus(422)->assertJsonValidationErrors('amount_minor');
        $this->refund($payment, ['amount_minor' => 100, 'currency' => 'USD'])->assertStatus(422)->assertJsonValidationErrors('currency');
        $this->withBearer($this->makeUser('admin'))->postJson("/api/admin/payments/{$payment->id}/refunds", ['amount_minor' => 100])
            ->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->refund($payment, ['amount_minor' => 100, 'provider_reference' => 'RF_1'])->assertCreated();
        $this->refund($payment, ['amount_minor' => 100, 'provider_reference' => 'RF_1'])->assertStatus(422)->assertJsonValidationErrors('provider_reference');

        $this->assertDatabaseCount('payment_refunds', 1);
    }

    public function test_only_administrators_can_record_a_refund(): void
    {
        $payment = $this->confirm(30000);

        $this->refund($payment, ['amount_minor' => 100], $this->student)->assertForbidden();
        $this->refund($payment, ['amount_minor' => 100], $this->makeUser('instructor'))->assertForbidden();
        $this->assertDatabaseCount('payment_refunds', 0);
    }

    public function test_recorded_refunds_and_allocations_cannot_be_changed(): void
    {
        $payment = $this->confirm(30000);
        $this->refund($payment, ['amount_minor' => 100])->assertCreated();

        $refund = $payment->refunds()->sole();
        $this->expectException(LogicException::class);
        $refund->update(['amount_minor' => 1]);
    }

    public function test_a_new_schedule_takes_over_what_was_paid(): void
    {
        $this->confirm(50000);
        $this->assertSame([40000, 10000, 0], $this->paidPerInstallment());

        $this->plan->update(['installment_count' => 2, 'version' => 2, 'name' => 'Two parts']);
        DB::table('installment_plan_items')->where('plan_id', $this->plan->id)->delete();
        foreach ([[1, 50000, '2027-03-01'], [2, 50000, '2027-04-01']] as [$sequence, $amount, $due]) {
            DB::table('installment_plan_items')->insert([
                'id' => (string) Str::uuid(), 'plan_id' => $this->plan->id, 'sequence' => $sequence,
                'amount_minor' => $amount, 'due_on' => $due,
            ]);
        }

        $this->withBearer($this->makeUser('admin'))
            ->postJson("/api/enrollments/{$this->enrollment}/installments", ['plan_id' => $this->plan->id, 'reason' => 'Moved to two parts'])
            ->assertSuccessful();

        $new = StudentInstallment::query()->where('enrollment_id', $this->enrollment)->whereNull('superseded_at')->orderBy('sequence')->get();
        $this->assertSame([50000, 0], $new->map(fn ($row) => (int) $row->allocations()->sum('amount_minor'))->all());
        // The old rows' allocations were reversed, not deleted.
        $this->assertSame([0, 0, 0], $this->paidPerInstallment());
        $this->assertSame(2, PaymentAllocation::query()->where('amount_minor', '<', 0)->count());
        $this->assertSame(500.0, (float) $this->enrolment()->balance_due);
    }

    public function test_the_sync_command_fills_missing_allocations_once(): void
    {
        // Payments confirmed before #44 have no stored allocation.
        $this->makePayment($this->student, $this->course, ['status' => Payment::SUCCESSFUL, 'amount' => 450, 'amount_minor' => 45000]);
        $this->assertSame([0, 0, 0], $this->paidPerInstallment());

        $this->assertSame(0, Artisan::call('payments:sync-allocations'));
        $this->assertSame([40000, 5000, 0], $this->paidPerInstallment());

        $rows = PaymentAllocation::query()->count();
        Artisan::call('payments:sync-allocations');
        $this->assertSame($rows, PaymentAllocation::query()->count());
    }

    public function test_the_total_outstanding_equals_the_sum_of_each_enrolments_balance(): void
    {
        $this->confirm(30000);
        $other = $this->makeUser();
        $this->makeEnrollment($other, $this->course, ['payment_status' => 'pending', 'total_price' => 1000, 'amount_paid' => 150, 'balance_due' => 850]);
        $payment = $this->confirm(20000);
        $this->refund($payment, ['amount_minor' => 5000])->assertCreated();

        $data = $this->withBearer($this->makeUser('admin'))->getJson('/api/admin/payments/outstanding')->assertOk()->json('data');
        $sum = (int) round(DB::table('enrollments')->sum('balance_due') * 100);

        $this->assertSame($sum, $data[0]['outstanding_minor']);
        $this->assertSame(55000 + 85000, $sum);
    }
}
