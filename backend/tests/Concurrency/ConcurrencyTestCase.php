<?php

namespace Tests\Concurrency;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Runs actions in separate PHP processes that start at the same moment against MySQL,
 * because SQLite cannot show how row locks and transaction snapshots behave.
 *
 * Not part of the default test suites. It is skipped unless CONCURRENCY_DB_DATABASE names a
 * disposable database on this machine ending in "_concurrency_test". All its rows are deleted.
 *
 *   CONCURRENCY_DB_PORT=3306 CONCURRENCY_DB_DATABASE=skilltech_concurrency_test \
 *   CONCURRENCY_DB_USERNAME=... CONCURRENCY_DB_PASSWORD=... \
 *   php vendor/bin/phpunit tests/Concurrency/PaymentConcurrencyTest.php
 */
abstract class ConcurrencyTestCase extends TestCase
{
    private static ?string $workdir = null;

    private static bool $prepared = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (! getenv('CONCURRENCY_DB_DATABASE')) {
            $this->markTestSkipped('Set CONCURRENCY_DB_DATABASE to a disposable local MySQL database to run this test.');
        }

        if (! self::$prepared) {
            $this->one('prepare');
            self::$prepared = true;
        }
        $this->one('reset', cacheStore: $this->cacheStore());
    }

    protected function cacheStore(): string
    {
        return 'database';
    }

    /** Runs one action by itself and returns its result. */
    protected function one(string $action, array $args = [], array $job = [], ?string $cacheStore = null): array
    {
        $running = $this->start([['action' => $action, 'args' => $args] + $job], null, $cacheStore ?? $this->cacheStore());

        return $this->finish($running)[0];
    }

    /**
     * Runs the jobs at the same time. Each job: action, args, and optionally delay (seconds after
     * the common start), pause, gateway, gateway_delay and config.
     *
     * @return list<array<string, mixed>> results in the order of the jobs
     */
    protected function together(array $jobs): array
    {
        $barrier = self::workdir() . '/barrier-' . bin2hex(random_bytes(6));
        mkdir($barrier);
        $running = $this->start($jobs, $barrier, $this->cacheStore());

        $limit = microtime(true) + 90;
        while (count(glob($barrier . '/ready-*')) < count($jobs)) {
            foreach ($running as [$process, $pipes, $errorFile]) {
                if (! proc_get_status($process)['running']) {
                    throw new RuntimeException('A process stopped before the start: ' . file_get_contents($errorFile));
                }
            }
            if (microtime(true) > $limit) {
                throw new RuntimeException('Processes did not become ready in time.');
            }
            usleep(10_000);
        }
        touch($barrier . '/go');

        return $this->finish($running);
    }

    /** Asserts what must hold for any student after any sequence of confirmations. */
    protected function assertBooksBalance(array $state, float $price = 100.0): void
    {
        $confirmed = array_sum(array_map(
            fn (array $payment) => $payment['status'] === 'successful' ? (float) $payment['amount'] : 0.0,
            $state['payments'],
        ));

        if ($confirmed <= 0) {
            $this->assertSame([], $state['enrollments'], 'No money was confirmed, so there is no enrollment.');

            return;
        }

        $this->assertCount(1, $state['enrollments']);
        $enrollment = $state['enrollments'][0];
        $this->assertEqualsWithDelta($confirmed, (float) $enrollment['amount_paid'], 0.001, 'Paid amount differs from confirmed payments.');
        $this->assertEqualsWithDelta(max(0.0, $price - $confirmed), (float) $enrollment['balance_due'], 0.001, 'Balance is wrong.');
        $this->assertSame($confirmed >= $price ? 'paid' : 'pending', $enrollment['payment_status']);
    }

    private function start(array $jobs, ?string $barrier, string $cacheStore): array
    {
        $running = [];

        foreach ($jobs as $job) {
            $name = self::workdir() . '/job-' . bin2hex(random_bytes(6));
            file_put_contents($name . '.json', json_encode($job + [
                'workdir' => self::workdir(), 'barrier' => $barrier, 'cache_store' => $cacheStore,
            ]));
            $process = proc_open(
                [PHP_BINARY, __DIR__ . '/worker.php', $name . '.json'],
                [1 => ['pipe', 'w'], 2 => ['file', $name . '.err', 'w']],
                $pipes,
            );
            $running[] = [$process, $pipes, $name . '.err'];
        }

        return $running;
    }

    private function finish(array $running): array
    {
        $results = [];

        foreach ($running as [$process, $pipes, $errorFile]) {
            $output = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $code = proc_close($process);
            $result = json_decode($output, true);

            if ($code !== 0 || ! is_array($result) || isset($result['exception'])) {
                throw new RuntimeException("A process failed (exit {$code}): " . ($result['exception'] ?? $output) . file_get_contents($errorFile));
            }
            $results[] = $result;
        }

        return $results;
    }

    private static function workdir(): string
    {
        if (self::$workdir === null) {
            $base = rtrim((string) (getenv('CONCURRENCY_WORKDIR') ?: sys_get_temp_dir()), '/\\');
            self::$workdir = str_replace('\\', '/', $base) . '/concurrency-' . bin2hex(random_bytes(6));
            mkdir(self::$workdir . '/storage/framework/cache/data', 0700, true);
        }

        return self::$workdir;
    }
}
