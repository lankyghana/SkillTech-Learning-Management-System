<?php

namespace Tests\Concurrency;

/**
 * Editing a course's price or currency at the same moment as payments, enrolments and settlements
 * for that course, on MySQL (see CourseLock).
 *
 * Every request goes through the real routes; only the payment provider is faked. Where order
 * matters, the first process pauses while it holds a lock, so the second arrives during its
 * transaction. What must hold, whatever the interleaving:
 *  - an edit that commits is never followed by a payment or enrolment priced with what it replaced,
 *    and one that commits first is never followed by an edit of the currency (it is refused);
 *  - nothing is held while the payment provider is asked, and the price is checked again after it;
 *  - nothing deadlocks.
 */
class CourseLockConcurrencyTest extends ConcurrencyTestCase
{
    /** Holds this process after it has recorded its payment, before its transaction ends. */
    private const AFTER_PAYMENT_INSERT = ['pause' => ['query' => ['insert into `payments`'], 'seconds' => 1.5]];

    /** Holds this process after it has recorded an enrolment, before its transaction ends. */
    private const AFTER_ENROLMENT_INSERT = ['pause' => ['query' => ['insert into `enrollments`'], 'seconds' => 1.5]];

    /** Holds this process after it has locked the course row for update. */
    private const HOLDING_COURSE_ROW = ['pause' => ['query' => ['from `courses`', 'for update'], 'seconds' => 1.5]];

    private const ARRIVING_SECOND = ['delay' => 0.5];

    /** A pending student with an enrolment intent, a course priced 100.00 GHS, and an administrator. */
    private function seed(array $extra = []): array
    {
        return $this->one('seed', $extra + [
            'student' => ['status' => 'pending', 'has_active_enrollment' => false],
            'intent' => true,
        ]);
    }

    private function pay(array $seed, array $job = []): array
    {
        return ['action' => 'initiate', 'args' => ['body' => [
            'enrollment_intent_id' => $seed['intent_id'], 'course_id' => $seed['course_id'], 'payment_type' => 'full',
        ]]] + $job;
    }

    private function edit(array $seed, array $body, array $job = []): array
    {
        return ['action' => 'update_course', 'args' => [
            'course_id' => $seed['course_id'], 'body' => $body, 'token' => $seed['admin_token'],
        ]] + $job;
    }

    private function enrol(array $seed, array $job = []): array
    {
        return ['action' => 'enrol', 'args' => [
            'student_id' => $seed['student_id'], 'course_id' => $seed['course_id'], 'token' => $seed['admin_token'],
        ]] + $job;
    }

    private function settle(array $seed, array $job = []): array
    {
        $payment = $seed['payments'][0];

        return ['action' => 'webhook', 'args' => ['reference' => $payment['reference']],
            'gateway' => [$payment['reference'] => ['status' => 'success', 'amount_minor' => $payment['amount_minor']]]] + $job;
    }

    private function state(array $seed): array
    {
        return $this->one('inspect_course', ['course_id' => $seed['course_id']]);
    }

    /** No error was logged, other than the refusal of a currency edit that is meant to be refused. */
    private function assertNoErrors(array $results, string $when = ''): void
    {
        $logged = array_values(array_filter(
            array_merge(...array_column($results, 'errors')),
            fn (string $message) => ! str_starts_with($message, 'This course already has enrolments or payments')
                && ! str_starts_with($message, 'Only an active plan can be issued'),
        ));

        $this->assertSame([], $logged, $when . json_encode($logged));
    }

