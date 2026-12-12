<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Every API error has one shape (#6, docs/API_CONTRACT.md): { message, code?, errors? }.
 *
 *  - message: a string the screen can show.
 *  - code: a string, where the client needs to act on the kind of error.
 *  - errors: for 422 only, field name => list of messages.
 *
 * Other keys may add detail (retry_after, next_step), but never replace these, and an unexpected
 * failure never discloses its cause.
 */
class ApiErrorShapeTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // What production does. With debug on, Laravel adds the exception, file and trace to every error.
        config(['app.debug' => false]);
    }

    private function assertErrorShape($response, int $status): void
    {
        $response->assertStatus($status);
        $body = $response->json();

        $this->assertIsArray($body, "{$status} must be JSON");
        $this->assertIsString($body['message'] ?? null, "{$status} needs a message");
        $this->assertNotSame('', $body['message']);

        if (array_key_exists('code', $body)) {
            $this->assertIsString($body['code']);
        }

        if ($status === 422) {
            $this->assertIsArray($body['errors'] ?? null, '422 lists what is wrong, by field');
            foreach ($body['errors'] as $field => $messages) {
                $this->assertIsString($field);
                $this->assertIsArray($messages);
                $this->assertContainsOnly('string', $messages);
            }
        } else {
            $this->assertArrayNotHasKey('errors', $body);
        }

        foreach (['exception', 'trace', 'file', 'line'] as $leak) {
            $this->assertArrayNotHasKey($leak, $body, "{$status} must not disclose how it failed");
        }
    }

    public function test_signed_out_is_401_in_the_shape(): void
    {
        $this->assertErrorShape($this->asGuest()->getJson('/api/user'), 401);
    }

    public function test_forbidden_is_403_with_a_code(): void
    {
        $student = $this->makeUser('student');

        $response = $this->withBearer($student)->getJson('/api/admin/users');

        $this->assertErrorShape($response, 403);
        $response->assertJsonPath('code', 'FORBIDDEN');
    }

    public function test_not_found_is_404_with_a_code_for_an_unknown_route_and_an_unknown_record(): void
    {
        $student = $this->makeUser('student');

        $route = $this->withBearer($student)->getJson('/api/this-route-does-not-exist');
        $record = $this->withBearer($student)->getJson('/api/student/quizzes/00000000-0000-0000-0000-000000000000');

        $this->assertErrorShape($route, 404);
        $this->assertErrorShape($record, 404);
        $route->assertJsonPath('code', 'NOT_FOUND');
        $record->assertJsonPath('code', 'NOT_FOUND');
    }

    public function test_validation_is_422_with_errors_by_field(): void
    {
        $response = $this->asGuest()->postJson('/api/login', ['email' => 'not-an-address']);

        $this->assertErrorShape($response, 422);
        $response->assertJsonStructure(['errors' => ['email', 'password', 'login_as']]);
    }

    public function test_a_wrong_method_is_405_in_the_shape(): void
    {
        $this->assertErrorShape($this->asGuest()->deleteJson('/api/login'), 405);
    }

    public function test_wrong_credentials_are_401_and_a_wrong_portal_is_403_with_a_code(): void
    {
        User::factory()->create([
            'email' => 'person@example.com', 'password' => Hash::make('password1'), 'role' => 'student',
            'status' => 'active', 'has_active_enrollment' => true,
        ]);

        $this->assertErrorShape(
            $this->asGuest()->postJson('/api/login', ['email' => 'person@example.com', 'password' => 'wrong-one', 'login_as' => 'student']),
            401,
        );

        $mismatch = $this->asGuest()->postJson('/api/login', ['email' => 'person@example.com', 'password' => 'password1', 'login_as' => 'admin']);
        $this->assertErrorShape($mismatch, 403);
        $mismatch->assertJsonPath('code', 'ROLE_MISMATCH');
    }

    public function test_too_many_attempts_is_429_with_a_code_and_retry_after(): void
    {
        $last = null;
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $last = $this->asGuest()->postJson('/api/login', ['email' => 'target@example.com', 'password' => 'wrong-one', 'login_as' => 'student']);
            if ($last->status() === 429) {
                break;
            }
        }

        $this->assertErrorShape($last, 429);
        $last->assertJsonPath('code', 'TOO_MANY_ATTEMPTS');
        $this->assertIsInt($last->json('retry_after'));
        $last->assertHeader('Retry-After');
    }

    public function test_an_unexpected_failure_is_a_500_that_does_not_say_why(): void
    {
        Route::middleware('api')->get('/api/_contract-failure', fn () => throw new \RuntimeException('database password is hunter2'));

        $response = $this->asGuest()->getJson('/api/_contract-failure');

        $this->assertErrorShape($response, 500);
        $this->assertStringNotContainsString('hunter2', $response->getContent());
    }
}
