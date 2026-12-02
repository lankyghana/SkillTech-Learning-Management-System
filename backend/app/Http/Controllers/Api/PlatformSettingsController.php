<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Setting;
use App\Support\Admin\Refused;
use App\Support\AuditTrail;
use App\Support\Currency;
use App\Support\Payments\PlatformCurrencyLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlatformSettingsController extends Controller
{
    private const KEY_CURRENCY = 'platform_currency';

    private const KEY_ENROLLMENT_FEE = 'enrollment_fee';

    /**
     * Public: safe subset of platform settings.
     */
    public function show()
    {
        $stored = Setting::getValue(self::KEY_CURRENCY);
        $currency = Currency::normalize(is_string($stored) ? $stored : null);

        if (! $currency) {
            // If not set yet, seed from env (preferred) or from existing course data.
            $seed = Currency::normalize((string) config('platform.default_currency'));
            if (! $seed) {
                $seed = Currency::normalize((string) Course::query()->whereNotNull('currency')->value('currency'));
            }
            if (! $seed) {
                return response()->json([
                    'message' => 'Platform currency is not configured. Set PLATFORM_CURRENCY or update platform settings.',
                ], 500);
            }

            Setting::setValue(self::KEY_CURRENCY, $seed);
            $currency = $seed;
        }

        $supported = Currency::supported();
        if (empty($supported)) {
            // Derive a stable list from stored course currencies plus platform currency.
            $derived = Course::query()
                ->select('currency')
                ->whereNotNull('currency')
                ->distinct()
                ->pluck('currency')
                ->map(fn ($c) => Currency::normalize((string) $c))
                ->filter()
                ->values()
                ->all();
            $supported = array_values(array_unique(array_merge([$currency], $derived)));
        }

        return response()->json([
            'currency' => $currency,
            'supported_currencies' => $supported,
            'currency_aliases' => Currency::aliases(),
            'enrollment_fee' => (float) Setting::getValue(self::KEY_ENROLLMENT_FEE, '0'),
        ]);
    }

    /**
     * Admin-only: update platform currency.
     */
    public function updateCurrency(Request $request)
    {
        if (! $request->user() || ! $request->user()->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $validated = $request->validate([
            'currency' => [
                'required',
                'string',
                'size:3',
                'regex:/^[A-Za-z]{3}$/',
            ],
        ]);

        $currency = Currency::normalize((string) $validated['currency']);
        if (! $currency) {
            return response()->json(['message' => 'Invalid currency code.'], 422);
        }

        $supported = Currency::supported();
        if (! empty($supported) && ! in_array($currency, $supported, true)) {
            return response()->json(['message' => 'Unsupported currency.'], 422);
        }

        $this->changeCurrency($request, $currency);

        return $this->show();
    }

    /**
     * Admin-only: update the platform-wide enrollment fee.
     */
    public function updateEnrollmentFee(Request $request)
    {
        if (! $request->user() || ! $request->user()->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $validated = $request->validate([
            'enrollment_fee' => 'required|numeric|min:0',
        ]);

        $this->change($request, self::KEY_ENROLLMENT_FEE, (string) $validated['enrollment_fee']);

        return $this->show();
    }

    /**
     * Changes the platform currency, unless that would silently re-currency existing money.
     *
     * A course with no currency of its own is priced in the platform currency, and what its
     * students paid is counted in that currency only. So while such a course has any enrolment or
     * payment, the platform currency stays as it is. Courses with a currency of their own are not
     * affected by this setting.
     *
     * The check, the write and the audit entry are one transaction, with the setting's row locked
     * first so that two currency changes cannot pass the check together. Creating a payment and
     * enrolling a student take the same row shared (PlatformCurrencyLock), so the change waits for
     * those already running, which it then sees as committed rows, and later ones wait for it.
     */
    private function changeCurrency(Request $request, string $currency): void
    {
        // The row has to exist to be locked. Outside the transaction, see PlatformCurrencyLock.
        PlatformCurrencyLock::ensureRow();

        DB::transaction(function () use ($request, $currency) {
            // Serialises concurrent currency changes and payments. Read straight from the table, never the cache.
            $stored = PlatformCurrencyLock::exclusive()->value;

            // What courses without a currency of their own are priced in right now.
            $effective = Currency::normalize((string) Setting::query()->where('key', 'currency')->value('value'))
                ?: Currency::normalize((string) $stored)
                ?: Currency::normalize((string) config('platform.default_currency'));

            if ($effective !== $currency) {
                $this->assertNoLegacyCourseDependsOn($effective, $currency);
            }

            if ($stored === $currency) {
                return;
            }

            Setting::write([self::KEY_CURRENCY => $currency]);

            AuditTrail::log('settings.updated', $request->user(), 'settings', 'platform', before: [self::KEY_CURRENCY => $stored], after: [self::KEY_CURRENCY => $currency], context: ['fields' => [self::KEY_CURRENCY]]);
        });

        // After the commit, so that no request can cache the old value again in between.
        Setting::flush();
    }

    /** @throws Refused when a course without its own currency has an enrolment or a payment */
    private function assertNoLegacyCourseDependsOn(?string $current, string $requested): void
    {
        $used = Course::query()
            ->where(fn ($query) => $query
                ->whereIn('id', DB::table('enrollments')->select('course_id'))
                ->orWhereIn('id', DB::table('payments')->select('course_id')))
            ->get(['id', 'title', 'currency'])
            // Only courses that fall back to the platform currency. A value that is not a valid code counts as none.
            ->filter(fn (Course $course) => Currency::normalize($course->currency) === null);

        if ($used->isEmpty()) {
            return;
        }

        $enrollments = DB::table('enrollments')->whereIn('course_id', $used->modelKeys())->groupBy('course_id')->selectRaw('course_id, COUNT(*) as n')->pluck('n', 'course_id');
        $payments = DB::table('payments')->whereIn('course_id', $used->modelKeys())->groupBy('course_id')->selectRaw('course_id, COUNT(*) as n')->pluck('n', 'course_id');

        $courses = $used->map(fn (Course $course) => [
            'id' => (string) $course->id,
            'title' => $course->title,
            'enrollments' => (int) ($enrollments[$course->id] ?? 0),
            'payments' => (int) ($payments[$course->id] ?? 0),
        ])->sortByDesc(fn (array $course) => $course['enrollments'] + $course['payments'])->values();

        throw new Refused(
            409,
            'PLATFORM_CURRENCY_LOCKED',
            'Some courses have no currency of their own and already have enrolments or payments, so they are priced in the current platform currency. Changing it would change the currency of that money.',
            [
                'currency' => $current,
                'requested_currency' => $requested,
                'records' => [
                    'courses' => $courses->count(),
                    'enrollments' => $courses->sum('enrollments'),
                    'payments' => $courses->sum('payments'),
                ],
                // The largest first; the counts above are for all of them.
                'courses' => $courses->take(20)->all(),
            ],
        );
    }

    /** Saves one setting and records the change in the same transaction. */
    private function change(Request $request, string $key, string $value): void
    {
        $before = Setting::getValue($key);
        if ($before === $value) {
            return;
        }

        DB::transaction(function () use ($request, $key, $value, $before) {
            Setting::write([$key => $value]);

            AuditTrail::log('settings.updated', $request->user(), 'settings', 'platform', before: [$key => $before], after: [$key => $value], context: ['fields' => [$key]]);
        });

        // After the commit, so that no request can cache the old value again in between.
        Setting::flush();
    }
}
