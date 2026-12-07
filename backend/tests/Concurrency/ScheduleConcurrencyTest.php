<?php

namespace Tests\Concurrency;

/**
 * Installment schedules being generated, issued and activated at the same time on MySQL (#43).
 *
 * Every request goes through the real routes; only the payment provider is faked. What must hold,
 * whatever the interleaving:
 *  - an enrolment has one current schedule, made whole from one version of one plan;
 *  - a course has at most one active plan;
 *  - nothing deadlocks.
 */
class ScheduleConcurrencyTest extends ConcurrencyTestCase
{
    private const ARRIVING_SECOND = ['delay' => 0.5];

    /** Holds this process after it has locked the plan row for update. */
    private const HOLDING_PLAN_ROW = ['pause' => ['query' => ['from `installment_plans`', 'for update'], 'seconds' => 1.5]];

    /** Holds this process after it has locked the plan row shared, to copy it. */
    private const COPYING_THE_PLAN = ['pause' => ['query' => ['from `installment_plans`', 'lock in share mode'], 'seconds' => 1.5]];

    /**
     * Holds this process after it has inserted the enrolment and before it reads the plan. It has
     * read other rows by now, so a plain read from here on would not see a later commit.
     */
    private const BEFORE_READING_THE_PLAN = ['pause' => ['query' => ['insert into `enrollments`'], 'seconds' => 2.5]];

    private function seed(array $extra = []): array
    {
        return $this->one('seed', $extra + ['intent' => false]);
    }

