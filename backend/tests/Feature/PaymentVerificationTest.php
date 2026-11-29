<?php

namespace Tests\Feature;

use App\Mail\EnrollmentConfirmed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class PaymentVerificationTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const URL = '/api/payments/verify';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePaystack();
        Mail::fake();
    }

    private function link(string $state = 'state-abc'): array
    {
        return ['verify_token_hash' => hash('sha256', $state)];
    }

    public function test_signed_in_owner_can_verify_without_a_state_token(): void
    {
        $this->fakeVerify();
        $student = $this->makeUser();
        $payment = $this->makePayment($student, $this->makeCourse(), $this->link());

        $this->withBearer($student)->postJson(self::URL, ['reference' => $payment->reference])
            ->assertOk()
            ->assertJsonPath('token', null)
            ->assertJsonPath('user.id', $student->id);

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'successful']);
        $this->assertDatabaseHas('enrollments', ['student_id' => $student->id, 'payment_status' => 'paid']);

        // The redirect link can no longer be used to sign anyone in.
        $this->asGuest()->postJson(self::URL, ['reference' => $payment->reference, 'state' => 'state-abc'])
            ->assertStatus(409);
    }

    public function test_signed_in_student_cannot_verify_another_students_payment(): void
    {
        $this->fakeVerify();
        $owner = $this->makeUser();
        $payment = $this->makePayment($owner, $this->makeCourse(), $this->link());

        $this->withBearer($this->makeUser())
            ->postJson(self::URL, ['reference' => $payment->reference, 'state' => 'state-abc'])
            ->assertForbidden();

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'pending']);
        $this->assertDatabaseCount('enrollments', 0);
        Http::assertNothingSent();
    }

    public function test_guest_without_the_state_token_cannot_verify(): void
    {
        $this->fakeVerify();
        $payment = $this->makePayment($this->makeUser(), $this->makeCourse(), $this->link());

        $this->asGuest()->postJson(self::URL, ['reference' => $payment->reference, 'state' => 'wrong'])
            ->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_client_cannot_claim_success_when_the_provider_says_failed(): void
    {
        $this->fakeVerify('failed');
        $student = $this->makeUser();
        $payment = $this->makePayment($student, $this->makeCourse());

        $this->withBearer($student)->postJson(self::URL, [
            'reference' => $payment->reference,
            'status' => 'success',
            'amount' => 100,
        ])->assertStatus(402);

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'failed']);
        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_unfinished_payment_stays_pending(): void
    {
        foreach (['ongoing', 'pending', 'processing', 'queued', 'abandoned'] as $providerStatus) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::preventStrayRequests();
            $this->fakeVerify($providerStatus);
            $student = $this->makeUser();
            $payment = $this->makePayment($student, $this->makeCourse());

            $this->withBearer($student)->postJson(self::URL, ['reference' => $payment->reference])
                ->assertStatus(402)
                ->assertJsonPath('code', 'PAYMENT_PENDING');

            $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'pending']);
        }

        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_provider_outage_does_not_mark_the_payment_failed(): void
    {
        Http::fake(['https://api.paystack.co/transaction/verify/*' => Http::response('upstream error', 500)]);
        $student = $this->makeUser();
        $payment = $this->makePayment($student, $this->makeCourse());

        $this->withBearer($student)->postJson(self::URL, ['reference' => $payment->reference])
            ->assertStatus(502);

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'pending']);
    }

    public function test_unreachable_provider_does_not_mark_the_payment_failed(): void
    {
        Http::fake(['https://api.paystack.co/*' => Http::failedConnection()]);
        $student = $this->makeUser();
        $payment = $this->makePayment($student, $this->makeCourse());

        $this->withBearer($student)->postJson(self::URL, ['reference' => $payment->reference])
            ->assertStatus(502);

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'pending']);
    }

    public function test_email_queue_failure_keeps_the_payment_and_allows_a_resend(): void
    {
        $this->fakeVerify();
        Exceptions::fake();
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('Queue unavailable'));
        $student = $this->makeUser();
        $payment = $this->makePayment($student, $this->makeCourse());

        $this->withBearer($student)->postJson(self::URL, ['reference' => $payment->reference])->assertOk();

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'successful']);
        $this->assertDatabaseHas('enrollments', ['student_id' => $student->id, 'confirmation_sent_at' => null]);
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_underpayment_is_rejected(): void
    {
        $this->fakeVerify('success', 100);
        $student = $this->makeUser();
        $payment = $this->makePayment($student, $this->makeCourse());

        $this->withBearer($student)->postJson(self::URL, ['reference' => $payment->reference])
            ->assertStatus(402);

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'failed']);
        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_webhook_then_repeated_verification_fulfils_only_once(): void
    {
        $this->fakeVerify();
        $student = $this->makeUser();
        $payment = $this->makePayment($student, $this->makeCourse(), $this->link());

        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $this->withBearer($student)->postJson(self::URL, ['reference' => $payment->reference])->assertOk();
        $this->withBearer($student)->postJson(self::URL, ['reference' => $payment->reference])->assertOk();

        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseHas('enrollments', ['amount_paid' => 100.0, 'balance_due' => 0.0]);
        $this->assertSame($payment->reference, $payment->fresh()->reference);
        Mail::assertQueued(EnrollmentConfirmed::class, 1);
        Http::assertSentCount(1);
    }

    public function test_webhook_does_not_fail_or_fulfil_an_unconfirmed_payment(): void
    {
        $this->fakeVerify('ongoing');
        $payment = $this->makePayment($this->makeUser(), $this->makeCourse());

        $this->sendPaystackWebhook($payment->reference)->assertStatus(409);

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'pending']);
        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_failed_fulfilment_leaves_the_payment_retryable(): void
    {
        $this->fakeVerify();
        $payment = $this->makePayment($this->makeUser(), $this->makeCourse());

        // Force fulfilment to fail part way through.
        DB::statement("CREATE TRIGGER block_enrollment BEFORE INSERT ON enrollments BEGIN SELECT RAISE(ABORT, 'blocked'); END");

        $this->sendPaystackWebhook($payment->reference)->assertStatus(502);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'pending']);

        DB::statement('DROP TRIGGER block_enrollment');

        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'successful']);
        $this->assertDatabaseCount('enrollments', 1);
    }

    public function test_guest_redirect_link_signs_in_once_only(): void
    {
        $this->fakeVerify();
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $payment = $this->makePayment($student, $this->makeCourse(), $this->link());
        $body = ['reference' => $payment->reference, 'state' => 'state-abc'];

        $first = $this->asGuest()->postJson(self::URL, $body)->assertOk();
        $this->assertNotEmpty($first->json('token'));

        $this->asGuest()->postJson(self::URL, $body)->assertStatus(409);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_payment_link_never_signs_in_a_non_student(): void
    {
        $this->fakeVerify();
        $student = $this->makeUser();
        $payment = $this->makePayment($student, $this->makeCourse(), $this->link());
        $student->forceFill(['role' => 'admin'])->save();

        $this->asGuest()->postJson(self::URL, ['reference' => $payment->reference, 'state' => 'state-abc'])
            ->assertForbidden()
            ->assertJsonMissingPath('user')
            ->assertJsonMissingPath('token');

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'successful']);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
