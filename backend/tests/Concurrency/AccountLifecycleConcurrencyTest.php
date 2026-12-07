<?php

namespace Tests\Concurrency;

/** Deactivations that overlap, on MySQL. */
class AccountLifecycleConcurrencyTest extends ConcurrencyTestCase
{
    public function test_two_administrators_deactivating_each_other_leave_one_active(): void
    {
        $first = $this->one('seed');
        $second = $this->one('seed');
        $this->assertSame(2, $this->one('active_admins')['count']);
        $close = fn (array $target, array $by) => ['action' => 'deactivate', 'args' => ['student_id' => $target['admin_id'], 'token' => $by['admin_token']]];

        $results = $this->together([
            $close($second, $first) + ['pause' => ['query' => ['from `users`', 'for update'], 'seconds' => 1.5]],
            $close($first, $second) + ['delay' => 0.5],
        ]);

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([200, 403], $statuses, json_encode($results));
        $this->assertSame(1, $this->one('active_admins')['count']);
    }
}
