<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Support\Payments\GatewaySettings;
use FilesystemIterator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class ConfigurationTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const FRONTEND = 'https://frontend.example.test/app';

    protected function setUp(): void
    {
        parent::setUp();

        // Known values, so a developer's local .env cannot affect the results.
        config([
            'app.frontend_url' => self::FRONTEND,
            'cors.allowed_origins' => [],
            'payments.gateway' => 'paystack',
            'payments.paystack' => ['public_key' => 'pk_configured', 'secret_key' => self::SECRET],
        ]);

        Setting::setValue('platform_currency', 'GHS');
        Setting::setValue('enrollment_fee', '20');
    }

    public function test_application_code_reads_the_environment_only_through_configuration(): void
    {
        $offenders = [];

        foreach (['app', 'bootstrap', 'database', 'routes'] as $directory) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(base_path($directory), FilesystemIterator::SKIP_DOTS)
            );

            foreach ($files as $file) {
                $path = str_replace('\\', '/', $file->getPathname());

                if (! str_ends_with($path, '.php') || str_contains($path, '/bootstrap/cache/')) {
                    continue;
                }

                $tokens = array_values(array_filter(
                    \PhpToken::tokenize(file_get_contents($path)),
                    fn (\PhpToken $token) => ! $token->isIgnorable()
                ));

                foreach ($tokens as $i => $token) {
                    $name = ltrim($token->text, '\\');
                    $isCall = in_array($name, ['env', 'getenv'], true)
                        && ($tokens[$i + 1]->text ?? '') === '('
                        && ! in_array($tokens[$i - 1]->text ?? '', ['->', '::', 'function'], true);
                    $isFacade = str_ends_with($name, 'Env') && ($tokens[$i + 1]->text ?? '') === '::';

                    if ($isCall || $isFacade || in_array($token->text, ['$_ENV', '$_SERVER'], true)) {
                        $offenders[] = "{$path}:{$token->line} {$token->text}";
                    }
                }
            }
        }

        $this->assertSame([], $offenders, 'These return nothing when configuration is cached. Read config() instead.');
    }

    public function test_payment_settings_come_from_configuration_unless_an_administrator_saved_them(): void
    {
        $this->assertSame('paystack', GatewaySettings::activeGateway());
        $this->assertSame('pk_configured', GatewaySettings::paystackPublicKey());
        $this->assertSame(self::SECRET, GatewaySettings::paystackSecretKey());

        Setting::setValue('paystack_secret_key', 'sk_saved');

        $this->assertSame('sk_saved', GatewaySettings::paystackSecretKey());
    }

    public function test_unset_payment_keys_read_as_not_configured(): void
    {
        config(['payments.paystack' => ['public_key' => null, 'secret_key' => null]]);

        $this->assertSame('', GatewaySettings::paystackPublicKey());
        $this->assertSame('', GatewaySettings::paystackSecretKey());
    }

    public function test_checkout_returns_to_the_configured_frontend_and_ignores_unlisted_origins(): void
    {
        $this->fakeInitialize();

        $this->startPayment(['Origin' => 'https://attacker.example'])->assertOk();

        Http::assertSent(fn ($request) => str_starts_with($request['callback_url'], self::FRONTEND . '/enrollment-success?state=')
            && $request->hasHeader('Authorization', 'Bearer ' . self::SECRET));
    }

    public function test_checkout_returns_to_an_allowed_origin(): void
    {
        config(['cors.allowed_origins' => ['https://listed.example.test']]);
        $this->fakeInitialize();

        $this->startPayment(['Origin' => 'https://listed.example.test'])->assertOk();

        Http::assertSent(fn ($request) => str_starts_with($request['callback_url'], 'https://listed.example.test/enrollment-success?'));
    }

    public static function brokenConfigurations(): array
    {
        $frontend = 'FRONTEND_URL is not configured.';

        return [
            'no secret key' => [['payments.paystack.secret_key' => null], 502, 'Paystack is not configured.'],
            'no frontend address' => [['app.frontend_url' => null], 500, $frontend],
            'address without a scheme' => [['app.frontend_url' => 'frontend.example.test'], 500, $frontend],
            'address that is not a web link' => [['app.frontend_url' => 'javascript:alert(1)'], 500, $frontend],
            'unknown gateway' => [['payments.gateway' => 'unknown'], 502, 'Unsupported payment gateway.'],
            'unsupported gateway' => [['payments.gateway' => 'bulkclix'], 501, 'Bulkclix payment initialization is not configured on the server.'],
        ];
    }

    #[DataProvider('brokenConfigurations')]
    public function test_broken_configuration_is_reported_without_changing_any_record(array $config, int $status, string $message): void
    {
        config($config);
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, ['balance_due' => 80, 'payment_status' => 'pending']);
        $earlier = $this->makePayment($student, $course);

        $response = $this->withBearer($student)->postJson('/api/payments/initiate', [
            'course_id' => (string) $course->id, 'payment_type' => 'balance',
        ]);

        $response->assertStatus($status)->assertExactJson(['message' => $message]);
        $this->assertSame('pending', $earlier->fresh()->status);
        $this->assertDatabaseCount('payments', 1);
        Http::assertNothingSent();
    }

    public function test_verification_without_a_secret_key_leaves_the_payment_pending(): void
    {
        config(['payments.paystack.secret_key' => null]);
        $student = $this->makeUser();
        $payment = $this->makePayment($student, $this->makeCourse());

        $this->withBearer($student)->postJson('/api/payments/verify', ['reference' => $payment->reference])
            ->assertStatus(501)->assertExactJson(['message' => 'Paystack is not configured.']);

        $this->assertSame('pending', $payment->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_webhook_is_refused_when_no_secret_key_is_configured(): void
    {
        config(['payments.paystack.secret_key' => null]);
        $payment = $this->makePayment($this->makeUser(), $this->makeCourse());
        $payload = json_encode(['event' => 'charge.success', 'data' => ['reference' => $payment->reference]]);

        // Signed with an empty key, which must never be accepted.
        $this->call('POST', '/api/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $payload, ''),
        ], $payload)->assertStatus(400);

        $this->assertSame('pending', $payment->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_webhook_signature_is_checked_with_the_configured_secret_key(): void
    {
        $payment = $this->makePayment($this->makeUser(), $this->makeCourse());
        $this->fakeVerify();

        config(['payments.paystack.secret_key' => 'a_different_key']);
        $this->sendPaystackWebhook($payment->reference)->assertUnauthorized();
        $this->assertSame('pending', $payment->fresh()->status);

        config(['payments.paystack.secret_key' => self::SECRET]);
        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $this->assertSame('successful', $payment->fresh()->status);
    }

    public function test_protected_administrators_are_read_from_configuration(): void
    {
        config(['admin.protected_emails' => ' Owner@Example.test , second@example.test ,']);

        $this->assertSame(['owner@example.test', 'second@example.test'], User::adminEmailAllowlist());
        $this->assertTrue($this->makeUser('admin', ['email' => 'owner@example.test'])->isProtectedAdmin());

        $student = $this->makeUser('student', ['email' => 'second@example.test']);
        $this->assertFalse($student->isProtectedAdmin());
        $this->assertFalse($student->isAdmin());
    }

    public function test_without_a_protected_list_nobody_is_protected_and_admins_keep_access(): void
    {
        config(['admin.protected_emails' => null]);
        $admin = $this->makeUser('admin');

        $this->assertSame([], User::adminEmailAllowlist());
        $this->assertFalse($admin->isProtectedAdmin());
        $this->assertTrue($admin->isAdmin());
    }

    private function startPayment(array $headers)
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, ['balance_due' => 80, 'payment_status' => 'pending']);

        return $this->withBearer($student)->postJson('/api/payments/initiate', [
            'course_id' => (string) $course->id, 'payment_type' => 'balance',
        ], $headers);
    }
}
