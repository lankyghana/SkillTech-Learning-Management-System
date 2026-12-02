<?php

namespace Tests\Concurrency;

/**
 * Payment creation, enrolment and platform currency changes at the same moment, on MySQL.
 *
 * Every request goes through the real routes; only the payment provider is faked. Where order
 * matters, the first process pauses while it holds the lock, so the second arrives during its
 * transaction. The courses here have no currency of their own, so they are priced in the platform
 * currency: the case the lock exists for.
 *
 * What must hold, whatever the interleaving: a change that commits is never followed by a payment
 * or enrolment priced in the old currency, and a payment or enrolment that commits is never followed
 * by a change (it is refused). So every payment on these courses ends up in the platform currency
 * that is in force at the end.
 */
class PlatformCurrencyConcurrencyTest extends ConcurrencyTestCase
{
    /** Holds this process after it has recorded its payment, before its transaction ends. */
    private const AFTER_PAYMENT_INSERT = ['pause' => ['query' => ['insert into `payments`'], 'seconds' => 1.5]];

    /** Holds this process after it has recorded its enrolment, before its transaction ends. */
    private const AFTER_ENROLMENT_INSERT = ['pause' => ['query' => ['insert into `enrollments`'], 'seconds' => 1.5]];

    /** Holds this process after it has locked the platform currency row for update. */
    private const HOLDING_CURRENCY_ROW = ['pause' => ['query' => ['from `settings`', 'for update'], 'seconds' => 1.5]];

    private const ARRIVING_SECOND = ['delay' => 0.5];

    /** A pending student with an enrolment intent, a course without a currency, and an administrator. */
    private function seed(): array
    {
        return $this->one('seed', [
            'course_currency' => null,
            'student' => ['status' => 'pending', 'has_active_enrollment' => false],
            'intent' => true,
        ]);
    }

    private function pay(array $seed, array $job = []): array
    {
        return ['action' => 'initiate', 'args' => ['body' => [
            'enrollment_intent_id' => $seed['intent_id'], 'course_id' => $seed['course_id'],
        ]]] + $job;
    }

    private function change(array $seed, string $currency, array $job = []): array
    {
        return ['action' => 'change_currency', 'args' => ['currency' => $currency, 'token' => $seed['admin_token']]] + $job;
    }

    private function enrol(array $seed, array $job = []): array
    {
        return ['action' => 'enrol', 'args' => [
            'student_id' => $seed['student_id'], 'course_id' => $seed['course_id'], 'token' => $seed['admin_token'],
        ]] + $job;
    }

    private function currencyState(): array
    {
        return $this->one('inspect_currency');
    }

    /** No error was logged, other than the refusal of a currency change that is meant to be refused. */
    private function assertNoErrors(array $results, string $when = ''): void
    {
        $logged = array_values(array_filter(
            array_merge(...array_column($results, 'errors')),
            fn (string $message) => ! str_starts_with($message, 'Some courses have no currency of their own'),
        ));

        $this->assertSame([], $logged, $when . json_encode($logged));
    }

    /** Every payment is in the platform currency in force at the end, and the row exists once. */
    private function assertConsistent(array $state, string $when = ''): void
    {
        $this->assertCount(1, $state['rows'], $when . 'The platform currency row exists exactly once.');
        foreach ($state['payments'] as $payment) {
            $this->assertSame($state['rows'][0], $payment['currency'], $when . 'A payment is in a currency other than the platform currency now in force.');
        }
    }

