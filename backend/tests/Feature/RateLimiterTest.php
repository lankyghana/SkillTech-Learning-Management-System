<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The named limiters in AppServiceProvider that no other test exercises:
 * 'webhooks', 'auth' (registration), 'payments' (by address) and 'account-links'.
 */
class RateLimiterTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private function webhook(string $address = '127.0.0.1')
    {
        $this->app['auth']->forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $address])->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => 'not-a-valid-signature',
        ], json_encode(['event' => 'charge.success', 'data' => ['reference' => 'x']]));
    }

    public function test_the_webhook_allows_thirty_requests_a_minute_then_refuses(): void
    {
        $this->configurePaystack();

        for ($request = 1; $request <= 30; $request++) {
            $this->assertSame(401, $this->webhook()->getStatusCode(), "request {$request}");
        }

        $refused = $this->webhook();
        $this->assertSame(429, $refused->getStatusCode());
        $this->assertNotNull($refused->headers->get('Retry-After'));
    }

    public function test_the_webhook_limit_is_counted_per_address(): void
    {
        $this->configurePaystack();

        for ($request = 1; $request <= 30; $request++) {
            $this->webhook('203.0.113.10');
        }

        $this->assertSame(429, $this->webhook('203.0.113.10')->getStatusCode());
        $this->assertSame(401, $this->webhook('203.0.113.11')->getStatusCode());
    }

    public function test_registration_is_limited_to_five_attempts_a_minute_for_one_email_and_address(): void
    {
        $body = ['email' => 'repeat@example.com'];

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->asGuest()->postJson('/api/register', $body)->assertStatus(422);
        }

        $this->asGuest()->postJson('/api/register', $body)->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_the_registration_limit_ignores_the_case_of_the_email(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->asGuest()->postJson('/api/register', ['email' => 'Mixed@Example.com'])->assertStatus(422);
        }

        $this->asGuest()->postJson('/api/register', ['email' => 'mixed@example.com'])->assertStatus(429);
    }

    public function test_the_registration_limit_for_one_email_does_not_block_another(): void
    {
        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $this->asGuest()->postJson('/api/register', ['email' => 'first@example.com']);
        }

        $this->asGuest()->postJson('/api/register', ['email' => 'second@example.com'])->assertStatus(422);
    }

    public function test_guests_share_the_payment_allowance_of_their_address(): void
    {
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->asGuest()->postJson('/api/payments/verify')->assertStatus(422);
        }

        $this->asGuest()->postJson('/api/payments/verify')->assertStatus(429);
        $this->asGuest()->postJson('/api/payments/initiate')->assertStatus(429);
    }

    public function test_emailed_links_can_be_used_ten_times_a_minute_from_one_address(): void
    {
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->asGuest()->postJson('/api/password/reset')->assertStatus(422);
        }

        $this->asGuest()->postJson('/api/password/reset')->assertStatus(429);
        $this->asGuest()->postJson('/api/admin-invitations/accept')->assertStatus(429);
    }
}
