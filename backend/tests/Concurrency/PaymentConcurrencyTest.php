<?php

namespace Tests\Concurrency;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Payments confirmed at the same moment on MySQL. Every request goes through the real routes;
 * only the payment provider is faked. Where an order matters, the first process pauses while it
 * holds the student's row so that the second arrives during the transaction.
 */
class PaymentConcurrencyTest extends ConcurrencyTestCase
{
    /** Pauses after the first locking read of the users table. */
    private const HOLDING_USER_ROW = ['pause' => ['query' => ['from `users`', 'for update'], 'seconds' => 1.5]];

    private const ARRIVING_SECOND = ['delay' => 0.5];

    /** @return array<string, array{int, int}> amounts against a price of 100 */
    public static function pairs(): array
    {
        return [
            'twenty then eighty' => [20, 80],
            'eighty then twenty' => [80, 20],
            'two partial payments' => [30, 25],
            'one arriving after the price is settled' => [100, 20],
            'together more than the price' => [60, 60],
        ];
    }

    #[DataProvider('pairs')]
    public function test_two_payments_confirmed_together_are_both_counted(int $first, int $second): void
    {
        $seed = $this->one('seed', ['payments' => [['amount' => $first], ['amount' => $second]]]);
        $before = $this->state($seed)['deadlocks'];

        $results = $this->together([
            $this->webhook($seed['payments'][0], self::HOLDING_USER_ROW),
            $this->webhook($seed['payments'][1], self::ARRIVING_SECOND),
        ]);

        $this->assertAnswered([200, 200], $results);
        $state = $this->state($seed);
        $this->assertSame(['successful', 'successful'], array_column($state['payments'], 'status'));
        $this->assertBooksBalance($state);
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
        $this->assertSame(1, array_sum(array_column($results, 'mails')), 'The confirmation email is sent once.');
    }

    public function test_many_payments_for_one_student_confirmed_at_once(): void
    {
        for ($round = 1; $round <= 3; $round++) {
            $this->one('reset');
            $seed = $this->one('seed', ['payments' => array_fill(0, 8, ['amount' => 10])]);

            $results = $this->together(array_map(fn (array $payment) => $this->webhook($payment), $seed['payments']));

            $this->assertAnswered(array_fill(0, 8, 200), $results);
            $state = $this->state($seed);
            $this->assertBooksBalance($state);
            $this->assertEqualsWithDelta(80.0, (float) $state['enrollments'][0]['amount_paid'], 0.001, "Round {$round}");
            $this->assertSame(1, array_sum(array_column($results, 'mails')));
        }
    }

    public function test_several_students_confirmed_at_once(): void
    {
        $seeds = [];
        for ($student = 0; $student < 4; $student++) {
            $seeds[] = $this->one('seed', ['payments' => [['amount' => 20], ['amount' => 80], ['amount' => 5]]]);
        }
        $before = $this->state($seeds[0])['deadlocks'];
        // First every student's first enrollment is created at the same moment: each process waits
        // after looking for the enrollment, so all of them have looked before any of them inserts.
        $holding = ['pause' => ['query' => ['from `enrollments`', '`student_id` = ?', '`course_id` = ?'], 'seconds' => 1.0]];
        $first = array_map(fn (array $seed) => $this->webhook($seed['payments'][0], $holding), $seeds);

        $this->assertAnswered(array_fill(0, 4, 200), $this->together($first));

        $jobs = [];
        foreach ($seeds as $seed) {
            foreach (array_slice($seed['payments'], 1) as $payment) {
                $jobs[] = $this->webhook($payment);
            }
        }

        $this->assertAnswered(array_fill(0, 8, 200), $this->together($jobs));

        foreach ($seeds as $seed) {
            $this->assertBooksBalance($this->state($seed));
        }
        // A deadlock would be hidden by the retry, so the database's own counter is checked.
        $this->assertSame($before, $this->state($seeds[0])['deadlocks'], 'A deadlock occurred.');
    }

