<?php

namespace Tests\Concurrency;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Sign-ins that overlap each other, the rate-limit counters, or an administrator closing the
 * account, on MySQL with the database cache.
 */
class SignInConcurrencyTest extends ConcurrencyTestCase
{
    private const RIGHT = 'Password-1x';

    private const WRONG = 'wrong-Password-9';

    /** Pauses once the sign-in has read the account and before it does anything with it. */
    private const AFTER_READING_THE_ACCOUNT = ['pause' => ['query' => ['from `users`', '`email` = ?'], 'seconds' => 1.5]];

    private const HOLDING_THE_ACCOUNT = ['pause' => ['query' => ['from `users`', 'for update'], 'seconds' => 1.5]];

    private const ARRIVING_SECOND = ['delay' => 0.5];

    /**
     * Every API request is counted by address. When two requests create the same counter at the
     * same moment MySQL ends one of the inserts as a deadlock; the request must survive that.
     */
    public function test_two_requests_creating_the_same_counter_are_both_answered(): void
    {
        $seed = $this->one('seed');
        $address = '203.0.113.40';
        $before = $this->deadlocks($seed);

        $results = $this->together([
            ['action' => 'hold_cache_key', 'args' => ['key' => 'concurrency-' . md5('api' . $address) . ':timer', 'seconds' => 2.0]],
            $this->signIn($seed, self::WRONG, $address, self::ARRIVING_SECOND),
            $this->signIn($seed, self::WRONG, $address, self::ARRIVING_SECOND),
        ]);

        $this->assertSame([401, 401], [$results[1]['status'], $results[2]['status']], json_encode([$results[1]['errors'], $results[2]['errors']]));
        $this->assertGreaterThan($before, $this->deadlocks($seed), 'The collision did not happen, so this test proved nothing.');
    }

    public function test_one_account_signing_in_from_many_places_at_once(): void
    {
        $seed = $this->one('seed');

        $results = $this->together(array_map(fn (int $i) => $this->signIn($seed, self::RIGHT, "198.51.100.{$i}"), range(1, 12)));

        $this->assertStatuses([200 => 12], $results);
        $this->assertSame(13, $this->tokens($seed), 'One session each, beside the one that was already open.');
    }

    public function test_many_accounts_signing_in_from_one_address_at_once(): void
    {
        $seeds = array_map(fn () => $this->one('seed'), range(1, 8));

        $results = $this->together(array_map(fn (array $seed) => $this->signIn($seed, self::RIGHT, '203.0.113.41'), $seeds));

        $this->assertStatuses([200 => 8], $results);
        foreach ($seeds as $seed) {
            $this->assertSame(2, $this->tokens($seed));
        }
    }

    public function test_right_passwords_are_served_while_wrong_ones_are_being_counted(): void
    {
        $owner = $this->one('seed');
        $guessed = $this->one('seed');

        $results = $this->together(array_merge(
            array_map(fn (int $i) => $this->signIn($owner, self::RIGHT, "198.51.100.{$i}"), range(1, 4)),
            array_map(fn () => $this->signIn($guessed, self::WRONG, '203.0.113.42'), range(1, 8)),
        ));

        $this->assertStatuses([200 => 4], array_slice($results, 0, 4));
        $this->assertStatuses([401 => 5, 429 => 3], array_slice($results, 4));
    }

    public function test_the_last_allowed_attempt_goes_to_only_one_of_several_requests(): void
    {
        $seed = $this->one('seed');
        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->assertSame(401, $this->one('login', $this->signIn($seed, self::WRONG, '203.0.113.43')['args'])['status']);
        }

        $results = $this->together(array_map(fn () => $this->signIn($seed, self::WRONG, '203.0.113.43'), range(1, 6)));

        $this->assertStatuses([401 => 1, 429 => 5], $results);
    }

    public function test_a_student_with_a_paused_course_signs_in(): void
    {
        $seed = $this->one('seed', ['enrollment' => ['amount_paid' => 20, 'balance_due' => 80, 'access_locked' => true]]);

        $results = $this->together(array_map(fn (int $i) => $this->signIn($seed, self::RIGHT, "198.51.100.{$i}"), range(1, 4)));

        $this->assertStatuses([200 => 4], $results);
    }

    /** @return array<string, array{string, int}> what the sign-in is answered with */
    public static function orders(): array
    {
        return [
            'sign-in has read the account when it is closed' => ['reading', 403],
            'the account is being closed when sign-in arrives' => ['closing', 403],
            'sign-in is issuing the session when it is closed' => ['issuing', 200],
        ];
    }

    #[DataProvider('orders')]
    public function test_no_session_survives_a_deactivation_that_overlaps_the_sign_in(string $order, int $answer): void
    {
        $seed = $this->one('seed');
        $deactivate = ['action' => 'deactivate', 'args' => ['student_id' => $seed['student_id'], 'token' => $seed['admin_token']]];
        $signIn = $this->signIn($seed, self::RIGHT, '203.0.113.44');

        [$signedIn, $closed] = match ($order) {
            'reading' => $this->together([$signIn + self::AFTER_READING_THE_ACCOUNT, $deactivate + self::ARRIVING_SECOND]),
            'closing' => array_reverse($this->together([$deactivate + self::HOLDING_THE_ACCOUNT, $signIn + self::ARRIVING_SECOND])),
            'issuing' => $this->together([$signIn + self::HOLDING_THE_ACCOUNT, $deactivate + self::ARRIVING_SECOND]),
        };

        $this->assertSame(200, $closed['status'], json_encode($closed));
        $this->assertSame(0, $this->tokens($seed), 'A session outlived the deactivation.');
        $this->assertSame($answer, $signedIn['status'], json_encode($signedIn));
        $this->assertSame(403, $this->one('login', $signIn['args'])['status']);
    }

    private function signIn(array $seed, string $password, string $address, array $job = []): array
    {
        return ['action' => 'login', 'args' => ['email' => $seed['student_email'], 'password' => $password, 'address' => $address]] + $job;
    }

    private function tokens(array $seed): int
    {
        return $this->one('inspect', ['student_id' => $seed['student_id']])['tokens'];
    }

    private function deadlocks(array $seed): int
    {
        return $this->one('inspect', ['student_id' => $seed['student_id']])['deadlocks'];
    }

    /** @param array<int, int> $expected status => how many */
    private function assertStatuses(array $expected, array $results): void
    {
        $actual = array_count_values(array_column($results, 'status'));
        ksort($actual);

        $this->assertSame($expected, $actual, json_encode(array_merge(...array_column($results, 'errors'))));
    }
}
