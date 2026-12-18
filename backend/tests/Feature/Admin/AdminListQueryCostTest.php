<?php

namespace Tests\Feature\Admin;

use App\Models\PaymentRefund;
use Illuminate\Support\Facades\DB;

/**
 * An admin list must cost the same however many rows it holds. A query per row (or, worse, a check
 * of the database's schema per row) is invisible with ten test rows and takes seconds on the real
 * host, where every query is a round trip to MySQL. These tests count queries, not time.
 */
class AdminListQueryCostTest extends AdminTestCase
{
    /** @return array{queries: int, schema: int} what one request cost */
    private function cost(string $url): array
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->asAdmin()->getJson($url)->assertOk();

        return [
            'queries' => count($queries),
            // sqlite_master is SQLite's schema table; information_schema is MySQL's.
            'schema' => count(array_filter($queries, fn (string $sql) => str_contains($sql, 'sqlite_master') || str_contains($sql, 'information_schema'))),
        ];
    }

    private function addPayments(int $count): void
    {
        $course = $this->priced();
        for ($i = 0; $i < $count; $i++) {
            $student = $this->makeUser('student');
            $this->enrolment($student, $course);
            $this->paid($student, $course, 100);
        }
    }

    public function test_the_payments_list_costs_the_same_for_three_rows_as_for_twenty_five(): void
    {
        PaymentRefund::forgetSupport();
        $this->addPayments(3);
        $this->asAdmin()->getJson('/api/admin/payments?per_page=25')->assertOk(); // the first request fills the caches
        $few = $this->cost('/api/admin/payments?per_page=25');

        $this->addPayments(22);
        $many = $this->cost('/api/admin/payments?per_page=25');

        $this->assertSame($few['queries'], $many['queries'], 'the payments list runs a query per row');
        $this->assertLessThanOrEqual(2, $many['schema'], 'the payments list checks the database schema per row');
    }

    public function test_the_reconciliation_report_does_not_check_the_schema_per_payment(): void
    {
        PaymentRefund::forgetSupport();
        $this->addPayments(20);

        $this->assertLessThanOrEqual(3, $this->cost('/api/admin/payments/reconciliation')['schema']);
    }

    public function test_a_refund_table_that_is_missing_is_remembered_as_missing_for_the_request(): void
    {
        // Payment code runs before the refunds migration in production; it must still ask only once.
        PaymentRefund::forgetSupport();
        $first = PaymentRefund::supported();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        for ($i = 0; $i < 30; $i++) {
            PaymentRefund::supported();
        }

        $this->assertSame($first, PaymentRefund::supported());
        $this->assertSame([], $queries);
    }
}
