<?php

namespace Tests\Feature\Admin;

use App\Models\Course;
use App\Models\SecurityAuditLog;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

/**
 * The platform currency is the currency of every course that has none of its own. It cannot change
 * while such a course already has an enrolment or a payment.
 */
class PlatformCurrencyLockTest extends AdminTestCase
{
    private const URL = '/api/platform-settings/currency';

    /** A course priced in the platform currency because it has none of its own. */
    private function legacyCourse(array $overrides = []): Course
    {
        return $this->priced(array_merge(['currency' => null], $overrides));
    }

    private function assertUnchanged(): void
    {
        $this->assertSame('GHS', Setting::query()->where('key', 'platform_currency')->value('value'));
        $this->assertSame('GHS', Setting::getValue('platform_currency'), 'The cached value is the old one too.');
        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'settings.updated')->count(), 'A refused change leaves no audit entry.');
    }

    // ---- Allowed -------------------------------------------------------------------------

    public function test_the_currency_can_change_when_no_course_without_a_currency_has_been_used(): void
    {
        // Used, but each has a currency of its own, so the platform currency is not what prices them.
        $own = $this->priced(['currency' => 'GHS']);
        $this->enrolment($this->makeUser('student'), $own);
        $this->paid($this->makeUser('student'), $own, 100);
        // Without a currency, but nobody has enrolled or paid.
        $this->legacyCourse();

        $this->asAdmin()->putJson(self::URL, ['currency' => 'usd'])->assertOk()->assertJsonPath('currency', 'USD');

        $this->assertSame('USD', Setting::getValue('platform_currency'));
        $log = SecurityAuditLog::query()->where('event', 'settings.updated')->firstOrFail();
        $this->assertSame('GHS', $log->context['before']['platform_currency']);
        $this->assertSame('USD', $log->context['after']['platform_currency']);
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertSame('GHS', $own->fresh()->currency, 'A course with its own currency is untouched.');
    }

    public function test_saving_the_current_currency_is_always_allowed_and_records_nothing(): void
    {
        $legacy = $this->legacyCourse();
        $this->enrolment($this->makeUser('student'), $legacy);
        $this->paid($this->makeUser('student'), $legacy, 100);

        foreach (['GHS', 'ghs', ' GHS'] as $same) {
            $this->asAdmin()->putJson(self::URL, ['currency' => $same])->assertOk()->assertJsonPath('currency', 'GHS');
        }

        $this->assertUnchanged();
    }

    // ---- Refused -------------------------------------------------------------------------

    public function test_a_course_without_a_currency_that_has_an_enrolment_blocks_the_change(): void
    {
        $legacy = $this->legacyCourse(['title' => 'Legacy Course']);
        $this->enrolment($this->makeUser('student'), $legacy);

        $this->asAdmin()->putJson(self::URL, ['currency' => 'USD'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'PLATFORM_CURRENCY_LOCKED')
            ->assertJsonPath('currency', 'GHS')
            ->assertJsonPath('requested_currency', 'USD')
            ->assertJsonPath('records', ['courses' => 1, 'enrollments' => 1, 'payments' => 0])
            ->assertJsonPath('courses.0.id', (string) $legacy->id)
            ->assertJsonPath('courses.0.title', 'Legacy Course');

        $this->assertUnchanged();
    }

    public function test_a_course_without_a_currency_that_has_a_payment_blocks_the_change(): void
    {
        $legacy = $this->legacyCourse();
        $this->makePayment($this->makeUser('student'), $legacy, ['status' => 'failed']);   // any payment, whatever its status

        $this->asAdmin()->putJson(self::URL, ['currency' => 'EUR'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'PLATFORM_CURRENCY_LOCKED')
            ->assertJsonPath('records', ['courses' => 1, 'enrollments' => 0, 'payments' => 1]);

        $this->assertUnchanged();
    }

    public function test_every_affected_course_is_counted_and_unaffected_ones_are_not(): void
    {
        $busy = $this->legacyCourse(['title' => 'Busy']);
        $quiet = $this->legacyCourse(['title' => 'Quiet']);
        $blank = $this->legacyCourse(['title' => 'Blank', 'currency' => '']);          // an empty value is no currency either
        $own = $this->priced(['title' => 'Own currency', 'currency' => 'GHS']);
        $unused = $this->legacyCourse(['title' => 'Unused']);

        foreach (range(1, 3) as $ignored) {
            $this->enrolment($this->makeUser('student'), $busy);
        }
        $this->paid($this->makeUser('student'), $busy, 100);
        $this->paid($this->makeUser('student'), $busy, 100);
        $this->makePayment($this->makeUser('student'), $quiet, ['status' => 'pending']);
        $this->enrolment($this->makeUser('student'), $blank);
        $this->enrolment($this->makeUser('student'), $own);                              // not affected

        $response = $this->asAdmin()->putJson(self::URL, ['currency' => 'USD'])->assertStatus(409)->assertJsonPath('code', 'PLATFORM_CURRENCY_LOCKED');

        $response->assertJsonPath('records', ['courses' => 3, 'enrollments' => 4, 'payments' => 3]);
        $titles = array_column($response->json('courses'), 'title');
        $this->assertSame('Busy', $titles[0], 'The most used course comes first.');
        $this->assertEqualsCanonicalizing(['Busy', 'Quiet', 'Blank'], $titles);
        $this->assertNotContains('Own currency', $titles);
        $this->assertNotContains('Unused', $titles);
        $this->assertSame(['id', 'title', 'enrollments', 'payments'], array_keys($response->json('courses.0')));

        $this->assertUnchanged();
    }

    public function test_a_course_given_its_own_currency_no_longer_blocks_the_change(): void
    {
        $legacy = $this->legacyCourse();
        $this->enrolment($this->makeUser('student'), $legacy);
        $this->asAdmin()->putJson(self::URL, ['currency' => 'USD'])->assertStatus(409);

        // Saving the currency it already effectively has fixes the course's currency in place (allowed, see the course lock).
        $this->asAdmin()->putJson("/api/courses/{$legacy->id}", ['currency' => 'GHS'])->assertOk();

        $this->asAdmin()->putJson(self::URL, ['currency' => 'USD'])->assertOk()->assertJsonPath('currency', 'USD');
        $this->assertSame('GHS', $legacy->fresh()->currency, 'The course stays in cedis.');
    }

    // ---- Authorisation and validation are unchanged ----------------------------------------

    public function test_only_administrators_can_change_the_currency(): void
    {
        $legacy = $this->legacyCourse();
        $this->enrolment($this->makeUser('student'), $legacy);

        foreach ([null, $this->makeUser('student'), $this->makeUser('instructor')] as $user) {
            $client = $user ? $this->withBearer($user) : $this->asGuest();
            $client->putJson(self::URL, ['currency' => 'USD'])->assertStatus($user ? 403 : 401);
        }

        // And with nothing blocking, still refused for them.
        DB::table('enrollments')->delete();
        foreach ([null, $this->makeUser('student'), $this->makeUser('instructor')] as $user) {
            $client = $user ? $this->withBearer($user) : $this->asGuest();
            $client->putJson(self::URL, ['currency' => 'USD'])->assertStatus($user ? 403 : 401);
        }

        $this->assertUnchanged();
    }

    public function test_validation_is_as_before(): void
    {
        $this->asAdmin()->putJson(self::URL, [])->assertStatus(422)->assertJsonValidationErrors('currency');
        $this->asAdmin()->putJson(self::URL, ['currency' => 'US'])->assertStatus(422);
        $this->asAdmin()->putJson(self::URL, ['currency' => '12$'])->assertStatus(422);

        config(['platform.supported_currencies' => 'GHS,USD']);
        $this->asAdmin()->putJson(self::URL, ['currency' => 'EUR'])->assertStatus(422)->assertJsonPath('message', 'Unsupported currency.');

        // A refusal for being unsupported comes before the lock check and costs nothing.
        $this->assertUnchanged();
    }

    // ---- Integrity -----------------------------------------------------------------------

    public function test_the_check_runs_inside_the_transaction_that_writes_the_change(): void
    {
        $legacy = $this->legacyCourse();
        $this->enrolment($this->makeUser('student'), $legacy);
        $levels = [];
        DB::listen(function ($query) use (&$levels) {
            if (str_contains($query->sql, 'from "enrollments"') || str_contains($query->sql, 'from "payments"')) {
                $levels[] = DB::connection()->transactionLevel();
            }
        });

        $this->asAdmin()->putJson(self::URL, ['currency' => 'USD'])->assertStatus(409);

        $this->assertNotEmpty($levels, 'The enrolment and payment counts were read.');
        foreach ($levels as $level) {
            $this->assertGreaterThanOrEqual(1, $level, 'A count was read outside the transaction, so another request could slip in between the check and the write.');
        }
    }

    public function test_the_change_and_its_audit_entry_are_kept_or_lost_together(): void
    {
        SecurityAuditLog::creating(function () {
            throw new \RuntimeException('The audit table is unavailable.');
        });

        $this->withoutExceptionHandling();
        try {
            $this->asAdmin()->putJson(self::URL, ['currency' => 'USD']);
            $this->fail('The request should have failed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The audit table is unavailable.', $e->getMessage());
        }

        $this->assertSame('GHS', Setting::query()->where('key', 'platform_currency')->value('value'), 'No change without its record.');
        $this->assertSame('GHS', Setting::getValue('platform_currency'));
    }

    public function test_a_second_change_sees_what_was_committed_before_it(): void
    {
        $legacy = $this->legacyCourse();
        $this->asAdmin()->putJson(self::URL, ['currency' => 'USD'])->assertOk();

        // The money arrives after the first change; the second is judged against it.
        $this->enrolment($this->makeUser('student'), $legacy);

        $this->asAdmin()->putJson(self::URL, ['currency' => 'EUR'])->assertStatus(409)
            ->assertJsonPath('currency', 'USD')->assertJsonPath('requested_currency', 'EUR');
        $this->assertSame('USD', Setting::getValue('platform_currency'));
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'settings.updated')->count());
    }
}
