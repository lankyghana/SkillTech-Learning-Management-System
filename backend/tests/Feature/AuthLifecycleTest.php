<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The shared sign-in, current-user and sign-out cycle for every account type (#3). The other
 * suites cover the edges (throttling, resets, verification, restrictions, session lifetimes,
 * privilege); this one follows the acceptance criteria from end to end for each role.
 */
class AuthLifecycleTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin.protected_emails' => '']);
    }

    private function account(string $role): User
    {
        return User::factory()->create([
            'email' => "{$role}@example.com",
            'password' => Hash::make('password1'),
            'role' => $role,
            'status' => 'active',
            'has_active_enrollment' => true,
        ]);
    }

    private function signIn(string $email, string $loginAs, string $password = 'password1')
    {
        return $this->asGuest()->postJson('/api/login', ['email' => $email, 'password' => $password, 'login_as' => $loginAs]);
    }

    /** @return array<string, array{string}> */
    public static function roles(): array
    {
        return ['student' => ['student'], 'instructor' => ['instructor'], 'admin' => ['admin']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('roles')]
    public function test_each_role_signs_in_is_identified_and_signs_out_with_the_token_revoked(string $role): void
    {
        $user = $this->account($role);

        $login = $this->signIn($user->email, $role)->assertOk();
        $token = $login->json('token');
        $this->assertNotEmpty($token);
        $login->assertJsonPath('user.role', $role);
        $this->assertArrayNotHasKey('password', $login->json('user'));

        // The role the portals route by comes from the current-user endpoint.
        $me = $this->asGuest()->withToken($token)->getJson('/api/user')->assertOk();
        $me->assertJsonPath('id', $user->id)->assertJsonPath('role', $role);
        $this->assertArrayNotHasKey('password', $me->json());
        $this->assertArrayNotHasKey('remember_token', $me->json());

        $this->asGuest()->withToken($token)->postJson('/api/logout')->assertOk();

        // The same token no longer works, on any endpoint, and is gone from the database.
        $this->asGuest()->withToken($token)->getJson('/api/user')->assertUnauthorized();
        $this->asGuest()->withToken($token)->postJson('/api/logout')->assertUnauthorized();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_signing_out_revokes_only_the_presented_token(): void
    {
        $user = $this->account('student');
        $phone = $this->signIn($user->email, 'student')->json('token');
        $laptop = $this->signIn($user->email, 'student')->json('token');

        $this->asGuest()->withToken($phone)->postJson('/api/logout')->assertOk();

        $this->asGuest()->withToken($phone)->getJson('/api/user')->assertUnauthorized();
        $this->asGuest()->withToken($laptop)->getJson('/api/user')->assertOk();
    }

    public function test_a_missing_malformed_or_unknown_token_is_a_401(): void
    {
        $this->asGuest()->getJson('/api/user')->assertUnauthorized();
        $this->asGuest()->withToken('not-a-token')->getJson('/api/user')->assertUnauthorized();
        $this->asGuest()->withToken('999|' . str_repeat('a', 40))->getJson('/api/user')->assertUnauthorized();
        $this->asGuest()->withHeaders(['Authorization' => 'Basic abc'])->getJson('/api/user')->assertUnauthorized();
    }

    public function test_wrong_password_and_unknown_address_get_the_same_answer_and_no_token(): void
    {
        $user = $this->account('student');

        $wrong = $this->signIn($user->email, 'student', 'not-the-password');
        $unknown = $this->signIn('nobody@example.com', 'student');

        $wrong->assertUnauthorized();
        $unknown->assertUnauthorized();
        $this->assertSame($wrong->json(), $unknown->json());
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_an_account_cannot_sign_in_through_another_portal(): void
    {
        foreach (['student', 'instructor', 'admin'] as $role) {
            $this->account($role);
        }

        foreach (['student', 'instructor', 'admin'] as $role) {
            foreach (array_diff(['student', 'instructor', 'admin'], [$role]) as $other) {
                $this->signIn("{$role}@example.com", $other)->assertForbidden()->assertJsonPath('code', 'ROLE_MISMATCH');
            }
        }

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_public_registration_makes_a_student_whatever_role_is_asked_for(): void
    {
        foreach (['admin', 'instructor', 'Administrator'] as $asked) {
            $email = strtolower($asked) . '-applicant@example.com';

            $this->asGuest()->postJson('/api/register', [
                'name' => 'Applicant', 'email' => $email, 'phone' => '+233241234567',
                'password' => 'password1', 'role' => $asked,
            ]);

            $this->assertSame(0, User::query()->where('email', $email)->whereIn('role', ['admin', 'instructor'])->count(), "role '{$asked}'");
        }
    }

    public function test_a_student_whose_course_access_is_restricted_still_signs_in(): void
    {
        $student = $this->account('student');
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, ['access_locked' => true, 'balance_due' => 500, 'payment_deadline' => now()->subDay()]);

        $this->signIn($student->email, 'student')->assertOk()->assertJsonPath('user.role', 'student');
    }
}
