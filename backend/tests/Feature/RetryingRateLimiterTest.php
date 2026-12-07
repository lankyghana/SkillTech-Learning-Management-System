<?php

namespace Tests\Feature;

use App\Support\LoginThrottle;
use App\Support\RetryingRateLimiter;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Tests\TestCase;

/**
 * No database refresh here: it would wrap each test in a transaction, inside which nothing is
 * retried. The collision itself needs MySQL: tests/Concurrency/SignInConcurrencyTest.php.
 */
class RetryingRateLimiterTest extends TestCase
{
    private const DEADLOCK = 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction';

    /** A limiter whose store refuses the first $failures inserts with the given database error. */
    private function limiter(int $failures, string $error = self::DEADLOCK): array
    {
        $store = new class($failures, $error) extends ArrayStore
        {
            public int $inserts = 0;

            public function __construct(private int $failures, private string $error)
            {
                parent::__construct();
            }

            public function add($key, $value, $seconds)
            {
                $this->inserts++;
                if ($this->failures-- > 0) {
                    throw new QueryException('mysql', 'insert ignore into `cache`', [], new PDOException($this->error));
                }
                if ($this->get($key) !== null) {
                    return false;
                }
                $this->put($key, $value, $seconds);

                return true;
            }
        };

        return [new RetryingRateLimiter(new Repository($store)), $store];
    }

    public function test_the_application_and_its_throttle_middleware_use_it(): void
    {
        $this->assertInstanceOf(RetryingRateLimiter::class, $this->app->make(RateLimiter::class));
        $this->assertNotNull($this->app->make(RateLimiter::class)->limiter('api'), 'The named limits are still registered.');
    }

    public function test_a_deadlocked_insert_is_tried_again_and_the_request_is_counted_once(): void
    {
        [$limiter] = $this->limiter(failures: 1);

        $this->assertSame(1, $limiter->hit('key', 60));
        $this->assertSame(2, $limiter->hit('key', 60));
        $this->assertSame(2, $limiter->attempts('key'));
    }

    public function test_a_deadlock_while_taking_the_sign_in_lock_is_tried_again(): void
    {
        config(['cache.limiter' => 'database']);
        Schema::create('cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });

        // The lock's insert, which the framework catches, then its fallback update, which it does not.
        $deadlocks = 2;
        DB::connection()->beforeExecuting(function (string $query) use (&$deadlocks) {
            if ($deadlocks > 0 && preg_match('/^(insert|update).*cache_locks/', $query)) {
                $deadlocks--;
                throw new QueryException('mysql', $query, [], new PDOException(self::DEADLOCK));
            }
        });

        $this->assertNull(LoginThrottle::attempt('person@example.test', '203.0.113.9'));
        $this->assertSame(0, $deadlocks);
        $this->assertSame(1, $this->app->make(RateLimiter::class)->attempts('login:address:203.0.113.9'));
    }

    public function test_it_gives_up_after_three_attempts(): void
    {
        [$limiter, $store] = $this->limiter(failures: 100);

        try {
            $limiter->hit('key', 60);
            $this->fail('The deadlock should have been passed on.');
        } catch (QueryException) {
            $this->assertSame(3, $store->inserts);
        }
    }

    public function test_another_database_error_is_not_retried(): void
    {
        [$limiter, $store] = $this->limiter(failures: 100, error: 'SQLSTATE[42S02]: Base table or view not found');

        try {
            $limiter->hit('key', 60);
            $this->fail('The error should have been passed on.');
        } catch (QueryException) {
            $this->assertSame(1, $store->inserts);
        }
    }

    public function test_inside_a_transaction_the_error_is_left_to_the_caller(): void
    {
        [$limiter, $store] = $this->limiter(failures: 100);

        DB::beginTransaction();
        try {
            $limiter->hit('key', 60);
            $this->fail('The deadlock should have been passed on.');
        } catch (QueryException) {
            $this->assertSame(1, $store->inserts);
        } finally {
            DB::rollBack();
        }
    }
}
