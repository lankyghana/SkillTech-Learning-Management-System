<?php

namespace Tests\Feature;

use App\Models\PaymentReview;
use App\Models\SecurityAuditLog;
use App\Support\Payments\VerificationMismatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/** What happens when the provider's amount or currency differs from the payment's (#45). */
class PaymentMismatchTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePaystack();
        Mail::fake();
    }

    /** @return array<string, array{int, string, string}> provider amount, provider currency, kind */
    public static function rejected(): array
    {
        return [
            'underpayment' => [9999, 'GHS', VerificationMismatch::BELOW_EXPECTED],
            'another currency, same figure' => [10000, 'USD', VerificationMismatch::CURRENCY_DIFFERS],
            // A smaller figure in another currency is a currency problem, not a short payment.
            'another currency, smaller figure' => [800, 'USD', VerificationMismatch::CURRENCY_DIFFERS],
            'another currency, larger figure' => [90000, 'NGN', VerificationMismatch::CURRENCY_DIFFERS],
        ];
    }

    #[DataProvider('rejected')]
    public function test_a_short_or_foreign_payment_is_not_confirmed_and_is_recorded_once(int $minor, string $currency, string $kind): void
    {
        $this->fakeVerify('success', $minor, $currency);
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $enrolment = $this->makeEnrollment($student, $course, ['amount_paid' => 0, 'balance_due' => 100, 'payment_status' => 'pending']);
        $payment = $this->makePayment($student, $course);

        // Webhook delivered twice, browser callback twice, and an administrator asking again.
        $this->sendPaystackWebhook($payment->reference)->assertStatus(400);
        $this->sendPaystackWebhook($payment->reference)->assertStatus(400);
        $this->withBearer($student)->postJson('/api/payments/verify', ['reference' => $payment->reference])->assertStatus(402);
        $this->withBearer($student)->postJson('/api/payments/verify', ['reference' => $payment->reference])->assertStatus(402);
        $this->withBearer($this->makeUser('admin'))
            ->postJson("/api/admin/payments/{$payment->id}/reverify", ['reason' => 'Check again'])
            ->assertOk()->assertJsonPath('data.status', 'failed');

        $fresh = $payment->fresh();
        $this->assertSame(['failed', 10000, 'GHS'], [$fresh->status, $fresh->amountMinor(), $fresh->currency]);
        $this->assertNull($fresh->verified_at);

        $row = DB::table('enrollments')->where('id', $enrolment)->first();
        $this->assertEquals([0, 100, 100], [(float) $row->amount_paid, (float) $row->balance_due, (float) $row->total_price]);
        $this->assertDatabaseCount('payments', 1);

        $this->assertSame(1, PaymentReview::query()->where('payment_id', $payment->id)->where('decision', 'flagged')->count());
        $log = SecurityAuditLog::query()->where('event', VerificationMismatch::EVENT)->sole();
        $this->assertSame($student->id, $log->subject_id);
        $this->assertNull($log->actor_id);
        $this->assertEquals([
            'payment_id' => $payment->id,
            'kind' => $kind,
            'expected_amount_minor' => 10000,
            'expected_currency' => 'GHS',
            'provider_amount_minor' => $minor,
            'provider_currency' => $currency,
        ], $log->context['after']);
    }

    public function test_an_overpayment_is_confirmed_for_the_expected_amount_and_flagged_once(): void
    {
        $this->fakeVerify('success', 15000);
        $student = $this->makeUser();
        $course = $this->makeCourse(null, ['price' => 300, 'price_minor' => 30000]);
        $enrolment = $this->makeEnrollment($student, $course, ['amount_paid' => 0, 'balance_due' => 300, 'total_price' => 300, 'payment_status' => 'pending']);
        $payment = $this->makePayment($student, $course);

        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $this->withBearer($student)->postJson('/api/payments/verify', ['reference' => $payment->reference])->assertOk();

        $this->assertSame(['successful', 10000], [$payment->fresh()->status, $payment->fresh()->amountMinor()]);
        $row = DB::table('enrollments')->where('id', $enrolment)->first();
        // The extra 50 is not credited and the agreed total is untouched.
        $this->assertEquals([100, 200, 300], [(float) $row->amount_paid, (float) $row->balance_due, (float) $row->total_price]);

        $this->assertSame(1, PaymentReview::query()->where('payment_id', $payment->id)->count());
        $log = SecurityAuditLog::query()->where('event', VerificationMismatch::EVENT)->sole();
        $this->assertSame(VerificationMismatch::ABOVE_EXPECTED, $log->context['after']['kind']);
        $this->assertSame(15000, $log->context['after']['provider_amount_minor']);
        Http::assertSentCount(1);
    }

    public function test_an_overpayment_found_by_an_administrator_check_follows_the_same_rule(): void
    {
        $this->fakeVerify('success', 15000);
        $student = $this->makeUser();
        $course = $this->makeCourse(null, ['price' => 300, 'price_minor' => 30000]);
        $enrolment = $this->makeEnrollment($student, $course, ['amount_paid' => 0, 'balance_due' => 300, 'total_price' => 300, 'payment_status' => 'pending']);
        $payment = $this->makePayment($student, $course);

        $this->withBearer($this->makeUser('admin'))
            ->postJson("/api/admin/payments/{$payment->id}/reverify", ['reason' => 'Webhook never arrived'])
            ->assertOk()->assertJsonPath('data.status', 'successful');

        $this->assertSame(10000, $payment->fresh()->amountMinor());
        $row = DB::table('enrollments')->where('id', $enrolment)->first();
        $this->assertEquals([100, 200, 300], [(float) $row->amount_paid, (float) $row->balance_due, (float) $row->total_price]);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_reviews', 1);
        $log = SecurityAuditLog::query()->where('event', VerificationMismatch::EVENT)->sole();
        $this->assertSame(15000, $log->context['after']['provider_amount_minor']);
    }

    public function test_reviewing_a_mismatch_neither_removes_it_nor_lets_it_be_recorded_twice(): void
    {
        $this->fakeVerify('success', 4000);
        $student = $this->makeUser();
        $payment = $this->makePayment($student, $this->makeCourse());
        $this->sendPaystackWebhook($payment->reference)->assertStatus(400);

        $admin = $this->makeUser('admin');
        $this->withBearer($admin)
            ->postJson("/api/admin/payments/{$payment->id}/review", ['decision' => 'reviewed', 'note' => 'Student contacted'])
            ->assertCreated();
        $this->sendPaystackWebhook($payment->reference)->assertStatus(400);

        $this->assertSame(
            ['flagged', 'reviewed'],
            PaymentReview::query()->where('payment_id', $payment->id)->pluck('decision')->sort()->values()->all()
        );
        $this->assertSame(1, SecurityAuditLog::query()->where('event', VerificationMismatch::EVENT)->count());
        $this->assertSame('failed', $payment->fresh()->status);
        $report = $this->withBearer($admin)->getJson('/api/admin/payments/reconciliation')
            ->assertOk()->json('data.verification_mismatches');
        $this->assertSame([1, $payment->id], [$report['total'], $report['payments'][0]['id']]);
    }

    public function test_a_matching_payment_leaves_no_mismatch_record(): void
    {
        $this->fakeVerify();
        $student = $this->makeUser();
        $payment = $this->makePayment($student, $this->makeCourse());

        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->assertSame('successful', $payment->fresh()->status);
        $this->assertDatabaseMissing('security_audit_logs', ['event' => VerificationMismatch::EVENT]);
        $this->assertDatabaseCount('payment_reviews', 0);
    }

    public function test_a_provider_failure_or_outage_is_not_a_mismatch(): void
    {
        $student = $this->makeUser();
        $failed = $this->makePayment($student, $this->makeCourse());
        $this->fakeVerify('failed', 1);
        $this->sendPaystackWebhook($failed->reference)->assertStatus(400);

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['https://api.paystack.co/*' => Http::response('down', 500)]);
        $unreachable = $this->makePayment($student, $this->makeCourse());
        $this->sendPaystackWebhook($unreachable->reference)->assertStatus(502);

        $this->assertSame('pending', $unreachable->fresh()->status);
        $this->assertDatabaseMissing('security_audit_logs', ['event' => VerificationMismatch::EVENT]);
    }

    public function test_a_different_report_from_the_provider_is_recorded_again_and_the_first_is_kept(): void
    {
        $student = $this->makeUser();
        $payment = $this->makePayment($student, $this->makeCourse());
        $this->fakeVerify('success', 5000);
        $this->sendPaystackWebhook($payment->reference)->assertStatus(400);

        Http::swap(new Factory);
        Http::preventStrayRequests();
        $this->fakeVerify();
        $this->sendPaystackWebhook($payment->reference)->assertOk();

        // The provider now confirms the full amount. The earlier flag stays on record and listed.
        $this->assertSame('successful', $payment->fresh()->status);
        $this->assertSame(1, PaymentReview::query()->where('payment_id', $payment->id)->count());
        $report = $this->withBearer($this->makeUser('admin'))->getJson('/api/admin/payments/reconciliation')
            ->assertOk()->json('data.verification_mismatches');
        $this->assertSame(1, $report['total']);
        $this->assertSame(5000, $report['payments'][0]['mismatches'][0]['provider_amount_minor']);
    }

    public function test_reconciliation_lists_each_mismatched_payment_with_its_own_currencies(): void
    {
        $student = $this->makeUser();
        $cedis = $this->makePayment($student, $this->makeCourse());
        $dollars = $this->makePayment($student, $this->makeCourse(null, ['currency' => 'USD']), ['currency' => 'USD']);

        $this->fakeVerify('success', 4000);
        $this->sendPaystackWebhook($cedis->reference)->assertStatus(400);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $this->fakeVerify('success', 12000, 'USD');
        $this->sendPaystackWebhook($dollars->reference)->assertOk();

        $report = $this->withBearer($this->makeUser('admin'))->getJson('/api/admin/payments/reconciliation')
            ->assertOk()->json('data.verification_mismatches');

        $this->assertSame(2, $report['total']);
        $byId = collect($report['payments'])->keyBy('id');
        $this->assertSame(['GHS', 'GHS'], [$byId[$cedis->id]['mismatches'][0]['expected_currency'], $byId[$cedis->id]['mismatches'][0]['provider_currency']]);
        $this->assertSame(['USD', 'USD'], [$byId[$dollars->id]['mismatches'][0]['expected_currency'], $byId[$dollars->id]['mismatches'][0]['provider_currency']]);
        // Nothing in the section adds amounts up, and no provider response or secret is in it.
        $this->assertSame(['total', 'payments'], array_keys($report));
        $this->assertStringNotContainsString(self::SECRET, json_encode($report));
        $this->assertArrayNotHasKey('paystack_response', $report['payments'][0]);
    }

    public function test_a_confirmed_payment_is_never_asked_about_or_changed_again(): void
    {
        $this->fakeVerify('success', 1, 'USD');
        $student = $this->makeUser();
        $payment = $this->makePayment($student, $this->makeCourse(), ['status' => 'successful']);

        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $this->withBearer($student)->postJson('/api/payments/verify', ['reference' => $payment->reference])->assertOk();
        $this->withBearer($this->makeUser('admin'))
            ->postJson("/api/admin/payments/{$payment->id}/reverify", ['reason' => 'Check'])->assertStatus(409);

        $this->assertSame(['successful', 10000, 'GHS'], [$payment->fresh()->status, $payment->fresh()->amountMinor(), $payment->fresh()->currency]);
        $this->assertDatabaseMissing('security_audit_logs', ['event' => VerificationMismatch::EVENT]);
        Http::assertNothingSent();
    }
}
