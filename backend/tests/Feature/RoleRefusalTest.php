<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Calls every protected route in config/rbac.php as each caller that must be refused, so a route
 * added to the matrix is covered without a new test. RoleAccessTest holds the allowed calls.
 */
class RoleRefusalTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // One test sends more requests than a rate limit window allows.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public static function roles(): array
    {
        return [
            'student' => ['student'],
            'instructor' => ['instructor'],
            'admin' => ['admin'],
        ];
    }

    public function test_every_protected_route_refuses_a_signed_out_caller(): void
    {
        $routes = config('rbac.route_permissions');
        $this->assertNotEmpty($routes);

        foreach (array_keys($routes) as $route) {
            [$method, $uri] = $this->request($route);

            $status = $this->asGuest()->json($method, $uri)->status();

            $this->assertSame(401, $status, "A signed-out caller was not refused by [{$route}].");
        }
    }

    #[DataProvider('roles')]
    public function test_every_route_refuses_a_role_that_lacks_its_permission(string $role): void
    {
        $user = $this->makeUser($role);
        // Permission names contain dots, so they cannot be read with config('rbac.permissions.name').
        $permissions = config('rbac.permissions');
        $refused = 0;

        foreach (config('rbac.route_permissions') as $route => $needed) {
            $lacking = array_filter($needed, fn (string $name) => ! in_array($role, $permissions[$name], true));
            if ($lacking === []) {
                continue;
            }

            [$method, $uri] = $this->request($route);
            $response = $this->withBearer($user)->json($method, $uri);

            $this->assertSame(
                [403, 'FORBIDDEN'],
                [$response->status(), $response->json('code')],
                "The {$role} role was not refused by [{$route}].",
            );
            $refused++;
        }

        $this->assertGreaterThan(0, $refused, "No route was checked for the {$role} role.");
    }

    public function test_a_student_cannot_read_an_assignment_from_a_course_they_are_not_enrolled_in(): void
    {
        $instructor = $this->makeUser('instructor');
        $enrolledCourse = $this->makeCourse($instructor);
        $otherCourse = $this->makeCourse($instructor);
        $own = $this->makeAssignment($enrolledCourse, $instructor);
        $foreign = $this->makeAssignment($otherCourse, $instructor);
        $student = $this->makeUser('student');
        $this->makeEnrollment($student, $enrolledCourse);

        $this->withBearer($student)->getJson('/api/student/assignments')
            ->assertOk()
            ->assertJsonFragment(['id' => $own->id])
            ->assertJsonMissing(['id' => $foreign->id]);

        $this->withBearer($student)->getJson('/api/student/assignments/' . $foreign->id)
            ->assertStatus(404)
            ->assertExactJson(['code' => 'NOT_FOUND', 'message' => 'Resource not found.']);
    }

    /**
     * Turn a matrix key such as "GET api/users/{id}" into a method and an address. The permission
     * is checked before any record is looked up, so the identifiers do not need to exist.
     *
     * @return array{0: string, 1: string}
     */
    private function request(string $route): array
    {
        [$method, $uri] = explode(' ', $route);

        return [$method, '/' . preg_replace('/\{[^}]+\}/', (string) Str::uuid(), $uri)];
    }
}
