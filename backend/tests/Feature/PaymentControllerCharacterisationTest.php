<?php

namespace Tests\Feature;

use App\Models\EnrollmentIntent;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * What `POST /api/payments/initiate` and `POST /api/payments/verify` do today (#99).
 *
 * These pin the observable behaviour of the payment controller before it is broken up, and must
 * keep passing, unchanged, after it is: every refusal (status, code and message), the amounts,
 * the record that is written, what the provider is sent and what the redirect link allows.
 *
 * Other suites cover the same routes from their own angle (locking, currency, pricing policy,
 * idempotency, configuration, webhooks). This one fills the gaps, so that together they describe
 * every branch.
 */
class PaymentControllerCharacterisationTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const INITIATE = '/api/payments/initiate';

    private const VERIFY = '/api/payments/verify';

    private array $origin = ['Origin' => 'http://localhost:5173'];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->configurePaystack();
        $this->fakeInitialize();
    }

    /** The first matching stub wins, so a test that needs a different answer starts from a clean client. */
    private function freshHttp(): void
    {
        Http::swap(new Factory);
    }

    private function pending(): User
    {
        return $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
    }

    private function intentFor(User $user, string $state = 'awaiting_course'): EnrollmentIntent
    {
        return EnrollmentIntent::create(['user_id' => $user->id, 'state' => $state]);
    }

    private function owing(float $balance = 80): array
    {
        return ['payment_status' => 'pending', 'amount_paid' => 100 - $balance, 'balance_due' => $balance];
    }

    private function initiate(array $body, $as = null)
    {
        $client = $as ? $this->withBearer($as) : $this->asGuest();

        return $client->postJson(self::INITIATE, $body, $this->origin);
    }

    /** The one request sent to the provider's initialize endpoint. */
    private function sentToProvider(): array
    {
        $sent = Http::recorded(fn (HttpRequest $request) => str_ends_with($request->url(), '/transaction/initialize'));
        $this->assertCount(1, $sent);

        return $sent->first()[0]->data();
    }

    // ---------------------------------------------------------------- initiate: request checks

    public function test_the_request_is_validated(): void
    {
        $student = $this->makeUser();

        $this->initiate([], $student)->assertUnprocessable()->assertJsonValidationErrors('course_id');
        $this->initiate(['course_id' => 'not-a-uuid'], $student)->assertUnprocessable()->assertJsonValidationErrors('course_id');
        $this->initiate(['course_id' => (string) $this->makeCourse()->id, 'payment_type' => 'gift'], $student)->assertUnprocessable()->assertJsonValidationErrors('payment_type');
        $this->initiate(['course_id' => (string) $this->makeCourse()->id, 'enrollment_intent_id' => (string) Str::uuid()], $student)
            ->assertUnprocessable()->assertJsonValidationErrors('enrollment_intent_id');

        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_only_student_accounts_can_pay(): void
    {
        $course = $this->makeCourse();

        foreach (['instructor', 'admin'] as $role) {
            $this->initiate(['course_id' => (string) $course->id], $this->makeUser($role))
                ->assertForbidden()
                ->assertExactJson(['message' => 'Only student accounts can make enrollment payments.']);
        }

        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_a_restricted_account_is_refused_with_its_code(): void
    {
        $student = $this->makeUser('student', ['status' => 'suspended']);

        $this->initiate(['course_id' => (string) $this->makeCourse()->id], $student)
            ->assertForbidden()
            ->assertExactJson(['message' => 'This account is restricted. Please contact an administrator.', 'code' => 'ACCOUNT_RESTRICTED']);

        Http::assertNothingSent();
    }

    public function test_the_portal_flow_is_for_activated_students(): void
    {
        $this->initiate(['course_id' => (string) $this->makeCourse()->id], $this->pending())
            ->assertForbidden()
            ->assertExactJson(['message' => 'Continue your enrollment to access this page.', 'next_step' => 'select-course']);

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_a_course_that_is_not_published_cannot_be_paid_for(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse(null, ['status' => 'draft', 'published' => false]);

        $this->initiate(['course_id' => (string) $course->id], $student)
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Course is not available for enrollment.']);
    }

    // ---------------------------------------------------------------- initiate: enrollment intents

    public function test_an_intent_for_an_account_that_is_already_active_and_enrolled_is_refused(): void
    {
        $student = $this->makeUser();
        $intent = $this->intentFor($student);

        $this->initiate(['enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $this->makeCourse()->id])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'User is already active and enrolled.']);

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_an_intent_must_be_in_a_state_that_can_resume(): void
    {
        $student = $this->pending();

        foreach (['awaiting_course', 'awaiting_payment'] as $state) {
            $this->initiate(['enrollment_intent_id' => (string) $this->intentFor($student, $state)->id, 'course_id' => (string) $this->makeCourse()->id])->assertOk();
        }

        $this->initiate(['enrollment_intent_id' => (string) $this->intentFor($student, 'completed')->id, 'course_id' => (string) $this->makeCourse()->id])
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Enrollment intent is not available for payment.']);
    }

    public function test_an_account_that_is_incomplete_but_not_marked_pending_is_normalised_to_pending(): void
    {
        $legacy = $this->makeUser('student', ['status' => 'active', 'has_active_enrollment' => false]);
        $intent = $this->intentFor($legacy);

        $this->initiate(['enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $this->makeCourse()->id])->assertOk();

        $this->assertSame('pending', $legacy->fresh()->status);
    }

    public function test_the_normalisation_is_kept_even_when_the_payment_is_then_refused(): void
    {
        // Pinned as it is: the status is written, and the refusal that follows does not undo it.
        $legacy = $this->makeUser('student', ['status' => 'active', 'has_active_enrollment' => false]);
        $intent = $this->intentFor($legacy, 'completed');

        $this->initiate(['enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $this->makeCourse()->id])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Enrollment intent is not available for payment.');

        $this->assertSame('pending', $legacy->fresh()->status);
    }

    public function test_an_intent_checkout_links_the_intent_to_the_payment(): void
    {
        $student = $this->pending();
        $course = $this->makeCourse();
        $intent = $this->intentFor($student);

        $response = $this->initiate(['enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $course->id])
            ->assertOk()
            ->assertExactJson(['authorization_url' => 'https://checkout.paystack.example/session', 'payment_url' => 'https://checkout.paystack.example/session']);

        $payment = Payment::query()->where('student_id', $student->id)->firstOrFail();
        $intent->refresh();
        $this->assertSame('awaiting_payment', $intent->state);
        $this->assertSame((string) $course->id, (string) $intent->course_id);
        $this->assertSame((string) $payment->id, (string) $intent->payment_id);
        $this->assertSame((string) $payment->reference, (string) $intent->reference);
        $this->assertNotNull($response->json('payment_url'));
    }

    public function test_a_second_checkout_for_the_same_intent_replaces_the_first(): void
    {
        $student = $this->pending();
        $course = $this->makeCourse();
        $intent = $this->intentFor($student);
        $body = ['enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $course->id];

        $this->initiate($body)->assertOk();
        $first = Payment::query()->where('student_id', $student->id)->firstOrFail();
        $this->initiate($body)->assertOk();

        $this->assertSame('failed', $first->fresh()->status);
        $this->assertSame(1, Payment::query()->where('student_id', $student->id)->where('status', 'pending')->count());
        $this->assertNotSame((string) $first->id, (string) $intent->fresh()->payment_id);
    }

    // ---------------------------------------------------------------- initiate: the amount

    public function test_the_enrolment_fee_is_charged_but_never_more_than_the_course_costs(): void
    {
        $student = $this->makeUser();

        $dear = $this->makeCourse(null, ['price' => 100]);
        $this->initiate(['course_id' => (string) $dear->id], $student)->assertOk();
        $this->assertDatabaseHas('payments', ['course_id' => (string) $dear->id, 'amount_minor' => 2000, 'payment_type' => 'enrollment_fee']);

        $cheap = $this->makeCourse(null, ['price' => 15]);
        $this->initiate(['course_id' => (string) $cheap->id], $student)->assertOk();
        $this->assertDatabaseHas('payments', ['course_id' => (string) $cheap->id, 'amount_minor' => 1500]);
    }

    public function test_a_full_payment_without_an_enrolment_charges_the_course_price(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse(null, ['price' => 250]);

        $this->initiate(['course_id' => (string) $course->id, 'payment_type' => 'full'], $student)->assertOk();

        $this->assertDatabaseHas('payments', ['course_id' => (string) $course->id, 'amount_minor' => 25000, 'payment_type' => 'full', 'status' => 'pending']);
    }

    public function test_a_balance_payment_without_an_enrolment_has_nothing_to_pay(): void
    {
        $this->initiate(['course_id' => (string) $this->makeCourse()->id, 'payment_type' => 'balance'], $this->makeUser())
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'There is no payable amount for this enrollment.']);

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_full_and_balance_payments_for_an_enrolment_charge_what_is_owed(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, $this->owing(65));

        foreach (['full', 'balance'] as $type) {
            $this->initiate(['course_id' => (string) $course->id, 'payment_type' => $type], $student)->assertOk();
        }

        $this->assertSame([6500, 6500], Payment::query()->where('student_id', $student->id)->orderBy('created_at')->pluck('amount_minor')->all());
    }

    public function test_an_enrolment_that_is_paid_up_has_nothing_to_pay(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, ['payment_status' => 'paid', 'amount_paid' => 100, 'balance_due' => 0]);

        $this->initiate(['course_id' => (string) $course->id, 'payment_type' => 'balance'], $student)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'There is no payable amount for this enrollment.');
    }

    // ---------------------------------------------------------------- initiate: the checkout and the record

    public function test_the_provider_is_sent_the_amount_the_callback_with_its_state_and_the_metadata(): void
    {
        $student = $this->pending();
        $course = $this->makeCourse();
        $intent = $this->intentFor($student);

        $this->initiate(['enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $course->id])->assertOk();

        $sent = $this->sentToProvider();
        $payment = Payment::query()->where('student_id', $student->id)->firstOrFail();

        $this->assertSame($student->email, $sent['email']);
        $this->assertSame(2000, $sent['amount']);
        $this->assertSame('GHS', $sent['currency']);
        $this->assertSame((string) $payment->reference, $sent['reference']);
        $this->assertSame(
            ['course_id' => (string) $course->id, 'user_id' => (string) $student->id, 'enrollment_intent_id' => (string) $intent->id],
            $sent['metadata']
        );

        // The browser comes back to the front end with a one-time state; only its hash is stored.
        $this->assertStringStartsWith('http://localhost:5173/enrollment-success?state=', $sent['callback_url']);
        parse_str((string) parse_url($sent['callback_url'], PHP_URL_QUERY), $query);
        $this->assertSame(64, strlen($query['state']));
        $this->assertSame(hash('sha256', $query['state']), $payment->verify_token_hash);
        $this->assertNull($payment->verify_token_used_at);
    }

    public function test_a_signed_in_checkout_sends_no_intent_in_the_metadata(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, $this->owing());

        $this->initiate(['course_id' => (string) $course->id, 'payment_type' => 'balance'], $student)->assertOk();

        $this->assertSame(['course_id' => (string) $course->id, 'user_id' => (string) $student->id], $this->sentToProvider()['metadata']);
    }

    public function test_the_payment_that_is_recorded(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse(null, ['price' => 100]);

        $this->initiate(['course_id' => (string) $course->id], $student)->assertOk();

        $payment = Payment::query()->where('student_id', $student->id)->firstOrFail();
        $this->assertSame('pending', $payment->status);
        $this->assertSame('paystack', $payment->gateway);
        $this->assertSame('paystack', $payment->payment_method);
        $this->assertSame('enrollment_fee', $payment->payment_type);
        $this->assertSame((string) $course->id, (string) $payment->course_id);
        $this->assertSame(20.0, (float) $payment->amount);
        $this->assertSame(2000, (int) $payment->amount_minor);
        $this->assertSame('GHS', $payment->currency);
        $this->assertSame((string) $payment->reference, (string) $payment->paystack_reference);
        $this->assertSame('https://checkout.paystack.example/session', $payment->payment_url);
        $this->assertSame('https://checkout.paystack.example/session', $payment->paystack_response['data']['authorization_url']);
        $this->assertSame(10000, (int) $payment->agreed_total_minor);
        $this->assertSame(64, strlen((string) $payment->verify_token_hash));
    }

    public function test_the_agreed_total_is_the_enrolments_not_the_current_price(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse(null, ['price' => 300]);
        $this->makeEnrollment($student, $course, ['total_price' => 120, 'balance_due' => 50, 'amount_paid' => 70, 'payment_status' => 'pending']);

        $this->initiate(['course_id' => (string) $course->id, 'payment_type' => 'balance'], $student)->assertOk();

        $this->assertDatabaseHas('payments', ['student_id' => $student->id, 'amount_minor' => 5000, 'agreed_total_minor' => 12000]);
    }

    public function test_a_course_in_another_currency_is_charged_in_it(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse(null, ['currency' => 'usd']);

        $this->initiate(['course_id' => (string) $course->id], $student)->assertOk();

        $this->assertSame('USD', $this->sentToProvider()['currency']);
        $this->assertDatabaseHas('payments', ['student_id' => $student->id, 'currency' => 'USD']);
    }

    public function test_the_signed_in_checkout_marks_that_students_earlier_pending_payments_for_the_course_failed(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $other = $this->makeCourse();
        $this->makeEnrollment($student, $course, $this->owing());
        $mine = $this->makePayment($student, $course);
        $elsewhere = $this->makePayment($student, $other);
        $someoneElses = $this->makePayment($this->makeUser(), $course);
        $done = $this->makePayment($student, $course, ['status' => 'successful']);

        $this->initiate(['course_id' => (string) $course->id, 'payment_type' => 'balance'], $student)->assertOk();

        $this->assertSame('failed', $mine->fresh()->status);
        $this->assertSame('pending', $elsewhere->fresh()->status);
        $this->assertSame('pending', $someoneElses->fresh()->status);
        $this->assertSame('successful', $done->fresh()->status);
        $this->assertSame(1, Payment::query()->where('student_id', $student->id)->where('course_id', (string) $course->id)->where('status', 'pending')->count());
    }

    public function test_a_provider_that_gives_no_payment_address_leaves_everything_as_it_was(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, $this->owing());
        $earlier = $this->makePayment($student, $course);
        $this->freshHttp();
        Http::fake(['https://api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => '']], 200)]);

        $this->initiate(['course_id' => (string) $course->id, 'payment_type' => 'balance'], $student)
            ->assertStatus(502)
            ->assertExactJson(['message' => 'Payment URL was not generated.']);

        $this->assertSame('pending', $earlier->fresh()->status);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_a_price_that_changed_while_the_checkout_was_opened_is_refused(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, $this->owing(80));
        Http::fake(function (HttpRequest $request) use ($student, $course) {
            // The balance changes while the provider is being asked.
            DB::table('enrollments')->where('student_id', $student->id)->where('course_id', (string) $course->id)->update(['balance_due' => 30]);

            return Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.example/session']], 200);
        });

        $this->initiate(['course_id' => (string) $course->id, 'payment_type' => 'balance'], $student)
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Your balance changed while the payment was starting. Please try again.', 'code' => 'BALANCE_CHANGED']);

        $this->assertDatabaseCount('payments', 0);
    }

    // ---------------------------------------------------------------- verify: who may ask

    private function verifiable(array $overrides = [], string $state = 'state-abc'): array
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $payment = $this->makePayment($student, $course, array_merge(['verify_token_hash' => hash('sha256', $state)], $overrides));

        return [$student, $course, $payment];
    }

    public function test_an_unknown_reference_is_refused(): void
    {
        $this->asGuest()->postJson(self::VERIFY, ['reference' => 'nothing-like-it', 'state' => 'x'])->assertForbidden();
        $this->postJson(self::VERIFY, [])->assertUnprocessable()->assertJsonValidationErrors('reference');
    }

    public function test_a_signed_in_account_that_is_not_the_payer_is_told_which_account_it_is(): void
    {
        [, , $payment] = $this->verifiable();

        $this->withBearer($this->makeUser())->postJson(self::VERIFY, ['reference' => $payment->reference])
            ->assertForbidden()
            ->assertExactJson(['message' => 'You are signed in to a different account. Sign out to continue.', 'code' => 'ACCOUNT_MISMATCH']);
    }

    public function test_a_payer_who_is_not_a_student_cannot_verify(): void
    {
        $this->fakeVerify();
        $instructor = $this->makeUser('instructor');
        $payment = $this->makePayment($instructor, $this->makeCourse(), ['verify_token_hash' => hash('sha256', 's')]);

        $this->withBearer($instructor)->postJson(self::VERIFY, ['reference' => $payment->reference])->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_a_guest_needs_the_state_from_the_redirect(): void
    {
        [, , $payment] = $this->verifiable();

        foreach ([[], ['state' => ''], ['state' => 'wrong']] as $extra) {
            $this->asGuest()->postJson(self::VERIFY, ['reference' => $payment->reference] + $extra)->assertForbidden();
        }
    }

    public function test_a_link_that_was_used_is_refused_before_the_provider_is_asked(): void
    {
        $this->fakeVerify();
        [, , $payment] = $this->verifiable(['verify_token_used_at' => now()]);

        $this->asGuest()->postJson(self::VERIFY, ['reference' => $payment->reference, 'state' => 'state-abc'])
            ->assertStatus(409)
            ->assertExactJson(['code' => 'VERIFY_LINK_USED', 'message' => 'This verification link was already used. Please log in to continue.']);

        Http::assertNothingSent();
    }

    public function test_a_payment_without_a_state_hash_can_be_verified_only_by_proving_the_intent(): void
    {
        $this->fakeVerify();
        $student = $this->pending();
        $payment = $this->makePayment($student, $this->makeCourse());
        $matching = $this->intentFor($student, 'awaiting_payment');
        $matching->update(['reference' => $payment->reference]);
        $stranger = $this->intentFor($this->makeUser(), 'awaiting_payment');
        $wrongReference = $this->intentFor($student, 'awaiting_payment');
        $wrongReference->update(['reference' => 'some-other-reference']);

        $this->asGuest()->postJson(self::VERIFY, ['reference' => $payment->reference])->assertForbidden();
        $this->asGuest()->postJson(self::VERIFY, ['reference' => $payment->reference, 'enrollment_intent_id' => (string) $stranger->id])->assertForbidden();
        $this->asGuest()->postJson(self::VERIFY, ['reference' => $payment->reference, 'enrollment_intent_id' => (string) $wrongReference->id])->assertForbidden();
        Http::assertNothingSent();

        $this->asGuest()->postJson(self::VERIFY, ['reference' => $payment->reference, 'enrollment_intent_id' => (string) $matching->id])
            ->assertOk()
            ->assertJsonPath('user.id', $student->id);
    }

    // ---------------------------------------------------------------- verify: what the provider says

    public function test_a_payment_the_provider_has_not_completed_is_pending(): void
    {
        $this->fakeVerify('abandoned');
        [, , $payment] = $this->verifiable();

        $this->asGuest()->postJson(self::VERIFY, ['reference' => $payment->reference, 'state' => 'state-abc'])
            ->assertStatus(402)
            ->assertExactJson(['message' => 'Payment has not been completed yet.', 'code' => 'PAYMENT_PENDING']);

        $this->assertSame('pending', $payment->fresh()->status);
        // Still usable: nothing was claimed.
        $this->assertNull($payment->fresh()->verify_token_used_at);
    }

    public function test_the_other_outcomes_that_are_not_a_success_are_all_402(): void
    {
        $cases = [
            'failed' => [fn () => $this->fakeVerify('failed'), 'Payment verification failed.'],
            'reversed' => [fn () => $this->fakeVerify('reversed'), 'Payment verification failed.'],
            'amount' => [fn () => $this->fakeVerify('success', 9999), 'Payment amount mismatch.'],
            'currency' => [fn () => $this->fakeVerify('success', 10000, 'USD'), 'Payment currency mismatch.'],
        ];

        foreach ($cases as $name => [$fake, $message]) {
            $this->freshHttp();
            $fake();
            [, , $payment] = $this->verifiable();

            $this->asGuest()->postJson(self::VERIFY, ['reference' => $payment->reference, 'state' => 'state-abc'])
                ->assertStatus(402)
                ->assertExactJson(['message' => $message]);

            $this->assertNotSame('successful', $payment->fresh()->status, $name);
            $this->assertDatabaseCount('enrollments', 0);
        }
    }

    public function test_a_provider_that_cannot_be_reached_or_asked_changes_nothing(): void
    {
        [, , $payment] = $this->verifiable();

        $this->freshHttp();
        Http::fake(['https://api.paystack.co/transaction/verify/*' => Http::response(['status' => false], 500)]);
        $this->asGuest()->postJson(self::VERIFY, ['reference' => $payment->reference, 'state' => 'state-abc'])
            ->assertStatus(502)
            ->assertExactJson(['message' => 'The payment provider could not confirm this transaction.']);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertNull($payment->fresh()->verify_token_used_at);
    }

    public function test_a_payment_of_a_gateway_that_cannot_verify_is_501(): void
    {
        [, , $payment] = $this->verifiable(['gateway' => 'bulkclix', 'payment_method' => 'bulkclix']);

        $this->asGuest()->postJson(self::VERIFY, ['reference' => $payment->reference, 'state' => 'state-abc'])
            ->assertStatus(501)
            ->assertExactJson(['message' => 'Unsupported payment gateway verification.']);
    }

    // ---------------------------------------------------------------- verify: the answer

    public function test_a_guest_who_completes_the_redirect_is_signed_in_once(): void
    {
        $this->fakeVerify();
        [$student, $course, $payment] = $this->verifiable();

        $response = $this->asGuest()->postJson(self::VERIFY, ['reference' => $payment->reference, 'state' => 'state-abc'])
            ->assertOk()
            ->assertJsonPath('user.id', $student->id)
            ->assertJsonPath('course.id', (string) $course->id)
            ->assertJsonPath('course.start_date', $course->start_date->toISOString());

        $this->assertNotEmpty($response->json('token'));
        $this->assertNotNull($payment->fresh()->verify_token_used_at);
        $this->assertSame('successful', $payment->fresh()->status);

        // The token works, and the link does not work a second time.
        $this->app['auth']->forgetGuards();
        $this->withToken($response->json('token'))->getJson('/api/user')->assertOk()->assertJsonPath('id', $student->id);
        $this->asGuest()->postJson(self::VERIFY, ['reference' => $payment->reference, 'state' => 'state-abc'])
            ->assertStatus(409)->assertJsonPath('code', 'VERIFY_LINK_USED');
    }

    public function test_a_signed_in_payer_gets_no_token_and_the_link_is_spent(): void
    {
        $this->fakeVerify();
        [$student, , $payment] = $this->verifiable();

        $this->withBearer($student)->postJson(self::VERIFY, ['reference' => $payment->reference])
            ->assertOk()
            ->assertJsonPath('token', null);

        $this->assertNotNull($payment->fresh()->verify_token_used_at);
    }

    public function test_a_pending_student_is_activated_by_the_payment_and_signed_in(): void
    {
        $this->fakeVerify();
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $payment = $this->makePayment($student, $this->makeCourse(), ['verify_token_hash' => hash('sha256', 'state-abc')]);

        $this->asGuest()->postJson(self::VERIFY, ['reference' => $payment->reference, 'state' => 'state-abc'])
            ->assertOk()
            ->assertJsonPath('user.id', $student->id);

        $this->assertSame('active', $student->fresh()->status);
    }

    public function test_a_student_whose_account_is_not_active_is_paid_but_not_signed_in(): void
    {
        $this->fakeVerify();
        $student = $this->makeUser('student', ['status' => 'suspended']);
        $payment = $this->makePayment($student, $this->makeCourse(), ['verify_token_hash' => hash('sha256', 'state-abc')]);

        $this->asGuest()->postJson(self::VERIFY, ['reference' => $payment->reference, 'state' => 'state-abc'])
            ->assertOk()
            ->assertJsonPath('token', null)
            ->assertJsonPath('user.id', $student->id);

        $this->assertSame('successful', $payment->fresh()->status);
    }

    public function test_verifying_a_payment_that_is_already_successful_asks_the_provider_nothing(): void
    {
        $this->fakeVerify();
        [$student, , $payment] = $this->verifiable(['status' => 'successful']);

        $this->withBearer($student)->postJson(self::VERIFY, ['reference' => $payment->reference])->assertOk();

        Http::assertNothingSent();
    }
}