    public function test_confirmations_and_new_payments_for_several_students_do_not_deadlock(): void
    {
        $seeds = [];
        for ($student = 0; $student < 4; $student++) {
            $seeds[] = $this->enrolledWithPendingBalancePayment();
        }
        $before = $this->state($seeds[0])['deadlocks'];

        for ($round = 1; $round <= 2; $round++) {
            $jobs = [];
            foreach ($seeds as $seed) {
                $waiting = $seed['payments'][1];
                array_push(
                    $jobs,
                    $this->initiate($seed, ['gateway_delay' => 0.2]),
                    $this->webhook($waiting),
                    $this->initiate($seed),
                    $this->verify($waiting, ['reference' => $waiting['reference']], $seed['student_token']),
                );
            }

            $results = $this->together($jobs);

            $statuses = array_column($results, 'status');
            $this->assertSame([], array_diff($statuses, [200, 409]), json_encode(array_column($results, 'errors')));
            $this->assertSame([], array_merge(...array_column($results, 'errors')), "Round {$round}");
        }

        foreach ($seeds as $seed) {
            $state = $this->state($seed);
            $this->assertBooksBalance($state);
            $this->assertEqualsWithDelta(50.0, (float) $state['enrollments'][0]['amount_paid'], 0.001);
            $this->assertLessThanOrEqual(1, count(array_filter($state['payments'], fn ($payment) => $payment['status'] === 'pending')));
        }
        $this->assertSame($before, $this->state($seeds[0])['deadlocks'], 'A deadlock occurred.');
    }

    public function test_one_transaction_confirmed_by_many_requests_at_once_counts_once(): void
    {
        $seed = $this->one('seed', ['payments' => [['amount' => 40, 'type' => 'enrollment_fee']]]);
        $payment = $seed['payments'][0];
        $verify = $this->verify($payment, ['reference' => $payment['reference'], 'state' => $payment['state']]);
        $before = $this->state($seed);

        $results = $this->together([
            $this->webhook($payment), $this->webhook($payment), $this->webhook($payment), $verify, $verify, $verify,
        ]);

        $this->assertAnswered([200, 200, 200], array_slice($results, 0, 3));
        $browser = array_column(array_slice($results, 3), 'status');
        $this->assertSame([], array_diff($browser, [200, 409]), 'Browser checks: ' . json_encode($browser));
        $signedIn = array_filter(array_slice($results, 3), fn (array $result) => ! empty($result['body']['token']));
        $this->assertLessThanOrEqual(1, count($signedIn), 'The return link signs in at most once.');

        $state = $this->state($seed);
        $this->assertBooksBalance($state);
        $this->assertSame($before['tokens'] + count($signedIn), $state['tokens']);
        $this->assertSame(1, array_sum(array_column($results, 'mails')));
    }

    public function test_confirming_a_payment_again_later_changes_nothing(): void
    {
        $seed = $this->one('seed', ['payments' => [['amount' => 40]]]);
        $payment = $seed['payments'][0];
        $this->together([$this->webhook($payment)]);
        $first = $this->state($seed);

        $results = $this->together([
            $this->webhook($payment),
            $this->verify($payment, ['reference' => $payment['reference']], $seed['student_token']),
        ]);

        $this->assertAnswered([200, 200], $results);
        $state = $this->state($seed);
        $this->assertSame($first['enrollments'][0]['amount_paid'], $state['enrollments'][0]['amount_paid']);
        $this->assertBooksBalance($state);
        $this->assertSame(0, array_sum(array_column($results, 'mails')));
    }

    public function test_a_failed_transaction_beside_a_successful_one(): void
    {
        $seed = $this->one('seed', ['payments' => [['amount' => 20], ['amount' => 80]]]);
        [$failed, $good] = $seed['payments'];

        $first = $this->together([$this->webhook($failed, [], 'failed')]);
        $this->assertAnswered([400], $first, false);
        $this->assertBooksBalance($this->state($seed));

        $this->assertAnswered([200], $this->together([$this->webhook($good)]));
        $state = $this->state($seed);
        $this->assertSame(['failed', 'successful'], array_column($state['payments'], 'status'));
        $this->assertBooksBalance($state);

        // The same two arriving together.
        $seed = $this->one('seed', ['payments' => [['amount' => 20], ['amount' => 80]]]);
        $results = $this->together([
            $this->webhook($seed['payments'][1], self::HOLDING_USER_ROW),
            $this->webhook($seed['payments'][0], self::ARRIVING_SECOND, 'failed'),
        ]);
        $this->assertAnswered([200, 400], $results, false);
        $state = $this->state($seed);
        $this->assertSame(['failed', 'successful'], array_column($state['payments'], 'status'));
        $this->assertBooksBalance($state);
    }

    public function test_a_manual_restriction_survives_concurrent_confirmations(): void
    {
        $seed = $this->one('seed', [
            'payments' => [['amount' => 20], ['amount' => 80]],
            'enrollment' => ['amount_paid' => 0, 'balance_due' => 100, 'access_locked' => true],
        ]);

        $this->assertAnswered([200, 200], $this->together([
            $this->webhook($seed['payments'][0], self::HOLDING_USER_ROW),
            $this->webhook($seed['payments'][1], self::ARRIVING_SECOND),
        ]));

        $state = $this->state($seed);
        $this->assertBooksBalance($state);
        $this->assertSame(1, (int) $state['enrollments'][0]['access_locked']);
    }

