<?php

namespace Tests\Concurrency;

use PHPUnit\Framework\Attributes\DataProvider;

/** Cohort changes that overlap, on MySQL (#34): the cohort row lock puts them in order. */
class CohortConcurrencyTest extends ConcurrencyTestCase
{
    private array $seed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed = $this->one('seed', ['enrollment' => ['status' => 'active']]);
    }

    private function request(string $path, array $body = [], string $method = 'POST'): array
    {
        return ['action' => 'cohort', 'args' => ['method' => $method, 'path' => $path, 'body' => $body, 'token' => $this->seed['admin_token']]];
    }

    private function cohort(string $code = 'RACE-1'): string
    {
        $id = $this->one('cohort', $this->request('/api/admin/cohorts', ['code' => $code, 'name' => 'Race', 'starts_on' => '2027-01-11'])['args'])['body']['data']['id'];
        $this->one('cohort', $this->request("/api/admin/cohorts/{$id}/courses", ['course_id' => $this->seed['course_id']])['args']);

        return $id;
    }

    private function join(string $id): array
    {
        return $this->request("/api/admin/cohorts/{$id}/enrollments", ['enrollment_ids' => [$this->seed['enrollment_id']], 'reason' => 'concurrency test']);
    }

    /** The first holds a lock (the cohort's, unless told otherwise) while the second arrives. */
    private function overlapping(array $first, array $second, string $table = 'cohorts'): array
    {
        return $this->together([
            $first + ['pause' => ['query' => ["from `{$table}`", 'for update'], 'seconds' => 1.5]],
            $second + ['delay' => 0.5],
        ]);
    }

    /** @return array<string, array{bool, list<int>, int}> whether joining goes first, statuses, members */
    public static function archiveOrders(): array
    {
        return ['archive first' => [false, [200, 409], 0], 'joining first' => [true, [201, 200], 1]];
    }

    #[DataProvider('archiveOrders')]
    public function test_an_enrolment_never_joins_an_archived_cohort(bool $joinFirst, array $expected, int $members): void
    {
        $id = $this->cohort();
        $archive = $this->request("/api/admin/cohorts/{$id}/archive", ['reason' => 'concurrency test']);

        $results = $this->overlapping(...($joinFirst ? [$this->join($id), $archive] : [$archive, $this->join($id)]));

        $this->assertSame($expected, array_column($results, 'status'), json_encode($results));
        $state = $this->one('inspect_cohort', ['id' => $id]);
        $this->assertSame(['archived', $members], [$state['status'], $state['members']]);
    }

    /** @return array<string, array{bool, list<int>, int, int}> whether joining goes first, statuses, courses, members */
    public static function removalOrders(): array
    {
        return ['removal first' => [false, [200, 422], 0, 0], 'joining first' => [true, [201, 409], 1, 1]];
    }

    #[DataProvider('removalOrders')]
    public function test_a_member_is_never_left_without_its_course(bool $joinFirst, array $expected, int $courses, int $members): void
    {
        $id = $this->cohort();
        $remove = $this->request("/api/admin/cohorts/{$id}/courses/{$this->seed['course_id']}", method: 'DELETE');

        $results = $this->overlapping(...($joinFirst ? [$this->join($id), $remove] : [$remove, $this->join($id)]));

        $this->assertSame($expected, array_column($results, 'status'), json_encode($results));
        $state = $this->one('inspect_cohort', ['id' => $id]);
        $this->assertSame([$courses, $members], [$state['courses'], $state['members']]);
    }

    public function test_one_enrolment_cannot_end_up_in_two_cohorts(): void
    {
        $first = $this->cohort('RACE-1');
        $second = $this->cohort('RACE-2');

        // Two cohorts have two locks, so it is the enrolment's row that must put these in order.
        $results = $this->overlapping($this->join($first), $this->join($second), 'enrollments');

        $this->assertSame([201, 409], array_column($results, 'status'), json_encode($results));
        $this->assertSame('ENROLLMENT_IN_ANOTHER_COHORT', $results[1]['body']['code']);
        $this->assertSame([1, 0], [$this->one('inspect_cohort', ['id' => $first])['members'], $this->one('inspect_cohort', ['id' => $second])['members']]);
    }

    public function test_the_same_code_sent_at_once_is_stored_once(): void
    {
        $create = $this->request('/api/admin/cohorts', ['code' => 'SAME-1', 'name' => 'Race', 'starts_on' => '2027-01-11']);

        $results = $this->together(array_fill(0, 6, $create));

        $statuses = array_count_values(array_column($results, 'status'));
        $this->assertSame(1, $statuses[201] ?? 0, json_encode($results));
        $this->assertSame([], array_diff(array_keys($statuses), [201, 409, 422]), json_encode($results));
        $this->assertSame(1, $this->one('inspect_cohort', ['code' => 'SAME-1'])['cohorts']);
    }
}
