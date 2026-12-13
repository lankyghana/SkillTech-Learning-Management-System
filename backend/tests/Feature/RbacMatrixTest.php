<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RbacMatrixTest extends TestCase
{
    public function test_matrix_roles_and_permissions_are_consistent(): void
    {
        $roles = config('rbac.roles');
        $permissions = config('rbac.permissions');

        $this->assertSame(['student', 'instructor', 'admin'], $roles);

        foreach ($permissions as $name => $allowedRoles) {
            $this->assertIsArray($allowedRoles, "Permission [{$name}] must map to an array of roles.");
            $this->assertNotEmpty($allowedRoles, "Permission [{$name}] must map to at least one role.");

            foreach ($allowedRoles as $role) {
                $this->assertContains($role, $roles, "Permission [{$name}] references unknown role [{$role}].");
            }
        }

        foreach ([
            'portal.student',
            'enrollment.read.self',
            'financial.read.self',
            'assignment.read.self',
            'submission.read.self',
            'submission.create.self',
            'certificate.read.self',
            'course.content.read',
        ] as $studentOnlyPermission) {
            $this->assertSame(['student'], $permissions[$studentOnlyPermission]);
        }

        $this->assertSame(['instructor'], $permissions['portal.instructor']);
        $this->assertSame(['admin'], $permissions['portal.admin']);
        $this->assertSame(['instructor', 'admin'], $permissions['teaching.manage']);
        $this->assertSame(['admin'], $permissions['admin.manage']);
    }

    public function test_instructors_have_no_financial_or_administrative_permissions(): void
    {
        $permissions = config('rbac.permissions');

        foreach ($permissions as $name => $allowedRoles) {
            if (str_starts_with($name, 'admin.')) {
                $this->assertNotContains('instructor', $allowedRoles, "Instructor must not hold [{$name}].");
                $this->assertNotContains('student', $allowedRoles, "Student must not hold [{$name}].");
            }

            if (str_contains($name, 'financial.')) {
                $this->assertSame(['student'], $allowedRoles, "Only students may hold [{$name}].");
            }
        }
    }

    public function test_every_api_route_matches_the_matrix(): void
    {
        $publicRoutes = config('rbac.public_routes');
        $routePermissions = config('rbac.route_permissions');
        $protectedRoutesFound = [];
        $signedRoutesFound = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/')) {
                continue;
            }

            $key = $route->methods()[0] . ' ' . $uri;
            $middleware = $route->gatherMiddleware();

            if (in_array($key, config('rbac.signed_routes'), true)) {
                $this->assertNotContains('auth:sanctum', $middleware, "Signed route [{$key}] authorizes in its controller.");
                $this->assertContains('throttle:downloads', $middleware, "Signed route [{$key}] must be rate limited.");
                $signedRoutesFound[] = $key;

                continue;
            }

            if (in_array($key, $publicRoutes, true)) {
                $this->assertNotContains('auth:sanctum', $middleware, "Public route [{$key}] must not require auth.");
                $this->assertSame([], $this->permissionMiddleware($middleware), "Public route [{$key}] must not require a permission.");

                continue;
            }

            $this->assertArrayHasKey($key, $routePermissions, "API route [{$key}] is missing from the RBAC matrix.");
            $this->assertContains('auth:sanctum', $middleware, "Protected route [{$key}] must require authentication.");

            $actualPermissions = $this->permissionMiddleware($middleware);
            $this->assertEqualsCanonicalizing(
                $routePermissions[$key],
                $actualPermissions,
                "Permission middleware for [{$key}] does not match the matrix."
            );

            foreach ($actualPermissions as $permission) {
                $this->assertArrayHasKey(
                    $permission,
                    config('rbac.permissions'),
                    "Route [{$key}] references undefined permission [{$permission}]."
                );
            }

            $protectedRoutesFound[] = $key;
        }

        $this->assertEqualsCanonicalizing(array_keys($routePermissions), $protectedRoutesFound);
        $this->assertEqualsCanonicalizing(config('rbac.signed_routes'), $signedRoutesFound);
    }

    public function test_documented_matrix_is_complete_and_referenced_by_api_docs(): void
    {
        $matrix = (string) file_get_contents(base_path('../docs/RBAC.md'));
        $apiDocs = (string) file_get_contents(base_path('../docs/API.md'));

        $this->assertStringContainsString('## Permissions matrix', $matrix);
        $this->assertStringContainsString('./RBAC.md', $apiDocs);

        foreach (array_keys(config('rbac.permissions')) as $permission) {
            $this->assertStringContainsString($permission, $matrix, "Permission [{$permission}] is not documented.");
        }
    }

    public function test_every_administrative_route_is_in_the_security_inventory(): void
    {
        $inventory = (string) file_get_contents(base_path('../docs/ADMIN_ENDPOINT_SECURITY.md'));
        $adminRoutes = array_filter(
            config('rbac.route_permissions'),
            static fn (array $permissions): bool => in_array('admin.manage', $permissions, true),
        );

        $this->assertNotEmpty($adminRoutes);

        foreach (array_keys($adminRoutes) as $route) {
            $this->assertStringContainsString(
                $route,
                $inventory,
                "Administrative route [{$route}] is missing from the security inventory.",
            );
        }
    }

    public function test_public_admin_bootstrap_routes_are_documented_as_narrow_exceptions(): void
    {
        $inventory = (string) file_get_contents(base_path('../docs/ADMIN_ENDPOINT_SECURITY.md'));

        foreach ([
            'GET api/admin/check',
            'POST api/admin-invitations/accept',
        ] as $route) {
            $this->assertContains($route, config('rbac.public_routes'));
            $this->assertStringContainsString($route, $inventory);
        }
    }

    /**
     * @param  array<int, string>  $middleware
     * @return array<int, string>
     */
    private function permissionMiddleware(array $middleware): array
    {
        return array_values(array_map(
            static fn (string $value) => substr($value, strlen('permission:')),
            array_values(array_filter(
                $middleware,
                static fn (string $value) => str_starts_with($value, 'permission:')
            ))
        ));
    }
}