    public function test_a_change_waits_for_a_payment_being_recorded_and_is_then_refused(): void
    {
        $seed = $this->seed();
        $before = $this->currencyState()['deadlocks'];

        $results = $this->together([
            $this->pay($seed, self::AFTER_PAYMENT_INSERT),
            $this->change($seed, 'USD', self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 409], array_column($results, 'status'), json_encode($results));
        $this->assertSame('PLATFORM_CURRENCY_LOCKED', $results[1]['body']['code']);
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The change waited for the payment instead of passing its check beside it.');
        $this->assertNoErrors($results);

        $state = $this->currencyState();
        $this->assertSame(['GHS'], $state['rows'], 'The currency did not change.');
        $this->assertSame(['GHS'], array_column($state['payments'], 'currency'));
        $this->assertSame(0, $state['audits']);
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
    }

    public function test_a_payment_waits_for_a_change_in_progress_and_is_priced_in_the_new_currency(): void
    {
        $seed = $this->seed();
        $before = $this->currencyState()['deadlocks'];

        $results = $this->together([
            $this->change($seed, 'USD', self::HOLDING_CURRENCY_ROW),
            $this->pay($seed, self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The payment waited for the change.');
        $this->assertNoErrors($results);

        $state = $this->currencyState();
        $this->assertSame(['USD'], $state['rows']);
        $this->assertSame(['USD'], array_column($state['payments'], 'currency'), 'Priced in the new currency, not the cached old one.');
        $this->assertSame(1, $state['audits']);
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
    }

    public function test_a_change_waits_for_an_enrolment_being_recorded_and_is_then_refused(): void
    {
        $seed = $this->seed();

        $results = $this->together([
            $this->enrol($seed, self::AFTER_ENROLMENT_INSERT),
            $this->change($seed, 'USD', self::ARRIVING_SECOND),
        ]);

        $this->assertSame([201, 409], array_column($results, 'status'), json_encode($results));
        $this->assertSame('PLATFORM_CURRENCY_LOCKED', $results[1]['body']['code']);
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The change waited for the enrolment.');
        $this->assertNoErrors($results);

        $state = $this->currencyState();
        $this->assertSame(['GHS'], $state['rows']);
        $this->assertSame(1, $state['enrollments']);
        $this->assertSame(0, $state['audits']);
    }

    public function test_an_enrolment_waits_for_a_change_in_progress(): void
    {
        $seed = $this->seed();

        $results = $this->together([
            $this->change($seed, 'USD', self::HOLDING_CURRENCY_ROW),
            $this->enrol($seed, self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 201], array_column($results, 'status'), json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The enrolment waited for the change.');
        $this->assertNoErrors($results);

        $state = $this->currencyState();
        $this->assertSame(['USD'], $state['rows']);
        $this->assertSame(1, $state['enrollments']);
    }

    public function test_payments_and_enrolments_do_not_wait_for_each_other(): void
    {
        $seeds = [$this->seed(), $this->seed(), $this->seed()];

        // The first holds its shared lock for 1.5 s; the others must not be held up by it.
        $results = $this->together([
            $this->pay($seeds[0], self::AFTER_PAYMENT_INSERT),
            $this->pay($seeds[1], self::ARRIVING_SECOND),
            $this->enrol($seeds[2], self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 200, 201], array_column($results, 'status'), json_encode($results));
        $this->assertLessThan(1.0, $results[1]['seconds'], 'A shared lock does not make another payment wait.');
        $this->assertLessThan(1.0, $results[2]['seconds'], 'Nor an enrolment.');
        $this->assertNoErrors($results);
    }

    public function test_the_row_is_created_once_when_many_requests_find_it_missing(): void
    {
        $seeds = array_map(fn () => $this->seed(), range(1, 4));
        $this->one('remove_currency_row');

        // The configured default stands in for the missing row, as it does in production.
        $default = ['config' => ['platform.default_currency' => 'GHS']];
        $results = $this->together([
            $this->pay($seeds[0], $default), $this->pay($seeds[1], $default), $this->enrol($seeds[2], $default), $this->change($seeds[3], 'GHS', $default),
        ]);

        $this->assertSame([], array_diff(array_column($results, 'status'), [200, 201, 409]), json_encode($results));
        $this->assertNoErrors($results);
        $state = $this->currencyState();
        $this->assertCount(1, $state['rows'], 'One row, however many requests created it.');
    }

    public function test_payments_enrolments_and_changes_together_never_disagree_or_deadlock(): void
    {
        $before = $this->currencyState()['deadlocks'];

        for ($round = 1; $round <= 4; $round++) {
            $this->one('reset');
            $seeds = array_map(fn () => $this->seed(), range(1, 6));
            $admin = $seeds[0];

            $jobs = [
                $this->pay($seeds[0]), $this->pay($seeds[1], ['gateway_delay' => 0.2]), $this->pay($seeds[2]),
                $this->enrol($seeds[3]), $this->enrol($seeds[4], ['delay' => 0.05]),
                $this->change($admin, 'USD'), $this->change($admin, 'EUR', ['delay' => 0.02]), $this->change($admin, 'GHS', ['delay' => 0.04]),
                $this->pay($seeds[5], ['delay' => 0.03]),
            ];
            $results = $this->together($jobs);

            $statuses = array_column($results, 'status');
            $this->assertSame([], array_diff($statuses, [200, 201, 409]), "Round {$round}: " . json_encode(array_map(fn ($r) => [$r['status'], $r['body']['code'] ?? $r['body']['message'] ?? null], $results)));
            $this->assertNoErrors($results, "Round {$round}: ");
            $this->assertConsistent($this->currencyState(), "Round {$round}: ");
        }

        $this->assertSame($before, $this->currencyState()['deadlocks'], 'A deadlock occurred.');
    }
}
