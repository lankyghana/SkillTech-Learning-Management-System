<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Builds a real configuration cache from dummy values, in a throwaway file, then reads it from a
 * process that no longer has those environment variables. The application's own cache file in
 * bootstrap/cache is never written.
 */
class CachedConfigurationTest extends TestCase
{
    private const VALUES = [
        'APP_URL' => 'https://api.example.test',
        'FRONTEND_URL' => 'https://frontend.example.test/app',
        'CORS_ALLOWED_ORIGINS' => 'https://frontend.example.test',
        'PAYMENT_GATEWAY' => 'paystack',
        'PAYSTACK_PUBLIC_KEY' => 'pk_test_cache_probe',
        'PAYSTACK_SECRET_KEY' => 'sk_test_cache_probe',
        'ADMIN_EMAILS' => 'owner@example.test',
        'ADMIN_EMAIL' => '',
        'DEFAULT_ADMIN_EMAIL' => 'first-admin@example.test',
        'DEFAULT_ADMIN_NAME' => 'Probe Admin',
        'DEFAULT_ADMIN_PASSWORD' => 'probe-password-1',
    ];

    public function test_payment_redirect_and_administrator_settings_work_from_a_cached_configuration(): void
    {
        $cache = 'storage/framework/testing/cached-config-' . bin2hex(random_bytes(6)) . '.php';
        $applicationCache = base_path('bootstrap/cache/config.php');
        $before = is_file($applicationCache) ? hash_file('sha256', $applicationCache) : null;

        try {
            $this->php(['artisan', 'config:cache'], [
                'APP_CONFIG_CACHE' => $cache,
                'CACHE_STORE' => 'array',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => ':memory:',
            ] + self::VALUES);

            $this->assertFileExists(base_path($cache));

            $output = $this->php(
                ['tests/fixtures/cached_config_probe.php'],
                ['APP_CONFIG_CACHE' => $cache, 'CACHE_STORE' => false] + array_fill_keys(array_keys(self::VALUES), false)
            );
        } finally {
            if (is_file(base_path($cache))) {
                unlink(base_path($cache));
            }
        }

        $this->assertSame([
            // Proof that the values below can only have come from the cache.
            'direct_environment_read' => null,
            'gateway' => 'paystack',
            'public_key' => 'pk_test_cache_probe',
            'secret_key' => 'sk_test_cache_probe',
            'return_address' => 'https://frontend.example.test/app',
            'listed_admin_is_protected' => true,
            'listed_student_is_admin' => false,
            'bootstrap' => [
                'email' => 'first-admin@example.test',
                'name' => 'Probe Admin',
                'password' => 'probe-password-1',
            ],
        ], json_decode($output, true));

        $this->assertSame($before, is_file($applicationCache) ? hash_file('sha256', $applicationCache) : null);
    }

    private function php(array $arguments, array $environment): string
    {
        $result = Process::path(base_path())->env($environment)->timeout(20)->run([PHP_BINARY, ...$arguments]);

        $this->assertTrue($result->successful(), $result->errorOutput() ?: $result->output());

        return $result->output();
    }
}
