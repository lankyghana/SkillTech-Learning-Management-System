<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Only a configured proxy may state the visitor's address. The framework would otherwise
 * trust any caller who sends one of its own hosting platforms' host names.
 */
class TrustedProxyTest extends TestCase
{
    use RefreshDatabase;

    private const CALLER = '198.51.100.7';

    private const CLAIMED = '203.0.113.50';

    /** @return array<string, array{string}> */
    public static function hostNames(): array
    {
        return [
            'an ordinary host' => ['shop.example.test'],
            'a Forge host' => ['anything.on-forge.com'],
            'a Vapor host' => ['anything.on-vapor.com'],
        ];
    }

    #[DataProvider('hostNames')]
    public function test_forwarding_headers_are_ignored_when_no_proxy_is_configured(string $host): void
    {
        config(['trustedproxy.proxies' => $this->configuredProxies(null)]);

        $this->assertSame(['address' => self::CALLER, 'secure' => false], $this->seenBy($host, self::CALLER));
    }

    #[DataProvider('hostNames')]
    public function test_changing_the_claimed_address_does_not_escape_the_sign_in_limit(string $host): void
    {
        User::create([
            'name' => 'Target', 'email' => 'target@example.test', 'password' => 'Existing-Pass-1',
            'role' => 'student', 'status' => 'active',
        ]);
        $statuses = [];

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $statuses[] = $this->call('POST', "http://{$host}/api/login", [], [], [], [
                'REMOTE_ADDR' => self::CALLER, 'HTTP_X_FORWARDED_FOR' => "203.0.113.{$attempt}",
                'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            ], json_encode(['email' => 'target@example.test', 'password' => 'wrong-pass-1', 'login_as' => 'student']))->getStatusCode();
        }

        $this->assertSame([401, 401, 401, 401, 401, 429], $statuses);
    }

    public function test_a_configured_proxy_may_state_the_visitor_address_and_scheme(): void
    {
        config(['trustedproxy.proxies' => $this->configuredProxies('192.0.2.0/24, 198.51.100.7')]);

        $this->assertSame(['address' => self::CLAIMED, 'secure' => true], $this->seenBy('shop.example.test', self::CALLER));
    }

    public function test_other_callers_are_still_ignored_when_a_proxy_is_configured(): void
    {
        config(['trustedproxy.proxies' => $this->configuredProxies('192.0.2.10')]);

        $this->assertSame(['address' => self::CALLER, 'secure' => false], $this->seenBy('anything.on-forge.com', self::CALLER));
    }

    public function test_the_setting_is_an_empty_list_by_default_and_never_a_wildcard(): void
    {
        $this->assertSame([], $this->configuredProxies(null));
        $this->assertSame([], $this->configuredProxies(''));
        $this->assertSame([], $this->configuredProxies('*'));
        $this->assertSame(['192.0.2.10'], $this->configuredProxies(' ** , 192.0.2.10 ,'));
    }

    /** @return array<string, array{string}> */
    public static function tooBroad(): array
    {
        $settings = [
            'REMOTE_ADDR', '0.0.0.0/0', '::/0', '0.0.0.0/1', '128.0.0.0/1', '10.0.0.0/7', '2000::/3',
            'PRIVATE_SUBNETS', 'private_ranges', 'proxy.example.test', '192.0.2.*', '192.0.2.10/33',
            '192.0.2.10/', '192.0.2.10/-1', '192.0.2.10/24/8', '2001:db8::/129',
        ];

        return array_combine($settings, array_map(fn (string $setting) => [$setting], $settings));
    }

    #[DataProvider('tooBroad')]
    public function test_a_setting_that_could_trust_any_caller_is_dropped(string $setting): void
    {
        $this->assertSame([], $this->configuredProxies($setting));

        config(['trustedproxy.proxies' => $this->configuredProxies($setting)]);
        $this->assertSame(['address' => self::CALLER, 'secure' => false], $this->seenBy('shop.example.test', self::CALLER));
    }

    public function test_addresses_and_ordinary_ranges_are_kept(): void
    {
        $setting = '192.0.2.10,10.0.0.0/8,172.16.0.0/12,198.51.100.7/32,::1,2001:db8::/32,fd00::/16';

        $this->assertSame(explode(',', $setting), $this->configuredProxies($setting));
    }

    public function test_an_address_added_by_the_visitor_before_the_proxy_is_not_believed(): void
    {
        config(['trustedproxy.proxies' => $this->configuredProxies(self::CALLER)]);
        Route::middleware('api')->get('/api/_trusted-proxy-chain', fn () => ['address' => request()->ip()]);

        // The visitor sent the first entry; the proxy appended the address it saw.
        $this->call('GET', 'http://shop.example.test/api/_trusted-proxy-chain', [], [], [], [
            'REMOTE_ADDR' => self::CALLER, 'HTTP_X_FORWARDED_FOR' => '192.0.2.66, ' . self::CLAIMED,
            'HTTP_ACCEPT' => 'application/json',
        ])->assertExactJson(['address' => self::CLAIMED]);
    }

    /** The configuration file's value for a given TRUSTED_PROXIES setting. */
    private function configuredProxies(?string $setting): array
    {
        $before = $_SERVER['TRUSTED_PROXIES'] ?? null;

        if ($setting === null) {
            unset($_SERVER['TRUSTED_PROXIES']);
        } else {
            $_SERVER['TRUSTED_PROXIES'] = $setting;
        }

        try {
            return (require config_path('trustedproxy.php'))['proxies'];
        } finally {
            if ($before === null) {
                unset($_SERVER['TRUSTED_PROXIES']);
            } else {
                $_SERVER['TRUSTED_PROXIES'] = $before;
            }
        }
    }

    /** @return array{address: string, secure: bool} what the application believes about a request */
    private function seenBy(string $host, string $caller): array
    {
        Route::middleware('api')->get('/api/_trusted-proxy-check', fn () => [
            'address' => request()->ip(), 'secure' => request()->secure(),
        ]);

        return $this->call('GET', "http://{$host}/api/_trusted-proxy-check", [], [], [], [
            'REMOTE_ADDR' => $caller, 'HTTP_X_FORWARDED_FOR' => self::CLAIMED,
            'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_ACCEPT' => 'application/json',
        ])->json();
    }
}
