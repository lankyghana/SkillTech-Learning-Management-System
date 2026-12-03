<?php

namespace App\Support\Payments;

use App\Models\Setting;
use App\Support\Currency;
use RuntimeException;

/**
 * The one lock that keeps the platform currency still while money is being priced against it.
 *
 * The lock is the `platform_currency` row of the settings table:
 *  - changing the platform currency takes it exclusively (see PlatformSettingsController);
 *  - creating a payment and enrolling a student take it shared, so many of them run at once but
 *    none runs while the currency is being changed, and a change waits for the ones running.
 *
 * Rules for a caller:
 *  1. Call ensureRow() BEFORE opening the transaction. A row that does not exist cannot be
 *     locked, and inserting inside a transaction invites deadlocks between two inserters.
 *  2. Inside the transaction, take this lock AFTER the student (and enrollment intent) locks and
 *     before anything is priced. The order is: student, enrollment intent, platform currency.
 *     A currency change takes nothing but this row, so no cycle is possible.
 *  3. Use the currency the lock call returns. It is read from the table, under the lock. The
 *     cached settings are flushed only after a change commits, so for a moment after the lock is
 *     released the cache still holds the old currency.
 */
final class PlatformCurrencyLock
{
    public const KEY = 'platform_currency';

    /**
     * Makes sure the row exists. Idempotent and safe to run in parallel: the row is only inserted
     * when missing, and an insert that loses a race is ignored. It is created empty, which every
     * reader already treats as "not set" (the configured default applies), so creating it
     * changes no behaviour. Run it outside a transaction.
     */
    public static function ensureRow(): void
    {
        if (Setting::query()->where('key', self::KEY)->exists()) {
            return;
        }

        Setting::query()->insertOrIgnore([
            'key' => self::KEY,
            'value' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Takes the lock shared, inside a transaction. Returns the locked row; pass it to inForce()
     * at the point where the currency is needed.
     */
    public static function shared(): Setting
    {
        return self::lock(exclusive: false);
    }

    /**
     * Takes the lock exclusively, inside a transaction. Returns the row, whose value is the stored
     * platform currency (null when never set).
     */
    public static function exclusive(): Setting
    {
        return self::lock(exclusive: true);
    }

    private static function lock(bool $exclusive): Setting
    {
        // Read from the table, never from the cache, and by key: a row that is present is locked.
        $find = function () use ($exclusive): ?Setting {
            $query = Setting::query()->where('key', self::KEY);

            return ($exclusive ? $query->lockForUpdate() : $query->sharedLock())->first();
        };

        // The row was removed since ensureRow(): put it back and lock it again.
        if (! ($row = $find())) {
            self::ensureRow();
            $row = $find();
        }

        return $row ?? throw new RuntimeException('The platform currency setting could not be locked.');
    }

    /**
     * The platform currency in force, or null when none is configured: the same order as
     * Currency::platform() (a legacy `currency` setting, then `platform_currency`, then the
     * configured default), with the stored value taken from the row locked by this class, not
     * from the cache.
     */
    public static function inForce(Setting $locked): ?string
    {
        $legacy = Setting::query()->where('key', 'currency')->value('value');

        // Chosen on the raw values, exactly as Currency::platform() does, then normalised.
        return Currency::normalize((string) ($legacy ?: $locked->value ?: config('platform.default_currency')));
    }
}