    public function test_a_deactivated_account_stays_deactivated(): void
    {
        $seed = $this->one('seed', [
            'student' => ['status' => 'suspended'],
            'payments' => [['amount' => 20], ['amount' => 80]],
        ]);

        $this->assertAnswered([200, 200], $this->together([
            $this->webhook($seed['payments'][0], self::HOLDING_USER_ROW),
            $this->webhook($seed['payments'][1], self::ARRIVING_SECOND),
        ]));

        $state = $this->state($seed);
        $this->assertBooksBalance($state);
        $this->assertSame('suspended', $state['user']['status']);
    }

    /** @return array<string, array{bool}> */
    public static function orders(): array
    {
        return ['payment first' => [true], 'administrator first' => [false]];
    }

    #[DataProvider('orders')]
    public function test_deactivating_an_account_while_a_payment_is_confirmed(bool $paymentFirst): void
    {
        $seed = $this->one('seed', ['payments' => [['amount' => 100]]]);
        $before = $this->state($seed)['deadlocks'];
        $deactivate = ['action' => 'deactivate', 'args' => ['student_id' => $seed['student_id'], 'token' => $seed['admin_token']]];

        $results = $this->together($paymentFirst
            ? [$this->webhook($seed['payments'][0], self::HOLDING_USER_ROW), $deactivate + self::ARRIVING_SECOND]
            : [$deactivate + self::HOLDING_USER_ROW, $this->webhook($seed['payments'][0], self::ARRIVING_SECOND)]);

        $this->assertAnswered([200, 200], $results);
        $state = $this->state($seed);
        $this->assertBooksBalance($state);
        $this->assertSame('suspended', $state['user']['status']);
        $this->assertSame(0, $state['tokens']);
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
    }

    public function test_a_balance_payment_started_during_a_confirmation_is_priced_after_it(): void
    {
        $seed = $this->enrolledWithPendingBalancePayment();
        $before = $this->state($seed)['deadlocks'];

        $results = $this->together([
            $this->webhook($seed['payments'][1], self::HOLDING_USER_ROW),
            $this->initiate($seed, self::ARRIVING_SECOND),
        ]);

        $this->assertAnswered([200, 200], $results);
        $state = $this->state($seed);
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
        $pending = array_values(array_filter($state['payments'], fn ($payment) => $payment['status'] === 'pending'));
        $this->assertCount(1, $pending);
        $this->assertEqualsWithDelta(50.0, (float) $pending[0]['amount'], 0.001, '20 and 30 are paid, so 50 is owed.');
        $this->assertBooksBalance($state);
    }

    public function test_a_confirmation_is_not_held_up_by_a_starting_payment_which_is_then_repriced(): void
    {
        $seed = $this->enrolledWithPendingBalancePayment();
        $before = $this->state($seed)['deadlocks'];

        $results = $this->together([
            $this->initiate($seed, ['gateway_delay' => 3.0]),
            $this->webhook($seed['payments'][1], self::ARRIVING_SECOND),
        ]);

        // Priced at 80 before 30 was confirmed, so that checkout must not be recorded.
        $this->assertAnswered([409, 200], $results);
        $this->assertSame('BALANCE_CHANGED', $results[0]['body']['code']);
        $this->assertLessThan(2.0, $results[1]['seconds'], 'The confirmation waited for the payment provider call.');
        $state = $this->state($seed);
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
        $this->assertSame(['successful', 'successful'], array_column($state['payments'], 'status'));
        $this->assertBooksBalance($state);

        $this->assertAnswered([200], $this->together([$this->initiate($seed)]));
        $pending = array_values(array_filter($this->state($seed)['payments'], fn ($payment) => $payment['status'] === 'pending'));
        $this->assertCount(1, $pending);
        $this->assertEqualsWithDelta(50.0, (float) $pending[0]['amount'], 0.001);
    }

    public function test_two_payment_starts_at_once_leave_one_pending(): void
    {
        $seed = $this->enrolledWithPendingBalancePayment();
        $before = $this->state($seed)['deadlocks'];

        $results = $this->together([
            $this->initiate($seed, ['gateway_delay' => 1.0]),
            $this->initiate($seed, self::ARRIVING_SECOND),
        ]);

        $this->assertAnswered([200, 200], $results);
        $state = $this->state($seed);
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
        $this->assertCount(1, array_filter($state['payments'], fn ($payment) => $payment['status'] === 'pending'));
    }

