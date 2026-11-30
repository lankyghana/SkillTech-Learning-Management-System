<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TrustedProxyConfigTest extends TestCase
{
    private const PROXY = '10.0.0.1';

    private const VISITOR = '203.0.113.9';

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/api/_test/client', fn (Request $request) => [
            'ip' => $request->ip(),
            'secure' => $request->secure(),
        ]);
    }

    public function test_forwarded_headers_are_ignored_without_a_configured_proxy(): void
    {
        config(['trustedproxy.proxies' => [], 'security.force_https' => false]);

        $this->throughProxy()->assertOk()->assertExactJson(['ip' => self::PROXY, 'secure' => false]);
    }

    public function test_a_configured_proxy_states_the_visitor_and_scheme(): void
    {
        config(['trustedproxy.proxies' => [self::PROXY], 'security.force_https' => false]);

        $this->throughProxy()->assertOk()->assertExactJson(['ip' => self::VISITOR, 'secure' => true]);
    }

    public function test_forced_https_does_not_redirect_requests_a_trusted_proxy_marks_secure(): void
    {
        config(['trustedproxy.proxies' => [self::PROXY], 'security.force_https' => true]);

        $this->throughProxy()->assertOk();
    }

    public function test_entries_that_would_trust_any_caller_are_dropped(): void
    {
        $previous = $_SERVER['TRUSTED_PROXIES'] ?? null;
        $_SERVER['TRUSTED_PROXIES'] = '*, REMOTE_ADDR, 0.0.0.0/0, ::/0, not-an-address, 10.0.0.1, 192.168.0.0/16';

        try {
            $config = require config_path('trustedproxy.php');

            $this->assertSame(['10.0.0.1', '192.168.0.0/16'], $config['proxies']);
        } finally {
            if ($previous === null) {
                unset($_SERVER['TRUSTED_PROXIES']);
            } else {
                $_SERVER['TRUSTED_PROXIES'] = $previous;
            }
        }
    }

    private function throughProxy()
    {
        return $this->call('GET', '/api/_test/client', [], [], [], [
            'REMOTE_ADDR' => self::PROXY,
            'HTTP_X_FORWARDED_FOR' => self::VISITOR,
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);
    }
}
