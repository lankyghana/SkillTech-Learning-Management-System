<?php

namespace Tests\Feature\Admin;

/**
 * Revenue on the admin dashboard is reported per currency and never added across currencies.
 */
class AdminRevenueMetricsTest extends AdminTestCase
{
    private function metrics(): array
    {
        return $this->asAdmin()->getJson('/api/admin/metrics')->assertOk()->json();
    }

    public function test_with_no_payments_there_is_no_revenue_in_any_currency(): void
    {
        $data = $this->metrics();

        $this->assertSame([], $data['metrics']['revenue_by_currency']);
        $this->assertSame(0, $data['metrics']['total_revenue']);
        $this->assertNull($data['metrics']['total_revenue_currency']);
    }

    public function test_one_currency_keeps_the_single_total_older_clients_read(): void
    {
        $course = $this->priced();
        $this->paid($this->makeUser('student'), $course, 600);
        $this->paid($this->makeUser('student'), $course, 400.5);
        $this->makePayment($this->makeUser('student'), $course, ['status' => 'pending', 'amount' => 999, 'amount_minor' => 99900]);
        $this->makePayment($this->makeUser('student'), $course, ['status' => 'failed', 'amount' => 999, 'amount_minor' => 99900]);

        $metrics = $this->metrics()['metrics'];

        $this->assertEquals(1000.5, $metrics['total_revenue']);
        $this->assertSame('GHS', $metrics['total_revenue_currency']);
        $this->assertEquals([['currency' => 'GHS', 'total_minor' => 100050, 'total' => 1000.5, 'payments' => 2]], $metrics['revenue_by_currency']);
    }

    public function test_several_currencies_are_listed_separately_and_never_added(): void
    {
        $course = $this->priced();
        $this->paid($this->makeUser('student'), $course, 1000);
        $this->paid($this->makeUser('student'), $course, 50, ['currency' => 'USD']);
        $this->paid($this->makeUser('student'), $course, 25, ['currency' => 'USD']);
        $this->paid($this->makeUser('student'), $course, 5000, ['currency' => 'EUR']);

        $metrics = $this->metrics()['metrics'];

        $this->assertEquals([
            ['currency' => 'EUR', 'total_minor' => 500000, 'total' => 5000.0, 'payments' => 1],
            ['currency' => 'GHS', 'total_minor' => 100000, 'total' => 1000.0, 'payments' => 1],
            ['currency' => 'USD', 'total_minor' => 7500, 'total' => 75.0, 'payments' => 2],
        ], $metrics['revenue_by_currency']);
        // No single figure is honest, so none is given.
        $this->assertNull($metrics['total_revenue']);
        $this->assertNull($metrics['total_revenue_currency']);
    }

    public function test_a_payment_without_a_currency_counts_in_its_courses_and_then_the_platforms_and_case_does_not_split_a_currency(): void
    {
        $usd = $this->priced(['currency' => 'USD']);
        $legacy = $this->priced(['currency' => null]);                                  // platform currency, GHS
        $this->paid($this->makeUser('student'), $usd, 10, ['currency' => null]);        // the course's: USD
        $this->paid($this->makeUser('student'), $usd, 15, ['currency' => 'usd']);       // same currency, written differently
        $this->paid($this->makeUser('student'), $legacy, 20, ['currency' => null]);     // the platform's: GHS

        $byCurrency = array_column($this->metrics()['metrics']['revenue_by_currency'], null, 'currency');

        $this->assertEqualsCanonicalizing(['GHS', 'USD'], array_keys($byCurrency));
        $this->assertSame(2500, $byCurrency['USD']['total_minor']);
        $this->assertSame(2, $byCurrency['USD']['payments']);
        $this->assertSame(2000, $byCurrency['GHS']['total_minor']);
    }

    public function test_the_other_dashboard_figures_are_unchanged(): void
    {
        $this->makeUser('student');
        $this->priced();

        $data = $this->metrics();

        foreach (['total_students', 'total_courses', 'total_enrollments', 'total_revenue'] as $key) {
            $this->assertArrayHasKey($key, $data['metrics']);
        }
        $this->assertSame(1, $data['metrics']['total_students']);
        $this->assertSame(1, $data['metrics']['total_courses']);
        foreach (['trend', 'top_courses', 'recent_enrollments'] as $key) {
            $this->assertArrayHasKey($key, $data);
        }
    }
}
