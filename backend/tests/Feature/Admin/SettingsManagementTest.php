<?php

namespace Tests\Feature\Admin;

use App\Models\SecurityAuditLog;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

class SettingsManagementTest extends AdminTestCase
{
    private const LIVE_SECRET = 'sk_live_ABCDEF1234567890abcdef';

    private const LIVE_PUBLIC = 'pk_live_ABCDEF1234567890abcdef';

    public function test_only_administrators_can_read_or_change_settings(): void
    {
        foreach ([null, $this->makeUser('student'), $this->makeUser('instructor')] as $user) {
            $client = $user ? $this->withBearer($user) : $this->asGuest();
            $expected = $user ? 403 : 401;

            $client->getJson('/api/admin/settings')->assertStatus($expected);
            $client->putJson('/api/admin/settings', ['platform_name' => 'Hijacked'])->assertStatus($expected);
        }

        $this->assertNull(Setting::getValue('platform_name'));
    }

    public function test_reading_shows_values_defaults_and_where_the_other_settings_are_changed(): void
    {
        $data = $this->asAdmin()->getJson('/api/admin/settings')->assertOk()->json('data');

        $this->assertSame(config('app.name'), $data['general']['platform_name']);
        $this->assertNull($data['general']['support_email']);
        $this->assertSame(0, $data['payment']['default_installment_grace_days']);
        $this->assertSame('GHS', $data['read_only']['payment']['platform_currency']);
        $this->assertSame('paystack', $data['read_only']['payment']['active_gateway']);
        $this->assertTrue($data['read_only']['payment']['paystack_secret_key_set']);
        $this->assertStringContainsString('/api/payment-gateway', $data['read_only']['payment']['edit_with']);
        $this->assertEquals(20, $data['read_only']['enrollment']['enrollment_fee']);
    }

    public function test_settings_can_be_changed_and_read_back_immediately(): void
    {
        $this->asAdmin()->putJson('/api/admin/settings', [
            'platform_name' => 'SkillTech Cohorts', 'support_email' => 'help@skilltech.test',
            'support_phone' => '+233 24 000 0000', 'default_installment_grace_days' => 7,
        ])->assertOk()
            ->assertJsonPath('data.general.platform_name', 'SkillTech Cohorts')
            ->assertJsonPath('data.general.support_email', 'help@skilltech.test')
            ->assertJsonPath('data.payment.default_installment_grace_days', 7);

        // The cache was cleared after the commit, so the model sees the new values at once.
        $this->assertSame('SkillTech Cohorts', Setting::getValue('platform_name'));
        $this->assertSame('7', Setting::getValue('default_installment_grace_days'));
        $this->asAdmin()->getJson('/api/admin/settings')->assertJsonPath('data.general.platform_name', 'SkillTech Cohorts');
    }

    public function test_a_partial_update_changes_only_what_was_sent_and_null_clears_a_value(): void
    {
        Setting::setValue('support_email', 'old@skilltech.test');
        Setting::setValue('platform_name', 'Keep Me');

        $this->asAdmin()->putJson('/api/admin/settings', ['support_email' => null])->assertOk()->assertJsonPath('data.general.support_email', null);

        $this->assertSame('Keep Me', Setting::getValue('platform_name'));
    }

