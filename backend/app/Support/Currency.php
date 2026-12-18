<?php

namespace App\Support;

use App\Models\Course;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

class Currency
{
    /** Cache key for the raw currency codes stored on courses (see courseCurrencies()). */
    public const COURSE_CURRENCIES_CACHE_KEY = 'currency.course_currencies';

    /**
     * Seconds the course currency list is kept. Saving or deleting a course clears it at once
     * (Course::boot()); the limit only covers writes that bypass the model, such as a seeder.
     */
    private const COURSE_CURRENCIES_TTL = 600;
    /** The setting the platform currency endpoint writes, locks (PlatformCurrencyLock) and audits. */
    public const PLATFORM_KEY = 'platform_currency';

    /**
     * An older setting that nothing in this application writes. Where a row for it holds a value
     * it has always won over PLATFORM_KEY, and money may already have been priced in it, so it
     * still does: ignoring it would change the currency of courses without a currency of their own.
     * A currency change writes both (see PlatformSettingsController), so they cannot disagree after one.
     */
    public const LEGACY_KEY = 'currency';

    /**
     * THE one place that decides the platform currency from the stored settings. Everything that
     * needs it goes through here: Currency::platform(), PlatformCurrencyLock::inForce(), the
     * currency change check, and the public settings endpoint, so they cannot disagree.
     *
     * The raw values are chosen first and normalised after, so an unusable legacy value is not
     * quietly replaced by another currency: it yields null, which callers treat as "not configured".
     * Nothing is converted or combined.
     */
    public static function resolve(?string $legacy, ?string $platform): ?string
    {
        return self::normalize((string) ($legacy ?: $platform ?: config('platform.default_currency')));
    }

    public static function aliases(): array
    {
        $raw = (string) config('platform.currency_aliases');
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        $pairs = preg_split('/\s*,\s*/', $raw) ?: [];
        $out = [];

        foreach ($pairs as $pair) {
            if ($pair === '') {
                continue;
            }

            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2) {
                continue;
            }

            $from = strtoupper(trim((string) $parts[0]));
            $to = strtoupper(trim((string) $parts[1]));

            if (preg_match('/^[A-Z]{3}$/', $from) && preg_match('/^[A-Z]{3}$/', $to)) {
                $out[$from] = $to;
            }
        }

        return $out;
    }

    public static function normalize(?string $currency): ?string
    {
        $c = strtoupper(trim((string) ($currency ?? '')));
        if ($c === '' || ! preg_match('/^[A-Z]{3}$/', $c)) {
            return null;
        }

        $aliases = self::aliases();

        return $aliases[$c] ?? $c;
    }

    /**
     * Returns the platform currency from DB settings or env.
     *
     * @throws \RuntimeException if not configured.
     */
    public static function platform(): string
    {
        $normalized = self::resolve(Setting::getValue(self::LEGACY_KEY), Setting::getValue(self::PLATFORM_KEY));

        if (! $normalized) {
            throw new \RuntimeException('Platform currency is not configured. Set PLATFORM_CURRENCY or update platform settings.');
        }

        return $normalized;
    }

    /**
     * The currency a course is priced in: its own, else the platform's. Empty when neither is known,
     * so that a read-only listing does not fail because settings are incomplete.
     */
    public static function forCourse(?string $courseCurrency): string
    {
        $own = self::normalize($courseCurrency);
        if ($own !== null) {
            return $own;
        }

        try {
            return self::platform();
        } catch (\RuntimeException) {
            return '';
        }
    }

    /**
     * The distinct currency codes stored on courses, as stored (not normalised: aliases are config
     * and are applied by the caller, so changing them needs no cache clear). Cached, because the
     * public platform settings endpoint asks on every app load and the answer rarely changes.
     *
     * @return list<string>
     */
    public static function courseCurrencies(): array
    {
        return Cache::remember(self::COURSE_CURRENCIES_CACHE_KEY, self::COURSE_CURRENCIES_TTL, fn () => Course::query()
            ->whereNotNull('currency')
            ->distinct()
            ->pluck('currency')
            ->map(fn ($c) => (string) $c)
            ->values()
            ->all());
    }

    public static function forgetCourseCurrencies(): void
    {
        Cache::forget(self::COURSE_CURRENCIES_CACHE_KEY);
    }

    /**
     * Returns supported currencies from env (if provided).
     * Empty array means "no explicit allow-list".
     */
    public static function supported(): array
    {
        $raw = (string) config('platform.supported_currencies');
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        $items = preg_split('/\s*,\s*/', $raw) ?: [];
        $out = [];
        foreach ($items as $item) {
            $norm = self::normalize($item);
            if ($norm) {
                $out[$norm] = true;
            }
        }

        return array_keys($out);
    }
}
