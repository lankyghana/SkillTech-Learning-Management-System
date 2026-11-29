<?php

namespace Tests\Concurrency;

use PHPUnit\Framework\Attributes\DataProvider;

/** Wrong passwords sent at the same moment must not get past the sign-in limits. */
class LoginThrottleConcurrencyTest extends ConcurrencyTestCase
{
    private string $store = 'database';

    private array $seed;

    protected function cacheStore(): string
    {
        return $this->store;
    }

    protected function setUp(): void
    {
        // The file store needs the same guarantees on hosts configured to use it.
        $this->store = $this->dataName() === 'file cache' ? 'file' : 'database';
        parent::setUp();
        $this->seed = $this->one('seed');
    }

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['database cache' => ['database'], 'file cache' => ['file']];
    }

    #[DataProvider('stores')]
    public function test_one_account_and_address_gets_exactly_five_attempts(string $store): void
    {
        for ($round = 1; $round <= 4; $round++) {
            $this->clearAttempts();

            $this->assertSame(5, $this->allowed(12, fn () => [$this->seed['student_email'], '203.0.113.1']), "Round {$round}");
        }
    }

    #[DataProvider('stores')]
    public function test_attempts_already_counted_still_apply(string $store): void
    {
        $this->clearAttempts();
        $this->assertSame(2, $this->allowed(2, fn () => [$this->seed['student_email'], '203.0.113.2']));

        $this->assertSame(3, $this->allowed(12, fn () => [$this->seed['student_email'], '203.0.113.2']));
    }

    #[DataProvider('stores')]
    public function test_one_account_is_limited_across_addresses(string $store): void
    {
        $this->clearAttempts();

        $this->assertSame(20, $this->allowed(28, fn (int $i) => [$this->seed['student_email'], "198.51.100.{$i}"]));
    }

    #[DataProvider('stores')]
    public function test_one_address_is_limited_across_accounts(string $store): void
    {
        $this->clearAttempts();
        $limit = ['security.login.per_address' => 8];

        $this->assertSame(8, $this->allowed(20, fn (int $i) => ["person{$i}@example.test", '203.0.113.3'], $limit));
    }

    #[DataProvider('stores')]
    public function test_spellings_of_one_address_share_the_limit(string $store): void
    {
        $this->clearAttempts();
        $email = $this->seed['student_email'];

        $this->assertSame(5, $this->allowed(12, fn (int $i) => [
            $i % 3 === 0 ? strtoupper($email) : ($i % 3 === 1 ? ucfirst($email) : $email), '203.0.113.4',
        ]));
    }

    public function test_the_limit_returns_after_the_waiting_period_and_still_holds(): void
    {
        $attempt = fn () => [$this->seed['student_email'], '203.0.113.5'];
        $this->assertSame(5, $this->allowed(12, $attempt));
        $this->assertSame(0, $this->allowed(6, $attempt));

        // Stands in for the passage of the window: every counter is now out of date but still stored.
        $this->one('expire_cache');

        $this->assertSame(5, $this->allowed(12, $attempt));
    }

    public function test_the_right_password_works_after_someone_else_was_refused(): void
    {
        $this->assertSame(5, $this->allowed(12, fn () => [$this->seed['student_email'], '203.0.113.6']));

        $owner = $this->one('login', [
            'email' => $this->seed['student_email'], 'password' => 'Password-1x', 'address' => '203.0.113.77',
        ]);

        $this->assertSame(200, $owner['status']);
    }

    /**
     * MySQL finds an account by accented spellings of its address, which the limits count
     * separately. Such a spelling must therefore never reach that account's password.
     */
    public function test_other_spellings_the_database_accepts_give_no_extra_guesses(): void
    {
        $this->one('reset');
        $this->seed = $this->one('seed', ['student' => ['email' => 'grace.owner@example.test']]);
        $signIn = fn (string $email, string $address) => $this->one('login', [
            'email' => $email, 'password' => 'Password-1x', 'address' => $address,
        ])['status'];

        // U+01E7 and U+01DF are equal to "g" and "a" in the database's collation.
        $this->assertSame(401, $signIn("\u{01E7}race.owner@example.test", '203.0.113.8'));
        $this->assertSame(401, $signIn("gr\u{01DF}ce.owner@example.test", '203.0.113.9'));
        $this->assertSame(200, $signIn('GRACE.Owner@Example.Test', '203.0.113.10'));
    }

    public function test_other_spellings_do_not_send_more_reset_emails(): void
    {
        $this->one('reset');
        $this->seed = $this->one('seed', ['student' => ['email' => 'grace.owner@example.test']]);
        $ask = fn (string $email) => $this->one('reset_link', ['email' => $email, 'address' => '203.0.113.11']);

        $variant = $ask("\u{01E7}race.owner@example.test");
        $this->assertSame([200, 0], [$variant['status'], $variant['links']]);

        $own = $ask('Grace.Owner@example.test');
        $this->assertSame([200, 1], [$own['status'], $own['links']]);
    }

    /** @return int how many of the simultaneous wrong passwords were actually checked */
    private function allowed(int $count, callable $who, array $config = []): int
    {
        $jobs = [];
        for ($i = 0; $i < $count; $i++) {
            [$email, $address] = $who($i);
            $jobs[] = ['action' => 'login', 'config' => $config,
                'args' => ['email' => $email, 'password' => 'wrong-Password-9', 'address' => $address]];
        }

        $results = $this->together($jobs);
        $statuses = array_count_values(array_column($results, 'status'));
        $this->assertSame([], array_diff(array_keys($statuses), [401, 429]), json_encode([$statuses, $results[0]]));
        $this->assertSame([], array_merge(...array_column($results, 'errors')));

        return $statuses[401] ?? 0;
    }

    private function clearAttempts(): void
    {
        $this->one('reset');
        $this->seed = $this->one('seed');
    }
}