    public function test_guest_checkout_restarted_during_its_confirmation_does_not_charge_again(): void
    {
        $seed = $this->one('seed', [
            'student' => ['status' => 'pending', 'has_active_enrollment' => false],
            'intent' => true,
            'payments' => [['amount' => 20, 'type' => 'enrollment_fee']],
        ]);
        $before = $this->state($seed)['deadlocks'];

        $results = $this->together([
            $this->webhook($seed['payments'][0], self::HOLDING_USER_ROW),
            ['action' => 'initiate', 'args' => ['body' => [
                'course_id' => $seed['course_id'], 'enrollment_intent_id' => $seed['intent_id'], 'payment_type' => 'enrollment_fee',
            ]]] + self::ARRIVING_SECOND,
        ]);

        $this->assertAnswered([200, 422], $results);
        $state = $this->state($seed);
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
        $this->assertCount(1, $state['payments']);
        $this->assertBooksBalance($state);
    }

    /** @return array<string, array{int, string, string, int, int}> */
    public static function mismatches(): array
    {
        // provider amount (minor), provider currency, status afterwards, webhook answer, callback answer
        return [
            'less than expected' => [9900, 'GHS', 'failed', 400, 402],
            'another currency' => [10000, 'USD', 'failed', 400, 402],
            'more than expected' => [12000, 'GHS', 'successful', 200, 200],
        ];
    }

    #[DataProvider('mismatches')]
    public function test_a_mismatch_reported_to_several_requests_at_once_is_recorded_once(
        int $amountMinor, string $currency, string $status, int $webhookAnswer, int $callbackAnswer,
    ): void {
        // With the agreed price recorded, the only reason to flag this payment is the mismatch.
        $seed = $this->one('seed', ['payments' => [['amount' => 100, 'agreed_total_minor' => 10000]]]);
        $payment = $seed['payments'][0];
        $gateway = ['gateway' => [$payment['reference'] => ['status' => 'success', 'amount_minor' => $amountMinor, 'currency' => $currency]]];
        $before = $this->state($seed)['deadlocks'];

        $results = $this->together([
            $gateway + $this->webhook($payment, self::HOLDING_USER_ROW),
            $gateway + $this->webhook($payment, self::ARRIVING_SECOND),
            $gateway + $this->webhook($payment, self::ARRIVING_SECOND),
            $gateway + $this->verify($payment, ['reference' => $payment['reference']], $seed['student_token']),
        ]);

        $this->assertSame(
            [$webhookAnswer, $webhookAnswer, $webhookAnswer, $callbackAnswer],
            array_column($results, 'status'),
            json_encode(array_column($results, 'errors')),
        );
        $state = $this->state($seed);
        $this->assertSame([$status], array_column($state['payments'], 'status'));
        $this->assertSame([1, 1], [$state['mismatches'], $state['reviews']]);
        $this->assertBooksBalance($state);
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
    }

    /** An enrolled student who has paid 20 of 100 and has a payment of 30 waiting for confirmation. */
    private function enrolledWithPendingBalancePayment(): array
    {
        return $this->one('seed', [
            'payments' => [['amount' => 20, 'status' => 'successful'], ['amount' => 30]],
            'enrollment' => ['amount_paid' => 20, 'balance_due' => 80, 'access_locked' => false],
        ]);
    }

    private function webhook(array $payment, array $job = [], string $outcome = 'success'): array
    {
        return ['action' => 'webhook', 'args' => ['reference' => $payment['reference']], 'gateway' => [
            $payment['reference'] => ['status' => $outcome, 'amount_minor' => $payment['amount_minor']],
        ]] + $job;
    }

    private function verify(array $payment, array $body, ?string $token = null): array
    {
        return ['action' => 'verify', 'args' => ['body' => $body, 'token' => $token], 'gateway' => [
            $payment['reference'] => ['status' => 'success', 'amount_minor' => $payment['amount_minor']],
        ]];
    }

    private function initiate(array $seed, array $job = []): array
    {
        return ['action' => 'initiate', 'args' => [
            'body' => ['course_id' => $seed['course_id'], 'payment_type' => 'balance'], 'token' => $seed['student_token'],
        ]] + $job;
    }

    private function state(array $seed): array
    {
        return $this->one('inspect', ['student_id' => $seed['student_id']]);
    }

    private function assertAnswered(array $statuses, array $results, bool $withoutErrors = true): void
    {
        $detail = json_encode(array_map(fn (array $result) => [$result['status'], $result['body']['message'] ?? null, $result['errors']], $results));

        $this->assertSame($statuses, array_column($results, 'status'), $detail);
        if ($withoutErrors) {
            $this->assertSame([], array_merge(...array_column($results, 'errors')), $detail);
        }
    }
}
