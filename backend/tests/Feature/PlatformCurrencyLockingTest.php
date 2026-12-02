<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\EnrollmentIntent;
use App\Models\Payment;
use App\Models\SecurityAuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Support\Currency;
use App\Support\Payments\PlatformCurrencyLock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The platform currency is guarded by one settings row. A currency change takes it exclusively;
 * creating a payment and enrolling a student take it shared (see PlatformCurrencyLock).
 *
 * These tests run on SQLite, one connection, so they show WHAT is locked, in WHICH order, and what
 * the code reads under the lock. They cannot show two requests waiting for each other: that is
 * tests/Concurrency/PlatformCurrencyConcurrencyTest.php, on MySQL.
 */
class PlatformCurrencyLockingTest extends TestCase
{
    use CreatesPlatformData, RefreshDatabase;

    private const URL = '/api/platform-settings/currency';

    private const ORIGIN = ['Origin' => 'http://localhost:5173'];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configurePaystack();
        $this->admin = $this->makeUser('admin');
    }

    // ---- Helpers -------------------------------------------------------------------------

    private function row(): ?object
    {
        return DB::table('settings')->where('key', 'platform_currency')->first();
    }

    /** What a currency change that has committed but not yet flushed the cache leaves behind. */
    private function commitCurrencyWithoutFlushingTheCache(string $currency): void
    {
        $this->assertNotSame($currency, Setting::getValue('platform_currency'), 'The cache holds the old currency.');
        DB::table('settings')->where('key', 'platform_currency')->update(['value' => $currency]);
        $this->assertNotSame($currency, Setting::getValue('platform_currency'), 'The cache still holds the old currency.');
    }

    private function legacyCourse(array $overrides = []): Course
    {
        return $this->makeCourse(null, array_merge(['currency' => null, 'price' => 100, 'start_date' => now()->addMonth()], $overrides));
    }

    private function pendingStudentWithIntent(): array
    {
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $intent = EnrollmentIntent::create([
            'id' => (string) Str::uuid(), 'user_id' => $student->id, 'state' => 'awaiting_course',
        ]);

        return [$student, $intent];
    }

    /** @return list<array{string, array, int}> the platform-currency lock queries, in order: [mode, bindings, level] */
    private function recordQueries(callable $action): array
    {
        $log = [];
        $base = DB::connection()->transactionLevel();
        DB::listen(function ($query) use (&$log, $base) {
            $log[] = [$query->sql, $query->bindings, DB::connection()->transactionLevel() - $base];
        });
        $action();

        return $log;
    }

    private function isLock(array $entry): bool
    {
        return str_starts_with($entry[0], 'select * from "settings" where "key" = ?') && ($entry[1][0] ?? null) === 'platform_currency';
    }

    private function position(array $log, callable $match): int
    {
        foreach ($log as $index => $entry) {
            if ($match($entry)) {
                return $index;
            }
        }

        return -1;
    }

    /** The lock mode of every platform-currency lock taken while $action runs: true exclusive, false shared. */
    private function lockModes(callable $action): array
    {
        $modes = [];
        Setting::addGlobalScope('spy', function (Builder $builder) use (&$modes) {
            $where = $builder->getQuery()->wheres[0] ?? null;
            if (($where['column'] ?? null) === 'key' && ($where['value'] ?? null) === 'platform_currency' && $builder->getQuery()->lock !== null) {
                $modes[] = $builder->getQuery()->lock;
            }
        });
        $action();

        return $modes;
    }

    private function initiate(Course $course, EnrollmentIntent $intent)
    {
        return $this->postJson('/api/payments/initiate', [
            'enrollment_intent_id' => (string) $intent->id,
            'course_id' => (string) $course->id,
        ], self::ORIGIN);
    }

    private function fakeProvider(?callable $during = null): array
    {
        $sent = [];
        Http::fake(['https://api.paystack.co/transaction/initialize' => function ($request) use (&$sent, $during) {
            $sent[] = $request['currency'] ?? null;
            if ($during) {
                $during();
            }

            return Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.example.test/pay']]);
        }]);

        return $sent;
    }

    // ---- Row initialisation --------------------------------------------------------------

    public function test_the_row_is_created_once_empty_and_changes_nothing(): void
    {
        Setting::query()->where('key', 'platform_currency')->delete();
        Setting::flush();
        config(['platform.default_currency' => 'EUR']);

        PlatformCurrencyLock::ensureRow();
        PlatformCurrencyLock::ensureRow();

        $this->assertSame(1, DB::table('settings')->where('key', 'platform_currency')->count());
        $this->assertNull($this->row()->value, 'Created empty: "not set", exactly as a missing row reads.');
        $this->assertSame('EUR', Currency::platform(), 'The configured default still applies.');
        $this->assertNull(Setting::getValue('platform_currency'));
    }

    public function test_an_existing_row_and_its_value_are_left_alone(): void
    {
        $before = (array) $this->row();
        $this->assertSame('GHS', $before['value']);

        PlatformCurrencyLock::ensureRow();

        $this->assertSame($before, (array) $this->row());
    }

    public function test_every_user_of_the_lock_creates_the_row_when_it_is_missing(): void
    {
        $course = $this->legacyCourse();
        $student = $this->makeUser('student');
        [, $intent] = $this->pendingStudentWithIntent();
        $this->fakeProvider();

        foreach ([
            'payment' => fn () => $this->initiate($course, $intent)->assertOk(),
            'enrolment' => fn () => $this->withBearer($this->admin)->postJson('/api/enrollments', ['student_id' => $student->id, 'course_id' => $course->id, 'reason' => 'test'])->assertCreated(),
            'currency change' => fn () => $this->withBearer($this->admin)->putJson(self::URL, ['currency' => 'GHS'])->assertOk(),
        ] as $name => $action) {
            DB::table('settings')->where('key', 'platform_currency')->delete();
            Setting::flush();
            config(['platform.default_currency' => 'GHS']);

            $action();

            $this->assertNotNull($this->row(), "The {$name} created the missing row.");
            $this->assertSame(1, DB::table('settings')->where('key', 'platform_currency')->count());
        }
    }

    public function test_a_row_removed_after_ensure_is_put_back_and_locked(): void
    {
        DB::table('settings')->where('key', 'platform_currency')->delete();

        $row = DB::transaction(fn () => PlatformCurrencyLock::shared());

        $this->assertSame('platform_currency', $row->key);
        $this->assertNotNull($this->row());
    }

    // ---- What is read under the lock -------------------------------------------------------

    public function test_the_currency_in_force_follows_the_order_of_currency_platform(): void
    {
        $cases = [
            // legacy `currency`, stored platform_currency, configured default => expected
            [null, 'USD', 'EUR', 'USD'],
            ['GBP', 'USD', 'EUR', 'GBP'],
            [null, null, 'EUR', 'EUR'],
            [null, 'usd', null, 'USD'],
            [null, null, null, null],
        ];

        foreach ($cases as [$legacy, $stored, $default, $expected]) {
            DB::table('settings')->whereIn('key', ['currency', 'platform_currency'])->delete();
            Setting::flush();
            config(['platform.default_currency' => $default]);
            $legacy === null || Setting::setValue('currency', $legacy);
            Setting::setValue('platform_currency', $stored);

            $row = DB::transaction(fn () => PlatformCurrencyLock::shared());

            $this->assertSame($expected, PlatformCurrencyLock::inForce($row));
            $expected === null
                ? $this->assertSame('', Currency::forCourse(null), 'Currency::platform() agrees that none is set.')
                : $this->assertSame($expected, Currency::platform(), 'Currency::platform() agrees.');
        }
    }

    public function test_a_payment_is_priced_in_the_currency_committed_before_the_lock_even_if_the_cache_is_stale(): void
    {
        $course = $this->legacyCourse();
        [, $intent] = $this->pendingStudentWithIntent();
        $currencies = [];
        Http::fake(['https://api.paystack.co/transaction/initialize' => function ($request) use (&$currencies) {
            $currencies[] = $request['currency'];

            return Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.example.test/pay']]);
        }]);

        $this->commitCurrencyWithoutFlushingTheCache('USD');
        $this->initiate($course, $intent)->assertOk();

        $this->assertSame(['USD'], $currencies);
        $this->assertSame('USD', Payment::query()->firstOrFail()->currency, 'Not the cached GHS.');
    }

    public function test_a_currency_change_between_planning_and_recording_stops_the_payment(): void
    {
        $course = $this->legacyCourse();
        [, $intent] = $this->pendingStudentWithIntent();
        // The change commits while the provider is being asked, and its cache flush has not run yet.
        Http::fake(['https://api.paystack.co/transaction/initialize' => function () {
            DB::table('settings')->where('key', 'platform_currency')->update(['value' => 'USD']);

            return Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.example.test/pay']]);
        }]);

        $this->initiate($course, $intent)->assertStatus(409)->assertJsonPath('code', 'BALANCE_CHANGED');

        $this->assertSame(0, Payment::query()->count(), 'Nothing is recorded in the currency that was priced.');
        $this->assertSame('awaiting_course', $intent->fresh()->state, 'The intent was not moved on.');
    }

    public function test_a_course_with_its_own_currency_is_not_repriced_by_a_platform_currency_change(): void
    {
        $course = $this->makeCourse(null, ['currency' => 'GHS', 'price' => 100, 'start_date' => now()->addMonth()]);
        [, $intent] = $this->pendingStudentWithIntent();
        $this->fakeProvider();

        $this->commitCurrencyWithoutFlushingTheCache('USD');
        $this->initiate($course, $intent)->assertOk();

        $this->assertSame('GHS', Payment::query()->firstOrFail()->currency);
        $this->assertSame(2000, (int) Payment::query()->firstOrFail()->amount_minor, 'The amount is unchanged: no conversion.');
    }

    public function test_an_enrolment_counts_payments_in_the_currency_committed_before_the_lock(): void
    {
        $course = $this->legacyCourse();
        $student = $this->makeUser('student');
        // 40 paid in dollars, 25 in cedis. The platform is now dollars; the cache still says cedis.
        $this->makePayment($student, $course, ['amount' => 40, 'amount_minor' => 4000, 'currency' => 'USD', 'status' => 'successful']);
        $this->makePayment($student, $course, ['amount' => 25, 'amount_minor' => 2500, 'currency' => 'GHS', 'status' => 'successful']);
        $this->commitCurrencyWithoutFlushingTheCache('USD');

        $this->withBearer($this->admin)->postJson('/api/enrollments', ['student_id' => $student->id, 'course_id' => $course->id, 'reason' => 'test'])
            ->assertCreated();

        $enrollment = DB::table('enrollments')->where('student_id', $student->id)->first();
        $this->assertEqualsWithDelta(40.0, (float) $enrollment->amount_paid, 0.001, 'Only dollars count; nothing is converted.');
        $this->assertEqualsWithDelta(60.0, (float) $enrollment->balance_due, 0.001);
    }

    public function test_an_enrolment_is_still_refused_when_no_currency_is_configured_anywhere(): void
    {
        $course = $this->legacyCourse();
        $student = $this->makeUser('student');
        DB::table('settings')->where('key', 'platform_currency')->update(['value' => null]);
        Setting::flush();
        config(['platform.default_currency' => null]);

        $this->withBearer($this->admin)->postJson('/api/enrollments', ['student_id' => $student->id, 'course_id' => $course->id, 'reason' => 'test'])
            ->assertStatus(422)->assertJsonPath('code', 'CURRENCY_NOT_CONFIGURED');

        $this->assertSame(0, DB::table('enrollments')->count());
    }

    // ---- Lock modes and order ----------------------------------------------------------------

    public function test_payment_and_enrolment_take_the_lock_shared_and_a_change_takes_it_exclusively(): void
    {
        $course = $this->legacyCourse();
        [, $intent] = $this->pendingStudentWithIntent();
        $student = $this->makeUser('student');
        $this->fakeProvider();

        $payment = $this->lockModes(fn () => $this->initiate($course, $intent)->assertOk());
        $enrolment = $this->lockModes(fn () => $this->withBearer($this->admin)->postJson('/api/enrollments', ['student_id' => $student->id, 'course_id' => $course->id, 'reason' => 'test'])->assertCreated());
        $change = $this->lockModes(fn () => $this->withBearer($this->admin)->putJson(self::URL, ['currency' => 'USD'])->assertStatus(409));

        // Payment: planned, then planned again when recorded. Both shared (false).
        $this->assertSame([false, false], $payment);
        $this->assertSame([false], $enrolment);
        $this->assertSame([true], $change);
    }

    public function test_payment_takes_the_lock_after_the_student_and_before_pricing_in_every_transaction(): void
    {
        $course = $this->legacyCourse();
        [$student, $intent] = $this->pendingStudentWithIntent();
        $this->fakeProvider();

        $log = $this->recordQueries(fn () => $this->initiate($course, $intent)->assertOk());

        $locks = array_keys(array_filter($log, fn ($entry) => $this->isLock($entry)));
        $this->assertCount(2, $locks, 'One in the planning transaction, one in the recording transaction.');

        foreach ($locks as $at) {
            $this->assertGreaterThanOrEqual(1, $log[$at][2], 'Taken inside a transaction.');
            $transaction = array_filter($log, fn ($entry, $index) => $index < $at, ARRAY_FILTER_USE_BOTH);
            // The nearest earlier student lock and intent lock both come before it.
            $student = $this->position(array_reverse($transaction, true), fn ($e) => str_contains($e[0], 'from "users" where "users"."id" = ?') || str_contains($e[0], 'from "users" where "id" = ?'));
            $this->assertNotSame(-1, $student, 'The student was locked first.');
            $intentAt = $this->position(array_reverse($transaction, true), fn ($e) => str_contains($e[0], 'from "enrollment_intents"'));
            $this->assertNotSame(-1, $intentAt, 'The intent was locked before the currency.');
            $this->assertLessThan($intentAt, $student, 'Order: student, intent, currency (read in reverse, so a lower index is later).');
        }

        $firstCourseRead = $this->position($log, fn ($e) => str_contains($e[0], 'from "courses"'));
        $firstInsert = $this->position($log, fn ($e) => str_starts_with($e[0], 'insert into "payments"'));
        $this->assertLessThan($firstCourseRead, $locks[0], 'The currency is locked before the course is priced.');
        $this->assertLessThan($firstInsert, $locks[1], 'And before the payment is recorded.');
        $this->assertSame(1, $log[$firstInsert][2] - ($log[$locks[1]][2] - 1), 'The record is inserted in the same transaction as the second lock.');
    }

    public function test_enrolment_takes_the_lock_after_the_student_and_before_pricing(): void
    {
        $course = $this->legacyCourse();
        $student = $this->makeUser('student');

        $log = $this->recordQueries(fn () => $this->withBearer($this->admin)->postJson('/api/enrollments', ['student_id' => $student->id, 'course_id' => $course->id, 'reason' => 'test'])->assertCreated());

        $lock = $this->position($log, fn ($e) => $this->isLock($e));
        $studentLock = $this->position($log, fn ($e) => str_contains($e[0], 'from "users" where "users"."id" = ?') && ($e[1][0] ?? null) === $student->id);
        $courseRead = $this->position($log, fn ($e) => $e[2] >= 1 && str_contains($e[0], 'from "courses"'));
        $insert = $this->position($log, fn ($e) => str_starts_with($e[0], 'insert into "enrollments"'));

        $this->assertGreaterThan($studentLock, $lock, 'The student first.');
        $this->assertLessThan($courseRead, $lock, 'The currency before anything is priced.');
        $this->assertLessThan($insert, $lock);
    }

    public function test_a_currency_change_takes_the_lock_first_and_no_student_payment_or_intent_lock(): void
    {
        $this->legacyCourse();

        $log = $this->recordQueries(fn () => $this->withBearer($this->admin)->putJson(self::URL, ['currency' => 'USD'])->assertOk());

        $lock = $this->position($log, fn ($e) => $this->isLock($e) && $e[2] >= 1);
        $this->assertNotSame(-1, $lock);
        $inside = array_filter($log, fn ($e) => $e[2] >= 1);
        $first = array_key_first($inside);
        $this->assertSame($lock, $first, 'The lock is the first statement of the transaction.');
        // A change never touches the rows the payment and enrolment transactions lock first (the
        // student and the intent), so the two cannot wait for each other in a circle. It only
        // counts enrolments and payments, with plain reads.
        foreach ($inside as $entry) {
            $this->assertDoesNotMatchRegularExpression('/from "(users|enrollment_intents)"|^(insert into|update) "(payments|enrollments)"/', $entry[0]);
        }
    }

    // ---- Rollback ----------------------------------------------------------------------------

    public function test_a_failed_enrolment_leaves_no_trace_and_the_currency_alone(): void
    {
        $course = $this->legacyCourse();
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        SecurityAuditLog::creating(function () {
            throw new RuntimeException('The audit table is unavailable.');
        });

        $this->withoutExceptionHandling();
        try {
            $this->withBearer($this->admin)->postJson('/api/enrollments', ['student_id' => $student->id, 'course_id' => $course->id, 'reason' => 'test']);
            $this->fail('The request should have failed.');
        } catch (RuntimeException $e) {
            $this->assertSame('The audit table is unavailable.', $e->getMessage());
        }

        $this->assertSame(0, DB::table('enrollments')->count());
        $this->assertSame('pending', $student->fresh()->status);
        $this->assertFalse((bool) $student->fresh()->has_active_enrollment);
        $this->assertSame('GHS', $this->row()->value, 'The currency row is as it was.');
    }

    public function test_a_failed_currency_change_keeps_the_old_currency_and_the_row(): void
    {
        DB::table('settings')->where('key', 'platform_currency')->delete();
        Setting::flush();
        config(['platform.default_currency' => 'GHS']);
        SecurityAuditLog::creating(function () {
            throw new RuntimeException('The audit table is unavailable.');
        });

        $this->withoutExceptionHandling();
        try {
            $this->withBearer($this->admin)->putJson(self::URL, ['currency' => 'USD']);
            $this->fail('The request should have failed.');
        } catch (RuntimeException) {
        }

        $this->assertNotNull($this->row(), 'The row, created before the transaction, is kept.');
        $this->assertNull($this->row()->value, 'The value was not written.');
        $this->assertSame('GHS', Currency::platform());
        $this->assertSame(0, SecurityAuditLog::query()->count());
    }

    public function test_a_payment_that_cannot_be_recorded_leaves_nothing_and_a_later_change_still_works(): void
    {
        $course = $this->legacyCourse();
        [, $intent] = $this->pendingStudentWithIntent();
        $this->fakeProvider();
        Payment::creating(function () {
            throw new RuntimeException('The payments table is unavailable.');
        });

        $this->withoutExceptionHandling();
        try {
            $this->initiate($course, $intent);
            $this->fail('The request should have failed.');
        } catch (RuntimeException $e) {
            $this->assertSame('The payments table is unavailable.', $e->getMessage());
        }
        Payment::flushEventListeners();

        $this->assertSame(0, Payment::query()->count());
        $this->assertSame('awaiting_course', $intent->fresh()->state);
        $this->assertSame('GHS', $this->row()->value);
        // Nothing was recorded, so nothing blocks the change.
        $this->withBearer($this->admin)->putJson(self::URL, ['currency' => 'USD'])->assertOk()->assertJsonPath('currency', 'USD');
    }

    public function test_a_refused_payment_or_provider_failure_leaves_no_payment_and_the_row_alone(): void
    {
        $course = $this->legacyCourse();
        [, $intent] = $this->pendingStudentWithIntent();
        Http::fake(['https://api.paystack.co/transaction/initialize' => Http::response(['message' => 'down'], 500)]);

        $this->initiate($course, $intent)->assertStatus(502);

        $this->assertSame(0, Payment::query()->count());
        $this->assertSame('GHS', $this->row()->value);
    }

    // ---- Nothing else changed ------------------------------------------------------------------

    public function test_confirmed_payments_and_installment_amounts_are_not_touched_by_the_lock(): void
    {
        $course = $this->legacyCourse();
        $student = $this->makeUser('student');
        $this->makePayment($student, $course, ['amount' => 40, 'amount_minor' => 4000, 'currency' => 'GHS', 'status' => 'successful']);
        $before = DB::table('payments')->get()->map(fn ($row) => (array) $row)->all();

        $this->withBearer($this->admin)->postJson('/api/enrollments', ['student_id' => $student->id, 'course_id' => $course->id, 'reason' => 'test'])->assertCreated();
        $this->withBearer($this->admin)->putJson(self::URL, ['currency' => 'USD'])->assertStatus(409);

        $this->assertSame($before, DB::table('payments')->get()->map(fn ($row) => (array) $row)->all());
    }
}
