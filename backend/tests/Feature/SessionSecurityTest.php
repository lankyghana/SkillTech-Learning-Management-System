<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class SessionSecurityTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin.protected_emails' => '']);
        $this->freezeSecond();
    }

    private function signIn(User $user): string
    {
        return $this->asGuest()->postJson('/api/login', [
            'email' => $user->email, 'password' => 'password1', 'login_as' => $user->role,
        ])->assertOk()->json('token');
    }

    private function whoAmI(string $token)
    {
        return $this->asGuest()->withToken($token)->getJson('/api/user');
    }

    public function test_an_unused_session_expires(): void
    {
        foreach (['student', 'instructor'] as $role) {
            $user = $this->makeUser($role);
            $used = $this->signIn($user);
            $unused = $this->signIn($user);

            $this->travel(7 * 24 * 60 - 1)->minutes();
            $this->whoAmI($used)->assertOk();

            $this->travel(2)->minutes();
            $this->whoAmI($unused)->assertUnauthorized();
            $this->whoAmI($used)->assertOk();
        }
    }

    public function test_normal_use_keeps_a_session_until_its_maximum_lifetime(): void
    {
        $token = $this->signIn($this->makeUser());

        // Used every six days for thirty days: never idle, so never signed out early.
        for ($day = 6; $day < 30; $day += 6) {
            $this->travel(6)->days();
            $this->whoAmI($token)->assertOk();
        }

        $this->travel(6 * 24 * 60 - 1)->minutes();
        $this->whoAmI($token)->assertOk();

        $this->travel(2)->minutes();
        $this->whoAmI($token)->assertUnauthorized();
    }

    public function test_administrator_sessions_expire_sooner(): void
    {
        $admin = $this->makeUser('admin');
        $idle = $this->signIn($admin);
        $busy = $this->signIn($admin);

        $this->travel(119)->minutes();
        $this->whoAmI($busy)->assertOk();

        $this->travel(2)->minutes();
        $this->whoAmI($idle)->assertUnauthorized();
        $this->asGuest()->withToken($idle)->getJson('/api/users')->assertUnauthorized();

        // Now 121 minutes old. Keep it in use up to one minute short of twelve hours.
        foreach ([110, 110, 110, 110, 110, 48] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->whoAmI($busy)->assertOk();
        }

        $this->travel(2)->minutes();
        $this->whoAmI($busy)->assertUnauthorized();
    }

    public function test_the_limits_apply_to_sessions_that_already_existed(): void
    {
        $user = $this->makeUser();
        $old = $user->createToken('auth_token');
        $old->accessToken->forceFill(['created_at' => now()->subDays(31), 'last_used_at' => now()])->save();
        $neverUsed = $user->createToken('auth_token');
        $neverUsed->accessToken->forceFill(['created_at' => now()->subDays(8)])->save();

        $this->whoAmI($old->plainTextToken)->assertUnauthorized();
        $this->whoAmI($neverUsed->plainTextToken)->assertUnauthorized();
    }

    public function test_the_limits_can_be_configured_but_not_switched_off(): void
    {
        config(['security.sessions.default.idle_minutes' => '10']);
        $short = $this->signIn($this->makeUser());
        $this->travel(11)->minutes();
        $this->whoAmI($short)->assertUnauthorized();

        foreach ([0, -5, null, 'never'] as $invalid) {
            config(['security.sessions.default' => ['idle_minutes' => $invalid, 'lifetime_minutes' => $invalid]]);
            $token = $this->signIn($this->makeUser());

            $this->travel(60)->minutes();
            $this->whoAmI($token)->assertOk();

            $this->travel(8)->days();
            $this->whoAmI($token)->assertUnauthorized();
        }
    }

    public function test_logging_out_ends_that_session_only(): void
    {
        $user = $this->makeUser();
        $first = $this->signIn($user);
        $second = $this->signIn($user);

        $this->asGuest()->withToken($first)->postJson('/api/logout')->assertOk();

        $this->whoAmI($first)->assertUnauthorized();
        $this->whoAmI($second)->assertOk();
        $this->asGuest()->withToken($first)->postJson('/api/logout')->assertUnauthorized();
        $this->asGuest()->postJson('/api/logout')->assertUnauthorized();
    }

    public function test_a_restricted_or_unpaid_account_can_still_log_out(): void
    {
        $accounts = [
            $this->makeUser('student', ['status' => 'suspended']),
            $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]),
        ];

        foreach ($accounts as $user) {
            $token = $user->createToken('auth_token')->plainTextToken;

            $this->asGuest()->withToken($token)->postJson('/api/logout')->assertOk();

            $this->assertSame(0, $user->tokens()->count());
        }
    }

    public function test_a_password_set_by_an_administrator_ends_the_accounts_sessions(): void
    {
        $admin = $this->makeUser('admin');

        foreach (['student', 'instructor', 'admin'] as $role) {
            $user = $this->makeUser($role);
            $token = $this->signIn($user);

            $this->withBearer($admin)->putJson("/api/users/{$user->id}", ['password' => 'Replacement-Pass-9'])->assertOk();

            $this->whoAmI($token)->assertUnauthorized();
        }
    }

    public function test_changing_ones_own_password_keeps_only_the_current_session(): void
    {
        $admin = $this->makeUser('admin');
        $elsewhere = $this->signIn($admin);
        $current = $this->signIn($admin);

        $this->asGuest()->withToken($current)
            ->putJson("/api/users/{$admin->id}", ['password' => 'Replacement-Pass-9'])->assertOk();

        $this->whoAmI($current)->assertOk();
        $this->whoAmI($elsewhere)->assertUnauthorized();
    }

    public function test_losing_the_administrator_role_ends_every_session(): void
    {
        $admin = $this->makeUser('admin');
        $other = $this->makeUser('admin');
        $token = $this->signIn($other);

        $this->withBearer($admin)->putJson("/api/users/{$other->id}/role", ['role' => 'instructor'])->assertOk();

        $this->whoAmI($token)->assertUnauthorized();
    }

    public function test_changes_to_ordinary_details_do_not_sign_anyone_out(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser();
        $token = $this->signIn($student);

        $this->withBearer($admin)->putJson("/api/users/{$student->id}", ['name' => 'Renamed', 'phone' => '+233111111111'])
            ->assertOk();

        $this->whoAmI($token)->assertOk();
    }
}
