<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\AccountProtection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class AdminProtectionTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const LISTED = 'owner@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'admin.protected_emails' => self::LISTED,
            'admin.bootstrap' => ['email' => null, 'name' => null, 'password' => null],
        ]);
    }

    private function protectedAdmin(): User
    {
        return $this->makeUser('admin', ['email' => self::LISTED]);
    }

    private function assertUnchanged(User $user): void
    {
        $this->assertSame(
            $user->only(['email', 'password', 'role', 'status', 'name']),
            $user->fresh()->only(['email', 'password', 'role', 'status', 'name']),
        );
    }

    public function test_only_administrators_can_manage_administrator_accounts(): void
    {
        $target = $this->makeUser('admin')->fresh();
        $requests = [
            ['deleteJson', "/api/users/{$target->id}", []],
            ['putJson', "/api/users/{$target->id}", ['email' => 'taken-over@example.com', 'password' => 'password999']],
            ['putJson', "/api/users/{$target->id}/role", ['role' => 'student']],
            ['postJson', '/api/users/bulk-role', ['role' => 'student', 'ids' => [$target->id]]],
            ['postJson', "/api/users/{$target->id}/deactivate", ['reason' => 'Test reason']],
        ];

        foreach ($requests as [$method, $url, $body]) {
            $this->asGuest()->{$method}($url, $body)->assertUnauthorized();

            foreach (['student', 'instructor'] as $role) {
                $this->withBearer($this->makeUser($role))->{$method}($url, $body)->assertForbidden();
            }
        }

        $this->assertUnchanged($target);
    }

    public function test_a_protected_administrator_cannot_be_deleted(): void
    {
        $protected = $this->protectedAdmin();
        $protected->createToken('auth_token');

        $this->withBearer($this->makeUser('admin'))->deleteJson("/api/users/{$protected->id}")
            ->assertForbidden()
            ->assertJsonPath('code', 'PROTECTED_ADMIN');

        $this->assertDatabaseHas('users', ['id' => $protected->id, 'role' => 'admin']);
        $this->assertSame(1, $protected->tokens()->count());
    }

    public function test_the_email_of_a_protected_administrator_cannot_be_changed_by_anyone(): void
    {
        $protected = $this->protectedAdmin()->fresh();

        foreach ([$this->makeUser('admin'), $protected] as $actor) {
            $this->withBearer($actor)
                ->putJson("/api/users/{$protected->id}", ['email' => 'elsewhere@example.com', 'name' => 'Renamed'])
                ->assertForbidden()
                ->assertJsonPath('code', 'PROTECTED_ADMIN');
        }

        // The whole request is refused, including the parts that would have been allowed.
        $this->assertUnchanged($protected);
    }

    public function test_only_the_holder_can_change_a_protected_administrators_password(): void
    {
        $protected = $this->protectedAdmin()->fresh();

        $this->withBearer($this->makeUser('admin'))
            ->putJson("/api/users/{$protected->id}", ['password' => 'chosen-by-someone-else'])
            ->assertForbidden()
            ->assertJsonPath('code', 'PROTECTED_ADMIN');
        $this->assertUnchanged($protected);

        $this->withBearer($protected)
            ->putJson("/api/users/{$protected->id}", ['password' => 'chosen-by-the-owner'])
            ->assertOk();
        $this->assertTrue(Hash::check('chosen-by-the-owner', $protected->fresh()->password));
    }

    public function test_other_details_of_a_protected_administrator_can_still_be_edited(): void
    {
        $protected = $this->protectedAdmin();

        // What the user management screen sends: every field, with the address and role unchanged.
        $this->withBearer($this->makeUser('admin'))->putJson("/api/users/{$protected->id}", [
            'name' => 'New Name', 'email' => strtoupper(self::LISTED), 'role' => 'admin',
            'full_name' => 'New Name', 'phone' => '', 'bio' => '',
        ])->assertOk()->assertJsonPath('name', 'New Name');

        $this->assertTrue($protected->fresh()->isProtectedAdmin());
    }

    public function test_role_requests_do_not_demote_a_protected_administrator(): void
    {
        $protected = $this->protectedAdmin();
        $actor = $this->makeUser('admin');

        $this->withBearer($actor)->putJson("/api/users/{$protected->id}", ['role' => 'student'])->assertOk();
        $this->withBearer($actor)->putJson("/api/users/{$protected->id}/role", ['role' => 'student'])->assertOk();
        $this->withBearer($actor)->postJson('/api/users/bulk-role', ['role' => 'student', 'ids' => [$protected->id]])
            ->assertOk();
        $this->withBearer($actor)->postJson("/api/users/{$protected->id}/deactivate", ['reason' => 'Test reason'])
            ->assertStatus(400)
            ->assertJsonPath('code', 'PROTECTED_ADMIN');

        $this->assertDatabaseHas('users', ['id' => $protected->id, 'role' => 'admin', 'status' => 'active']);
    }

    public function test_user_management_cannot_hand_out_a_protected_address(): void
    {
        $actor = $this->makeUser('admin');
        $otherAdmin = $this->makeUser('admin');
        $student = $this->makeUser();

        foreach (['admin', 'instructor', 'student'] as $role) {
            $this->withBearer($actor)->postJson('/api/users', [
                'name' => 'New', 'email' => 'Owner@Example.com', 'password' => 'password999', 'role' => $role,
            ])->assertForbidden()->assertJsonPath('code', 'PROTECTED_EMAIL');
        }

        foreach ([$actor, $otherAdmin, $student] as $target) {
            $this->withBearer($actor)->putJson("/api/users/{$target->id}", ['email' => self::LISTED])
                ->assertForbidden()->assertJsonPath('code', 'PROTECTED_EMAIL');
        }

        $this->assertDatabaseMissing('users', ['email' => self::LISTED]);
        $this->assertDatabaseCount('users', 3);
    }

    public function test_an_account_with_a_protected_address_cannot_be_promoted_through_the_api(): void
    {
        $actor = $this->makeUser('admin');
        $listed = $this->makeUser('student', ['email' => self::LISTED]);
        $other = $this->makeUser('instructor');

        $this->withBearer($actor)->putJson("/api/users/{$listed->id}", ['role' => 'admin'])
            ->assertForbidden()->assertJsonPath('code', 'PROTECTED_EMAIL');
        $this->withBearer($actor)->putJson("/api/users/{$listed->id}/role", ['role' => 'admin'])
            ->assertForbidden()->assertJsonPath('code', 'PROTECTED_EMAIL');
        $this->withBearer($actor)->postJson('/api/users/bulk-role', ['role' => 'admin', 'ids' => [$other->id, $listed->id]])
            ->assertForbidden()->assertJsonPath('code', 'PROTECTED_EMAIL');

        $this->assertSame('student', $listed->fresh()->role);
        // All or nothing: the account processed first was rolled back too.
        $this->assertSame('instructor', $other->fresh()->role);

        // The server command remains the way to grant it, after which the protection applies.
        $this->artisan('app:bootstrap-admin', [
            '--email' => self::LISTED, '--password' => 'operator-secret-1', '--force' => true,
        ])->assertExitCode(0);
        $this->assertTrue($listed->fresh()->isProtectedAdmin());
    }

    public function test_the_last_active_administrator_cannot_be_removed(): void
    {
        $only = $this->makeUser('admin');
        $this->makeUser('admin', ['status' => 'suspended']);
        $student = $this->makeUser();

        $attempts = [
            fn () => $this->putJson("/api/users/{$only->id}", ['role' => 'student']),
            fn () => $this->putJson("/api/users/{$only->id}/role", ['role' => 'instructor']),
            fn () => $this->postJson('/api/users/bulk-role', ['role' => 'student', 'ids' => [$student->id, $only->id]]),
        ];

        foreach ($attempts as $attempt) {
            $this->withBearer($only);
            $attempt()->assertStatus(409)->assertJsonPath('code', 'LAST_ADMIN');
            $this->assertSame('admin', $only->fresh()->role);
        }

        $this->withBearer($only)->deleteJson("/api/users/{$only->id}")->assertStatus(400);
        $this->withBearer($only)->postJson("/api/users/{$only->id}/deactivate", ['reason' => 'Test reason'])->assertStatus(400);
        $this->assertDatabaseHas('users', ['id' => $only->id, 'role' => 'admin', 'status' => 'active']);
    }

    public function test_all_administrators_cannot_be_demoted_in_one_request(): void
    {
        $first = $this->makeUser('admin');
        $second = $this->makeUser('admin');

        $this->withBearer($first)
            ->postJson('/api/users/bulk-role', ['role' => 'student', 'ids' => [$first->id, $second->id]])
            ->assertStatus(409)->assertJsonPath('code', 'LAST_ADMIN');

        $this->assertSame(2, User::where('role', 'admin')->count());
    }

    public function test_an_administrator_can_step_down_while_another_remains(): void
    {
        $leaving = $this->makeUser('admin');
        $this->makeUser('admin');

        $this->withBearer($leaving)->putJson("/api/users/{$leaving->id}/role", ['role' => 'instructor'])->assertOk();

        $this->assertSame('instructor', $leaving->fresh()->role);
    }

    public function test_an_actor_who_lost_the_role_in_the_meantime_cannot_complete_a_change(): void
    {
        $actor = $this->makeUser('admin');
        $this->makeUser('admin');
        // The request is already past the role check when another administrator demotes the actor.
        User::whereKey($actor->id)->update(['role' => 'student']);
        $ran = false;

        try {
            AccountProtection::change($actor, function () use (&$ran) {
                $ran = true;
            });
            $this->fail('The change was accepted.');
        } catch (HttpResponseException $e) {
            $this->assertSame(403, $e->getResponse()->getStatusCode());
        }

        $this->assertFalse($ran);
    }

    public function test_legitimate_administrator_management_still_works(): void
    {
        $this->enableAccountEmails();
        $actor = $this->makeUser('admin');

        $id = $this->withBearer($actor)->postJson('/api/users', [
            'name' => 'Colleague', 'email' => 'colleague@example.com', 'password' => 'password999', 'role' => 'admin',
        ])->assertCreated()->json('id');
        $this->activate($this->activationToken('colleague@example.com'))->assertOk();

        $this->withBearer($actor)->putJson("/api/users/{$id}", ['name' => 'Renamed', 'email' => 'renamed@example.com'])
            ->assertOk()->assertJsonPath('email', 'renamed@example.com');
        $this->withBearer($actor)->postJson("/api/users/{$id}/deactivate", ['reason' => 'Test reason'])->assertOk();
        $this->withBearer($actor)->postJson("/api/users/{$id}/reactivate", ['reason' => 'Test reason'])->assertOk()->assertJsonPath('user.status', 'active');
        $this->withBearer($actor)->putJson("/api/users/{$id}/role", ['role' => 'instructor'])->assertOk();
        $this->withBearer($actor)->putJson("/api/users/{$id}/role", ['role' => 'admin'])->assertStatus(202);
        $this->activate($this->activationToken('renamed@example.com'), 'Another-Admin-Pass-2')->assertOk();
        $this->assertSame('admin', User::find($id)->role);
        $this->withBearer($actor)->deleteJson("/api/users/{$id}")->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $id]);
    }

    public function test_privilege_fields_cannot_be_manipulated(): void
    {
        $actor = $this->makeUser('admin');
        $target = $this->makeUser('student', ['status' => 'suspended', 'has_active_enrollment' => false]);

        foreach (['superadmin', 'Admin', ['admin'], null] as $role) {
            $this->withBearer($actor)->putJson("/api/users/{$target->id}", ['role' => $role])->assertStatus(422);
            $this->withBearer($actor)->putJson("/api/users/{$target->id}/role", ['role' => $role])->assertStatus(422);
        }

        $this->withBearer($actor)->putJson("/api/users/{$target->id}", [
            'name' => 'Edited', 'status' => 'active', 'has_active_enrollment' => true, 'is_admin' => true,
        ])->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $target->id, 'role' => 'student', 'status' => 'suspended', 'has_active_enrollment' => false,
        ]);
    }

    public function test_demotion_takes_effect_on_sessions_that_are_already_open(): void
    {
        $actor = $this->makeUser('admin');
        $demoted = $this->makeUser('admin');
        $token = $demoted->createToken('auth_token')->plainTextToken;

        $this->asGuest()->withToken($token)->getJson('/api/users')->assertOk();
        $this->withBearer($actor)->putJson("/api/users/{$demoted->id}/role", ['role' => 'student'])->assertOk();

        $this->asGuest()->withToken($token)->getJson('/api/users')->assertUnauthorized();
        $this->assertSame(0, $demoted->tokens()->count());
    }

    public function test_a_new_password_ends_an_administrators_other_sessions(): void
    {
        $actor = $this->makeUser('admin');
        $colleague = $this->makeUser('admin');
        $colleague->createToken('auth_token');

        $this->withBearer($actor)->putJson("/api/users/{$colleague->id}", ['password' => 'replacement-1'])->assertOk();
        $this->assertSame(0, $colleague->tokens()->count());

        // Changing one's own password keeps only the session that made the change.
        $stale = $actor->createToken('auth_token')->plainTextToken;
        $current = $actor->createToken('auth_token')->plainTextToken;
        $this->asGuest()->withToken($current)->putJson("/api/users/{$actor->id}", ['password' => 'replacement-2'])
            ->assertOk();

        $this->assertSame(1, $actor->tokens()->count());
        $this->asGuest()->withToken($stale)->getJson('/api/user')->assertUnauthorized();
        $this->asGuest()->withToken($current)->getJson('/api/user')->assertOk();
    }

    public function test_bootstrap_command_ends_sessions_when_it_changes_a_password_or_lifts_a_restriction(): void
    {
        $admin = $this->makeUser('admin', ['email' => 'second@example.com']);
        $admin->createToken('auth_token');
        $run = fn (array $options = []) => $this->artisan(
            'app:bootstrap-admin',
            ['--email' => $admin->email, '--force' => true] + $options,
        )->assertExitCode(0)->run();

        $run();
        $this->assertSame(1, $admin->tokens()->count());

        $run(['--password' => 'operator-secret-1']);
        $this->assertSame(0, $admin->tokens()->count());

        $admin->forceFill(['status' => 'suspended'])->save();
        $admin->createToken('auth_token');
        $run();
        $this->assertSame(0, $admin->tokens()->count());
    }
}
