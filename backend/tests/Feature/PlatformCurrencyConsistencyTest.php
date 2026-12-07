<?php

namespace Tests\Feature;

use App\Models\EnrollmentIntent;
use App\Models\Payment;
use App\Models\SecurityAuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Support\Currency;
use App\Support\Payments\PlatformCurrencyLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * One platform currency, whichever way it is asked for, and a public settings page that never writes.
 *
 * The platform currency is stored under `platform_currency`, which the change endpoint writes. An
 * older setting, `currency`, has always won over it where a row holds a value, and nothing in the
 * application writes it. These tests pin that every reader resolves the two the same way, and that a
 * change cannot leave them disagreeing.
 */
class PlatformCurrencyConsistencyTest extends TestCase
{
    use CreatesPlatformData, RefreshDatabase;

    private const URL = '/api/platform-settings/currency';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configurePaystack();
        $this->admin = $this->makeUser('admin');
        config(['platform.default_currency' => 'GHS']);
    }

    // ---- Helpers -------------------------------------------------------------------------

    private function store(?string $legacy, ?string $platform): void
    {
        DB::table('settings')->whereIn('key', ['currency', 'platform_currency'])->delete();
        $legacy === null || DB::table('settings')->insert(['key' => 'currency', 'value' => $legacy, 'created_at' => now(), 'updated_at' => now()]);
        $platform === null || DB::table('settings')->insert(['key' => 'platform_currency', 'value' => $platform, 'created_at' => now(), 'updated_at' => now()]);
        Setting::flush();
    }

    private function settings(): array
    {
        return DB::table('settings')->orderBy('key')->get()->map(fn ($row) => (array) $row)->all();
    }

    private function legacyRow(): ?object
    {
        return DB::table('settings')->where('key', 'currency')->first();
    }

    private function platformRow(): ?object
    {
        return DB::table('settings')->where('key', 'platform_currency')->first();
    }

    /** The statements that change data, run while $action does. */
    private function writesDuring(callable $action): array
    {
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $action();

        return $writes;
    }

    // ---- Public GET: read-only ----------------------------------------------------------------

    public function test_the_public_page_keeps_its_contract(): void
    {
        $this->getJson('/api/platform-settings')->assertOk()
            ->assertExactJson(['currency' => 'GHS', 'supported_currencies' => ['GHS'], 'currency_aliases' => [], 'enrollment_fee' => 20]);
    }

    public function test_repeated_reads_write_nothing_when_the_row_has_a_value(): void
    {
        $before = $this->settings();

        $writes = $this->writesDuring(function () {
            foreach (range(1, 4) as $_) {
                $this->getJson('/api/platform-settings')->assertOk()->assertJsonPath('currency', 'GHS');
            }
        });

        $this->assertSame([], $writes);
        $this->assertSame($before, $this->settings(), 'Not even a timestamp moved.');
    }

    public function test_repeated_reads_write_nothing_when_the_row_was_never_given_a_value(): void
    {
        $this->store(null, null);
        DB::table('settings')->insert(['key' => 'platform_currency', 'value' => null, 'created_at' => now(), 'updated_at' => now()]);
        config(['platform.default_currency' => 'eur']);
        $before = $this->settings();

        $writes = $this->writesDuring(function () {
            foreach (range(1, 4) as $_) {
                $this->getJson('/api/platform-settings')->assertOk()->assertJsonPath('currency', 'EUR')->assertJsonPath('supported_currencies', ['EUR']);
            }
        });

        $this->assertSame([], $writes, 'The configured default is shown, not saved.');
        $this->assertSame($before, $this->settings());
        $this->assertNull($this->platformRow()->value);
    }

    public function test_repeated_reads_do_not_create_a_missing_row(): void
    {
        $this->store(null, null);
        $before = $this->settings();

        $writes = $this->writesDuring(function () {
            foreach (range(1, 3) as $_) {
                $this->getJson('/api/platform-settings')->assertOk()->assertJsonPath('currency', 'GHS');
            }
        });

        $this->assertSame([], $writes);
        $this->assertNull($this->platformRow());
        $this->assertSame($before, $this->settings());
    }

    public function test_with_no_currency_anywhere_the_page_refuses_and_does_not_borrow_one_from_a_course(): void
    {
        $this->store(null, null);
        config(['platform.default_currency' => null]);
        $this->makeCourse(null, ['currency' => 'USD']);
        $before = $this->settings();

        $writes = $this->writesDuring(function () {
            foreach (range(1, 2) as $_) {
                $this->getJson('/api/platform-settings')->assertStatus(500)->assertJsonPath('message', 'Platform currency is not configured. Set PLATFORM_CURRENCY or update platform settings.');
            }
        });

        $this->assertSame([], $writes, 'It used to save the first course\'s currency as the platform currency.');
        $this->assertSame($before, $this->settings());
        $this->assertSame('', Currency::forCourse(null), 'Payments agree that no currency is set.');
    }

    public function test_the_payment_path_still_creates_the_row_that_a_read_leaves_missing(): void
    {
        $this->store(null, null);
        $course = $this->makeCourse(null, ['currency' => null, 'price' => 100, 'start_date' => now()->addMonth()]);
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $intent = EnrollmentIntent::create(['id' => (string) Str::uuid(), 'user_id' => $student->id, 'state' => 'awaiting_course']);
        Setting::setValue('paystack_secret_key', self::SECRET);
        Http::fake(['https://api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.example.test/pay']])]);

        $this->getJson('/api/platform-settings')->assertOk();
        $this->assertNull($this->platformRow(), 'A read leaves it missing.');

        $this->postJson('/api/payments/initiate', ['enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $course->id], ['Origin' => 'http://localhost:5173'])->assertOk();

        $this->assertNotNull($this->platformRow(), 'A payment creates it, empty, before it locks it.');
        $this->assertSame('GHS', Payment::query()->firstOrFail()->currency, 'And is priced in the configured default.');
    }

    // ---- One resolution of the two settings ----------------------------------------------------

    public function test_every_reader_agrees_when_a_legacy_value_and_the_platform_currency_disagree(): void
    {
        $this->store('USD', 'GHS');
        $course = $this->makeCourse(null, ['currency' => null, 'price' => 100, 'start_date' => now()->addMonth()]);
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $intent = EnrollmentIntent::create(['id' => (string) Str::uuid(), 'user_id' => $student->id, 'state' => 'awaiting_course']);
        Http::fake(['https://api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.example.test/pay']])]);

        $locked = DB::transaction(fn () => PlatformCurrencyLock::inForce(PlatformCurrencyLock::shared()));
        $this->assertSame('USD', Currency::platform());
        $this->assertSame('USD', $locked, 'The locked path agrees with the cached one.');
        $this->assertSame('USD', Currency::forCourse(null));
        $this->assertSame('USD', $this->getJson('/api/platform-settings')->assertOk()->json('currency'), 'The page shows what is charged.');

        $this->postJson('/api/payments/initiate', ['enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $course->id], ['Origin' => 'http://localhost:5173'])->assertOk();
        $this->assertSame('USD', Payment::query()->firstOrFail()->currency);
    }

    public function test_an_empty_legacy_value_is_ignored(): void
    {
        foreach ([null, ''] as $empty) {
            $this->store(null, 'EUR');
            DB::table('settings')->insert(['key' => 'currency', 'value' => $empty, 'created_at' => now(), 'updated_at' => now()]);
            Setting::flush();

            $this->assertSame('EUR', Currency::platform());
            $this->assertSame('EUR', $this->getJson('/api/platform-settings')->json('currency'));
        }
    }

    public function test_the_resolution_order_is_one_function(): void
    {
        foreach ([
            // legacy, platform_currency, default => expected
            ['GBP', 'USD', 'EUR', 'GBP'],
            [null, 'usd', 'EUR', 'USD'],
            ['', '', 'eur', 'EUR'],
            [null, null, null, null],
            ['xx', 'USD', 'EUR', null], // an unusable legacy value is not quietly replaced by another currency
        ] as [$legacy, $platform, $default, $expected]) {
            config(['platform.default_currency' => $default]);
            $this->assertSame($expected, Currency::resolve($legacy, $platform));
        }
    }

    // ---- A change cannot leave the two disagreeing --------------------------------------------

    public function test_a_change_takes_effect_when_a_legacy_value_is_stored_and_both_rows_follow(): void
    {
        $this->store('USD', 'GHS');

        $this->withBearer($this->admin)->putJson(self::URL, ['currency' => 'eur'])->assertOk()->assertJsonPath('currency', 'EUR');

        $this->assertSame('EUR', $this->legacyRow()->value);
        $this->assertSame('EUR', $this->platformRow()->value);
        $this->assertSame('EUR', Currency::platform(), 'Before this, the legacy USD would have stayed in force.');

        $log = SecurityAuditLog::query()->where('event', 'settings.updated')->firstOrFail();
        $this->assertSame(['platform_currency' => 'GHS', 'currency' => 'USD'], $log->context['before']);
        $this->assertSame(['platform_currency' => 'EUR', 'currency' => 'EUR'], $log->context['after']);
    }

    public function test_a_change_neither_creates_a_legacy_row_nor_fills_an_empty_one(): void
    {
        $this->withBearer($this->admin)->putJson(self::URL, ['currency' => 'USD'])->assertOk();
        $this->assertNull($this->legacyRow(), 'Never created.');

        DB::table('settings')->insert(['key' => 'currency', 'value' => '', 'created_at' => now(), 'updated_at' => now()]);
        $this->withBearer($this->admin)->putJson(self::URL, ['currency' => 'EUR'])->assertOk();
        $this->assertSame('', $this->legacyRow()->value, 'An empty one is left alone.');
        $this->assertSame('EUR', Currency::platform());
    }

    public function test_asking_for_what_is_already_in_force_repairs_the_stored_platform_currency_without_touching_the_legacy_value(): void
    {
        $this->store('USD', 'GHS');
        $legacy = (array) $this->legacyRow();

        $this->withBearer($this->admin)->putJson(self::URL, ['currency' => 'USD'])->assertOk()->assertJsonPath('currency', 'USD');

        $this->assertSame('USD', $this->platformRow()->value);
        $this->assertSame($legacy, (array) $this->legacyRow(), 'The currency in force did not change, so that row was not written.');
        $this->assertSame('USD', Currency::platform());
    }

    public function test_a_change_is_refused_while_money_depends_on_the_legacy_currency_and_nothing_is_written(): void
    {
        $this->store('USD', 'GHS');
        $course = $this->makeCourse(null, ['currency' => null]);
        $student = $this->makeUser('student');
        $payment = $this->makePayment($student, $course, ['currency' => 'USD', 'status' => 'successful']);
        $this->makeEnrollment($student, $course);
        $before = ['settings' => $this->settings(), 'payment' => (array) DB::table('payments')->where('id', $payment->id)->first(), 'enrolments' => DB::table('enrollments')->get()->toJson()];

        $this->withBearer($this->admin)->putJson(self::URL, ['currency' => 'EUR'])
            ->assertStatus(409)->assertJsonPath('code', 'PLATFORM_CURRENCY_LOCKED')->assertJsonPath('currency', 'USD');

        $this->assertSame($before['settings'], $this->settings());
        $this->assertEquals($before['payment'], (array) DB::table('payments')->where('id', $payment->id)->first(), 'No record changed currency, and none was converted.');
        $this->assertSame($before['enrolments'], DB::table('enrollments')->get()->toJson());
        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'settings.updated')->count());
    }

    public function test_a_course_with_its_own_currency_does_not_stop_a_change_and_is_not_repriced(): void
    {
        $this->store('USD', 'GHS');
        $course = $this->makeCourse(null, ['currency' => 'GHS', 'price' => 100]);
        $student = $this->makeUser('student');
        $this->makePayment($student, $course, ['status' => 'successful']);
        $this->makeEnrollment($student, $course);

        $this->withBearer($this->admin)->putJson(self::URL, ['currency' => 'EUR'])->assertOk();

        $this->assertSame('GHS', $course->fresh()->currency);
        $this->assertSame('GHS', Payment::query()->firstOrFail()->currency);
        $this->assertEquals(100, $course->fresh()->price, 'No conversion.');
    }

    public function test_the_admin_settings_page_shows_the_currency_in_force(): void
    {
        $this->store('USD', 'GHS');

        $data = $this->withBearer($this->admin)->getJson('/api/admin/settings')->assertOk()->json('data');

        $this->assertSame('USD', $data['read_only']['payment']['platform_currency']);
    }
}