    /** A course (priced 100.00) with an active plan of two parts of 50.00, and one student. */
    private function courseWithPlan(array $extra = []): array
    {
        $seed = $this->seed($extra);
        $plan = $this->one('create_plan', ['course_id' => $seed['course_id'], 'token' => $seed['admin_token']]);
        $this->assertSame(200, $plan['status'], json_encode($plan));

        return $seed + ['plan_id' => $plan['plan_id']];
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

    private function editPlan(array $seed, array $job = []): array
    {
        // New amounts as well as a new version, so that old items under a new version would show.
        return ['action' => 'update_plan', 'args' => ['plan_id' => $seed['plan_id'], 'token' => $seed['admin_token'], 'body' => [
            'items' => [
                ['amount_minor' => 3000, 'due_on' => date('Y-m-d', strtotime('+40 days'))],
                ['amount_minor' => 7000, 'due_on' => date('Y-m-d', strtotime('+70 days'))],
            ],
        ]]] + $job;
    }

    private function state(array $seed): array
    {
        return $this->one('inspect_schedules', ['course_id' => $seed['course_id']]);
    }

    /** @return list<array{int, int, int}> sequence, plan version and amount of each current row */
    private function schedule(array $enrollment): array
    {
        return array_map(fn (array $row) => [(int) $row['sequence'], (int) $row['plan_version'], (int) $row['amount_minor']], $enrollment['rows']);
    }

    private const VERSION_1 = [[1, 1, 5000], [2, 1, 5000]];

    private const VERSION_2 = [[1, 2, 3000], [2, 2, 7000]];

    /** @param  list<string>  $expected  starts of refusal messages that are meant to be logged */
    private function assertNoErrors(array $results, array $expected = []): void
    {
        $logged = array_values(array_filter(
            array_merge(...array_column($results, 'errors')),
            fn (string $message) => array_filter($expected, fn (string $start) => str_starts_with($message, $start)) === [],
        ));

        $this->assertSame([], $logged, json_encode($logged));
    }

    public function test_several_confirmations_of_one_payment_at_once_make_one_schedule(): void
    {
        $seed = $this->courseWithPlan(['student' => [], 'payments' => [['amount' => 100, 'type' => 'full']]]);
        $before = $this->state($seed)['deadlocks'];

        $results = $this->together(array_fill(0, 5, $this->settle($seed)));

        $this->assertSame(array_fill(0, 5, 200), array_column($results, 'status'), json_encode($results));
        $this->assertNoErrors($results);
        $state = $this->state($seed);
        $this->assertCount(1, $state['enrollments']);
        $this->assertSame(self::VERSION_1, $this->schedule($state['enrollments'][0]));
        $this->assertSame(2, $state['enrollments'][0]['all_rows'], 'Nothing was written twice and superseded.');
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
    }

    public function test_issuing_the_same_plan_several_times_at_once_writes_one_schedule(): void
    {
        $seed = $this->courseWithPlan(['student' => [], 'enrollment' => ['balance_due' => 100]]);
        $issue = ['action' => 'issue', 'args' => [
            'plan_id' => $seed['plan_id'], 'enrollment_id' => $seed['enrollment_id'], 'token' => $seed['admin_token'],
        ]];

        $results = $this->together(array_fill(0, 5, $issue));

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([200, 200, 200, 200, 201], $statuses, json_encode($results));
        $this->assertNoErrors($results);
        $this->assertSame(2, $this->state($seed)['enrollments'][0]['all_rows']);
    }

    public function test_an_enrolment_waits_for_a_plan_edit_in_progress_and_copies_the_new_version_whole(): void
    {
        $seed = $this->courseWithPlan(['student' => []]);

        $results = $this->together([
            $this->editPlan($seed, self::HOLDING_PLAN_ROW),
            $this->enrol($seed, self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 201], array_column($results, 'status'), json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The enrolment waited for the edit.');
        $this->assertNoErrors($results);
        $this->assertSame(self::VERSION_2, $this->schedule($this->state($seed)['enrollments'][0]));
    }

    public function test_a_plan_edit_waits_for_a_schedule_being_generated(): void
    {
        $seed = $this->courseWithPlan(['student' => []]);

        $results = $this->together([
            $this->enrol($seed, self::COPYING_THE_PLAN),
            $this->editPlan($seed, self::ARRIVING_SECOND),
        ]);

        $this->assertSame([201, 200], array_column($results, 'status'), json_encode($results));
        $this->assertGreaterThan(0.9, $results[1]['seconds'], 'The edit waited for the enrolment.');
        $this->assertNoErrors($results);
        $this->assertSame(self::VERSION_1, $this->schedule($this->state($seed)['enrollments'][0]));
    }

    public function test_an_edit_committed_while_a_settlement_is_under_way_is_never_copied_in_part(): void
    {
        $seed = $this->courseWithPlan(['student' => [], 'payments' => [['amount' => 20, 'type' => 'enrollment_fee', 'agreed_total_minor' => 10000]]]);

        $results = $this->together([
            $this->settle($seed, self::BEFORE_READING_THE_PLAN),
            $this->editPlan($seed, self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results));
        $this->assertLessThan(2.0, $results[1]['seconds'], 'The edit committed while the settlement was paused.');
        $this->assertNoErrors($results);
        $this->assertSame(self::VERSION_2, $this->schedule($this->state($seed)['enrollments'][0]), 'The new version, with its own amounts.');
    }

    public function test_two_plans_activated_at_once_leave_one_active(): void
    {
        $seed = $this->seed(['student' => []]);
        $plan = fn () => $this->one('create_plan', ['course_id' => $seed['course_id'], 'token' => $seed['admin_token'], 'activate' => false])['plan_id'];
        $activate = fn (string $id, array $job) => ['action' => 'activate_plan', 'args' => ['plan_id' => $id, 'token' => $seed['admin_token']]] + $job;
        $first = $plan();
        $second = $plan();

        $results = $this->together([
            $activate($first, ['pause' => ['query' => ['update `installment_plans`'], 'seconds' => 1.5]]),
            $activate($second, self::ARRIVING_SECOND),
        ]);

        $this->assertSame([200, 409], array_column($results, 'status'), json_encode($results));
        $this->assertSame('COURSE_HAS_ACTIVE_PLAN', $results[1]['body']['code']);
        $this->assertNoErrors($results, ['This course already has an active plan']);
        $this->assertSame(1, $this->state($seed)['active_plans']);
    }

    public function test_enrolments_settlements_and_plan_changes_together_never_deadlock_or_mix_versions(): void
    {
        $seed = $this->courseWithPlan(['student' => []]);
        $others = fn (array $extra) => $this->seed(['course_id' => $seed['course_id'], 'student' => []] + $extra) + ['plan_id' => $seed['plan_id']];
        $before = $this->state($seed)['deadlocks'];

        for ($round = 0; $round < 3; $round++) {
            $enrolling = [$others([]), $others([])];
            $paying = [
                $others(['payments' => [['amount' => 100, 'type' => 'full', 'agreed_total_minor' => 10000]]]),
                $others(['payments' => [['amount' => 20, 'type' => 'enrollment_fee', 'agreed_total_minor' => 10000]]]),
            ];

            $results = $this->together([
                $this->enrol($enrolling[0]),
                $this->settle($paying[0]),
                $this->editPlan($seed),
                $this->enrol($enrolling[1]),
                $this->settle($paying[1]),
                ['action' => 'update_course', 'args' => ['course_id' => $seed['course_id'], 'token' => $seed['admin_token'], 'body' => ['title' => "Round {$round}"]]],
            ]);

            $this->assertSame([201, 200, 200, 201, 200, 200], array_column($results, 'status'), json_encode($results));
            $this->assertNoErrors($results);
        }

        $state = $this->state($seed);
        $this->assertCount(12, $state['enrollments']);
        foreach ($state['enrollments'] as $enrollment) {
            $rows = $this->schedule($enrollment);
            $this->assertCount(2, $rows, 'Every enrolment has a whole schedule.');
            $this->assertCount(1, array_unique(array_column($rows, 1)), 'From one version.');
            $this->assertSame(10000, array_sum(array_column($rows, 2)));
            $this->assertSame($rows[0][1] === 1 ? self::VERSION_1 : [[1, $rows[0][1], 3000], [2, $rows[0][1], 7000]], $rows);
            $this->assertSame(2, $enrollment['all_rows']);
        }
        $this->assertSame($before, $state['deadlocks'], 'A deadlock occurred.');
    }
}