    public function test_a_price_edit_waits_for_a_payment_being_recorded_and_the_payment_keeps_the_price_it_was_shown(): void
    {
        $seed = $this->seed();
        $before = $this->state($seed)['deadlocks'];

        $results = $this->together([
            $this->pay($seed, self::AFTER_PAYMENT_INSERT),
            $this->edit($seed, ['price' => 150], self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The edit waited for the payment instead of passing beside it.');
        $this->assertNoErrors($results);

        $state = $this->state($seed);
        $this->assertSame([10000], array_column($state['payments'], 'amount_minor'), 'Priced at what the course said when the payment began.');
        $this->assertEquals(150, $state['course']['price']);
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
    }

    public function test_a_currency_edit_waits_for_a_payment_being_recorded_and_is_then_refused(): void
    {
        $seed = $this->seed();

        $results = $this->together([
            $this->pay($seed, self::AFTER_PAYMENT_INSERT),
            $this->edit($seed, ['currency' => 'USD'], self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 409], array_column($results, 'status'), json_encode($results));
        $this->assertSame('COURSE_CURRENCY_LOCKED', $results[1]['body']['code'], 'It saw the payment, which had not committed when it arrived.');
        $this->assertGreaterThan(0.9, $results[1]['seconds']);
        $this->assertNoErrors($results);

        $state = $this->state($seed);
        $this->assertSame('GHS', $state['course']['currency']);
        $this->assertSame(['GHS'], array_column($state['payments'], 'currency'));
        $this->assertSame(0, $state['edits'], 'A refused edit is not recorded as one.');
    }

    public function test_a_payment_waits_for_an_edit_in_progress_and_is_priced_with_it(): void
    {
        $seed = $this->seed();
        $before = $this->state($seed)['deadlocks'];

        $results = $this->together([
            $this->edit($seed, ['price' => 150, 'currency' => 'USD'], self::HOLDING_COURSE_ROW),
            $this->pay($seed, self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The payment waited for the edit.');
        $this->assertNoErrors($results);

        $state = $this->state($seed);
        $this->assertSame([15000], array_column($state['payments'], 'amount_minor'), 'The new price, not the one the course had.');
        $this->assertSame(['USD'], array_column($state['payments'], 'currency'), 'The new currency.');
        $this->assertSame([15000], array_column($state['payments'], 'agreed_total_minor'), 'And the total it was started against.');
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
    }

    public function test_a_settlement_that_waits_for_a_price_edit_still_uses_the_total_the_payment_was_started_against(): void
    {
        // An enrolment fee of 20 started when the course cost 100.
        $seed = $this->seed(['student' => [], 'intent' => false, 'payments' => [
            ['amount' => 20, 'type' => 'enrollment_fee', 'agreed_total_minor' => 10000],
        ]]);

        $results = $this->together([
            $this->edit($seed, ['price' => 150], self::HOLDING_COURSE_ROW),
            $this->settle($seed, self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The settlement waited for the edit, so it saw the new price.');
        $this->assertNoErrors($results);

        $state = $this->state($seed);
        $this->assertEquals(150, $state['course']['price']);
        $this->assertEquals(100.0, (float) $state['enrollments'][0]['total_price'], 'And did not use it.');
        $this->assertEquals(80.0, (float) $state['enrollments'][0]['balance_due']);
    }

    // ---- Schedules and plan edits ------------------------------------------------------

    /** An enrolment priced at the course price, with an active two-part plan for the course. */
    private function enrolmentWithPlan(): array
    {
        $seed = $this->seed(['student' => [], 'intent' => false, 'enrollment' => ['balance_due' => 100]]);
        $plan = $this->one('create_plan', ['course_id' => $seed['course_id'], 'token' => $seed['admin_token']]);
        $this->assertSame(200, $plan['status'], json_encode($plan));

        return $seed + ['plan_id' => $plan['plan_id']];
    }

    private function planJob(string $action, array $seed, array $job = [], array $body = []): array
    {
        return ['action' => $action, 'args' => [
            'plan_id' => $seed['plan_id'], 'enrollment_id' => $seed['enrollment_id'], 'token' => $seed['admin_token'], 'body' => $body,
        ]] + $job;
    }

    /** Holds this process after it has locked the plan row for update. */
    private const HOLDING_PLAN_ROW = ['pause' => ['query' => ['from `installment_plans`', 'for update'], 'seconds' => 1.5]];

    private function scheduleOf(array $seed): array
    {
        return $this->one('inspect_schedule', ['enrollment_id' => $seed['enrollment_id']]);
    }

    public function test_issuing_waits_for_a_plan_edit_in_progress_and_copies_the_new_version(): void
    {
        $seed = $this->enrolmentWithPlan();
        $before = $this->scheduleOf($seed)['deadlocks'];

        $results = $this->together([
            $this->planJob('update_plan', $seed, self::HOLDING_PLAN_ROW, ['grace_days' => 30]),
            $this->planJob('issue', $seed, self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 201], array_column($results, 'status'), json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The issue waited for the edit.');
        $this->assertNoErrors($results);
        $state = $this->scheduleOf($seed);
        $this->assertSame([2, 2], array_column($state['rows'], 'plan_version'), 'Not the version the edit replaced.');
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
    }

    public function test_issuing_waits_for_a_plan_being_retired_and_is_then_refused(): void
    {
        $seed = $this->enrolmentWithPlan();

        $results = $this->together([
            $this->planJob('retire_plan', $seed, self::HOLDING_PLAN_ROW),
            $this->planJob('issue', $seed, self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 409], array_column($results, 'status'), json_encode($results));
        $this->assertSame('PLAN_NOT_ACTIVE', $results[1]['body']['code']);
        $this->assertNoErrors($results);
        $this->assertSame([], $this->scheduleOf($seed)['rows']);
    }

    public function test_a_plan_edit_waits_for_a_schedule_being_issued(): void
    {
        $seed = $this->enrolmentWithPlan();

        $results = $this->together([
            $this->planJob('issue', $seed, ['pause' => ['query' => ['from `installment_plans`', 'lock in share mode'], 'seconds' => 1.5]]),
            $this->planJob('update_plan', $seed, self::ARRIVING_SECOND, ['grace_days' => 30]),
        ]);

        $this->assertSame([201, 200], array_column($results, 'status'), json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The edit waited for the issue.');
        $this->assertNoErrors($results);
        $this->assertSame([1, 1], array_column($this->scheduleOf($seed)['rows'], 'plan_version'));
    }

    public function test_an_enrolment_waits_for_an_edit_in_progress_and_is_priced_with_it(): void
    {
        $seed = $this->seed(['student' => [], 'intent' => false]);

        $results = $this->together([
            $this->edit($seed, ['price' => 150], self::HOLDING_COURSE_ROW),
            $this->enrol($seed, self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 201], array_column($results, 'status'), json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The enrolment waited for the edit.');
        $this->assertNoErrors($results);
        $this->assertEquals([150.0], array_map(fn ($row) => (float) $row['total_price'], $this->state($seed)['enrollments']));
    }

    public function test_an_edit_waits_for_an_enrolment_being_recorded_which_keeps_the_price_it_began_with(): void
    {
        $seed = $this->seed(['student' => [], 'intent' => false]);

        $results = $this->together([
            $this->enrol($seed, self::AFTER_ENROLMENT_INSERT),
            $this->edit($seed, ['price' => 150], self::ARRIVING_SECOND),
        ]);

        $this->assertSame([201, 200], array_column($results, 'status'), json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The edit waited for the enrolment.');
        $this->assertNoErrors($results);

        $state = $this->state($seed);
        $this->assertEquals([100.0], array_map(fn ($row) => (float) $row['total_price'], $state['enrollments']));
        $this->assertEquals(150, $state['course']['price']);
    }

    public function test_an_edit_waits_for_a_settlement_that_creates_an_enrolment(): void
    {
        $seed = $this->seed(['student' => [], 'intent' => false, 'payments' => [['amount' => 100, 'type' => 'full']]]);

        $results = $this->together([
            $this->settle($seed, self::AFTER_ENROLMENT_INSERT),
            $this->edit($seed, ['price' => 150], self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The edit waited for the settlement.');
        $this->assertNoErrors($results);

        $state = $this->state($seed);
        $this->assertCount(1, $state['enrollments']);
        $this->assertEquals(100.0, (float) $state['enrollments'][0]['total_price'], 'Created at the price the payment was made for.');
        $this->assertEquals(0.0, (float) $state['enrollments'][0]['balance_due']);
        $this->assertEquals(150, $state['course']['price']);
    }

    /**
     * The window the lock exists for. The rows a payment, enrolment or settlement inserts already
     * make an edit wait, because InnoDB takes a shared lock on the course row for their foreign key
     * (so "waits for a payment being recorded" holds with or without CourseLock). But that comes
     * after the price was read. Held right after the locked read, only CourseLock keeps the price still.
     * Matching "lock in share mode" also skips the validation query that reads the course earlier.
     */
    private const AFTER_READING_THE_COURSE = ['pause' => ['query' => ['from `courses`', 'lock in share mode'], 'seconds' => 1.5]];

    public function test_an_edit_waits_for_a_payment_that_has_read_the_price_but_not_yet_recorded_it(): void
    {
        $seed = $this->seed();

        $results = $this->together([
            $this->pay($seed, self::AFTER_READING_THE_COURSE),
            $this->edit($seed, ['price' => 150], self::ARRIVING_SECOND),
        ]);

        $this->assertSame(200, $results[1]['status'], json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The edit waited for the payment that had read the old price.');
        // The payment either finished at the price it read, or, if the edit committed before it was
        // recorded, stopped with BALANCE_CHANGED. It is never recorded at a price the edit replaced.
        $this->assertContains($results[0]['status'], [200, 409], json_encode($results[0]));
        $this->assertNoErrors($results);

        $state = $this->state($seed);
        $this->assertSame($results[0]['status'] === 200 ? [10000] : [], array_column($state['payments'], 'amount_minor'));
        $this->assertEquals(150, $state['course']['price']);
    }

    public function test_an_edit_waits_for_an_enrolment_that_has_read_the_price_but_not_yet_recorded_it(): void
    {
        $seed = $this->seed(['student' => [], 'intent' => false]);

        $results = $this->together([
            $this->enrol($seed, self::AFTER_READING_THE_COURSE),
            $this->edit($seed, ['price' => 150], self::ARRIVING_SECOND),
        ]);

        $this->assertSame([201, 200], array_column($results, 'status'), json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The edit waited for the enrolment that had read the old price.');
        $this->assertNoErrors($results);

        $state = $this->state($seed);
        $this->assertEquals([100.0], array_map(fn ($row) => (float) $row['total_price'], $state['enrollments']), 'Priced at what it read, not at a price it never saw.');
        $this->assertEquals(150, $state['course']['price']);
    }

    public function test_an_edit_waits_for_a_settlement_that_has_read_the_price_but_not_yet_created_the_enrolment(): void
    {
        $seed = $this->seed(['student' => [], 'intent' => false, 'payments' => [['amount' => 100, 'type' => 'full']]]);

        $results = $this->together([
            $this->settle($seed, self::AFTER_READING_THE_COURSE),
            $this->edit($seed, ['price' => 150], self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The edit waited for the settlement that had read the old price.');
        $this->assertNoErrors($results);

        $state = $this->state($seed);
        $this->assertEquals([100.0], array_map(fn ($row) => (float) $row['total_price'], $state['enrollments']));
        $this->assertEquals([0.0], array_map(fn ($row) => (float) $row['balance_due'], $state['enrollments']), 'Paid in full at the price it was made for.');
        $this->assertEquals(150, $state['course']['price']);
    }

    public function test_an_edit_during_the_provider_call_is_not_held_up_and_stops_the_payment(): void
    {
        $seed = $this->seed();

        $results = $this->together([
            $this->pay($seed, ['gateway_delay' => 1.5]),
            $this->edit($seed, ['price' => 150], self::ARRIVING_SECOND),
        ]);

        $this->assertSame(200, $results[1]['status'], json_encode($results));
        $this->assertLessThan(1.0, $results[1]['seconds'], 'No lock is held while the provider is asked.');
        $this->assertSame(409, $results[0]['status'], json_encode($results[0]));
        $this->assertSame('BALANCE_CHANGED', $results[0]['body']['code']);
        $this->assertNoErrors($results);

        $state = $this->state($seed);
        $this->assertSame([], $state['payments'], 'Nothing is recorded at the price that was shown.');
        $this->assertEquals(150, $state['course']['price']);
    }

    public function test_payments_and_enrolments_for_one_course_do_not_wait_for_each_other(): void
    {
        $first = $this->seed();
        $others = [$this->seed(['course_id' => $first['course_id']]), $this->seed(['course_id' => $first['course_id']])];

        // The first holds its shared lock for 1.5 s; the others must not be held up by it.
        $results = $this->together([
            $this->pay($first, self::AFTER_PAYMENT_INSERT),
            $this->pay($others[0], self::ARRIVING_SECOND),
            $this->enrol($others[1], self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 200, 201], array_column($results, 'status'), json_encode($results));
        $this->assertLessThan(1.0, $results[1]['seconds'], 'A shared lock does not make another payment wait.');
        $this->assertLessThan(1.0, $results[2]['seconds'], 'Nor an enrolment.');
        $this->assertNoErrors($results);
    }

    public function test_edits_payments_enrolments_and_settlements_together_never_deadlock_or_disagree(): void
    {
        $before = $this->state($this->seed())['deadlocks'];

        for ($round = 1; $round <= 4; $round++) {
            $this->one('reset');

            // Course A is contended by payments, enrolments and edits of price and currency.
            $a = $this->seed();
            $students = array_map(fn () => $this->seed(['course_id' => $a['course_id']]), range(1, 5));
            // Course B has a pending payment to settle while its price is edited.
            $b = $this->seed(['student' => [], 'intent' => false, 'payments' => [['amount' => 100, 'type' => 'full', 'agreed_total_minor' => 10000]]]);

            $results = $this->together([
                $this->pay($a), $this->pay($students[0], ['gateway_delay' => 0.2]), $this->pay($students[1], ['delay' => 0.03]),
                $this->enrol($students[2]), $this->enrol($students[3], ['delay' => 0.05]),
                $this->edit($a, ['price' => 120]), $this->edit($a, ['currency' => 'USD'], ['delay' => 0.02]),
                $this->edit($a, ['price' => 130, 'currency' => 'GHS'], ['delay' => 0.04]),
                $this->settle($b), $this->edit($b, ['price' => 140], ['delay' => 0.01]),
            ]);

            $statuses = array_column($results, 'status');
            $this->assertSame([], array_diff($statuses, [200, 201, 409]), "Round {$round}: " . json_encode(array_map(fn ($r) => [$r['status'], $r['body']['code'] ?? $r['body']['message'] ?? null], $results)));
            $this->assertNoErrors($results, "Round {$round}: ");

            $state = $this->state($a);
            $currencies = array_unique(array_column($state['payments'], 'currency'));
            $this->assertLessThanOrEqual(1, count($currencies), "Round {$round}: payments of one course in two currencies: " . json_encode($state['payments']));
            $currencies === [] || $this->assertSame($state['course']['currency'], $currencies[0], "Round {$round}: a payment is in a currency other than the course's now.");

            $stateB = $this->state($b);
            $this->assertCount(1, $stateB['enrollments'], "Round {$round}: the settlement created one enrolment.");
            // Settled before the edit or after it, the enrolment takes the total the payment was
            // started against, never the new price (the pricing policy).
            $row = $stateB['enrollments'][0];
            $this->assertEquals(100.0, (float) $row['total_price'], "Round {$round}: priced at what the payment was started against.");
            $this->assertEquals(100.0, (float) $row['amount_paid'], "Round {$round}: paid is what was confirmed.");
            $this->assertEquals(0.0, (float) $row['balance_due'], "Round {$round}: nothing more is owed.");
        }

        $this->assertSame($before, $this->state($this->seed())['deadlocks'], 'A deadlock occurred.');
    }
}
