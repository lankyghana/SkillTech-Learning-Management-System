<?php

namespace Tests\Feature\Admin;

use App\Models\Course;
use App\Models\EnrollmentIntent;
use App\Models\Payment;
use App\Models\PaymentReview;
use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Support\Payments\PriceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The approved course pricing policy (docs/implementation/PHASE_3_COURSE_PRICING_POLICY_DECISION.md):
 * new enrolments take the price of the day, existing ones keep what they agreed, a payment keeps
 * the total it was started against, issued schedules never change, and legacy enrolments with a
 * total of 0 are neither made paid nor made unpaid.
 *
 * Everything goes through the real routes; only the payment provider is faked.
 */
class CoursePricingPolicyTest extends AdminTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:5173'];

    private const FEE_MINOR = 2000; // the enrolment fee configurePaystack() sets: 20.00

    /** @var (callable(): void)|null run while the provider is being asked for a checkout */
    private $duringCheckout = null;

    protected function setUp(): void
    {
        parent::setUp();

        // One fake each, registered once: the first matching stub wins. The provider reports exactly
        // what each payment asked for, so that no confirmation is short or over.
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => function () {
                if ($this->duringCheckout) {
                    $during = $this->duringCheckout;
                    $this->duringCheckout = null;
                    $during();
                }

                return Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.example.test/pay']]);
            },
            'https://api.paystack.co/transaction/verify/*' => function ($request) {
                $reference = urldecode(Str::afterLast($request->url(), '/'));
                $amount = Payment::query()->where('reference', $reference)->sole()->amountMinor();

                return Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => $amount, 'currency' => 'GHS']]);
            },
        ]);
    }

    // ---- Helpers -------------------------------------------------------------------------

    /** @return array{User, EnrollmentIntent} */
    private function applicant(): array
    {
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $intent = EnrollmentIntent::create(['id' => (string) Str::uuid(), 'user_id' => $student->id, 'state' => 'awaiting_course']);

        return [$student, $intent];
    }

    private function start(EnrollmentIntent $intent, Course $course, string $type = 'enrollment_fee')
    {
        return $this->asGuest()->postJson('/api/payments/initiate', [
            'enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $course->id, 'payment_type' => $type,
        ], self::ORIGIN);
    }

    private function startedPayment(EnrollmentIntent $intent, Course $course, string $type = 'enrollment_fee'): Payment
    {
        $before = Payment::query()->pluck('id')->all();
        $this->start($intent, $course, $type)->assertOk();

        return Payment::query()->whereNotIn('id', $before)->firstOrFail();
    }

    private function confirm(Payment $payment): void
    {
        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $this->assertSame('successful', $payment->fresh()->status);
    }

    private function reprice(Course $course, int $price): void
    {
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['price' => $price])->assertOk();
    }

    private function enrolmentOf(User $student, Course $course): object
    {
        return DB::table('enrollments')->where('student_id', $student->id)->where('course_id', $course->id)->sole();
    }

    private function row(string $enrollmentId): array
    {
        return (array) DB::table('enrollments')->where('id', $enrollmentId)->first();
    }

    private function money(object $enrolment): array
    {
        return [(float) $enrolment->total_price, (float) $enrolment->amount_paid, (float) $enrolment->balance_due, $enrolment->payment_status];
    }

    private function flags(Payment $payment, ?string $kind = null): int
    {
        return PaymentReview::query()->where('payment_id', $payment->id)->where('decision', PaymentReview::FLAGGED)
            ->when($kind, fn ($query) => $query->where('note', 'like', $kind . '%'))->count();
    }

    private function course(int $price = 1000, array $overrides = []): Course
    {
        return $this->priced(['price' => $price, 'price_minor' => $price * 100] + $overrides);
    }

    private function issuedSchedule(string $enrollmentId, Course $course): string
    {
        $items = [];
        foreach ([40000, 30000, 30000] as $index => $amount) {
            $items[] = ['amount_minor' => $amount, 'due_on' => Carbon::today()->addDays(30 + $index * 30)->toDateString()];
        }
        $plan = $this->asAdmin()->postJson('/api/admin/installment-plans', [
            'course_id' => (string) $course->id, 'name' => 'Three part plan', 'grace_days' => 5, 'items' => $items,
        ])->assertCreated()->json('data.id');
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$plan}/activate")->assertOk();
        $this->asAdmin()->postJson("/api/enrollments/{$enrollmentId}/installments", ['plan_id' => $plan, 'reason' => 'Monthly'])->assertCreated();

        return $plan;
    }

    /**
     * What was issued: every column except the state (status, updated_at), which a payment
     * correctly brings up to date (#46).
     */
    private function schedule(string $enrollmentId): string
    {
        return DB::table('student_installments')->where('enrollment_id', $enrollmentId)->orderBy('id')->get()
            ->map(fn ($row) => collect((array) $row)->except(['status', 'updated_at'])->all())->toJson();
    }

    // ---- New and existing enrolments ------------------------------------------------------

    public function test_a_new_enrolment_after_a_price_increase_takes_the_new_price(): void
    {
        $course = $this->course(1000);
        $this->reprice($course, 1500);

        $byAdmin = $this->makeUser('student');
        $this->asAdmin()->postJson('/api/enrollments', ['student_id' => $byAdmin->id, 'course_id' => (string) $course->id, 'reason' => 'test'])->assertCreated();

        [$byPayment, $intent] = $this->applicant();
        $payment = $this->startedPayment($intent, $course, 'full');
        $this->confirm($payment);

        $this->assertSame([1500.0, 0.0, 1500.0, 'pending'], $this->money($this->enrolmentOf($byAdmin, $course)));
        $this->assertSame(150000, (int) $payment->agreed_total_minor);
        $this->assertSame([1500.0, 1500.0, 0.0, 'paid'], $this->money($this->enrolmentOf($byPayment, $course)));
    }

    public static function priceChanges(): array
    {
        return ['increase' => [1500], 'decrease' => [500]];
    }

    #[DataProvider('priceChanges')]
    public function test_an_existing_enrolment_keeps_its_agreed_total_and_balance(int $newPrice): void
    {
        $student = $this->makeUser('student');
        $course = $this->course(1000);
        $enrolment = $this->enrolment($student, $course, ['total_price' => 1000, 'amount_paid' => 400, 'balance_due' => 600]);
        $earlier = $this->makePayment($student, $course, ['amount' => 400, 'amount_minor' => 40000, 'status' => 'successful']);
        $before = $this->row($enrolment);
        $confirmedBefore = (array) DB::table('payments')->where('id', $earlier->id)->first();

        $this->reprice($course, $newPrice);

        $this->assertEquals($before, $this->row($enrolment), 'The edit does not touch the enrolment.');
        $this->withBearer($student)->getJson("/api/courses/{$course->id}/balance-summary")->assertOk()
            ->assertJsonPath('total_price', 1000)->assertJsonPath('balance_due', 600);

        $this->withBearer($student)->postJson('/api/payments/initiate', ['course_id' => (string) $course->id, 'payment_type' => 'balance'], self::ORIGIN)->assertOk();
        $payment = Payment::query()->where('status', 'pending')->sole();
        $this->assertSame(60000, (int) $payment->amount_minor, 'What the enrolment owes, whatever the course costs now.');
        $this->assertSame(100000, (int) $payment->agreed_total_minor);
        $this->confirm($payment);

        $this->assertSame([1000.0, 1000.0, 0.0, 'paid'], $this->money($this->enrolmentOf($student, $course)));
        $this->assertSame(0, $this->flags($payment));
        $this->assertEquals($confirmedBefore, (array) DB::table('payments')->where('id', $earlier->id)->first(), 'A confirmed payment is not touched.');
    }

    public function test_the_agreed_total_cannot_be_changed_through_the_enrolment_endpoints(): void
    {
        $student = $this->makeUser('student');
        $course = $this->course();
        $enrolment = $this->enrolment($student, $course);
        $before = $this->row($enrolment);

        $this->asAdmin()->putJson("/api/enrollments/{$enrolment}", ['total_price' => 1, 'reason' => 'attempt'])
            ->assertStatus(422)->assertJsonValidationErrors('total_price');

        $this->assertEquals($before, $this->row($enrolment));
    }

    // ---- A payment keeps the price it was started against ---------------------------------

    #[DataProvider('priceChanges')]
    public function test_a_full_payment_confirmed_after_a_price_change_pays_the_enrolment_in_full(int $newPrice): void
    {
        $course = $this->course(1000);
        [$student, $intent] = $this->applicant();
        $payment = $this->startedPayment($intent, $course, 'full');

        $this->reprice($course, $newPrice);
        $this->confirm($payment);

        $this->assertSame([1000.0, 1000.0, 0.0, 'paid'], $this->money($this->enrolmentOf($student, $course)));
        $this->assertSame(0, $this->flags($payment));
    }

    #[DataProvider('priceChanges')]
    public function test_an_enrolment_fee_confirmed_after_a_price_change_creates_the_enrolment_at_the_original_total(int $newPrice): void
    {
        $course = $this->course(1000);
        [$student, $intent] = $this->applicant();
        $payment = $this->startedPayment($intent, $course);
        $this->assertSame([self::FEE_MINOR, 100000, 'GHS'], [(int) $payment->amount_minor, (int) $payment->agreed_total_minor, $payment->currency]);

        $this->reprice($course, $newPrice);
        $this->confirm($payment);

        $this->assertSame([1000.0, 20.0, 980.0, 'pending'], $this->money($this->enrolmentOf($student, $course)));
        $this->assertSame(0, $this->flags($payment));
    }

    public function test_verification_by_the_student_applies_the_payments_price_too(): void
    {
        $course = $this->course(1000);
        [$student, $intent] = $this->applicant();
        $payment = $this->startedPayment($intent, $course);
        $this->reprice($course, 1500);

        $this->withBearer($student)->postJson('/api/payments/verify', ['reference' => $payment->reference])->assertOk();
        $this->withBearer($student)->postJson('/api/payments/verify', ['reference' => $payment->reference])->assertOk();

        $this->assertSame([1000.0, 20.0, 980.0, 'pending'], $this->money($this->enrolmentOf($student, $course)));
    }

    public function test_a_price_edit_while_the_provider_is_asked_stops_an_enrolment_fee_too(): void
    {
        $course = $this->course(1000);
        [, $intent] = $this->applicant();
        // The fee is 20.00 before and after, so only the agreed total shows that the price moved.
        $this->duringCheckout = fn () => $this->reprice($course, 1500);

        $this->start($intent, $course)->assertStatus(409)->assertJsonPath('code', 'BALANCE_CHANGED');

        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(150000, (int) $this->startedPayment($intent, $course)->agreed_total_minor, 'A second attempt shows the new price.');
    }

    public function test_a_currency_edit_while_the_provider_is_asked_stops_the_payment(): void
    {
        $course = $this->course(1000);
        [, $intent] = $this->applicant();
        $this->duringCheckout = fn () => $this->asAdmin()->putJson("/api/courses/{$course->id}", ['currency' => 'USD'])->assertOk();

        $this->start($intent, $course)->assertStatus(409)->assertJsonPath('code', 'BALANCE_CHANGED');
        $this->assertSame(0, Payment::query()->count(), 'Nothing is recorded in either currency.');

        $this->assertSame('USD', $this->startedPayment($intent, $course)->currency);
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['currency' => 'GHS'])->assertStatus(409)->assertJsonPath('code', 'COURSE_CURRENCY_LOCKED');
    }

    public function test_an_administrator_enrolment_made_before_the_confirmation_stands_and_the_difference_is_flagged(): void
    {
        $course = $this->course(1000);
        [$student, $intent] = $this->applicant();
        $payment = $this->startedPayment($intent, $course);
        $this->reprice($course, 1500);
        $this->asAdmin()->postJson('/api/enrollments', ['student_id' => $student->id, 'course_id' => (string) $course->id, 'reason' => 'walk in'])->assertCreated();

        $this->confirm($payment);
        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->assertSame([1500.0, 20.0, 1480.0, 'pending'], $this->money($this->enrolmentOf($student, $course)), 'Not repriced in either direction.');
        $this->assertSame(1, $this->flags($payment, PriceContext::DIFFERS), 'Flagged once, however often it settles.');
        $log = SecurityAuditLog::query()->where('event', 'payment.price_review_required')->sole();
        $this->assertSame(100000, $log->context['after']['payment_total_minor']);
        $this->assertSame(150000, $log->context['after']['enrollment_total_minor']);
    }

    public function test_the_first_confirmed_payment_fixes_the_price_and_a_later_one_at_another_price_is_flagged(): void
    {
        $course = $this->course(1000);
        [$student, $intent] = $this->applicant();
        $old = $this->startedPayment($intent, $course);
        $this->reprice($course, 1500);
        $new = $this->startedPayment($intent, $course);
        $this->assertSame('failed', $old->fresh()->status, 'Replaced, but the provider can still confirm it.');

        $this->confirm($old);
        $this->confirm($new);

        $this->assertSame([1000.0, 40.0, 960.0, 'pending'], $this->money($this->enrolmentOf($student, $course)));
        $this->assertSame(0, $this->flags($old));
        $this->assertSame(1, $this->flags($new, PriceContext::DIFFERS));
    }

    public function test_an_older_full_payment_with_no_recorded_total_is_settled_for_its_own_amount(): void
    {
        $course = $this->course(1500);
        [$student] = $this->applicant();
        $payment = $this->makePayment($student, $course, ['amount' => 1000, 'amount_minor' => 100000, 'payment_type' => 'full']);

        $this->confirm($payment);

        $this->assertSame([1000.0, 1000.0, 0.0, 'paid'], $this->money($this->enrolmentOf($student, $course)));
        // Not the price now, so somebody is asked to confirm it.
        $this->assertSame(1, $this->flags($payment, PriceContext::NOT_RECORDED));
    }

    public function test_an_older_full_payment_for_the_current_price_is_not_flagged(): void
    {
        $course = $this->course(1000);
        [$student] = $this->applicant();
        $payment = $this->makePayment($student, $course, ['amount' => 1000, 'amount_minor' => 100000, 'payment_type' => 'full']);

        $this->confirm($payment);

        $this->assertSame([1000.0, 1000.0, 0.0, 'paid'], $this->money($this->enrolmentOf($student, $course)));
        $this->assertSame(0, $this->flags($payment));
    }

    public function test_an_older_enrolment_fee_with_no_recorded_total_takes_the_course_price_and_is_flagged(): void
    {
        // The known gap: nothing stored what this payment was started against.
        $course = $this->course(1500);
        [$student] = $this->applicant();
        $payment = $this->makePayment($student, $course, ['amount' => 20, 'amount_minor' => 2000, 'payment_type' => 'enrollment_fee']);

        $this->confirm($payment);

        $this->assertSame([1500.0, 20.0, 1480.0, 'pending'], $this->money($this->enrolmentOf($student, $course)));
        $this->assertSame(1, $this->flags($payment, PriceContext::NOT_RECORDED));
    }

    public function test_payments_start_and_settle_before_the_migration_has_run(): void
    {
        Schema::table('payments', fn ($table) => $table->dropColumn(PriceContext::COLUMN));
        $this->assertFalse(PriceContext::supported());
        $course = $this->course(1000);
        [$student, $intent] = $this->applicant();

        $payment = $this->startedPayment($intent, $course);
        $this->confirm($payment);

        $this->assertSame([1000.0, 20.0, 980.0, 'pending'], $this->money($this->enrolmentOf($student, $course)));
        $this->assertSame(0, $this->flags($payment), 'Every payment is without a total then; flagging all of them would say nothing.');
    }

    // ---- Issued schedules -----------------------------------------------------------------

    public function test_an_issued_schedule_is_unchanged_by_price_edits_plan_edits_and_payments(): void
    {
        $student = $this->makeUser('student');
        $course = $this->course(1000);
        $enrolment = $this->enrolment($student, $course);
        $plan = $this->issuedSchedule($enrolment, $course);
        $issued = $this->schedule($enrolment);

        $this->reprice($course, 1500);
        $this->asAdmin()->putJson("/api/admin/installment-plans/{$plan}", ['grace_days' => 30, 'items' => [
            ['amount_minor' => 75000, 'due_on' => Carbon::today()->addDays(10)->toDateString()],
            ['amount_minor' => 75000, 'due_on' => Carbon::today()->addDays(40)->toDateString()],
        ]])->assertOk();
        $this->confirm($this->makePayment($student, $course, ['amount' => 400, 'amount_minor' => 40000, 'payment_type' => 'balance']));

        $this->assertSame($issued, $this->schedule($enrolment), 'Not one column of one row.');
        $this->assertSame([1000.0, 400.0, 600.0, 'pending'], $this->money($this->enrolmentOf($student, $course)));

        // The plan now describes the new price, so it cannot be put on this enrolment.
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", ['plan_id' => $plan, 'reason' => 'Try'])
            ->assertStatus(409)->assertJsonPath('code', 'PLAN_FEE_MISMATCH');
        $this->assertSame($issued, $this->schedule($enrolment));
    }

    public function test_an_unused_plan_can_still_be_edited_to_the_new_price_and_activated(): void
    {
        $course = $this->course(1000);
        $plan = $this->asAdmin()->postJson('/api/admin/installment-plans', ['course_id' => (string) $course->id, 'name' => 'Two', 'items' => [
            ['amount_minor' => 50000, 'due_on' => Carbon::today()->addDays(10)->toDateString()],
            ['amount_minor' => 50000, 'due_on' => Carbon::today()->addDays(40)->toDateString()],
        ]])->assertCreated()->json('data.id');
        $this->reprice($course, 1500);

        $this->asAdmin()->putJson("/api/admin/installment-plans/{$plan}", ['items' => [
            ['amount_minor' => 75000, 'due_on' => Carbon::today()->addDays(10)->toDateString()],
            ['amount_minor' => 75000, 'due_on' => Carbon::today()->addDays(40)->toDateString()],
        ]])->assertOk();
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$plan}/activate")->assertOk();
    }

    // ---- Legacy enrolments with a total of 0 ----------------------------------------------

    public static function legacyStates(): array
    {
        return ['left pending' => ['pending'], 'left paid' => ['paid']];
    }

    #[DataProvider('legacyStates')]
    public function test_a_confirmed_payment_does_not_turn_a_zero_total_enrolment_into_a_paid_or_unpaid_one(string $paymentStatus): void
    {
        $student = $this->makeUser('student');
        $course = $this->course(1000);
        $enrolment = $this->enrolment($student, $course, ['total_price' => 0, 'amount_paid' => 0, 'balance_due' => 0, 'payment_status' => $paymentStatus]);
        $payment = $this->makePayment($student, $course, ['amount' => 100, 'amount_minor' => 10000, 'payment_type' => 'balance']);

        $this->confirm($payment);
        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->assertSame([0.0, 100.0, 0.0, $paymentStatus], $this->money($this->enrolmentOf($student, $course)), 'The money is recorded; the rest is as it was.');
        $this->assertSame(1, $this->flags($payment, PriceContext::NO_PRICE_ON_ENROLLMENT));
        $this->reprice($course, 1500);
        $this->assertSame([0.0, 100.0, 0.0, $paymentStatus], $this->money((object) $this->row($enrolment)));
    }

    public function test_nothing_is_charged_against_a_zero_total_enrolment_on_a_priced_course(): void
    {
        $course = $this->course(1000);
        [$student, $intent] = $this->applicant();
        $enrolment = $this->enrolment($student, $course, ['total_price' => 0, 'balance_due' => 0]);
        $before = $this->row($enrolment);

        foreach (['enrollment_fee', 'full', 'balance'] as $type) {
            $this->start($intent, $course, $type)->assertStatus(422)->assertJsonPath('code', 'ENROLLMENT_PRICE_UNDER_REVIEW');
        }

        $this->assertSame(0, Payment::query()->count());
        $this->assertEquals($before, $this->row($enrolment));
        Http::assertNothingSent();
    }

    public function test_an_enrolment_in_a_free_course_is_not_treated_as_a_problem(): void
    {
        $course = $this->course(0);
        [$student, $intent] = $this->applicant();
        $this->enrolment($student, $course, ['total_price' => 0, 'balance_due' => 0, 'payment_status' => 'paid']);

        $this->start($intent, $course)->assertStatus(422)->assertJsonPath('message', 'There is no payable amount for this enrollment.');
    }

    public function test_the_report_lists_zero_total_enrolments_and_writes_nothing(): void
    {
        $course = $this->course(1000);
        $free = $this->course(0);
        $paid = $this->makeUser('student');
        $withPayments = $this->enrolment($paid, $course, ['total_price' => 0, 'balance_due' => 0, 'payment_status' => 'paid', 'amount_paid' => 100, 'status' => 'active']);
        $this->makePayment($paid, $course, ['status' => 'successful', 'amount' => 100, 'currency' => 'GHS']);
        $this->makePayment($paid, $course, ['status' => 'successful', 'amount' => 5, 'currency' => 'USD']);
        $this->makePayment($paid, $course, ['status' => 'pending', 'amount' => 30, 'currency' => 'GHS']);
        $this->enrolment($this->makeUser('student'), $free, ['total_price' => 0, 'balance_due' => 0, 'payment_status' => 'pending', 'status' => 'pending']);
        $this->enrolment($this->makeUser('student'), $course, ['total_price' => 1000]); // not listed
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            preg_match('/^\s*(insert|update|delete|replace|alter|create|drop)\b/i', $query->sql) && $writes[] = $query->sql;
        });

        $this->assertSame(0, Artisan::call('enrollments:zero-total-report', ['--json' => true]));
        $report = json_decode(Artisan::output(), true);

        $this->assertSame([], $writes);
        $this->assertSame([2, 1, 1, 0], [$report['total'], $report['on_priced_courses'], $report['with_confirmed_payment'], $report['with_schedule']]);
        $this->assertEquals(['paid' => 1, 'pending' => 1], $report['by_payment_status']);
        $this->assertEquals(['active' => 1, 'pending' => 1], $report['by_status']);
        $listed = collect($report['enrollments'])->firstWhere('enrollment_id', $withPayments);
        $this->assertSame([
            ['status' => 'pending', 'currency' => 'GHS', 'count' => 1, 'amount_minor' => 3000],
            ['status' => 'successful', 'currency' => 'GHS', 'count' => 1, 'amount_minor' => 10000],
            ['status' => 'successful', 'currency' => 'USD', 'count' => 1, 'amount_minor' => 500],
        ], $listed['payments'], 'One line per currency: never added together.');
        $this->assertStringNotContainsString($paid->email, Artisan::output() . json_encode($report));
    }
}