    public function test_changes_are_audited_with_before_and_after_and_unchanged_saves_are_not(): void
    {
        Setting::setValue('platform_name', 'Before');

        $this->asAdmin()->putJson('/api/admin/settings', ['platform_name' => 'After', 'support_phone' => '0240000000'])->assertOk();

        $log = SecurityAuditLog::query()->where('event', 'settings.updated')->firstOrFail();
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertSame('Before', $log->context['before']['platform_name']);
        $this->assertSame('After', $log->context['after']['platform_name']);
        $this->assertNull($log->context['before']['support_phone']);
        $this->assertEqualsCanonicalizing(['platform_name', 'support_phone'], $log->context['fields']);

        // Sending the same values again changes nothing, so records nothing.
        $this->asAdmin()->putJson('/api/admin/settings', ['platform_name' => 'After'])->assertOk();
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'settings.updated')->count());
    }

    public function test_validation(): void
    {
        $bad = [
            ['platform_name' => str_repeat('a', 101)],
            ['support_email' => 'not-an-email'],
            ['support_phone' => 'call me maybe'],
            ['default_installment_grace_days' => 91],
            ['default_installment_grace_days' => -1],
            ['default_installment_grace_days' => 'many'],
            [],
        ];

        foreach ($bad as $body) {
            $this->asAdmin()->putJson('/api/admin/settings', $body)->assertStatus(422);
        }
        $this->assertSame(0, SecurityAuditLog::query()->count());
    }

    public function test_a_setting_that_is_not_on_the_list_cannot_be_written(): void
    {
        foreach ([
            'paystack_secret_key' => self::LIVE_SECRET, 'paystack_public_key' => self::LIVE_PUBLIC, 'payment_active_gateway' => 'paystack',
            'platform_currency' => 'USD', 'enrollment_fee' => 0, 'APP_KEY' => 'base64:abc', 'app.debug' => true, 'anything_else' => 'x',
        ] as $key => $value) {
            $this->asAdmin()->putJson('/api/admin/settings', [$key => $value])->assertStatus(422)->assertJsonValidationErrors($key);
            // Even when sent alongside a legitimate setting, nothing is saved.
            $this->asAdmin()->putJson('/api/admin/settings', ['platform_name' => 'Sneaky', $key => $value])->assertStatus(422);
        }

        $this->assertNull(Setting::getValue('platform_name'));
        $this->assertSame('GHS', Setting::getValue('platform_currency'));
        $this->assertSame(self::SECRET, Setting::getValue('paystack_secret_key'));
    }

    public function test_the_environment_file_and_configuration_are_never_touched(): void
    {
        $env = base_path('.env');
        $before = is_file($env) ? hash_file('sha256', $env) : null;
        $name = config('app.name');

        $this->asAdmin()->putJson('/api/admin/settings', ['platform_name' => 'Renamed At Runtime'])->assertOk();

        $this->assertSame($before, is_file($env) ? hash_file('sha256', $env) : null);
        $this->assertSame($name, config('app.name'), 'Configuration is read from the settings table, not rewritten.');
    }

    public function test_no_response_contains_a_credential(): void
    {
        Setting::setValue('paystack_secret_key', self::LIVE_SECRET);

        foreach (['get' => null, 'put' => ['platform_name' => 'X']] as $method => $body) {
            $response = $method === 'get' ? $this->asAdmin()->getJson('/api/admin/settings') : $this->asAdmin()->putJson('/api/admin/settings', $body);
            $this->assertStringNotContainsString(self::LIVE_SECRET, $response->getContent());
            $this->assertStringNotContainsString('sk_live', $response->getContent());
        }
    }

    // ---- Existing settings endpoints now leave an audit record -------------------------

    public function test_changing_the_currency_or_enrolment_fee_is_audited(): void
    {
        $this->asAdmin()->putJson('/api/platform-settings/enrollment-fee', ['enrollment_fee' => 35])->assertOk();

        $log = SecurityAuditLog::query()->where('event', 'settings.updated')->firstOrFail();
        $this->assertSame('20', $log->context['before']['enrollment_fee']);
        $this->assertSame('35', $log->context['after']['enrollment_fee']);
        $this->assertSame(35.0, (float) Setting::getValue('enrollment_fee'));

        // Same value again: nothing to record.
        $this->asAdmin()->putJson('/api/platform-settings/enrollment-fee', ['enrollment_fee' => 35])->assertOk();
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'settings.updated')->count());

        $this->asAdmin()->putJson('/api/platform-settings/currency', ['currency' => 'USD'])->assertOk();
        $currency = SecurityAuditLog::query()->where('event', 'settings.updated')->orderByDesc('id')->firstOrFail();
        $this->assertSame('GHS', $currency->context['before']['platform_currency']);
        $this->assertSame('USD', $currency->context['after']['platform_currency']);
        $this->assertSame('USD', Setting::getValue('platform_currency'), 'The cache is cleared after the change.');
    }

    public function test_changing_gateway_credentials_records_field_names_and_never_a_value(): void
    {
        $this->asAdmin()->putJson('/api/payment-gateway', [
            'active_gateway' => 'paystack', 'paystack_public_key' => self::LIVE_PUBLIC, 'paystack_secret_key' => self::LIVE_SECRET,
        ])->assertOk();

        $log = SecurityAuditLog::query()->where('event', 'settings.payment_gateway_updated')->firstOrFail();
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertEqualsCanonicalizing(['paystack_public_key', 'paystack_secret_key'], $log->context['fields_replaced']);
        $this->assertSame('paystack', $log->context['after']['active_gateway']);

        $everything = json_encode(DB::table('security_audit_logs')->get()->toArray());
        $this->assertStringNotContainsString(self::LIVE_SECRET, $everything);
        $this->assertStringNotContainsString(self::LIVE_PUBLIC, $everything);
        $this->assertStringNotContainsString('ABCDEF1234567890', $everything);

        $audit = $this->asAdmin()->getJson('/api/admin/audit-logs')->assertOk()->getContent();
        $this->assertStringNotContainsString('ABCDEF1234567890', $audit);
        $this->assertSame(self::LIVE_SECRET, Setting::getValue('paystack_secret_key'), 'The credential itself was saved.');
    }

    public function test_a_refused_gateway_change_records_nothing_and_changes_nothing(): void
    {
        $this->asAdmin()->putJson('/api/payment-gateway', ['active_gateway' => 'bulkclix'])->assertStatus(422);
        $this->asAdmin()->putJson('/api/payment-gateway', ['active_gateway' => 'paystack', 'paystack_secret_key' => 'sk_test_valid123', 'paystack_public_key' => self::LIVE_PUBLIC])->assertStatus(422);

        $this->assertSame(0, SecurityAuditLog::query()->count());
        $this->assertSame(self::SECRET, Setting::getValue('paystack_secret_key'));
    }
}
