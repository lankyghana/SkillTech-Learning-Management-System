<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SecurityControlsTest extends TestCase
{
    use RefreshDatabase;

    public function test_auth_endpoint_is_rate_limited(): void
    {
        $payload = ['email' => 'nobody@example.com', 'password' => 'password', 'login_as' => 'student'];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/login', $payload)->assertUnauthorized();
        }

        $this->postJson('/api/login', $payload)->assertStatus(429);
    }

    public function test_auth_limiter_rejects_a_non_text_email_without_a_server_error(): void
    {
        $this->postJson('/api/login', ['email' => ['nobody@example.com'], 'password' => 'password', 'login_as' => 'student'])
            ->assertStatus(422);
    }

    public function test_authentication_and_payment_routes_declare_limiters(): void
    {
        $routes = [
            ['POST', '/api/register', 'throttle:auth'],
            ['POST', '/api/password/reset-request', 'throttle:reset-requests'],
            ['POST', '/api/payments/initiate', 'throttle:payments'],
            ['POST', '/api/payments/verify', 'throttle:payments'],
            ['POST', '/api/webhooks/paystack', 'throttle:webhooks'],
        ];

        foreach ($routes as [$method, $uri, $limiter]) {
            $route = Route::getRoutes()->match(Request::create($uri, $method));
            $this->assertContains($limiter, $route->gatherMiddleware(), $uri);
        }
    }

    public function test_signed_in_users_behind_one_address_do_not_share_a_payment_allowance(): void
    {
        [$first, $second] = array_map(fn (string $email) => User::create([
            'name' => 'Student',
            'email' => $email,
            'password' => 'password',
            'role' => 'student',
            'status' => 'active',
            'has_active_enrollment' => true,
        ])->createToken('auth_token')->plainTextToken, ['first@example.com', 'second@example.com']);

        // An empty request is refused by validation, and still counts towards the limit.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->withToken($first)->postJson('/api/payments/initiate')->assertStatus(422);
        }
        $this->withToken($first)->postJson('/api/payments/initiate')->assertStatus(429);

        $this->app['auth']->forgetGuards();
        $this->withToken($second)->postJson('/api/payments/initiate')->assertStatus(422);
    }

    public function test_https_can_be_forced(): void
    {
        config(['security.force_https' => true]);

        $response = $this->get('/api/login');
        $response->assertStatus(302);
        $this->assertStringStartsWith('https://', (string) $response->headers->get('Location'));
    }

    public function test_cors_uses_configured_origins_and_methods(): void
    {
        config([
            'cors.allowed_origins' => ['https://app.example'],
            'cors.allowed_methods' => ['GET', 'POST'],
        ]);

        $response = $this->withHeaders([
            'Origin' => 'https://app.example',
            'Access-Control-Request-Method' => 'POST',
        ])->options('/api/login');

        $response->assertStatus(204)
            ->assertHeader('Access-Control-Allow-Origin', 'https://app.example')
            ->assertHeader('Access-Control-Allow-Methods', 'GET, POST')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
    }

    public function test_cors_does_not_allow_unconfigured_origins(): void
    {
        config(['cors.allowed_origins' => ['https://app.example', 'https://admin.example']]);

        $response = $this->withHeaders([
            'Origin' => 'https://evil.example',
            'Access-Control-Request-Method' => 'POST',
        ])->options('/api/login');

        $response->assertStatus(204);
        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_webhook_requires_a_matching_signature(): void
    {
        config(['payments.paystack.secret_key' => 'whsec_test_secret']);

        $payload = json_encode(['event' => 'ping']);
        $signature = hash_hmac('sha512', $payload, 'whsec_test_secret');

        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $signature,
        ], $payload)->assertOk()->assertJson(['message' => 'Webhook received']);

        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => str_repeat('0', 128),
        ], $payload)->assertUnauthorized();
    }

    public function test_payment_serialization_hides_sensitive_fields(): void
    {
        $payment = new Payment;
        $payment->paystack_response = ['secret' => 'hidden'];
        $payment->verify_token_hash = hash('sha256', 'hidden');
        $payment->payment_url = 'https://pay.example/session';

        $data = $payment->toArray();

        $this->assertArrayNotHasKey('paystack_response', $data);
        $this->assertArrayNotHasKey('verify_token_hash', $data);
        $this->assertArrayNotHasKey('payment_url', $data);
    }
}
