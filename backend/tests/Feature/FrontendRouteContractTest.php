<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Route drift between the frontend and the backend (#6).
 *
 * Every request the frontend makes through apiClient or api (src/services, pages and components)
 * must be answered by a route declared in backend/routes/api.php, with the same HTTP method.
 * The paths in docs/API_CONTRACT.md are held to the same rule, so the document cannot drift
 * either. It runs with the rest of the backend suite in CI.
 *
 * What it reads: calls of the form apiClient.get('/api/...'), api.post(`/x/${id}`), including
 * a per-file `base()` helper that builds a path prefix. A `${...}` between slashes matches any
 * single segment. A call whose path cannot be read statically must be listed in UNREADABLE with a
 * reason, so a new one never slips through unchecked.
 */
class FrontendRouteContractTest extends TestCase
{
    /** Calls whose path is not written in the source. Each needs a reason. */
    private const UNREADABLE = [
        'src/services/certificates.ts' => [
            'toApiPath(certificateUrl)' => 'The link is given by the API (the certificate list), not written in the frontend.',
        ],
    ];

    /**
     * Uploads that are sent as POST with `_method=PUT`, because PHP does not read a multipart PUT.
     * Laravel routes them as the PUT. Each is checked as that method.
     */
    private const SPOOFED = [
        'src/pages/admin/CreateEditCourse.tsx' => ['post /api/courses/{}' => 'put'],
    ];

    /** The least number of calls expected, so a broken reader fails instead of passing on nothing. */
    private const AT_LEAST_CALLS = 120;

    /** @return array{calls: list<array{method: string, path: string, file: string}>, unreadable: list<array{file: string, arg: string}>} */
    private function frontendCalls(): array
    {
        $root = realpath(base_path('../src'));
        $this->assertNotFalse($root, 'The frontend source (src/) is not next to backend/.');

        $calls = [];
        $unreadable = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            if (! preg_match('/\.(ts|tsx)$/', $path) || str_contains($path, '/__tests__/') || preg_match('/\.test\.(ts|tsx)$/', $path)) {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            $relative = 'src/' . ltrim(substr($path, strlen(str_replace('\\', '/', $root))), '/');
            $helpers = $this->pathHelpers($source);
            $constants = $this->stringConstants($source);

            $found = preg_match_all(
                '/\b(?<client>apiClient|api)\s*\.\s*(?<method>get|post|put|patch|delete)\s*(?:<[^()]*>)?\s*\(\s*'
                . '(?:(?<q>[\'"`])(?<literal>(?:\\\\.|(?!\k<q>).)*?)\k<q>|(?<ident>[A-Za-z_][\w.]*(?:\([^()]*\))?))/s',
                $source,
                $matches,
                PREG_SET_ORDER,
            );
            if (! $found) {
                continue;
            }

            foreach ($matches as $match) {
                $raw = $match['literal'] ?? '';
                $argument = $match['ident'] ?? '';

                if ($raw === '' && $argument !== '') {
                    $raw = $this->resolveArgument($argument, $helpers, $constants) ?? '';
                }

                if ($raw === '') {
                    $unreadable[] = ['file' => $relative, 'arg' => $argument !== '' ? $argument : '(empty)'];

                    continue;
                }

                $raw = $this->expandHelpers($raw, $helpers);
                $path = $this->normalise(($match['client'] === 'api' ? '/api' : '') . $raw);
                $calls[] = ['method' => strtolower($match['method']), 'path' => $path, 'file' => $relative];
            }
        }

        return ['calls' => $calls, 'unreadable' => $unreadable];
    }

    /** `const base = (id: string) => `/api/courses/${id}`` becomes ['base' => '/api/courses/${id}']. */
    private function pathHelpers(string $source): array
    {
        preg_match_all('/const\s+(\w+)\s*=\s*\(\s*\w+\s*(?::\s*\w+)?\s*\)\s*=>\s*`([^`]*)`/', $source, $found, PREG_SET_ORDER);

        return array_column($found, 2, 1);
    }

    /** `const PASSWORD_ENDPOINT = '/api/user/password'` */
    private function stringConstants(string $source): array
    {
        preg_match_all('/const\s+([A-Z_][A-Z0-9_]*)\s*=\s*([\'"])(\/[^\'"]*)\2/', $source, $found, PREG_SET_ORDER);

        return array_column($found, 3, 1);
    }

    private function resolveArgument(string $argument, array $helpers, array $constants): ?string
    {
        if (isset($constants[$argument])) {
            return $constants[$argument];
        }

        if (preg_match('/^(\w+)\(/', $argument, $call) && isset($helpers[$call[1]])) {
            return $helpers[$call[1]];
        }

        return null;
    }

    /** `${base(courseId)}/order` becomes the helper's own path followed by `/order`. */
    private function expandHelpers(string $raw, array $helpers): string
    {
        foreach ($helpers as $name => $template) {
            $raw = preg_replace('/\$\{' . preg_quote($name, '/') . '\([^)]*\)\}/', str_replace('$', '\\$', $template), $raw) ?? $raw;
        }

        return $raw;
    }

    /** A path with `{}` for anything that varies and the query string removed. */
    private function normalise(string $path): string
    {
        // A placeholder between slashes is a value in the path. One written straight after text
        // (a $qs on the end) is a query suffix and is dropped.
        $path = (string) preg_replace_callback(
            '/\$\{[^}]*\}/',
            fn (array $match) => '{}',
            $path,
        );
        $path = (string) preg_replace('/(?<=[^\/])\{\}$/', '', $path);
        $path = (string) preg_replace('/\?.*$/s', '', $path);

        return '/' . trim($path, '/');
    }

    /** @return array<string, list<list<string>>> method => routes as segment lists */
    private function backendRoutes(): array
    {
        $routes = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $segments = explode('/', trim($route->uri(), '/'));
            foreach ($route->methods() as $method) {
                $routes[strtolower($method)][] = $segments;
            }
        }

        return $routes;
    }

    private function answered(string $method, string $path, array $routes): bool
    {
        $wanted = explode('/', trim($path, '/'));

        foreach ($routes[$method] ?? [] as $segments) {
            if (count($segments) !== count($wanted)) {
                continue;
            }

            foreach ($segments as $i => $segment) {
                $isParameter = str_starts_with($segment, '{');
                if (! $isParameter && $wanted[$i] !== '{}' && $wanted[$i] !== $segment) {
                    continue 2;
                }
                // A literal in the frontend where the route has a parameter is fine: it is a value.
            }

            return true;
        }

        return false;
    }

    public function test_every_request_the_frontend_makes_is_answered_by_a_backend_route(): void
    {
        ['calls' => $calls] = $this->frontendCalls();
        $routes = $this->backendRoutes();

        $this->assertGreaterThanOrEqual(self::AT_LEAST_CALLS, count($calls), 'The reader found too few calls: has the way requests are written changed?');

        $missing = [];
        foreach ($calls as $call) {
            $method = self::SPOOFED[$call['file']]["{$call['method']} {$call['path']}"] ?? $call['method'];
            if (! $this->answered($method, $call['path'], $routes)) {
                $missing["{$call['method']} {$call['path']}"][] = $call['file'];
            }
        }

        $this->assertSame([], array_map(fn (array $files) => implode(', ', array_unique($files)), $missing), "Frontend requests with no backend route (method and path):\n");
    }

    public function test_a_request_whose_path_cannot_be_read_is_listed_with_a_reason(): void
    {
        $unlisted = [];
        foreach ($this->frontendCalls()['unreadable'] as $call) {
            $reason = self::UNREADABLE[$call['file']][$call['arg']] ?? null;
            if ($reason === null) {
                $unlisted[] = "{$call['file']}: {$call['arg']}";
            }
        }

        $this->assertSame([], $unlisted, 'Write the path as a literal, or list the call in UNREADABLE with a reason.');
    }

    public function test_the_reader_does_not_pass_a_route_that_is_missing(): void
    {
        $routes = $this->backendRoutes();

        $this->assertTrue($this->answered('get', '/api/student/quizzes/{}', $routes));
        $this->assertTrue($this->answered('post', '/api/login', $routes));
        $this->assertFalse($this->answered('get', '/api/this/does/not/exist', $routes));
        $this->assertFalse($this->answered('delete', '/api/login', $routes), 'A route that exists under another method is not an answer.');
        $this->assertFalse($this->answered('get', '/api/student/quizzes/{}/extra', $routes));
    }

    public function test_every_path_in_the_contract_document_is_a_backend_route(): void
    {
        $document = (string) file_get_contents(base_path('../docs/API_CONTRACT.md'));
        preg_match_all('/`(GET|POST|PUT|PATCH|DELETE) (\/api\/[^`\s]*)`/', $document, $found, PREG_SET_ORDER);

        $this->assertGreaterThan(40, count($found), 'The contract lists too few routes.');

        $routes = $this->backendRoutes();
        $missing = [];
        foreach ($found as [, $method, $path]) {
            $path = (string) preg_replace('/\{[^}\/]*\}/', '{}', $path);
            if (! $this->answered(strtolower($method), $path, $routes)) {
                $missing[] = "{$method} {$path}";
            }
        }

        $this->assertSame([], $missing, 'Routes named in docs/API_CONTRACT.md that do not exist.');
    }

    public function test_every_frontend_service_is_named_in_the_contract_document(): void
    {
        $document = (string) file_get_contents(base_path('../docs/API_CONTRACT.md'));
        $services = glob(base_path('../src/services/*.ts')) ?: [];
        $this->assertNotEmpty($services);

        $unlisted = [];
        foreach ($services as $service) {
            $name = basename($service);
            if (! str_contains($document, "`{$name}`")) {
                $unlisted[] = $name;
            }
        }

        $this->assertSame([], $unlisted, 'Services missing from the contract document (add each to its endpoint family).');
    }
}
