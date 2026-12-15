<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class AdminPrivilegeTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const ALLOWLISTED = 'owner@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        // The bootstrap values are cleared so a developer's local .env cannot affect the results.
        config([
            'admin.protected_emails' => self::ALLOWLISTED,
            'admin.bootstrap' => ['email' => null, 'name' => null, 'password' => null],
        ]);
    }

    private function register(): void
    {
        $this->asGuest()->postJson('/api/register', [
            'name' => 'Squatter',
            'email' => self::ALLOWLISTED,
            'phone' => '+233000000000',
            'password' => 'password1',
            'role' => 'admin',
        ])->assertCreated();
    }

    public function test_registering_an_allowlisted_email_creates_only_a_student(): void
    {
        $this->register();

        $user = User::where('email', self::ALLOWLISTED)->firstOrFail();
        $this->assertSame('student', $user->role);
        $this->assertSame('pending', $user->status);
        $this->assertFalse($user->isAdmin());
        $this->asGuest()->getJson('/api/admin/check')->assertOk()->assertJsonPath('exists', false);
    }

    public function test_logging_in_does_not_promote_an_allowlisted_account(): void
    {
        $this->register();

        $this->asGuest()->postJson('/api/login', [
            'email' => self::ALLOWLISTED, 'password' => 'password1', 'login_as' => 'admin',
        ])->assertForbidden()->assertJsonPath('code', 'ROLE_MISMATCH');

        $this->assertSame('student', User::where('email', self::ALLOWLISTED)->value('role'));
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_allowlisted_non_admin_cannot_reach_admin_functions(): void
    {
        $user = $this->makeUser('student', ['email' => self::ALLOWLISTED]);

        $this->withBearer($user)->getJson('/api/users')->assertForbidden();
        $this->assertFalse($user->isAdmin());
    }

    public function test_existing_admins_keep_access(): void
    {
        $listed = $this->makeUser('admin', ['email' => self::ALLOWLISTED]);
        $unlisted = $this->makeUser('admin');

        foreach ([$listed, $unlisted] as $admin) {
            $this->asGuest()->postJson('/api/login', [
                'email' => $admin->email, 'password' => 'password1', 'login_as' => 'admin',
            ])->assertOk()->assertJsonStructure(['token']);
            $this->withBearer($admin)->getJson('/api/users')->assertOk();
        }
    }

    public function test_role_changes_do_not_escalate_an_allowlisted_non_admin(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser('student', ['email' => self::ALLOWLISTED]);

        $this->withBearer($admin)->putJson("/api/users/{$target->id}/role", ['role' => 'instructor'])
            ->assertOk()->assertJsonPath('role', 'instructor');
        $this->withBearer($admin)->postJson('/api/users/bulk-role', ['role' => 'student', 'ids' => [$target->id]])
            ->assertOk();

        $this->assertSame('student', $target->fresh()->role);
    }

    public function test_allowlisted_admin_cannot_be_demoted_through_any_role_endpoint(): void
    {
        $actor = $this->makeUser('admin');
        $protected = $this->makeUser('admin', ['email' => self::ALLOWLISTED]);

        $this->withBearer($actor)->putJson("/api/users/{$protected->id}/role", ['role' => 'student'])->assertOk();
        $this->withBearer($actor)->postJson('/api/users/bulk-role', ['role' => 'student', 'ids' => [$protected->id]])->assertOk();
        $this->withBearer($actor)->putJson("/api/users/{$protected->id}", ['role' => 'student'])->assertOk();

        $this->assertSame('admin', $protected->fresh()->role);
    }

    public function test_bootstrap_command_will_not_promote_an_existing_account_without_a_new_password(): void
    {
        $this->register();

        $this->artisan('app:bootstrap-admin', ['--email' => self::ALLOWLISTED, '--force' => true])
            ->assertExitCode(1);
        $this->assertSame('student', User::where('email', self::ALLOWLISTED)->value('role'));

        $this->artisan('app:bootstrap-admin', [
            '--email' => self::ALLOWLISTED, '--password' => 'operator-secret-1', '--force' => true,
        ])->assertExitCode(0);

        $this->asGuest()->postJson('/api/login', [
            'email' => self::ALLOWLISTED, 'password' => 'password1', 'login_as' => 'admin',
        ])->assertUnauthorized();
        $this->asGuest()->postJson('/api/login', [
            'email' => self::ALLOWLISTED, 'password' => 'operator-secret-1', 'login_as' => 'admin',
        ])->assertOk();
    }

    public function test_registration_ignores_manipulated_privilege_fields(): void
    {
        $this->asGuest()->postJson('/api/register', [
            'name' => 'Manipulator',
            'email' => 'manipulator@example.com',
            'phone' => '+233000000000',
            'password' => 'password1',
            'role' => 'admin',
            'status' => 'active',
            'has_active_enrollment' => true,
            'is_admin' => true,
        ])->assertCreated()->assertJsonMissingPath('token');

        $user = User::where('email', 'manipulator@example.com')->firstOrFail();
        $this->assertSame('student', $user->role);
        $this->assertSame('pending', $user->status);
        $this->assertFalse($user->has_active_enrollment);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_allowlisted_active_student_signs_in_only_as_a_student(): void
    {
        $this->makeUser('student', ['email' => self::ALLOWLISTED]);

        $token = $this->asGuest()->postJson('/api/login', [
            'email' => self::ALLOWLISTED, 'password' => 'password1', 'login_as' => 'student',
        ])->assertOk()->assertJsonPath('user.role', 'student')->json('token');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/users')->assertForbidden();
        $this->assertSame('student', User::where('email', self::ALLOWLISTED)->value('role'));
    }

    public function test_ordinary_users_cannot_change_their_own_role(): void
    {
        foreach (['student', 'instructor'] as $role) {
            $user = $this->makeUser($role);

            $this->withBearer($user)->putJson("/api/users/{$user->id}", ['role' => 'admin'])->assertForbidden();
            $this->withBearer($user)->putJson("/api/users/{$user->id}/role", ['role' => 'admin'])->assertForbidden();
            $this->withBearer($user)->postJson('/api/users/bulk-role', ['role' => 'admin', 'ids' => [$user->id]])
                ->assertForbidden();
            // The profile endpoint is open to every account, so it refuses privilege fields outright (#77).
            $this->withBearer($user)->postJson('/api/user/profile', [
                'full_name' => 'Changed', 'role' => 'admin', 'status' => 'active',
            ])->assertUnprocessable()->assertJsonValidationErrors(['role', 'status']);
            $this->assertNotSame('Changed', $user->fresh()->full_name, 'a refused request changes nothing');

            $this->assertSame($role, $user->fresh()->role);
        }
    }

    public function test_only_an_administrator_can_create_an_administrator(): void
    {
        $payload = ['name' => 'New', 'email' => 'new-admin@example.com', 'password' => 'password1', 'role' => 'admin'];

        $this->asGuest()->postJson('/api/users', $payload)->assertUnauthorized();
        foreach (['student', 'instructor'] as $role) {
            $this->withBearer($this->makeUser($role))->postJson('/api/users', $payload)->assertForbidden();
        }
        $this->assertDatabaseMissing('users', ['email' => 'new-admin@example.com']);

        $this->enableAccountEmails();
        $this->withBearer($this->makeUser('admin'))->postJson('/api/users', $payload)
            ->assertCreated()->assertJsonPath('code', 'ADMIN_ACTIVATION_REQUIRED');
        // The role follows only from the invited person's own activation.
        $this->assertSame('student', User::where('email', 'new-admin@example.com')->value('role'));

        $this->activate($this->activationToken('new-admin@example.com'))->assertOk();
        $this->assertSame('admin', User::where('email', 'new-admin@example.com')->value('role'));
    }

    public function test_promotion_by_an_administrator_ends_the_accounts_earlier_sessions(): void
    {
        $admin = $this->makeUser('admin');
        $promotions = [
            fn (User $user) => $this->putJson("/api/users/{$user->id}", ['role' => 'admin']),
            fn (User $user) => $this->putJson("/api/users/{$user->id}/role", ['role' => 'admin']),
            fn (User $user) => $this->postJson('/api/users/bulk-role', ['role' => 'admin', 'ids' => [$user->id]]),
        ];

        $this->enableAccountEmails();

        foreach ($promotions as $promote) {
            $user = $this->makeUser('instructor');
            $user->createToken('auth_token');

            $this->withBearer($admin);
            $promote($user)->assertStatus(202);
            $this->assertSame('instructor', $user->fresh()->role);

            $this->activate($this->activationToken($user->email))->assertOk();

            $this->assertSame('admin', $user->fresh()->role);
            $this->assertSame(0, $user->tokens()->count());
        }
    }

    public function test_changes_that_are_not_a_promotion_keep_the_session(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser();
        $student->createToken('auth_token');
        $otherAdmin = $this->makeUser('admin');
        $otherAdmin->createToken('auth_token');

        $this->withBearer($admin)->putJson("/api/users/{$student->id}/role", ['role' => 'instructor'])->assertOk();
        $this->withBearer($admin)->putJson("/api/users/{$otherAdmin->id}", ['role' => 'admin', 'name' => 'Same'])->assertOk();

        $this->assertSame(1, $student->tokens()->count());
        $this->assertSame(1, $otherAdmin->tokens()->count());
    }

    public function test_bootstrap_command_creates_a_new_administrator(): void
    {
        $this->artisan('app:bootstrap-admin', [
            '--email' => 'first@example.com', '--name' => 'First Admin', '--password' => 'operator-secret-1',
        ])->assertExitCode(0);

        $this->assertDatabaseHas('users', ['email' => 'first@example.com', 'role' => 'admin', 'name' => 'First Admin']);
        $this->asGuest()->postJson('/api/login', [
            'email' => 'first@example.com', 'password' => 'operator-secret-1', 'login_as' => 'admin',
        ])->assertOk()->assertJsonStructure(['token']);
    }

    public function test_bootstrap_command_uses_the_configured_defaults(): void
    {
        config(['admin.bootstrap' => [
            'email' => 'configured@example.com', 'name' => 'Configured', 'password' => 'operator-secret-1',
        ]]);

        $this->artisan('app:bootstrap-admin')->assertExitCode(0);

        $this->assertDatabaseHas('users', ['email' => 'configured@example.com', 'role' => 'admin', 'name' => 'Configured']);
    }

    public function test_bootstrap_command_explains_missing_configuration(): void
    {
        $this->artisan('app:bootstrap-admin')
            ->expectsOutputToContain('Admin email is required')
            ->assertExitCode(1);
        $this->artisan('app:bootstrap-admin', ['--email' => 'first@example.com'])
            ->expectsOutputToContain('Admin password is required')
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_seeder_creates_a_missing_administrator_but_never_changes_an_existing_account(): void
    {
        config(['admin.bootstrap' => [
            'email' => self::ALLOWLISTED, 'name' => 'Seeded', 'password' => 'operator-secret-1',
        ]]);
        $this->register();
        $before = User::where('email', self::ALLOWLISTED)->firstOrFail();

        $this->seed(AdminUserSeeder::class);

        $after = $before->fresh();
        $this->assertSame('student', $after->role);
        $this->assertSame($before->password, $after->password);

        config(['admin.bootstrap.email' => 'seeded@example.com']);
        $this->seed(AdminUserSeeder::class);

        $this->assertDatabaseHas('users', ['email' => 'seeded@example.com', 'role' => 'admin']);
    }
}
