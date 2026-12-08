<?php

namespace Tests\Feature;

use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class PaystackWebhookTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->configurePaystack();
        // Every provider call is faked: no real transaction can take place.
        $this->fakeVerify();
        $this->payment = $this->makePayment($this->makeUser(), $this->makeCourse());
    }

    private function body(mixed $content = null): string
    {
        return json_encode($content ?? [
            'event' => 'charge.success',
            'data' => ['reference' => $this->payment->reference],
        ]);
    }

    private function sign(string $payload, string $secret = self::SECRET): string
    {
        return hash_hmac('sha512', $payload, $secret);
    }

    private function deliver(string $payload, ?string $signature, string $query = '')
    {
        $this->asGuest();
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        if ($signature !== null) {
            $server['HTTP_X_PAYSTACK_SIGNATURE'] = $signature;
        }

        return $this->call('POST', '/api/webhooks/paystack' . $query, [], [], [], $server, $payload);
    }

    private function assertNothingFulfilled(): void
    {
        Http::assertNothingSent();
        $this->assertSame('pending', $this->payment->fresh()->status);
        $this->assertDatabaseCount('enrollments', 0);
        Mail::assertNothingOutgoing();
    }

    public function test_a_validly_signed_charge_is_fulfilled(): void
    {
        $payload = $this->body();

        $this->deliver($payload, $this->sign($payload))->assertOk()->assertJsonPath('message', 'Webhook received');

        $this->assertSame('successful', $this->payment->fresh()->status);
        $this->assertDatabaseCount('enrollments', 1);
        Http::assertSentCount(1);
    }

    public function test_an_invalid_signature_is_rejected(): void
    {
        $payload = $this->body();
        $otherPayload = $this->body(['event' => 'charge.success', 'data' => ['reference' => 'another']]);

        $this->deliver($payload, $this->sign($payload, 'wrong-secret'))->assertUnauthorized();
        // A genuine signature belonging to a different body.
        $this->deliver($payload, $this->sign($otherPayload))->assertUnauthorized();
        $this->deliver($payload . ' ', $this->sign($payload))->assertUnauthorized();

        $this->assertNothingFulfilled();
    }

    public function test_a_missing_signature_is_rejected(): void
    {
        $this->deliver($this->body(), null)->assertUnauthorized()->assertJsonPath('message', 'Invalid signature');

        $this->assertNothingFulfilled();
    }

    public function test_malformed_signatures_are_rejected(): void
    {
        $payload = $this->body();
        $valid = $this->sign($payload);
        $malformed = [
            '', '0', 'not-a-signature', substr($valid, 0, -1), $valid . '0', strtoupper($valid),
            'sha512=' . $valid, hash_hmac('sha256', $payload, self::SECRET), str_repeat('a', 10000),
        ];

        foreach ($malformed as $signature) {
            $this->deliver($payload, $signature)->assertUnauthorized();
        }

        $this->assertNothingFulfilled();
    }

    public function test_a_validly_signed_but_invalid_payload_is_rejected(): void
    {
        $reference = $this->payment->reference;
        $invalid = [
            '', 'not json', '{"event":', '[]', '"charge.success"', 'null',
            $this->body(['data' => ['reference' => $reference]]),
            $this->body(['event' => ['charge.success'], 'data' => ['reference' => $reference]]),
            $this->body(['event' => 'charge.success']),
            $this->body(['event' => 'charge.success', 'data' => $reference]),
            $this->body(['event' => 'charge.success', 'data' => []]),
            $this->body(['event' => 'charge.success', 'data' => ['reference' => '']]),
            $this->body(['event' => 'charge.success', 'data' => ['reference' => [$reference]]]),
            $this->body(['event' => 'charge.success', 'data' => ['reference' => 12345]]),
            $this->body(['event' => 'charge.success', 'data' => ['reference' => true]]),
        ];

        foreach ($invalid as $payload) {
            $this->deliver($payload, $this->sign($payload))->assertStatus(400);
        }

        $this->assertNothingFulfilled();
    }

    public function test_other_events_and_unknown_references_fulfil_nothing(): void
    {
        $other = $this->body(['event' => 'charge.failed', 'data' => ['reference' => $this->payment->reference]]);
        $unknown = $this->body(['event' => 'charge.success', 'data' => ['reference' => 'no-such-reference']]);

        $this->deliver($other, $this->sign($other))->assertOk();
        $this->deliver($unknown, $this->sign($unknown))->assertNotFound();

        $this->assertNothingFulfilled();
    }

    public function test_the_unsigned_query_string_cannot_change_the_outcome(): void
    {
        $payload = $this->body(['event' => 'charge.failed']);
        $query = '?event=charge.success&data[reference]=' . $this->payment->reference;

        $this->deliver($payload, $this->sign($payload), $query)->assertOk();

        $this->assertNothingFulfilled();
    }

    public function test_a_duplicate_delivery_fulfils_only_once(): void
    {
        $payload = $this->body();
        $signature = $this->sign($payload);

        $this->deliver($payload, $signature)->assertOk();
        $paidAt = $this->payment->fresh()->updated_at;
        $this->travel(5)->minutes();
        $this->deliver($payload, $signature)->assertOk()->assertJsonPath('message', 'Payment already verified');

        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseHas('enrollments', ['amount_paid' => 100.0, 'balance_due' => 0.0]);
        $this->assertEquals($paidAt, $this->payment->fresh()->updated_at);
        Http::assertSentCount(1);
    }

    public function test_a_rejected_signature_is_logged_without_secrets(): void
    {
        Log::spy();
        $payload = $this->body();
        $sent = $this->sign($payload, 'wrong-secret');

        $this->deliver($payload, $sent)->assertUnauthorized();

        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($sent, $payload) {
            $logged = $message . json_encode($context);

            return array_keys($context) === ['ip']
                && ! str_contains($logged, self::SECRET)
                && ! str_contains($logged, $sent)
                && ! str_contains($logged, $this->sign($payload));
        });
    }

    public function test_the_signature_is_compared_in_constant_time(): void
    {
        $source = file_get_contents(app_path('Support/Payments/PaystackGateway.php'));

        $this->assertStringContainsString("hash_equals(hash_hmac('sha512', \$payload, \$this->secretKey), \$signature)", $source);
    }
}
