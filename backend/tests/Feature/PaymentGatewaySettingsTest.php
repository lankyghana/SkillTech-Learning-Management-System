<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Support\Payments\GatewaySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class PaymentGatewaySettingsTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const PUBLIC_KEY = 'pk_test_saved1111';

    private const SECRET_KEY = 'sk_test_saved2222';

    private User $admin;

    /** @var array<string, string|false> */
    private array $environmentFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->makeUser('admin');
        Setting::setValues([
            GatewaySettings::KEY_ACTIVE_GATEWAY => 'paystack',
            GatewaySettings::KEY_PAYSTACK_PUBLIC => self::PUBLIC_KEY,
            GatewaySettings::KEY_PAYSTACK_SECRET => self::SECRET_KEY,
        ]);

        foreach (['.env', '.env.example'] as $name) {
            $this->environmentFiles[$name] = is_file(base_path($name)) ? hash_file('sha256', base_path($name)) : false;
        }
    }

    protected function assertPostConditions(): void
    {
        // Whatever the request did, no environment file was written.
        foreach ($this->environmentFiles as $name => $hash) {
            $this->assertSame($hash, is_file(base_path($name)) ? hash_file('sha256', base_path($name)) : false, $name);
        }

        parent::assertPostConditions();
    }

    private function save(array $body, ?User $user = null)
    {
        return $this->withBearer($user ?? $this->admin)->putJson('/api/payment-gateway', $body + ['active_gateway' => 'paystack']);
    }

    /** @return array<string, string> what is stored, read from the database itself */
    private function stored(): array
    {
        return DB::table('settings')
            ->where(fn ($query) => $query->where('key', 'like', 'paystack%')->orWhere('key', 'like', '%gateway%')->orWhere('key', 'like', 'bulkclix%'))
            ->orderBy('key')->pluck('value', 'key')->all();
    }

    public function test_an_administrator_saves_new_keys_without_the_secret_coming_back(): void
    {
        $response = $this->save(['paystack_public_key' => 'pk_live_new3333', 'paystack_secret_key' => 'sk_live_new4444'])
            ->assertOk()
            ->assertJsonPath('data.paystack_public_key', 'pk_live_new3333')
            ->assertJsonPath('data.paystack_secret_key_set', true);

        $this->assertStringNotContainsString('sk_live_new4444', $response->getContent());
        $this->assertSame('sk_live_new4444', GatewaySettings::paystackSecretKey());
        $this->assertSame('pk_live_new3333', GatewaySettings::paystackPublicKey());

        $shown = $this->withBearer($this->admin)->getJson('/api/payment-gateway')->assertOk();
        $this->assertStringNotContainsString('sk_live_new4444', $shown->getContent());
    }

    /** @return array<string, array{string, mixed}> */
    public static function malformed(): array
    {
        $secret = 'paystack_secret_key';
        $public = 'paystack_public_key';

        return [
            'a second line' => [$secret, "sk_test_abc\nAPP_KEY=overwritten"],
            'a carriage return' => [$secret, "sk_test_abc\r\nDB_PASSWORD=x"],
            'an unclosed quote' => [$secret, 'sk_test_abc"'],
            'a quoted value' => [$secret, '"sk_test_abc"'],
            'a space' => [$secret, 'sk_test_abc def'],
            'a comment sign' => [$secret, 'sk_test_abc#def'],
            'a variable reference' => [$secret, 'sk_test_${APP_KEY}'],
            'a backslash' => [$secret, 'sk_test_abc\\'],
            'a null byte' => [$secret, "sk_test_abc\0def"],
            'no prefix' => [$secret, 'abcdef'],
            'only the prefix' => [$secret, 'sk_live_'],
            'a public key as the secret' => [$secret, 'pk_test_abc'],
            'too long' => [$secret, 'sk_test_' . str_repeat('a', 250)],
            'a list' => [$secret, ['sk_test_abc']],
            'a secret key as the public key' => [$public, 'sk_test_saved2222'],
            'a public key with a new line' => [$public, "pk_test_abc\nX=1"],
            'a gateway address without https' => ['bulkclix_base_url', 'http://api.example.com'],
            'a gateway address that is not one' => ['bulkclix_base_url', 'not a url'],
            'a gateway key with a new line' => ['bulkclix_api_key', "abc\nX=1"],
            'a gateway key with a space' => ['bulkclix_api_key', 'abc def'],
        ];
    }

    #[DataProvider('malformed')]
    public function test_a_malformed_value_is_refused_and_nothing_changes(string $field, mixed $value): void
    {
        $before = $this->stored();

        $response = $this->save([$field => $value])->assertStatus(422)->assertJsonValidationErrors($field);

        $this->assertSame($before, $this->stored());
        // The refused value is not repeated back. (A bare prefix is part of the message itself.)
        if (is_string($value) && $value !== 'sk_live_') {
            $this->assertStringNotContainsString($value, $response->getContent());
        }
    }

    public function test_visible_special_characters_in_a_gateway_key_are_stored_exactly(): void
    {
        $key = 'a"b\'c#d$e=f\\g${HOME};h&i|j';

        $this->save(['bulkclix_api_key' => $key])->assertOk()->assertJsonPath('data.bulkclix_api_key_set', true);

        $this->assertSame($key, GatewaySettings::bulkclixApiKey());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function missing(): array
    {
        return [
            'left out' => [[]],
            'empty' => [['paystack_public_key' => '', 'paystack_secret_key' => '']],
            'null' => [['paystack_public_key' => null, 'paystack_secret_key' => null]],
            'only spaces' => [['paystack_public_key' => '   ', 'paystack_secret_key' => " \n "]],
        ];
    }

    #[DataProvider('missing')]
    public function test_a_missing_value_keeps_what_is_saved(array $body): void
    {
        $before = $this->stored();

        $this->save($body)->assertOk();

        $this->assertSame($before, $this->stored());
    }

    public function test_paystack_cannot_be_saved_without_both_keys(): void
    {
        DB::table('settings')->where('key', GatewaySettings::KEY_PAYSTACK_SECRET)->delete();
        cache()->flush();
        config(['payments.paystack.secret_key' => null]);
        $before = $this->stored();

        $this->save(['paystack_public_key' => 'pk_test_other'])->assertStatus(422)->assertJsonValidationErrors('active_gateway');

        $this->assertSame($before, $this->stored());
    }

    public function test_one_live_key_cannot_be_paired_with_a_test_key(): void
    {
        $before = $this->stored();

        $this->save(['paystack_secret_key' => 'sk_live_new4444'])->assertStatus(422)->assertJsonValidationErrors('paystack_secret_key');
        $this->save(['paystack_public_key' => 'pk_live_new3333'])->assertStatus(422);

        $this->assertSame($before, $this->stored());
    }

    public function test_one_key_can_be_replaced_by_one_of_the_same_kind(): void
    {
        $this->save(['paystack_public_key' => self::PUBLIC_KEY, 'paystack_secret_key' => 'sk_test_rotated'])->assertOk();

        $this->assertSame('sk_test_rotated', GatewaySettings::paystackSecretKey());
        $this->assertSame(self::PUBLIC_KEY, GatewaySettings::paystackPublicKey());
    }

    public function test_an_unsupported_gateway_changes_nothing(): void
    {
        $before = $this->stored();

        $this->save(['active_gateway' => 'bulkclix', 'bulkclix_api_key' => 'abc'])->assertStatus(422);

        $this->assertSame($before, $this->stored());
    }

    public function test_a_failed_write_changes_nothing_and_discloses_nothing(): void
    {
        // The database refuses the second key after the first has been written.
        DB::unprepared("CREATE TRIGGER refuse_secret BEFORE UPDATE ON settings WHEN NEW.key = 'paystack_secret_key'
            BEGIN SELECT RAISE(ABORT, 'refused'); END");
        $before = $this->stored();
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $entry) use (&$logged) {
            $logged[] = $entry->message . ' ' . print_r($entry->context, true);
        });

        $response = $this->save(['paystack_public_key' => 'pk_live_new3333', 'paystack_secret_key' => 'sk_live_new4444'])
            ->assertStatus(500)
            ->assertExactJson(['message' => 'The settings could not be saved. Nothing was changed.']);

        $this->assertSame($before, $this->stored());
        $this->assertSame(self::PUBLIC_KEY, GatewaySettings::paystackPublicKey());
        $this->assertSame(self::SECRET_KEY, GatewaySettings::paystackSecretKey());
        $this->assertCount(1, $logged);
        $this->assertStringNotContainsString('sk_live_new4444', $logged[0] . $response->getContent());
    }

    public function test_saving_does_not_clear_unrelated_cached_data(): void
    {
        RateLimiter::hit('login:account:someone', 900);
        cache()->forever('unrelated', 'kept');

        $this->save(['paystack_secret_key' => 'sk_test_rotated'])->assertOk();

        $this->assertSame(1, (int) RateLimiter::attempts('login:account:someone'));
        $this->assertSame('kept', cache()->get('unrelated'));
    }

    public function test_a_secret_key_saved_as_the_public_key_is_not_shown(): void
    {
        Setting::setValue(GatewaySettings::KEY_PAYSTACK_PUBLIC, 'sk_live_misplaced');

        $response = $this->withBearer($this->admin)->getJson('/api/payment-gateway')
            ->assertOk()->assertJsonPath('data.paystack_public_key', '');

        $this->assertStringNotContainsString('sk_live_misplaced', $response->getContent());
    }

    public function test_only_an_administrator_may_read_or_change_the_settings(): void
    {
        $before = $this->stored();
        $body = ['active_gateway' => 'paystack', 'paystack_secret_key' => 'sk_test_intruder'];

        $this->asGuest()->getJson('/api/payment-gateway')->assertUnauthorized();
        $this->asGuest()->putJson('/api/payment-gateway', $body)->assertUnauthorized();

        foreach (['student', 'instructor'] as $role) {
            $user = $this->makeUser($role);
            $this->withBearer($user)->getJson('/api/payment-gateway')->assertForbidden();
            $this->withBearer($user)->putJson('/api/payment-gateway', $body)->assertForbidden();
        }

        $this->assertSame($before, $this->stored());
    }
}
