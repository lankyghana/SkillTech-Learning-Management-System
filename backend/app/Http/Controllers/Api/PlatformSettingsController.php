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
     *
     * Read-only: it never writes a setting, however often it is called, so an anonymous request
     * cannot change the platform's money settings. The currency is the one payments use
     * (Currency::resolve(): a legacy value if one is stored, else the stored platform currency,
     * else the configured default), so what is shown is what is charged. A row that was never
     * given a value is not filled in here; the payment and enrolment paths create the row (empty)
     * before they lock it, and an administrator's change writes it.
     */
    public function show()
    {
        $currency = Currency::resolve(Setting::getValue(Currency::LEGACY_KEY), Setting::getValue(self::KEY_CURRENCY));

        if (! $currency) {
            return response()->json([
                'message' => 'Platform currency is not configured. Set PLATFORM_CURRENCY or update platform settings.',
            ], 500);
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

            // What courses without a currency of their own are priced in right now: decided where
            // everything else decides it, from the rows read here under the lock.
            $legacy = Setting::query()->where('key', Currency::LEGACY_KEY)->value('value');
            $effective = Currency::resolve($legacy, $stored);

            if ($effective !== $currency) {
                $this->assertNoLegacyCourseDependsOn($effective, $currency);
            }

            // A legacy value, where one is stored, beats the platform currency (see Currency::LEGACY_KEY).
            // Writing only the platform currency would leave it in force and the change would do
            // nothing, while the settings page showed the new one. So both are written, in this
            // transaction, and only here, after the check above has shown that no money depends on the
            // old value. A legacy row without a value is left alone, and none is ever created.
            $writes = [self::KEY_CURRENCY => $currency];
            if (filled($legacy) && $legacy !== $currency) {
                $writes[Currency::LEGACY_KEY] = $currency;
            }

            $before = array_intersect_key([self::KEY_CURRENCY => $stored, Currency::LEGACY_KEY => $legacy], $writes);
            $changes = array_filter($writes, fn ($value, $key) => ($before[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH);
            if ($changes === []) {
                return;
            }

            Setting::write($changes);

            AuditTrail::log('settings.updated', $request->user(), 'settings', 'platform', before: array_intersect_key($before, $changes), after: $changes, context: ['fields' => array_keys($changes)]);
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
