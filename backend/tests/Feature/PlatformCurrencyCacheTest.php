<?php

namespace Tests\Feature;

use App\Models\Course;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The public settings endpoint lists the currencies courses use when no allow-list is configured.
 * That list is cached, and every way a course changes its currency through the model clears it.
 */
class PlatformCurrencyCacheTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'platform.default_currency' => 'GHS',
            'platform.supported_currencies' => '',
            'platform.currency_aliases' => '',
        ]);
        Cache::flush();
    }

    private function supported(): array
    {
        $list = $this->getJson('/api/platform-settings')->assertOk()->json('supported_currencies');
        sort($list);

        return $list;
    }

    private function courseCurrencyQueries(callable $run): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        $count = collect(DB::getQueryLog())
            ->filter(fn (array $q) => str_contains($q['query'], 'distinct') && str_contains($q['query'], 'courses'))
            ->count();
        DB::disableQueryLog();

        return $count;
    }

    public function test_the_list_is_read_from_the_database_once_and_then_served_from_cache(): void
    {
        $this->makeCourse(null, ['currency' => 'USD']);

        $this->assertSame(1, $this->courseCurrencyQueries(fn () => $this->assertSame(['GHS', 'USD'], $this->supported())));
        $this->assertSame(0, $this->courseCurrencyQueries(fn () => $this->assertSame(['GHS', 'USD'], $this->supported())));
    }

    public function test_creating_a_course_in_a_new_currency_shows_at_once(): void
    {
        $this->assertSame(['GHS'], $this->supported());

        $this->makeCourse(null, ['currency' => 'EUR']);

        $this->assertSame(['EUR', 'GHS'], $this->supported());
    }

    public function test_changing_and_deleting_a_course_currency_shows_at_once(): void
    {
        $course = $this->makeCourse(null, ['currency' => 'USD']);
        $this->assertSame(['GHS', 'USD'], $this->supported());

        $course->update(['currency' => 'EUR']);
        $this->assertSame(['EUR', 'GHS'], $this->supported());

        DB::table('course_instructors')->where('course_id', $course->id)->delete();
        $course->delete();
        $this->assertSame(['GHS'], $this->supported());
    }

    public function test_an_unrelated_course_edit_keeps_the_cache(): void
    {
        $course = $this->makeCourse(null, ['currency' => 'USD']);
        $this->supported();

        $course->update(['title' => 'Renamed ' . Str::random(6)]);

        $this->assertSame(0, $this->courseCurrencyQueries(fn () => $this->assertSame(['GHS', 'USD'], $this->supported())));
    }

    public function test_a_rolled_back_change_leaves_the_list_as_it_was(): void
    {
        $course = $this->makeCourse(null, ['currency' => 'USD']);
        $this->supported();

        try {
            DB::transaction(function () use ($course) {
                $course->update(['currency' => 'EUR']);
                throw new \RuntimeException('roll back');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame('USD', Course::query()->findOrFail($course->id)->currency);
        $this->assertSame(['GHS', 'USD'], $this->supported());
    }

    public function test_the_list_is_not_cleared_until_the_change_commits(): void
    {
        $course = $this->makeCourse(null, ['currency' => 'USD']);
        $this->supported();

        DB::transaction(function () use ($course) {
            $course->update(['currency' => 'EUR']);
            $this->assertTrue(Cache::has(\App\Support\Currency::COURSE_CURRENCIES_CACHE_KEY), 'Still cached before the commit.');
        });

        $this->assertFalse(Cache::has(\App\Support\Currency::COURSE_CURRENCIES_CACHE_KEY));
        $this->assertSame(['EUR', 'GHS'], $this->supported());
    }
}
