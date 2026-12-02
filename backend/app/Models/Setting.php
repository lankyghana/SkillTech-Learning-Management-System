<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class Setting extends Model
{
    protected $fillable = [
        'key',
        'value',
    ];

    private const CACHE_KEY = 'settings.all';

    public static function getValue(string $key, ?string $default = null): ?string
    {
        $settings = self::cachedMap();

        if (! array_key_exists($key, $settings) || $settings[$key] === null) {
            return $default;
        }

        return (string) $settings[$key];
    }

    public static function setValue(string $key, ?string $value): void
    {
        self::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );

        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Saves several settings together: all of them, or none if one cannot be written.
     *
     * @param  array<string, string>  $values
     */
    public static function setValues(array $values): void
    {
        DB::transaction(function () use ($values) {
            foreach ($values as $key => $value) {
                self::query()->updateOrCreate(['key' => $key], ['value' => $value]);
            }
        });

        // Only now: forgetting earlier would let another request cache the old values again.
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Writes settings without clearing the cache. For a caller that writes inside a transaction of
     * its own: it must call flush() after that transaction commits, because clearing the cache
     * earlier would let another request cache the old values again.
     *
     * @param  array<string, string|null>  $values
     */
    public static function write(array $values): void
    {
        foreach ($values as $key => $value) {
            self::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        }
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * All settings as a [key => value] map, cached until the next write.
     *
     * @return array<string, string|null>
     */
    private static function cachedMap(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, function () {
            return self::query()->pluck('value', 'key')->all();
        });
    }
}
