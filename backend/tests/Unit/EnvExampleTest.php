<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Keeps backend/.env.example in step with the configuration the application reads (#24).
 *
 * Every variable read by this project's own configuration files must be listed in
 * .env.example, either set or commented out, so a new environment can be configured from
 * the example alone. Laravel's stock configuration files are excluded: their variables are
 * optional and have working defaults in config/*.php.
 */
class EnvExampleTest extends TestCase
{
    /** Configuration files shipped by Laravel and its packages rather than written for this project. */
    private const STOCK_CONFIG = [
        'app', 'auth', 'cache', 'cors', 'database', 'filesystems', 'logging',
        'mail', 'queue', 'sanctum', 'services', 'session',
    ];

    private static function backendPath(string $path = ''): string
    {
        return dirname(__DIR__, 2) . ($path === '' ? '' : DIRECTORY_SEPARATOR . $path);
    }

    /** @return list<string> */
    private static function envNamesIn(string $file): array
    {
        preg_match_all('/\benv\(\s*[\'"]([A-Z0-9_]+)[\'"]/', (string) file_get_contents($file), $matches);

        return array_values(array_unique($matches[1]));
    }

    /** @return list<string> Names listed in .env.example, including commented-out entries. */
    private static function documentedNames(): array
    {
        preg_match_all('/^\s*#?\s*([A-Z][A-Z0-9_]*)=/m', (string) file_get_contents(self::backendPath('.env.example')), $matches);

        return array_values(array_unique($matches[1]));
    }

    public function test_every_variable_read_by_project_configuration_is_in_the_example(): void
    {
        $documented = self::documentedNames();
        $missing = [];

        foreach (glob(self::backendPath('config/*.php')) as $file) {
            if (in_array(basename($file, '.php'), self::STOCK_CONFIG, true)) {
                continue;
            }

            foreach (self::envNamesIn($file) as $name) {
                if (! in_array($name, $documented, true)) {
                    $missing[] = basename($file) . ': ' . $name;
                }
            }
        }

        $this->assertSame([], $missing, 'Add these variables to backend/.env.example (set, or commented out with a note).');
    }

    public function test_application_code_reads_settings_through_config_not_env(): void
    {
        // env() returns null once `php artisan config:cache` has run, so it may only be called in config/.
        $offenders = [];

        foreach (['app', 'routes', 'bootstrap'] as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::backendPath($directory), \FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR)) {
                    continue;
                }

                foreach (self::envNamesIn($file->getPathname()) as $name) {
                    $offenders[] = $directory . '/' . basename($file->getPathname()) . ': ' . $name;
                }
            }
        }

        $this->assertSame([], $offenders, 'Read these through a config/*.php entry and config() instead of env().');
    }
}
