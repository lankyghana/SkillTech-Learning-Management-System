<?php

namespace Tests\Feature\Admin;

use App\Models\Payment;
use App\Models\PaymentReview;
use App\Models\SecurityAuditLog;
use App\Support\Payments\PaymentSettlement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PaymentManagementTest extends AdminTestCase
{
    // ---- Authorisation ------------------------------------------------------------------

    public function test_only_administrators_can_use_the_payment_endpoints(): void
    {
        $student = $this->makeUser('student');
        $payment = $this->makePayment($student, $this->priced());
        $id = $payment->id;

        foreach ([null, $student, $this->makeUser('instructor')] as $user) {
            $client = $user ? $this->withBearer($user) : $this->asGuest();
            $expected = $user ? 403 : 401;

            $client->getJson('/api/admin/payments')->assertStatus($expected);
            $client->getJson("/api/admin/payments/{$id}")->assertStatus($expected);
            $client->getJson('/api/admin/payments/outstanding')->assertStatus($expected);
            $client->getJson('/api/admin/payments/overdue-installments')->assertStatus($expected);
            $client->getJson('/api/admin/payments/reconciliation')->assertStatus($expected);
            $client->getJson("/api/users/{$student->id}/payments")->assertStatus($expected);
            $client->postJson("/api/admin/payments/{$id}/review", ['decision' => 'reviewed'])->assertStatus($expected);
            $client->postJson("/api/admin/payments/{$id}/reverify", ['reason' => 'because'])->assertStatus($expected);
        }

        $this->assertSame(0, PaymentReview::query()->count());
        Http::assertNothingSent();
    }

    // ---- Listing ------------------------------------------------------------------------

    public function test_listing_filters_by_every_dimension(): void
    {
        $ama = $this->makeUser('student', ['name' => 'Ama Mensah', 'email' => 'ama@example.com']);
        $kofi = $this->makeUser('student', ['name' => 'Kofi Boateng']);
        $python = $this->priced(['title' => 'Python Foundations']);
        $design = $this->priced(['title' => 'Graphic Design']);

        $this->makePayment($ama, $python, ['status' => 'successful', 'verified_at' => now(), 'reference' => 'REF-AMA-1', 'created_at' => now()->subDays(10)]);
        $this->makePayment($ama, $design, ['status' => 'pending', 'reference' => 'REF-AMA-2']);
        $this->makePayment($kofi, $python, ['status' => 'failed', 'payment_method' => 'card', 'gateway' => 'paystack']);
        $this->makePayment($kofi, $design, ['status' => 'successful', 'currency' => 'USD', 'amount' => 50, 'amount_minor' => 5000, 'verified_at' => null]);

        $count = fn (string $query) => $this->asAdmin()->getJson('/api/admin/payments?' . $query)->assertOk()->json('total');

        $this->assertSame(4, $count(''));
        $this->assertSame(2, $count("student_id={$ama->id}"));
        $this->assertSame(2, $count("course_id={$python->id}"));
        $this->assertSame(2, $count('status=successful'));
        $this->assertSame(1, $count('method=card'));
        $this->assertSame(1, $count('currency=usd'));
        $this->assertSame(1, $count('verified=yes'));
        $this->assertSame(3, $count('verified=no'));
        $this->assertSame(1, $count('search=REF-AMA-2'));
        $this->assertSame(2, $count('search=Mensah'));
        $this->assertSame(2, $count('search=Graphic'));
        $this->assertSame(1, $count('from=' . now()->subDays(11)->toDateString() . '&to=' . now()->subDays(9)->toDateString()));
        $this->assertSame(0, $count('search=nothing-like-this'));
        $this->assertSame(0, $count('search=%25'));
    }

    public function test_listing_validates_filters_and_sort_keys(): void
    {
        foreach (['status=refunded', 'sort=paystack_response', 'direction=up', 'verified=maybe', 'currency=EURO', 'per_page=101', 'to=2020-01-01&from=2021-01-01'] as $query) {
            $this->asAdmin()->getJson('/api/admin/payments?' . $query)->assertStatus(422);
        }
    }

    public function test_listing_paginates_and_sorts(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        foreach ([300, 100, 200] as $amount) {
            $this->makePayment($student, $course, ['amount' => $amount, 'amount_minor' => $amount * 100]);
        }

        $response = $this->asAdmin()->getJson('/api/admin/payments?sort=amount&direction=asc&per_page=2')->assertOk();
        $response->assertJsonPath('total', 3)->assertJsonPath('last_page', 2)->assertJsonCount(2, 'data');
        $this->assertSame([10000, 20000], array_column($response->json('data'), 'amount_minor'));
    }

    public function test_totals_cover_the_whole_filtered_set_and_never_mix_currencies(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $this->makePayment($student, $course, ['status' => 'successful', 'amount' => 100, 'amount_minor' => 10000]);
        $this->makePayment($student, $course, ['status' => 'successful', 'amount' => 250, 'amount_minor' => 25000]);
        $this->makePayment($student, $course, ['status' => 'pending', 'amount' => 70, 'amount_minor' => 7000]);
        $this->makePayment($student, $course, ['status' => 'failed', 'amount' => 30, 'amount_minor' => 3000]);
        $this->makePayment($student, $course, ['status' => 'successful', 'currency' => 'USD', 'amount' => 40, 'amount_minor' => 4000]);

        // per_page=1 proves the totals are not just the visible page.
        $totals = $this->asAdmin()->getJson('/api/admin/payments?per_page=1')->assertOk()->json('totals');

        $this->assertCount(2, $totals);
        $this->assertSame(['currency' => 'GHS', 'successful_count' => 2, 'successful_minor' => 35000, 'pending_count' => 1, 'pending_minor' => 7000, 'failed_count' => 1, 'failed_minor' => 3000], $totals[0]);
        $this->assertSame('USD', $totals[1]['currency']);
        $this->assertSame(4000, $totals[1]['successful_minor']);
    }

    public function test_amounts_fall_back_to_the_decimal_when_the_minor_column_is_empty(): void
    {
        $student = $this->makeUser('student');
        $this->makePayment($student, $this->priced(), ['status' => 'successful', 'amount' => 12.34, 'amount_minor' => null]);

        $json = $this->asAdmin()->getJson('/api/admin/payments')->assertOk()->json();

        $this->assertSame(1234, $json['data'][0]['amount_minor']);
        $this->assertSame(1234, $json['totals'][0]['successful_minor']);
    }

    public function test_responses_never_expose_provider_data_or_tokens(): void
    {
        $student = $this->makeUser('student');
        $payment = $this->makePayment($student, $this->priced(), [
            'paystack_response' => ['authorization' => ['card_type' => 'visa', 'last4' => '4081']],
            'verify_token_hash' => 'secret-hash', 'payment_url' => 'https://checkout.example/private',
        ]);

        foreach (['/api/admin/payments', "/api/admin/payments/{$payment->id}", "/api/users/{$student->id}/payments"] as $url) {
            $body = $this->asAdmin()->getJson($url)->assertOk()->getContent();
            foreach (['paystack_response', 'verify_token_hash', 'secret-hash', 'checkout.example', '4081', 'test_secret_key'] as $leak) {
                $this->assertStringNotContainsString($leak, $body, "{$url} leaked {$leak}");
            }
        }
    }

    // ---- Detail and per-student history -------------------------------------------------

    public function test_detail_includes_review_history_and_the_enrolment(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $this->enrolment($student, $course, ['amount_paid' => 400, 'balance_due' => 600]);
        $payment = $this->makePayment($student, $course, ['status' => 'successful', 'amount' => 400, 'amount_minor' => 40000, 'verified_at' => now()]);

        $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/review", ['decision' => 'reviewed', 'note' => 'Matches the bank statement'])->assertCreated();

        $this->asAdmin()->getJson("/api/admin/payments/{$payment->id}")->assertOk()
            ->assertJsonPath('data.id', $payment->id)
            ->assertJsonPath('data.reviews.0.decision', 'reviewed')
            ->assertJsonPath('data.reviews.0.reviewer.id', $this->admin->id)
            ->assertJsonPath('data.latest_review.note', 'Matches the bank statement')
            ->assertJsonPath('data.enrollment.balance_minor', 60000);

        $this->asAdmin()->getJson('/api/admin/payments/' . Str::uuid())->assertNotFound();
        $this->asAdmin()->getJson('/api/admin/payments/not-a-uuid')->assertNotFound();
    }

    public function test_a_students_history_contains_only_that_student(): void
    {
        $ama = $this->makeUser('student');
        $kofi = $this->makeUser('student');
        $course = $this->priced();
        $this->makePayment($ama, $course);
        $this->makePayment($ama, $course, ['status' => 'successful']);
        $this->makePayment($kofi, $course);

        $this->asAdmin()->getJson("/api/users/{$ama->id}/payments")->assertOk()->assertJsonPath('total', 2);
        // A student_id filter cannot widen the path's student.
        $this->asAdmin()->getJson("/api/users/{$ama->id}/payments?student_id={$kofi->id}")->assertOk()->assertJsonPath('total', 2);
        $this->asAdmin()->getJson('/api/users/999999/payments')->assertNotFound();
        $this->asAdmin()->getJson('/api/users/' . Str::uuid() . '/payments')->assertNotFound();
    }

    public function test_the_old_unpaginated_payments_list_is_gone_and_the_admin_list_replaces_it(): void
    {
        $this->makePayment($this->makeUser('student'), $this->priced(), ['status' => 'pending']);

        // GET /api/payments returned up to 500 raw rows with bare ids and nothing called it (#185).
        $this->asAdmin()->getJson('/api/payments')->assertStatus(404);
        $this->asAdmin()->getJson('/api/admin/payments')->assertOk()->assertJsonPath('total', 1);
        $this->asAdmin()->getJson('/api/admin/payments?status=successful')->assertOk()->assertJsonPath('total', 0);
    }

    // ---- Outstanding balances -----------------------------------------------------------

    public function test_outstanding_balances_are_totalled_per_currency_and_exclude_withdrawn_enrolments(): void
    {
        $ghs = $this->priced();
        $usd = $this->priced(['currency' => 'USD', 'price' => 200, 'price_minor' => 20000]);

        $this->enrolment($this->makeUser('student'), $ghs);                                                     // owes 1000 GHS
        $this->enrolment($this->makeUser('student'), $ghs, ['balance_due' => 250, 'payment_deadline' => now()->subDay()]); // owes 250, overdue
        $this->enrolment($this->makeUser('student'), $ghs, ['balance_due' => 0, 'payment_status' => 'paid']);    // settled
        $this->enrolment($this->makeUser('student'), $ghs, ['status' => 'withdrawn', 'withdrawn_at' => now()]);  // not counted
        $this->enrolment($this->makeUser('student'), $usd, ['total_price' => 200, 'balance_due' => 200]);        // owes 200 USD

        $data = $this->asAdmin()->getJson('/api/admin/payments/outstanding')->assertOk()->json('data');

        $this->assertCount(2, $data);
        $this->assertSame(['currency' => 'GHS', 'enrolments' => 2, 'outstanding_minor' => 125000, 'overdue_enrolments' => 1, 'overdue_minor' => 25000, 'credit_enrolments' => 0, 'credit_minor' => 0], $data[0]);
        $this->assertSame('USD', $data[1]['currency']);
        $this->assertSame(20000, $data[1]['outstanding_minor']);

        $this->asAdmin()->getJson("/api/admin/payments/outstanding?course_id={$usd->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->asAdmin()->getJson('/api/admin/payments/outstanding?course_id=nope')->assertStatus(422);
    }

    // ---- Overdue installments -----------------------------------------------------------

    public function test_overdue_installments_use_due_date_plus_grace_and_payments_in_order(): void
    {
        $student = $this->makeUser('student', ['name' => 'Late Payer']);
        $course = $this->priced();
        $enrolment = $this->enrolment($student, $course);
        $plan = $this->asAdmin()->postJson('/api/admin/installment-plans', [
            'course_id' => (string) $course->id, 'name' => 'Overdue plan', 'grace_days' => 5,
            'items' => [
                ['amount_minor' => 40000, 'due_on' => Carbon::today()->subDays(40)->toDateString()],
                ['amount_minor' => 30000, 'due_on' => Carbon::today()->subDays(20)->toDateString()],
                ['amount_minor' => 30000, 'due_on' => Carbon::today()->subDays(3)->toDateString()],   // still within grace
            ],
        ])->assertCreated()->json('data.id');
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$plan}/activate")->assertOk();
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", ['plan_id' => $plan, 'reason' => 'Catch up'])->assertCreated();

        $this->paid($student, $course, 450);   // first installment paid, 5.00 of the second

        $response = $this->asAdmin()->getJson('/api/admin/payments/overdue-installments')->assertOk();
        $rows = $response->json('data');

        $this->assertCount(1, $rows, 'Only the second installment is past due plus grace and unpaid.');
        $this->assertSame(2, $rows[0]['sequence']);
        $this->assertSame(25000, $rows[0]['outstanding_minor']);
        $this->assertSame('Late Payer', $rows[0]['student']['name']);
        $this->assertSame(15, $rows[0]['days_overdue']);
        $response->assertJsonPath('totals.0.currency', 'GHS')->assertJsonPath('totals.0.overdue_minor', 25000)->assertJsonPath('truncated', false);

        // Withdrawing the enrolment takes it out of the report.
        $this->asAdmin()->putJson("/api/enrollments/{$enrolment}", ['status' => 'withdrawn', 'reason' => 'Left'])->assertOk();
        $this->asAdmin()->getJson('/api/admin/payments/overdue-installments')->assertOk()->assertJsonPath('total', 0);
    }

    // ---- Reconciliation -----------------------------------------------------------------

    public function test_reconciliation_reports_disagreements_without_changing_anything(): void
    {
        $course = $this->priced();

        // Enrolment says 500 paid, payments say 300.
        $mismatch = $this->makeUser('student');
        $enrolment = $this->enrolment($mismatch, $course, ['amount_paid' => 500, 'balance_due' => 500]);
        $this->paid($mismatch, $course, 300);

        // Consistent enrolment: must not be listed.
        $fine = $this->makeUser('student');
        $this->enrolment($fine, $course, ['amount_paid' => 200, 'balance_due' => 800]);
        $this->paid($fine, $course, 200);

        // Successful payment with no enrolment, and one that was never marked verified.
        $orphan = $this->makeUser('student');
        $this->paid($orphan, $course, 100, ['verified_at' => null]);

        // Pending for two days (stale at the default 24 hours), and one pending for three hours (stale only at 1 hour).
        $this->makePayment($this->makeUser('student'), $course, ['status' => 'pending', 'created_at' => now()->subDays(2)]);
        $this->makePayment($this->makeUser('student'), $course, ['status' => 'pending', 'created_at' => now()->subHours(3)]);

        $paymentsBefore = DB::table('payments')->get()->toArray();
        $enrolmentsBefore = DB::table('enrollments')->get()->toArray();

        $data = $this->asAdmin()->getJson('/api/admin/payments/reconciliation')->assertOk()->json('data');

        $this->assertSame(1, $data['enrolment_amount_mismatches']['total']);
        $this->assertSame($enrolment, $data['enrolment_amount_mismatches']['items'][0]['enrollment_id']);
        $this->assertSame(50000, $data['enrolment_amount_mismatches']['items'][0]['recorded_paid_minor']);
        $this->assertSame(30000, $data['enrolment_amount_mismatches']['items'][0]['payments_total_minor']);
        $this->assertSame(1, $data['successful_without_enrolment']['total']);
        $this->assertSame(1, $data['successful_unverified']['total']);
        $this->assertSame(1, $data['stale_pending']['total']);
        $this->assertSame(2, DB::table('payments')->where('status', 'pending')->count());

        $this->asAdmin()->getJson('/api/admin/payments/reconciliation?stale_hours=1')->assertOk()->assertJsonPath('data.stale_pending.total', 2);
        $this->asAdmin()->getJson('/api/admin/payments/reconciliation?stale_hours=0')->assertStatus(422);

        $this->assertEquals($paymentsBefore, DB::table('payments')->get()->toArray(), 'Reconciliation is read-only.');
        $this->assertEquals($enrolmentsBefore, DB::table('enrollments')->get()->toArray());
    }

    // ---- Review -------------------------------------------------------------------------

    public function test_a_review_is_a_note_that_never_changes_the_payment(): void
    {
        $student = $this->makeUser('student');
        $payment = $this->makePayment($student, $this->priced(), ['status' => 'successful', 'verified_at' => now()]);
        $before = DB::table('payments')->where('id', $payment->id)->first();

        $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/review", ['decision' => 'flagged', 'note' => 'Amount looks unusual'])
            ->assertCreated()->assertJsonPath('data.decision', 'flagged');

        $this->assertEquals($before, DB::table('payments')->where('id', $payment->id)->first());
        $this->assertSame(1, PaymentReview::query()->count());

        $log = SecurityAuditLog::query()->where('event', 'payment.flagged')->firstOrFail();
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertSame($payment->id, $log->target_id);
    }

    public function test_a_review_cannot_carry_a_change_and_a_flag_needs_a_note(): void
    {
        $payment = $this->makePayment($this->makeUser('student'), $this->priced(), ['status' => 'pending']);
        $url = "/api/admin/payments/{$payment->id}/review";

        $this->asAdmin()->postJson($url, [])->assertStatus(422)->assertJsonValidationErrors('decision');
        $this->asAdmin()->postJson($url, ['decision' => 'approved'])->assertStatus(422);
        $this->asAdmin()->postJson($url, ['decision' => 'flagged'])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->asAdmin()->postJson($url, ['decision' => 'reviewed'])->assertCreated();

        foreach (['status' => 'successful', 'amount' => 1, 'amount_minor' => 1, 'currency' => 'USD', 'reference' => 'x', 'verified_at' => now()->toDateTimeString()] as $field => $value) {
            $this->asAdmin()->postJson($url, ['decision' => 'reviewed', $field => $value])->assertStatus(422)->assertJsonValidationErrors($field);
        }

        $this->assertSame('pending', DB::table('payments')->where('id', $payment->id)->value('status'));
        $this->asAdmin()->postJson('/api/admin/payments/' . Str::uuid() . '/review', ['decision' => 'reviewed'])->assertNotFound();
    }

    public function test_reviews_are_append_only(): void
    {
        $payment = $this->makePayment($this->makeUser('student'), $this->priced());
        $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/review", ['decision' => 'reviewed'])->assertCreated();
        $review = PaymentReview::query()->firstOrFail();

        $this->expectException(\LogicException::class);
        $review->update(['note' => 'rewritten']);
    }

    // ---- Re-verification ----------------------------------------------------------------

    private function pendingPayment(float $amount = 1000): array
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $enrolment = $this->enrolment($student, $course);
        $payment = $this->makePayment($student, $course, ['amount' => $amount, 'amount_minor' => (int) ($amount * 100), 'status' => 'pending']);

        return [$student, $course, $enrolment, $payment];
    }

    public function test_reverify_applies_the_providers_confirmation_exactly_once(): void
    {
        [, , $enrolment, $payment] = $this->pendingPayment();
        $this->fakeVerify('success', 100000);

        $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/reverify", ['reason' => 'Student says they paid'])
            ->assertOk()->assertJsonPath('outcome', 'successful')->assertJsonPath('data.status', 'successful');

        $row = DB::table('enrollments')->where('id', $enrolment)->first();
        $this->assertEqualsWithDelta(1000.0, (float) $row->amount_paid, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $row->balance_due, 0.001);
        $this->assertNotNull(Payment::query()->find($payment->id)->verified_at);

        // A second request must not fulfil again: it is refused, and nothing is counted twice.
        $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/reverify", ['reason' => 'again'])
            ->assertStatus(409)->assertJsonPath('code', 'ALREADY_SUCCESSFUL');
        $this->assertEqualsWithDelta(1000.0, (float) DB::table('enrollments')->where('id', $enrolment)->value('amount_paid'), 0.001);

        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'payment.reverify_requested')->count());
        $log = SecurityAuditLog::query()->where('event', 'payment.reverified')->firstOrFail();
        $this->assertSame('Student says they paid', $log->reason);
        $this->assertSame('pending', $log->context['before']['status']);
        $this->assertSame('successful', $log->context['after']['status']);
    }

    public function test_reverify_leaves_a_payment_the_provider_has_not_completed_as_it_was(): void
    {
        [, , $enrolment, $payment] = $this->pendingPayment();
        $this->fakeVerify('abandoned', 100000);

        $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/reverify", ['reason' => 'Check again'])
            ->assertOk()->assertJsonPath('outcome', 'pending')->assertJsonPath('data.status', 'pending');

        $this->assertEqualsWithDelta(0.0, (float) DB::table('enrollments')->where('id', $enrolment)->value('amount_paid'), 0.001);
    }

    public function test_reverify_does_not_credit_a_short_payment(): void
    {
        [, , $enrolment, $short] = $this->pendingPayment();
        $this->fakeVerify('success', 50000);

        $this->asAdmin()->postJson("/api/admin/payments/{$short->id}/reverify", ['reason' => 'Check'])
            ->assertOk()->assertJsonPath('outcome', 'amount_mismatch')->assertJsonPath('data.status', 'failed');

        $this->assertEqualsWithDelta(0.0, (float) DB::table('enrollments')->where('id', $enrolment)->value('amount_paid'), 0.001);
    }

    public function test_reverify_does_not_credit_a_payment_in_the_wrong_currency(): void
    {
        [, , $enrolment, $foreign] = $this->pendingPayment();
        $this->fakeVerify('success', 100000, 'USD');

        $this->asAdmin()->postJson("/api/admin/payments/{$foreign->id}/reverify", ['reason' => 'Check'])
            ->assertOk()->assertJsonPath('outcome', 'currency_mismatch')->assertJsonPath('data.status', 'failed');

        $this->assertEqualsWithDelta(0.0, (float) DB::table('enrollments')->where('id', $enrolment)->value('amount_paid'), 0.001);
    }

    public function test_reverify_reports_a_provider_outage_and_changes_nothing(): void
    {
        [, , , $payment] = $this->pendingPayment();
        Http::fake(['https://api.paystack.co/transaction/verify/*' => Http::response(['message' => 'down'], 500)]);

        $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/reverify", ['reason' => 'Check'])
            ->assertStatus(502)->assertJsonPath('code', 'GATEWAY_UNAVAILABLE');

        $this->assertSame('pending', DB::table('payments')->where('id', $payment->id)->value('status'));
    }

    public function test_reverify_cannot_be_told_what_the_outcome_is(): void
    {
        [, , , $payment] = $this->pendingPayment();
        $url = "/api/admin/payments/{$payment->id}/reverify";

        $this->asAdmin()->postJson($url, [])->assertStatus(422)->assertJsonValidationErrors('reason');
        foreach (['status' => 'successful', 'outcome' => 'successful', 'amount' => 1, 'amount_minor' => 1, 'verified' => true] as $field => $value) {
            $this->asAdmin()->postJson($url, ['reason' => 'Check', $field => $value])->assertStatus(422)->assertJsonValidationErrors($field);
        }

        Http::assertNothingSent();
        $this->assertSame('pending', DB::table('payments')->where('id', $payment->id)->value('status'));
        $this->asAdmin()->postJson('/api/admin/payments/' . Str::uuid() . '/reverify', ['reason' => 'Check'])->assertNotFound();
    }

    public function test_reverify_can_turn_a_failed_payment_into_a_successful_one_once(): void
    {
        [, , $enrolment, $payment] = $this->pendingPayment();
        DB::table('payments')->where('id', $payment->id)->update(['status' => 'failed']);
        $this->fakeVerify('success', 100000);

        $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/reverify", ['reason' => 'Webhook never arrived'])
            ->assertOk()->assertJsonPath('outcome', 'successful')->assertJsonPath('data.status', 'successful');

        $row = DB::table('enrollments')->where('id', $enrolment)->first();
        $this->assertEqualsWithDelta(1000.0, (float) $row->amount_paid, 0.001);
        $this->assertSame('paid', $row->payment_status);
        $this->assertNotNull(DB::table('payments')->where('id', $payment->id)->value('verified_at'));

        $log = SecurityAuditLog::query()->where('event', 'payment.reverified')->firstOrFail();
        $this->assertSame('failed', $log->context['before']['status']);
        $this->assertSame('successful', $log->context['after']['status']);

        // And not again.
        $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/reverify", ['reason' => 'Twice'])->assertStatus(409);
        $this->assertEqualsWithDelta(1000.0, (float) DB::table('enrollments')->where('id', $enrolment)->value('amount_paid'), 0.001);
    }

    public function test_settling_the_same_payment_twice_counts_it_once(): void
    {
        [$student, , $enrolment, $payment] = $this->pendingPayment();
        $this->fakeVerify('success', 100000);

        $first = PaymentSettlement::settle($payment->fresh(), $payment->reference);
        $verifiedAt = DB::table('payments')->where('id', $payment->id)->value('verified_at');

        // The browser check and the webhook both arrive: the second one finds it confirmed.
        $second = PaymentSettlement::settle($payment->fresh(), $payment->reference);

        $this->assertSame([PaymentSettlement::SUCCESSFUL, PaymentSettlement::SUCCESSFUL], [$first, $second]);
        $row = DB::table('enrollments')->where('id', $enrolment)->first();
        $this->assertEqualsWithDelta(1000.0, (float) $row->amount_paid, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $row->balance_due, 0.001);
        $this->assertSame(1, DB::table('payments')->where('student_id', $student->id)->where('status', 'successful')->count());
        $this->assertSame($verifiedAt, DB::table('payments')->where('id', $payment->id)->value('verified_at'), 'The first confirmation time is kept.');
        Http::assertSentCount(1);
    }

    public function test_the_webhook_and_a_reverify_that_follow_each_other_count_the_payment_once(): void
    {
        [, , $enrolment, $payment] = $this->pendingPayment();
        $this->fakeVerify('success', 100000);

        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/reverify", ['reason' => 'After the webhook'])->assertStatus(409);

        $this->assertEqualsWithDelta(1000.0, (float) DB::table('enrollments')->where('id', $enrolment)->value('amount_paid'), 0.001);
    }

    // ---- Currencies are never combined when a payment settles ----------------------------

    public function test_a_payment_in_another_currency_does_not_count_towards_the_balance(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();                                       // 1,000.00 GHS
        $enrolment = $this->enrolment($student, $course, ['amount_paid' => 0, 'balance_due' => 1000]);
        $this->paid($student, $course, 1000, ['currency' => 'USD']);    // confirmed earlier, in dollars
        $payment = $this->makePayment($student, $course, ['amount' => 400, 'amount_minor' => 40000, 'status' => 'pending']);
        $this->fakeVerify('success', 40000);

        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $row = DB::table('enrollments')->where('id', $enrolment)->first();
        $this->assertEqualsWithDelta(400.0, (float) $row->amount_paid, 0.001, 'Only the cedi payment counts.');
        $this->assertEqualsWithDelta(600.0, (float) $row->balance_due, 0.001);
        $this->assertSame('pending', $row->payment_status);
    }

    public function test_a_payment_settled_in_another_currency_is_recorded_but_does_not_pay_the_enrolment(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $enrolment = $this->enrolment($student, $course, ['amount_paid' => 0, 'balance_due' => 1000]);
        // A checkout that was opened in dollars (for example before the course was repriced in cedis).
        $payment = $this->makePayment($student, $course, ['amount' => 1000, 'amount_minor' => 100000, 'currency' => 'USD', 'status' => 'pending']);
        $this->fakeVerify('success', 100000, 'USD');

        $this->sendPaystackWebhook($payment->reference)->assertOk();

        // The provider's confirmation is applied as before ...
        $this->assertSame('successful', DB::table('payments')->where('id', $payment->id)->value('status'));
        // ... but 1,000 USD is not 1,000 GHS.
        $row = DB::table('enrollments')->where('id', $enrolment)->first();
        $this->assertEqualsWithDelta(0.0, (float) $row->amount_paid, 0.001);
        $this->assertEqualsWithDelta(1000.0, (float) $row->balance_due, 0.001);
        $this->assertSame('pending', $row->payment_status);

        // Reconciliation lists the disagreement for an administrator, with the currencies marked as mixed.
        $items = $this->asAdmin()->getJson('/api/admin/payments/reconciliation')->assertOk()->json('data.enrolment_amount_mismatches.items');
        $this->assertSame($enrolment, $items[0]['enrollment_id']);
    }

    public function test_the_providers_currency_check_still_rejects_a_mismatch(): void
    {
        [, , $enrolment, $payment] = $this->pendingPayment();
        $this->fakeVerify('success', 100000, 'USD');   // the provider says dollars, the payment says cedis

        $this->sendPaystackWebhook($payment->reference)->assertStatus(400);

        $this->assertSame('failed', DB::table('payments')->where('id', $payment->id)->value('status'));
        $this->assertEqualsWithDelta(0.0, (float) DB::table('enrollments')->where('id', $enrolment)->value('amount_paid'), 0.001);
    }

    public function test_payments_in_the_right_currency_still_settle_exactly_as_before(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $enrolment = $this->enrolment($student, $course, ['amount_paid' => 0, 'balance_due' => 1000]);
        $first = $this->makePayment($student, $course, ['amount' => 400, 'amount_minor' => 40000, 'status' => 'pending']);
        $second = $this->makePayment($student, $course, ['amount' => 600, 'amount_minor' => 60000, 'status' => 'pending']);

        Http::fake(['https://api.paystack.co/transaction/verify/*' => Http::sequence()
            ->push(['status' => true, 'data' => ['status' => 'success', 'amount' => 40000, 'currency' => 'GHS']], 200)
            ->push(['status' => true, 'data' => ['status' => 'success', 'amount' => 60000, 'currency' => 'GHS']], 200)]);

        $this->sendPaystackWebhook($first->reference)->assertOk();
        $this->assertEqualsWithDelta(400.0, (float) DB::table('enrollments')->where('id', $enrolment)->value('amount_paid'), 0.001);
        $this->assertSame('pending', DB::table('enrollments')->where('id', $enrolment)->value('payment_status'));

        $this->sendPaystackWebhook($second->reference)->assertOk();

        $row = DB::table('enrollments')->where('id', $enrolment)->first();
        $this->assertEqualsWithDelta(1000.0, (float) $row->amount_paid, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $row->balance_due, 0.001);
        $this->assertSame('paid', $row->payment_status);
    }

    // ---- A payment that arrives for a withdrawn enrolment --------------------------------

    private function withdrawnWithOpenCheckout(): array
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $enrolment = $this->enrolment($student, $course);
        $payment = $this->makePayment($student, $course, ['amount' => 1000, 'amount_minor' => 100000, 'status' => 'pending']);
        // The student opened checkout, then an administrator withdrew them.
        $this->asAdmin()->putJson("/api/enrollments/{$enrolment}", ['status' => 'withdrawn', 'reason' => 'Left the programme'])->assertOk();

        return [$student, $course, $enrolment, $payment];
    }

    public function test_a_payment_that_settles_after_withdrawal_is_recorded_and_flagged_for_an_administrator(): void
    {
        [$student, , $enrolment, $payment] = $this->withdrawnWithOpenCheckout();
        $this->fakeVerify('success', 100000);

        $this->sendPaystackWebhook($payment->reference)->assertOk();

        // The money is on record; the enrolment is not brought back and the student's access is not restored.
        $this->assertSame('successful', DB::table('payments')->where('id', $payment->id)->value('status'));
        $row = DB::table('enrollments')->where('id', $enrolment)->first();
        $this->assertSame('withdrawn', $row->status);
        $this->assertEqualsWithDelta(1000.0, (float) $row->amount_paid, 0.001);
        $this->assertNull($row->confirmation_sent_at);

        // It is flagged, with something an administrator can act on.
        $review = PaymentReview::query()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame('flagged', $review->decision);
        $this->assertNull($review->reviewer_id);
        $this->assertStringContainsString('withdrawn enrolment', (string) $review->note);

        $log = SecurityAuditLog::query()->where('event', 'payment.received_on_withdrawn_enrollment')->firstOrFail();
        $this->assertNull($log->actor_id);
        $this->assertSame('payment', $log->target_type);
        $this->assertSame($payment->id, $log->target_id);
        $this->assertSame($student->id, $log->subject_id);
        $this->assertSame($enrolment, $log->context['after']['enrollment_id']);
        $this->assertSame(100000, $log->context['after']['amount_minor']);
        $this->assertSame('GHS', $log->context['after']['currency']);

        // Visible on the payment itself and in reconciliation.
        $this->asAdmin()->getJson("/api/admin/payments/{$payment->id}")->assertOk()->assertJsonPath('data.latest_review.decision', 'flagged');
        $report = $this->asAdmin()->getJson('/api/admin/payments/reconciliation')->assertOk()->json('data');
        $this->assertSame(1, $report['received_on_withdrawn_enrolment']['total']);
        $this->assertSame($payment->id, $report['received_on_withdrawn_enrolment']['payments'][0]['id']);
    }

    public function test_the_flag_is_written_once_however_often_the_payment_settles(): void
    {
        [, , , $payment] = $this->withdrawnWithOpenCheckout();
        $this->fakeVerify('success', 100000);

        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $this->sendPaystackWebhook($payment->reference)->assertOk();
        PaymentSettlement::settle($payment->fresh(), $payment->reference);

        $this->assertSame(1, PaymentReview::query()->where('payment_id', $payment->id)->count());
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'payment.received_on_withdrawn_enrollment')->count());
    }

    public function test_an_administrator_decision_does_not_hide_the_payment_from_reconciliation(): void
    {
        [, , , $payment] = $this->withdrawnWithOpenCheckout();
        $this->fakeVerify('success', 100000);
        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/review", ['decision' => 'reviewed', 'note' => 'Refunded in the Paystack dashboard'])->assertCreated();

        $this->asAdmin()->getJson('/api/admin/payments/reconciliation')->assertOk()->assertJsonPath('data.received_on_withdrawn_enrolment.total', 1);
        $this->asAdmin()->getJson("/api/admin/payments/{$payment->id}")->assertOk()->assertJsonPath('data.latest_review.decision', 'reviewed');
    }

    public function test_a_payment_made_before_withdrawal_is_not_flagged_and_an_active_enrolment_is_unaffected(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $enrolment = $this->enrolment($student, $course);
        $payment = $this->makePayment($student, $course, ['amount' => 1000, 'amount_minor' => 100000, 'status' => 'pending']);
        $this->fakeVerify('success', 100000);

        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->assertSame('active', DB::table('enrollments')->where('id', $enrolment)->value('status'));
        $this->assertSame(0, PaymentReview::query()->count());
        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'payment.received_on_withdrawn_enrollment')->count());
        $this->asAdmin()->getJson('/api/admin/payments/reconciliation')->assertOk()->assertJsonPath('data.received_on_withdrawn_enrolment.total', 0);
    }

    // ---- Review history ------------------------------------------------------------------

    public function test_the_latest_review_is_deterministic_when_reviews_share_a_second(): void
    {
        $payment = $this->makePayment($this->makeUser('student'), $this->priced());
        $sameSecond = now()->startOfSecond();

        // Time-ordered ids, inserted newest first so that insertion order cannot be what decides.
        foreach ([['00000000-0000-7000-8000-000000000002', 'flagged', 'Second thoughts'], ['00000000-0000-7000-8000-000000000001', 'reviewed', null]] as [$id, $decision, $note]) {
            DB::table('payment_reviews')->insert(['id' => $id, 'payment_id' => $payment->id, 'reviewer_id' => $this->admin->id, 'decision' => $decision, 'note' => $note, 'created_at' => $sameSecond]);
        }

        for ($i = 0; $i < 3; $i++) {
            $this->asAdmin()->getJson("/api/admin/payments/{$payment->id}")->assertOk()->assertJsonPath('data.latest_review.decision', 'flagged');
        }
        $this->assertSame('flagged', Payment::query()->with('latestReview')->find($payment->id)->latestReview->decision);
        $this->assertSame(['flagged', 'reviewed'], Payment::query()->find($payment->id)->reviews->pluck('decision')->all());
        $this->assertSame(['flagged', 'reviewed'], array_column($this->asAdmin()->getJson("/api/admin/payments/{$payment->id}")->json('data.reviews'), 'decision'));
    }

    public function test_reviews_cannot_be_changed_or_removed_in_bulk_either(): void
    {
        $payment = $this->makePayment($this->makeUser('student'), $this->priced());
        $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/review", ['decision' => 'reviewed', 'note' => 'Original'])->assertCreated();
        $before = DB::table('payment_reviews')->get()->toArray();

        foreach ([
            fn () => PaymentReview::query()->delete(),
            fn () => PaymentReview::query()->where('payment_id', $payment->id)->delete(),
            fn () => PaymentReview::query()->update(['note' => 'Rewritten']),
            fn () => PaymentReview::query()->truncate(),
            fn () => PaymentReview::query()->firstOrFail()->delete(),
            fn () => PaymentReview::query()->increment('id'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A payment review was changed or removed.');
            } catch (\LogicException $e) {
                $this->assertSame('Payment reviews cannot be changed or deleted.', $e->getMessage());
            }
        }

        $this->assertEquals($before, DB::table('payment_reviews')->get()->toArray());
    }

    public function test_a_confirmed_payment_cannot_be_downgraded_by_reverify(): void
    {
        $student = $this->makeUser('student');
        $payment = $this->makePayment($student, $this->priced(), ['status' => 'successful', 'verified_at' => now()]);
        $this->fakeVerify('failed');

        $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/reverify", ['reason' => 'Check'])->assertStatus(409);

        $this->assertSame('successful', DB::table('payments')->where('id', $payment->id)->value('status'));
        Http::assertNothingSent();
    }
}
