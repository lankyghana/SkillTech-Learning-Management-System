<?php

namespace App\Support;

use Closure;
use Illuminate\Cache\FileStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Filesystem\LockableFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Limits password guessing by account and by request origin. An attempt is counted before the
 * password is checked and given back if it succeeds. The limits behave the same whether or not
 * the account exists.
 *
 * Each counter is changed under a lock, because the framework's counter is not exact on its own:
 * requests arriving together can restart it (database cache) or overwrite each other's count
 * (file cache). The limits therefore need a cache that every web server shares.
 */
class LoginThrottle
{
    /** A cache lock left behind by a request that died is taken over after this long. */
    private const LOCK_SECONDS = 10;

    private const LOCK_WAIT_SECONDS = 5;

    /** How soon to try again when a counter was too busy to count the attempt. */
    private const BUSY_RETRY_SECONDS = 5;

    /** How many lock files the file cache shares between all counters. */
    private const LOCK_FILES = 16;

    /** @return int|null seconds to wait when the attempt is refused, or null when it may proceed */
    public static function attempt(string $email, string $address): ?int
    {
        // In this order, so that an origin already refused does not use up the account's allowance.
        foreach (self::buckets($email, $address) as $name => $key) {
            try {
                $count = self::exclusively($key, fn () => RateLimiter::hit($key, self::window()));
            } catch (LockTimeoutException) {
                // An attempt that cannot be counted is not allowed.
                return self::BUSY_RETRY_SECONDS;
            }

            if ($count > self::limit($name)) {
                return max(1, RateLimiter::availableIn($key));
            }
        }

        return null;
    }

    /** The password was right: forgive this origin's mistakes and do not count the attempt. */
    public static function succeeded(string $email, string $address): void
    {
        $buckets = self::buckets($email, $address);

        $changes = [
            $buckets['per_account_and_address'] => fn (string $key) => RateLimiter::clear($key),
            $buckets['per_address'] => fn (string $key) => RateLimiter::decrement($key, self::window()),
            $buckets['per_account'] => fn (string $key) => RateLimiter::decrement($key, self::window()),
        ];

        foreach ($changes as $key => $change) {
            try {
                self::exclusively($key, fn () => $change($key));
            } catch (LockTimeoutException) {
                // The attempt stays counted. A correct password is not turned away for this.
            }
        }
    }

    /** After a password reset the owner can sign in at once. */
    public static function forget(string $email, string $address): void
    {
        $buckets = self::buckets($email, $address);

        RateLimiter::clear($buckets['per_account_and_address']);
        RateLimiter::clear($buckets['per_account']);
    }

    /** @return array<string, string> limit name => cache key */
    private static function buckets(string $email, string $address): array
    {
        $account = EmailKey::for($email);

        return [
            'per_address' => "login:address:{$address}",
            'per_account_and_address' => "login:pair:{$account}:{$address}",
            'per_account' => "login:account:{$account}",
        ];
    }

    /**
     * Runs one change to a counter while no other request is changing the same counter.
     *
     * @throws LockTimeoutException
     */
    private static function exclusively(string $key, Closure $change): mixed
    {
        $cache = Cache::store(config('cache.limiter'));
        $store = $cache->getStore();

        if (! $store instanceof FileStore) {
            $lock = $cache->lock("{$key}:lock", self::LOCK_SECONDS)->betweenBlockedAttemptsSleepFor(20);

            // MySQL can end the database lock's own query as a deadlock when many requests want one
            // lock. Nothing is held or counted at that point, so asking again is safe. Only taking
            // the lock is repeated, never the change made under it.
            RetryOnDeadlock::run(fn () => $lock->block(self::LOCK_WAIT_SECONDS));

            try {
                return $change();
            } finally {
                $lock->release();
            }
        }

        // The file cache's own locks delete their file on release, which fails on Windows while
        // another request has it open. A lasting file is locked instead; the operating system
        // releases it if the request dies.
        $file = new LockableFile($store->getDirectory() . '/login-throttle-' . (crc32($key) % self::LOCK_FILES) . '.lock', 'c');

        try {
            $file->getExclusiveLock(true);

            return $change();
        } finally {
            $file->close();
        }
    }

    private static function limit(string $name): int
    {
        return max(1, (int) config("security.login.{$name}"));
    }

    private static function window(): int
    {
        return max(1, (int) config('security.login.window_minutes')) * 60;
    }
}
