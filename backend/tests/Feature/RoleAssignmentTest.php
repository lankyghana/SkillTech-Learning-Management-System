<?php

namespace Tests\Feature;

use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Support\RoleGrants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Role assignment and the permissions attached to roles (#31, ADM-05). Rules: docs/RBAC.md,
 * "Role assignment". The protections around administrator accounts (protected, last, invitation)
 * are in AdminProtectionTest and AdminPrivilegeTest; this follows the acceptance criteria.
 */
class RoleAssignmentTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin.protected_emails' => '']);
        $this->admin = $this->makeUser('admin');
    }

    private function entries(string $event): \Illuminate\Database\Eloquent\Collection
    {
        return SecurityAuditLog::query()->where('event', $event)->orderBy('id')->get();
    }

    // ---- Assigning each role --------------------------------------------------------------

    public function test_an_administrator_gives_the_student_and_instructor_roles_in_both_directions(): void
    {
        $user = $this->makeUser('student');

        $this->withBearer($this->admin)->putJson("/api/users/{$user->id}/role", ['role' => 'instructor'])->assertOk()->assertJsonPath('role', 'instructor');
        $this->assertSame('instructor', $user->fresh()->role);

        $this->withBearer($this->admin)->putJson("/api/users/{$user->id}/role", ['role' => 'student'])->assertOk()->assertJsonPath('role', 'student');
        $this->assertSame('student', $user->fresh()->role);
    }

    public function test_the_administrator_role_is_given_by_invitation_and_held_only_once_accepted(): void
    {
        $this->enableAccountEmails();
        $user = $this->makeUser('instructor');

        $this->withBearer($this->admin)->putJson("/api/users/{$user->id}/role", ['role' => 'admin'])
            ->assertStatus(202)->assertJsonPath('code', 'ADMIN_ACTIVATION_REQUIRED');
        $this->assertSame('instructor', $user->fresh()->role, 'Not an administrator yet.');

        $this->activate($this->activationToken($user->email))->assertOk();

        $this->assertSame('admin', $user->fresh()->role);
    }

    public function test_an_administrator_steps_another_administrator_down(): void
    {
        $other = $this->makeUser('admin');

        $this->withBearer($this->admin)->putJson("/api/users/{$other->id}/role", ['role' => 'instructor'])->assertOk();

        $this->assertSame('instructor', $other->fresh()->role);
    }

    public function test_an_unknown_role_is_refused(): void
    {
        $user = $this->makeUser('student');

        $this->withBearer($this->admin)->putJson("/api/users/{$user->id}/role", ['role' => 'superuser'])->assertUnprocessable();
        $this->withBearer($this->admin)->putJson("/api/users/{$user->id}/role", [])->assertUnprocessable();
        $this->assertSame('student', $user->fresh()->role);
    }

    // ---- Beyond the acting administrator's authority --------------------------------------

    public function test_a_student_or_instructor_cannot_give_any_role_to_anyone_including_themselves(): void
    {
        foreach (['student', 'instructor'] as $actorRole) {
            $actor = $this->makeUser($actorRole);
            $other = $this->makeUser('student');

            foreach (['student', 'instructor', 'admin'] as $role) {
                $this->withBearer($actor)->putJson("/api/users/{$actor->id}/role", ['role' => $role])->assertForbidden();
                $this->withBearer($actor)->putJson("/api/users/{$other->id}/role", ['role' => $role])->assertForbidden();
                $this->withBearer($actor)->putJson("/api/users/{$actor->id}", ['role' => $role])->assertForbidden();
                $this->withBearer($actor)->postJson('/api/users/bulk-role', ['role' => $role, 'ids' => [$other->id, $actor->id]])->assertForbidden();
                $this->withBearer($actor)->postJson('/api/users', ['name' => 'X', 'email' => "x-{$actorRole}-{$role}@example.com", 'password' => 'password1', 'role' => $role])->assertForbidden();
            }

            $this->assertSame([$actorRole, 'student'], [$actor->fresh()->role, $other->fresh()->role]);
        }
        $this->assertSame(0, User::query()->where('email', 'like', 'x-%')->count());
    }

    public function test_a_role_outside_the_actors_grants_is_refused_on_every_route_and_changes_nothing(): void
    {
        // The rule is data: an administrator who may not give "instructor" cannot, on any route.
        config(['rbac.role_grants.admin' => ['student']]);
        $user = $this->makeUser('student');

        $this->withBearer($this->admin)->putJson("/api/users/{$user->id}/role", ['role' => 'instructor'])
            ->assertForbidden()->assertJsonPath('code', 'ROLE_GRANT_NOT_ALLOWED');
        $this->withBearer($this->admin)->putJson("/api/users/{$user->id}", ['role' => 'instructor'])
            ->assertForbidden()->assertJsonPath('code', 'ROLE_GRANT_NOT_ALLOWED');
        $this->withBearer($this->admin)->postJson('/api/users/bulk-role', ['role' => 'instructor', 'ids' => [$user->id]])
            ->assertForbidden()->assertJsonPath('code', 'ROLE_GRANT_NOT_ALLOWED');
        $this->withBearer($this->admin)->postJson('/api/users', ['name' => 'N', 'email' => 'n@example.com', 'password' => 'password1', 'role' => 'instructor'])
            ->assertForbidden()->assertJsonPath('code', 'ROLE_GRANT_NOT_ALLOWED');

        $this->assertSame('student', $user->fresh()->role);
        $this->assertSame(0, User::query()->where('email', 'n@example.com')->count());
        $this->assertCount(0, $this->entries('user.role_changed'));
    }

    public function test_a_refused_grant_is_recorded_against_the_administrator_who_tried_it(): void
    {
        config(['rbac.role_grants.admin' => ['student']]);
        $user = $this->makeUser('student');

        $this->withBearer($this->admin)->putJson("/api/users/{$user->id}/role", ['role' => 'instructor'])->assertForbidden();

        $entry = $this->entries('admin.change_refused')->sole();
        $this->assertSame($this->admin->id, (int) $entry->actor_id);
        $this->assertSame('ROLE_GRANT_NOT_ALLOWED', $entry->context['reason']);
        $this->assertSame($user->id, (int) $entry->subject_id);
    }

    public function test_granting_the_role_an_account_already_has_is_not_a_grant(): void
    {
        config(['rbac.role_grants.admin' => []]);
        $user = $this->makeUser('student');

        $this->withBearer($this->admin)->putJson("/api/users/{$user->id}/role", ['role' => 'student'])->assertOk();
        $this->withBearer($this->admin)->putJson("/api/users/{$user->id}", ['role' => 'student', 'name' => 'Renamed'])->assertOk();

        $this->assertCount(0, $this->entries('user.role_changed'));
    }

    // ---- Effect on the next request -------------------------------------------------------

    public function test_a_role_change_gains_and_loses_access_on_the_next_request_with_the_same_token(): void
    {
        $user = $this->makeUser('student');
        $token = $user->createToken('auth_token')->plainTextToken;
        $as = fn () => $this->asGuest()->withToken($token);

        $as()->getJson('/api/student/dashboard')->assertOk();
        $as()->getJson('/api/instructor/dashboard')->assertForbidden();

        $this->withBearer($this->admin)->putJson("/api/users/{$user->id}/role", ['role' => 'instructor'])->assertOk();

        $as()->getJson('/api/instructor/dashboard')->assertOk();
        $as()->getJson('/api/student/dashboard')->assertForbidden();

        $this->withBearer($this->admin)->putJson("/api/users/{$user->id}/role", ['role' => 'student'])->assertOk();

        $as()->getJson('/api/student/dashboard')->assertOk();
        $as()->getJson('/api/instructor/dashboard')->assertForbidden();
    }

    public function test_a_demoted_administrator_loses_the_admin_api_at_once_and_their_sessions_end(): void
    {
        $other = $this->makeUser('admin');
        $token = $other->createToken('auth_token')->plainTextToken;
        $this->asGuest()->withToken($token)->getJson('/api/admin/roles')->assertOk();

        $this->withBearer($this->admin)->putJson("/api/users/{$other->id}/role", ['role' => 'student'])->assertOk();

        $this->asGuest()->withToken($token)->getJson('/api/admin/roles')->assertUnauthorized();
        $this->assertSame(0, $other->tokens()->count());
    }

    public function test_permissions_are_read_on_every_request_so_nothing_is_cached_to_clear(): void
    {
        $student = $this->makeUser('student');
        $token = $student->createToken('auth_token')->plainTextToken;

        $this->asGuest()->withToken($token)->getJson('/api/student/dashboard')->assertOk();
        config(['rbac.permissions' => array_merge(config('rbac.permissions'), ['portal.student' => ['instructor']])]);
        $this->asGuest()->withToken($token)->getJson('/api/student/dashboard')->assertForbidden();
    }

    // ---- Audit ----------------------------------------------------------------------------

    public function test_every_role_change_names_the_acting_administrator_and_the_roles(): void
    {
        $a = $this->makeUser('student');
        $b = $this->makeUser('student');
        $c = $this->makeUser('student');
        $d = $this->makeUser('instructor');

        $this->withBearer($this->admin)->putJson("/api/users/{$a->id}/role", ['role' => 'instructor'])->assertOk();
        $this->withBearer($this->admin)->putJson("/api/users/{$b->id}", ['role' => 'instructor'])->assertOk();
        $this->withBearer($this->admin)->postJson('/api/users/bulk-role', ['role' => 'instructor', 'ids' => [$c->id]])->assertOk();
        $this->withBearer($this->admin)->putJson("/api/users/{$d->id}/role", ['role' => 'student'])->assertOk();

        $entries = $this->entries('user.role_changed');
        $this->assertCount(4, $entries);
        foreach ($entries as $entry) {
            $this->assertSame($this->admin->id, (int) $entry->actor_id);
        }
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $c->id, $d->id], $entries->pluck('subject_id')->map(fn ($id) => (int) $id)->all());
        $demotion = $entries->firstWhere('subject_id', $d->id);
        $this->assertSame(['instructor', 'student'], [$demotion->context['before']['role'], $demotion->context['after']['role']]);
    }

    public function test_demoting_an_administrator_is_recorded_with_the_role_change(): void
    {
        $other = $this->makeUser('admin');

        $this->withBearer($this->admin)->putJson("/api/users/{$other->id}/role", ['role' => 'instructor'])->assertOk();

        $this->assertSame($this->admin->id, (int) $this->entries('user.role_changed')->sole()->actor_id);
        $this->assertSame($this->admin->id, (int) $this->entries('admin.demoted')->sole()->actor_id);
    }

    public function test_the_acceptance_of_an_administrator_invitation_is_recorded(): void
    {
        $this->enableAccountEmails();
        $user = $this->makeUser('instructor');
        $this->withBearer($this->admin)->putJson("/api/users/{$user->id}/role", ['role' => 'admin'])->assertStatus(202);
        $this->activate($this->activationToken($user->email))->assertOk();

        $invited = $this->entries('admin.invited')->sole();
        $this->assertSame($this->admin->id, (int) $invited->actor_id, 'The invitation names the administrator who gave the role.');
        $this->assertSame($user->id, (int) $this->entries('admin.activated')->sole()->actor_id, 'Accepting it is recorded by the new administrator.');
    }

    // ---- Exposing roles and permissions ---------------------------------------------------

    public function test_the_roles_endpoint_shows_each_roles_permissions_grants_and_account_counts(): void
    {
        $this->makeUser('student');
        $this->makeUser('student', ['status' => 'pending']);
        $this->makeUser('instructor');

        $roles = collect($this->withBearer($this->admin)->getJson('/api/admin/roles')->assertOk()->json('data'))->keyBy('role');

        $this->assertSame(['student', 'instructor', 'admin'], $roles->keys()->all(), 'Lowest authority first.');
        $this->assertSame([2, 1], [$roles['student']['users']['total'], $roles['student']['users']['active']]);
        $this->assertSame(1, $roles['instructor']['users']['total']);
        $this->assertSame([], $roles['student']['can_grant']);
        $this->assertSame([], $roles['instructor']['can_grant']);
        $this->assertSame(['student', 'instructor', 'admin'], $roles['admin']['can_grant']);

        // What it says is what the permission middleware enforces.
        foreach (config('rbac.roles') as $role) {
            $held = collect(config('rbac.permissions'))->filter(fn ($allowed) => in_array($role, $allowed, true))->keys()->sort()->values()->all();
            $this->assertSame($held, $roles[$role]['permissions'], $role);
        }
        $this->assertContains('admin.manage', $roles['admin']['permissions']);
        $this->assertNotContains('admin.manage', $roles['instructor']['permissions']);
        $this->assertContains('teaching.manage', $roles['instructor']['permissions']);
        $this->assertContains('quiz.take.self', $roles['student']['permissions']);
    }

    public function test_only_an_administrator_can_read_the_roles(): void
    {
        $this->asGuest()->getJson('/api/admin/roles')->assertUnauthorized();
        $this->withBearer($this->makeUser('student'))->getJson('/api/admin/roles')->assertForbidden();
        $this->withBearer($this->makeUser('instructor'))->getJson('/api/admin/roles')->assertForbidden();
    }

    // ---- The rule itself ------------------------------------------------------------------

    public function test_the_grant_configuration_is_sound(): void
    {
        $roles = config('rbac.roles');
        $rank = config('rbac.role_rank');
        $grants = config('rbac.role_grants');

        $this->assertEqualsCanonicalizing($roles, array_keys($rank), 'Every role has a rank.');
        $this->assertEqualsCanonicalizing($roles, array_keys($grants), 'Every role says what it grants, even if nothing.');
        $this->assertSame(count($rank), count(array_unique($rank)), 'Ranks are distinct.');

        foreach ($grants as $granter => $granted) {
            foreach ($granted as $role) {
                $this->assertContains($role, $roles, "{$granter} grants {$role}, which is not a role.");
                $this->assertLessThanOrEqual($rank[$granter], $rank[$role], "{$granter} may not grant {$role}, which outranks it.");
            }
        }
    }

    public function test_a_grant_to_a_higher_rank_is_ignored_even_if_the_configuration_lists_it(): void
    {
        config(['rbac.role_grants.instructor' => ['student', 'instructor', 'admin']]);

        $this->assertSame(['student', 'instructor'], RoleGrants::grantableBy('instructor'));
        $this->assertFalse(RoleGrants::mayGrant($this->makeUser('instructor'), 'admin'));
    }

    public function test_a_role_that_is_not_configured_grants_nothing(): void
    {
        $this->assertSame([], RoleGrants::grantableBy('visitor'));
    }
}
