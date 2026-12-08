<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\WebhookController;
use App\Mail\EnrollmentConfirmed;
use App\Models\Payment;
use App\Models\User;
use App\Support\Payments\BulkclixGateway;
use App\Support\Payments\GatewayManager;
use App\Support\Payments\HandlesPaymentWebhooks;
use App\Support\Payments\PaystackGateway;
use App\Support\Payments\VerificationMismatch;
use App\Support\Payments\WebhookRejected;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\HeaderBag;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The provider seam (#119): what a gateway must do to receive notifications, and that a payment
 * ends up the same whether the browser or the provider's webhook reported it.
 */
class PaymentGatewaySeamTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->configurePaystack();
    }

    private function read(array $body, ?string $signature = null)
    {
        $payload = json_encode($body);

        return (new PaystackGateway(self::SECRET))->readWebhook($payload, new HeaderBag([
            'x-paystack-signature' => $signature ?? hash_hmac('sha512', $payload, self::SECRET),
        ]));
    }

    public function test_only_a_gateway_that_receives_webhooks_is_complete(): void
    {
        $this->assertInstanceOf(HandlesPaymentWebhooks::class, GatewayManager::resolve('paystack'));
        $this->assertNotInstanceOf(HandlesPaymentWebhooks::class, new BulkclixGateway('', ''));

        $this->assertTrue(GatewayManager::isComplete('paystack'));
        $this->assertFalse(GatewayManager::isComplete('bulkclix'));
    }

    public function test_the_admin_api_will_not_activate_an_incomplete_gateway(): void
    {
        $this->withBearer($this->makeUser('admin'))
            ->putJson('/api/payment-gateway', ['active_gateway' => 'bulkclix'])
            ->assertStatus(422)
            ->assertJsonPath('errors.active_gateway.0', 'Bulkclix is not supported yet. Please use Paystack.');

        $this->assertDatabaseHas('settings', ['key' => 'payment_active_gateway', 'value' => 'paystack']);
    }

    public function test_a_notification_is_reduced_to_a_reference(): void
    {
        // The amount, currency and status in the body are not carried any further.
        $event = $this->read(['event' => 'charge.success', 'data' => [
            'reference' => 'ref-1', 'amount' => 999999, 'currency' => 'USD', 'status' => 'success',
        ]]);

        $this->assertSame(['reference' => 'ref-1'], get_object_vars($event));
        $this->assertNull($this->read(['event' => 'transfer.success', 'data' => ['reference' => 'ref-1']])->reference);
    }

    public function test_nothing_is_read_from_a_notification_that_is_not_authentic(): void
    {
        try {
            $this->read(['event' => 'charge.success', 'data' => ['reference' => 'ref-1']], 'forged');
            $this->fail('A forged notification was accepted.');
        } catch (WebhookRejected $e) {
            $this->assertTrue($e->badSignature);
            $this->assertSame(401, $e->status);
        }
    }

    public function test_the_webhook_address_is_unchanged_and_the_sender_cannot_choose_the_gateway(): void
    {
        $this->fakeVerify();
        $payment = $this->makePayment($this->makeUser(), $this->makeCourse());
        $payload = json_encode(['event' => 'charge.success', 'data' => ['reference' => $payment->reference]]);

        $route = app('router')->getRoutes()->match(Request::create('/api/webhooks/paystack', 'POST'));
        $this->assertSame(WebhookController::class . '@handle', $route->getActionName());
        $this->assertSame('paystack', $route->defaults['gateway']);

        $this->call('POST', '/api/webhooks/paystack?gateway=bulkclix', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $payload, self::SECRET),
        ], $payload)->assertOk();

        $this->assertSame('successful', $payment->fresh()->status);
    }

    public function test_the_webhook_controller_holds_no_provider_specific_code(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/Api/WebhookController.php'));

        foreach (['paystack', 'bulkclix', 'hash_hmac', 'charge.success', 'signature\')'] as $detail) {
            $this->assertStringNotContainsStringIgnoringCase($detail, $source);
        }
    }

    /** @return array<string, array{string, int, string, int, int}> */
    public static function providerAnswers(): array
    {
        // status, amount, currency, expected webhook response, expected callback response
        return [
            'paid exactly' => ['success', 10000, 'GHS', 200, 200],
            'paid one minor unit too much' => ['success', 10001, 'GHS', 200, 200],
            'paid one minor unit too little' => ['success', 9999, 'GHS', 400, 402],
            'paid in another currency' => ['success', 10000, 'USD', 400, 402],
            'failed' => ['failed', 10000, 'GHS', 400, 402],
            'reversed' => ['reversed', 10000, 'GHS', 400, 402],
            'not finished' => ['abandoned', 10000, 'GHS', 409, 402],
        ];
    }

    #[DataProvider('providerAnswers')]
    public function test_the_webhook_and_the_callback_leave_the_same_records(
        string $status,
        int $amount,
        string $currency,
        int $webhookStatus,
        int $callbackStatus,
    ): void {
        $this->fakeVerify($status, $amount, $currency);
        $newcomer = ['status' => 'pending', 'has_active_enrollment' => false];
        $byWebhook = $this->makePayment($this->makeUser('student', $newcomer), $this->makeCourse());
        $byCallback = $this->makePayment($this->makeUser('student', $newcomer), $this->makeCourse());

        $this->sendPaystackWebhook($byWebhook->reference)->assertStatus($webhookStatus);
        $this->viaCallback($byCallback)->assertStatus($callbackStatus);

        $this->assertSame($this->records($byWebhook), $this->records($byCallback));
    }

    /** @return array<string, array{int, string, float}> */
    public static function installmentAmounts(): array
    {
        // amount the provider reports for a 33.33 installment, payment status, balance left of 100
        return [
            'in full' => [3333, 'successful', 46.67],
            'one minor unit short' => [3332, 'failed', 80.0],
        ];
    }

    #[DataProvider('installmentAmounts')]
    public function test_a_part_payment_is_reconciled_in_minor_units_on_both_paths(int $reported, string $status, float $balance): void
    {
        $this->fakeVerify('success', $reported);

        $payments = [];
        foreach (['webhook', 'callback'] as $path) {
            $student = $this->makeUser();
            $course = $this->makeCourse();
            $this->makePayment($student, $course, ['amount' => 20, 'amount_minor' => 2000, 'status' => 'successful']);
            $this->makeEnrollment($student, $course, ['payment_status' => 'pending', 'amount_paid' => 20, 'balance_due' => 80]);
            $payments[$path] = $this->makePayment($student, $course, [
                'amount' => 33.33, 'amount_minor' => 3333, 'payment_type' => 'balance',
            ]);
        }

        $this->sendPaystackWebhook($payments['webhook']->reference);
        $this->viaCallback($payments['callback']);

        foreach ($payments as $payment) {
            $this->assertSame($status, $payment->fresh()->status);
            $this->assertEqualsWithDelta($balance, (float) $this->enrollment($payment)->balance_due, 0.001);
        }
        $this->assertSame($this->records($payments['webhook']), $this->records($payments['callback']));
    }

    /** @return array<string, array{list<string>}> */
    public static function replayOrders(): array
    {
        return [
            'webhook first' => [['webhook', 'callback', 'webhook']],
            'callback first' => [['callback', 'webhook', 'callback']],
        ];
    }

    #[DataProvider('replayOrders')]
    public function test_a_reference_replayed_across_both_paths_is_fulfilled_once(array $order): void
    {
        $this->fakeVerify();
        $payment = $this->makePayment($this->makeUser(), $this->makeCourse());

        foreach ($order as $path) {
            $response = $path === 'webhook' ? $this->sendPaystackWebhook($payment->reference) : $this->viaCallback($payment);
            $response->assertOk();
        }

        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseHas('enrollments', ['amount_paid' => 100.0, 'balance_due' => 0.0]);
        Mail::assertQueued(EnrollmentConfirmed::class, 1);
    }

    public function test_a_mismatch_reported_by_both_paths_is_recorded_once(): void
    {
        $this->fakeVerify('success', 9999);
        $payment = $this->makePayment($this->makeUser(), $this->makeCourse());

        $this->sendPaystackWebhook($payment->reference)->assertStatus(400);
        $this->viaCallback($payment)->assertStatus(402);

        $this->assertCount(1, VerificationMismatch::entries($payment->student_id));
        $this->assertDatabaseCount('enrollments', 0);
    }

    private function viaCallback(Payment $payment)
    {
        return $this->withBearer(User::query()->findOrFail($payment->student_id))
            ->postJson('/api/payments/verify', ['reference' => $payment->reference]);
    }

    private function enrollment(Payment $payment): ?object
    {
        return DB::table('enrollments')
            ->where('student_id', $payment->student_id)
            ->where('course_id', $payment->course_id)
            ->first();
    }

    /** What a verification leaves behind, without the ids that differ between two payments. */
    private function records(Payment $payment): array
    {
        $fresh = $payment->fresh();
        $student = User::query()->findOrFail($payment->student_id);
        $enrollment = $this->enrollment($payment);

        return [
            'payment' => [$fresh->status, $fresh->verified_at !== null],
            'student' => [$student->status, (bool) $student->has_active_enrollment],
            'enrollment' => $enrollment === null ? null : [
                $enrollment->payment_status,
                (float) $enrollment->amount_paid,
                (float) $enrollment->balance_due,
                (float) $enrollment->total_price,
                $enrollment->confirmation_sent_at !== null,
            ],
            'mismatches' => VerificationMismatch::entries($payment->student_id)->pluck('kind')->all(),
            'reviews' => DB::table('payment_reviews')->where('payment_id', $payment->getKey())->count(),
        ];
    }
}
