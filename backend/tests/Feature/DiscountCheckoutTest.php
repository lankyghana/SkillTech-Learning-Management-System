<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\DiscountCode;
use App\Models\DiscountRedemption;
use App\Models\EnrollmentIntent;
use App\Models\Payment;
use App\Models\PaymentReview;
use App\Models\SecurityAuditLog;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/** A discount code at checkout: the quote, the payment, the confirmation and the enrolment with no payment. */
class DiscountCheckoutTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private array $origin = ['Origin' => 'http://localhost:5173'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePaystack();
        Setting::setValue('platform_currency', 'GHS');
        Setting::setValue('enrollment_fee', '100');
        Mail::fake();
    }

    private function course(array $overrides = []): Course
    {
        return $this->makeCourse(null, array_merge(['price' => 1000, 'price_minor' => 100000, 'start_date' => now()->addMonth()], $overrides));
    }

    private function newStudent(): array
    {
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $intent = EnrollmentIntent::create(['user_id' => $student->id, 'state' => 'awaiting_course']);

        return [$student, $intent];
    }

    private function code(array $overrides = []): DiscountCode
    {
        return DiscountCode::create(array_merge([
            'code' => 'SAVE10', 'type' => 'percent', 'percent_bp' => 1000, 'all_courses' => true, 'active' => true,
        ], $overrides));
    }

    private function quote(EnrollmentIntent $intent, Course $course, ?string $code)
    {
        return $this->asGuest()->postJson('/api/enrollment/quote', array_filter([
            'enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $course->id, 'discount_code' => $code,
        ]));
    }

    private function initiate(EnrollmentIntent $intent, Course $course, ?string $code, string $type = 'full')
    {
        return $this->asGuest()->postJson('/api/payments/initiate', array_filter([
            'enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $course->id, 'payment_type' => $type, 'discount_code' => $code,
        ]), $this->origin);
    }

    private function fakeProvider(int $paidMinor = 90000): void
    {
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.example/s']], 200),
            'https://api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => $paidMinor, 'currency' => 'GHS']], 200),
        ]);
    }

    private function confirm(User $student, Payment $payment)
    {
        return $this->withBearer($student)->postJson('/api/payments/verify', ['reference' => $payment->reference]);
    }

    private function enrolFree(EnrollmentIntent $intent, Course $course, string $code)
    {
        return $this->asGuest()->postJson('/api/enrollment/free', [
            'course_id' => (string) $course->id, 'enrollment_intent_id' => (string) $intent->id, 'discount_code' => $code,
        ]);
    }

    // ---- the quote ---------------------------------------------------------------------------

    public function test_the_quote_shows_the_original_price_the_discount_and_the_final_total(): void
    {
        [, $intent] = $this->newStudent();
        $course = $this->course();
        $this->code();

        $this->quote($intent, $course, ' save10 ')->assertOk()
            ->assertJsonPath('original_total', 1000)
            ->assertJsonPath('discount.code', 'SAVE10')
            ->assertJsonPath('discount.amount', 100)
            ->assertJsonPath('total_price', 900)
            ->assertJsonPath('payable_now', 900);

        $this->quote($intent, $course, null)->assertOk()->assertJsonPath('total_price', 1000)->assertJsonPath('discount', null);
        $this->assertSame(0, DiscountRedemption::query()->count(), 'a quote reserves nothing');
    }

    public function test_unknown_inactive_expired_exhausted_and_misdirected_codes_are_refused_by_the_quote(): void
    {
        [$student, $intent] = $this->newStudent();
        $course = $this->course();
        $other = $this->course();

        $this->code(['code' => 'OFF', 'active' => false]);
        $this->code(['code' => 'OLD', 'expires_at' => now()->subDay()]);
        $this->code(['code' => 'LATER', 'starts_at' => now()->addDay()]);
        $this->code(['code' => 'ONLYOTHER', 'all_courses' => false])->courses()->attach($other->id);
        $this->code(['code' => 'USD5', 'type' => 'fixed', 'percent_bp' => null, 'amount_minor' => 500, 'currency' => 'USD']);
        $full = $this->code(['code' => 'FULLUP', 'max_uses' => 1]);
        DiscountRedemption::query()->create([
            'discount_code_id' => $full->id, 'code' => 'FULLUP', 'student_id' => $this->makeUser()->id, 'course_id' => (string) $other->id,
            'status' => 'redeemed', 'original_total_minor' => 1, 'discount_minor' => 0, 'final_total_minor' => 1, 'currency' => 'GHS',
        ]);

        $expect = ['NOPE' => 'DISCOUNT_INVALID', 'OFF' => 'DISCOUNT_INVALID', 'LATER' => 'DISCOUNT_INVALID', 'OLD' => 'DISCOUNT_EXPIRED',
            'ONLYOTHER' => 'DISCOUNT_NOT_FOR_COURSE', 'USD5' => 'DISCOUNT_CURRENCY_MISMATCH', 'FULLUP' => 'DISCOUNT_EXHAUSTED'];
        foreach ($expect as $text => $code) {
            $this->quote($intent, $course, $text)->assertStatus(422)->assertJsonPath('code', $code);
        }

        // Unknown, switched off and not yet started cannot be told apart.
        $this->assertSame(
            $this->quote($intent, $course, 'NOPE')->json('message'),
            $this->quote($intent, $course, 'OFF')->json('message'),
        );
    }

    public function test_a_code_is_not_applied_to_a_free_course(): void
    {
        [, $intent] = $this->newStudent();
        $this->code();

        $this->quote($intent, $this->course(['price' => 0, 'price_minor' => 0, 'is_free' => true]), 'SAVE10')
            ->assertStatus(422)->assertJsonPath('code', 'DISCOUNT_NOT_APPLICABLE');
    }

    // ---- paying -------------------------------------------------------------------------------

    public function test_the_payment_is_started_at_the_discounted_price_and_the_use_is_reserved(): void
    {
        [$student, $intent] = $this->newStudent();
        $course = $this->course();
        $this->code();
        $this->fakeProvider();

        $this->initiate($intent, $course, 'save10')->assertOk();

        $payment = Payment::query()->firstOrFail();
        $this->assertSame(90000, $payment->amountMinor());
        $this->assertSame(90000, (int) $payment->agreed_total_minor);
        $this->assertSame('GHS', $payment->currency);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'initialize') && (int) $request['amount'] === 90000);

        $redemption = DiscountRedemption::query()->firstOrFail();
        $this->assertSame('reserved', $redemption->status);
        $this->assertSame((string) $payment->id, (string) $redemption->payment_id);
        $this->assertSame([100000, 10000, 90000], [$redemption->original_total_minor, $redemption->discount_minor, $redemption->final_total_minor]);
        $this->assertTrue($redemption->reserved_until->isFuture());
    }

    public function test_a_code_only_applies_to_a_full_payment(): void
    {
        [, $intent] = $this->newStudent();
        $course = $this->course();
        $this->code();
        $this->fakeProvider();

        $this->initiate($intent, $course, 'SAVE10', 'enrollment_fee')->assertStatus(422)->assertJsonPath('code', 'DISCOUNT_FULL_PAYMENT_ONLY');

        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(0, DiscountRedemption::query()->count());
    }

    public function test_confirming_the_payment_enrols_at_the_discounted_total_and_redeems_the_code_once(): void
    {
        [$student, $intent] = $this->newStudent();
        $course = $this->course();
        $this->code();
        $this->fakeProvider();
        $this->initiate($intent, $course, 'SAVE10')->assertOk();
        $payment = Payment::query()->firstOrFail();

        $this->confirm($student, $payment)->assertOk();
        $this->confirm($student, $payment)->assertOk();

        $enrolment = DB::table('enrollments')->where('student_id', $student->id)->firstOrFail();
        $this->assertEquals(900, (float) $enrolment->total_price);
        $this->assertEquals(900, (float) $enrolment->amount_paid);
        $this->assertEquals(0, (float) $enrolment->balance_due);
        $this->assertSame('paid', $enrolment->payment_status);

        $this->assertSame(1, DiscountRedemption::query()->count());
        $redemption = DiscountRedemption::query()->firstOrFail();
        $this->assertSame('redeemed', $redemption->status);
        $this->assertSame((string) $enrolment->id, (string) $redemption->enrollment_id);
        $this->assertSame(0, PaymentReview::query()->count(), 'nothing needs an administrator');
    }

    public function test_a_student_cannot_use_one_code_twice(): void
    {
        [$student, $intent] = $this->newStudent();
        $first = $this->course();
        $second = $this->course();
        $this->code();
        $this->fakeProvider();
        $this->initiate($intent, $first, 'SAVE10')->assertOk();
        $this->confirm($student, Payment::query()->firstOrFail())->assertOk();

        $again = EnrollmentIntent::create(['user_id' => $student->id, 'state' => 'awaiting_course']);
        User::query()->whereKey($student->id)->update(['status' => 'pending', 'has_active_enrollment' => false]);

        $this->quote($again, $second, 'SAVE10')->assertStatus(422)->assertJsonPath('code', 'DISCOUNT_ALREADY_USED');
        $this->initiate($again, $second, 'SAVE10')->assertStatus(422)->assertJsonPath('code', 'DISCOUNT_ALREADY_USED');
    }

    public function test_a_code_cannot_be_added_to_an_enrolment_that_exists(): void
    {
        $student = $this->makeUser();
        $course = $this->course();
        $this->makeEnrollment($student, $course, ['payment_status' => 'pending', 'amount_paid' => 100, 'total_price' => 1000, 'balance_due' => 900]);
        $this->code();
        $this->fakeProvider();

        $this->withBearer($student)->postJson('/api/payments/initiate', ['course_id' => (string) $course->id, 'payment_type' => 'balance', 'discount_code' => 'SAVE10'], $this->origin)
            ->assertStatus(422)->assertJsonPath('code', 'DISCOUNT_FULL_PAYMENT_ONLY');
        $this->withBearer($student)->postJson('/api/payments/initiate', ['course_id' => (string) $course->id, 'payment_type' => 'full', 'discount_code' => 'SAVE10'], $this->origin)
            ->assertStatus(422)->assertJsonPath('code', 'DISCOUNT_NOT_APPLICABLE');

        $this->assertSame(0, Payment::query()->count());
    }

    public function test_the_client_cannot_name_an_amount(): void
    {
        [, $intent] = $this->newStudent();
        $course = $this->course();
        $this->code();
        $this->fakeProvider();

        $this->asGuest()->postJson('/api/payments/initiate', [
            'enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $course->id, 'payment_type' => 'full',
            'discount_code' => 'SAVE10', 'amount' => 1, 'discount_amount' => 999, 'final_total' => 1, 'percent' => 100,
        ], $this->origin)->assertOk();

        $this->assertSame(90000, Payment::query()->firstOrFail()->amountMinor());
    }

    public function test_a_payment_that_fails_releases_the_use(): void
    {
        [$student, $intent] = $this->newStudent();
        $course = $this->course();
        $this->code(['max_uses' => 1]);
        $this->fakeProvider();
        $this->initiate($intent, $course, 'SAVE10')->assertOk();
        $payment = Payment::query()->firstOrFail();

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['https://api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'failed', 'amount' => 90000, 'currency' => 'GHS']], 200)]);
        $this->confirm($student, $payment);

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame('released', DiscountRedemption::query()->firstOrFail()->status);

        [, $other] = $this->newStudent();
        $this->quote($other, $course, 'SAVE10')->assertOk();
    }

    public function test_starting_a_new_payment_replaces_the_earlier_reservation(): void
    {
        [$student, $intent] = $this->newStudent();
        $course = $this->course();
        $this->code(['max_uses' => 1]);
        $this->fakeProvider();

        $this->initiate($intent, $course, 'SAVE10')->assertOk();
        $this->initiate($intent, $course, 'SAVE10')->assertOk();

        $this->assertSame(1, DiscountRedemption::query()->where('status', 'reserved')->count());
        $this->assertSame(1, DiscountRedemption::query()->where('status', 'released')->count());
    }

    // ---- limits -------------------------------------------------------------------------------

    public function test_the_last_use_goes_to_the_first_payment_started(): void
    {
        [, $first] = $this->newStudent();
        [, $second] = $this->newStudent();
        $course = $this->course();
        $this->code(['max_uses' => 1]);
        $this->fakeProvider();

        $this->initiate($first, $course, 'SAVE10')->assertOk();
        $this->initiate($second, $course, 'SAVE10')->assertStatus(422)->assertJsonPath('code', 'DISCOUNT_EXHAUSTED');

        $this->assertSame(1, Payment::query()->count());
    }

    public function test_a_lapsed_reservation_is_given_to_the_next_student_and_the_late_payment_is_honoured_and_flagged(): void
    {
        [$firstStudent, $first] = $this->newStudent();
        [$secondStudent, $second] = $this->newStudent();
        $course = $this->course();
        $this->code(['max_uses' => 1]);
        $this->fakeProvider();

        $this->initiate($first, $course, 'SAVE10')->assertOk();
        $latePayment = Payment::query()->firstOrFail();
        DiscountRedemption::query()->update(['reserved_until' => now()->subMinute()]);

        $this->initiate($second, $course, 'SAVE10')->assertOk();
        $this->confirm($secondStudent, Payment::query()->whereKeyNot($latePayment->id)->firstOrFail())->assertOk();

        $this->confirm($firstStudent, $latePayment)->assertOk();

        $this->assertEquals(900, (float) DB::table('enrollments')->where('student_id', $firstStudent->id)->value('total_price'));
        $this->assertSame(2, DiscountRedemption::query()->where('status', 'redeemed')->count());
        $this->assertSame(1, PaymentReview::query()->where('payment_id', $latePayment->id)->where('note', 'like', 'Discount honoured after its reservation lapsed.%')->count());
    }

    // ---- a code that takes off the whole price -----------------------------------------------

    public function test_a_code_that_covers_the_price_enrols_without_a_payment(): void
    {
        [$student, $intent] = $this->newStudent();
        $course = $this->course();
        $this->code(['code' => 'ALLFREE', 'percent_bp' => 10000]);
        $this->fakeProvider();

        $this->initiate($intent, $course, 'ALLFREE')->assertStatus(422)->assertJsonPath('code', 'DISCOUNT_COVERS_TOTAL');

        $this->enrolFree($intent, $course, 'allfree')->assertCreated();

        $enrolment = DB::table('enrollments')->where('student_id', $student->id)->firstOrFail();
        $this->assertEquals(0, (float) $enrolment->total_price);
        $this->assertSame('paid', $enrolment->payment_status);
        $this->assertSame(0, Payment::query()->count());
        Http::assertNothingSent();

        $redemption = DiscountRedemption::query()->firstOrFail();
        $this->assertSame('redeemed', $redemption->status);
        $this->assertNull($redemption->payment_id);
        $this->assertSame([100000, 100000, 0], [$redemption->original_total_minor, $redemption->discount_minor, $redemption->final_total_minor]);
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'enrollment.discount_enrolled')->count());
        $this->assertSame('active', $student->fresh()->status);

        $this->enrolFree($intent, $course, 'ALLFREE')->assertOk();
        $this->assertSame(1, DiscountRedemption::query()->count());
    }

    public function test_a_fixed_discount_larger_than_the_price_is_clamped_to_zero(): void
    {
        [$student, $intent] = $this->newStudent();
        $course = $this->course(['price' => 80, 'price_minor' => 8000]);
        $this->code(['code' => 'BIG', 'type' => 'fixed', 'percent_bp' => null, 'amount_minor' => 50000, 'currency' => 'GHS']);

        $this->quote($intent, $course, 'BIG')->assertOk()->assertJsonPath('total_price', 0)->assertJsonPath('discount.amount', 80)->assertJsonPath('discount.covers_total', true);
        $this->enrolFree($intent, $course, 'BIG')->assertCreated();

        $this->assertSame(8000, DiscountRedemption::query()->firstOrFail()->discount_minor);
    }

    public function test_a_code_that_does_not_cover_the_price_cannot_make_an_enrolment_free(): void
    {
        [$student, $intent] = $this->newStudent();
        $this->code();

        $this->enrolFree($intent, $this->course(), 'SAVE10')->assertStatus(422)->assertJsonPath('code', 'DISCOUNT_NOT_FULL');
        $this->enrolFree($intent, $this->course(), 'NOPE')->assertStatus(422)->assertJsonPath('code', 'DISCOUNT_INVALID');

        $this->assertSame(0, DB::table('enrollments')->count());
        $this->assertSame(0, DiscountRedemption::query()->count());
    }

    public function test_a_paid_course_without_a_code_still_cannot_be_enrolled_in_for_free(): void
    {
        [, $intent] = $this->newStudent();

        $this->asGuest()->postJson('/api/enrollment/free', ['course_id' => (string) $this->course()->id, 'enrollment_intent_id' => (string) $intent->id])
            ->assertStatus(422)->assertJsonPath('code', 'COURSE_NOT_FREE');
    }

    public function test_a_restricted_student_cannot_use_a_code_to_enrol(): void
    {
        [$student, $intent] = $this->newStudent();
        $this->code(['code' => 'ALLFREE', 'percent_bp' => 10000]);
        User::query()->whereKey($student->id)->update(['status' => 'restricted']);

        $this->enrolFree($intent, $this->course(), 'ALLFREE')->assertStatus(403);
        $this->assertSame(0, DiscountRedemption::query()->count());
    }

    // ---- schedules and history ---------------------------------------------------------------

    public function test_the_courses_installment_plan_is_scaled_to_the_discounted_total(): void
    {
        [$student, $intent] = $this->newStudent();
        $course = $this->course();
        $admin = $this->makeUser('admin');
        $planId = $this->withBearer($admin)->postJson('/api/admin/installment-plans', [
            'course_id' => (string) $course->id, 'name' => 'Three part', 'grace_days' => 3,
            'items' => [
                ['amount_minor' => 30000, 'due_on' => now()->addDays(10)->toDateString()],
                ['amount_minor' => 30000, 'due_on' => now()->addDays(40)->toDateString()],
                ['amount_minor' => 40000, 'due_on' => now()->addDays(70)->toDateString()],
            ],
        ])->assertCreated()->json('data.id');
        $this->withBearer($admin)->postJson("/api/admin/installment-plans/{$planId}/activate")->assertOk();
        $this->code();
        $this->fakeProvider();
        $this->initiate($intent, $course, 'SAVE10')->assertOk();

        $this->confirm($student, Payment::query()->firstOrFail())->assertOk();

        $enrolmentId = DB::table('enrollments')->where('student_id', $student->id)->value('id');
        $amounts = DB::table('student_installments')->where('enrollment_id', $enrolmentId)->orderBy('sequence')->pluck('amount_minor')->map(fn ($a) => (int) $a)->all();
        $this->assertSame([27000, 27000, 36000], $amounts);
        $this->assertSame(90000, array_sum($amounts));
    }

    public function test_changing_or_switching_off_a_code_never_changes_what_was_redeemed(): void
    {
        [$student, $intent] = $this->newStudent();
        $course = $this->course();
        $code = $this->code();
        $this->fakeProvider();
        $this->initiate($intent, $course, 'SAVE10')->assertOk();
        $payment = Payment::query()->firstOrFail();
        $this->confirm($student, $payment)->assertOk();

        $code->forceFill(['active' => false, 'percent_bp' => 5000])->save();
        $course->forceFill(['price' => 1500, 'price_minor' => 150000])->save();

        $this->assertSame(90000, $payment->fresh()->amountMinor());
        $this->assertEquals(900, (float) DB::table('enrollments')->where('student_id', $student->id)->value('total_price'));
        $redemption = DiscountRedemption::query()->firstOrFail();
        $this->assertSame([100000, 10000, 90000, 'SAVE10'], [$redemption->original_total_minor, $redemption->discount_minor, $redemption->final_total_minor, $redemption->code]);
    }
}
