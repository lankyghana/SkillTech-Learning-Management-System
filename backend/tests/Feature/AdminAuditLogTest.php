<?php

namespace Tests\Feature;

use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Support\AccountChangeRefused;
use App\Support\AccountProtection;
use App\Support\AuditTrail;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class AdminAuditLogTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const LISTED = 'owner@example.com';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'admin.protected_emails' => self::LISTED,
            'admin.bootstrap' => ['email' => null, 'name' => null, 'password' => null],
        ]);
        $this->enableAccountEmails();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->admin = $this->makeUser('admin');
    }

    /** The single record of this event. */
    private function entry(string $event): SecurityAuditLog
    {
        $entries = SecurityAuditLog::where('event', $event)->get();
        $this->assertCount(1, $entries, "{$event}: " . SecurityAuditLog::pluck('event')->implode(', '));

        return $entries->first();
    }

    private function assertRecorded(string $event, ?User $actor, User $subject, string $source = 'api'): SecurityAuditLog
    {
        $entry = $this->entry($event);

        $this->assertSame(
            [$actor?->id, $actor?->email, $subject->id, $source],
            [$entry->actor_id, $entry->actor_email, $entry->subject_id, $entry->source],
            $event,
        );
        $this->assertNotNull($entry->created_at);
        $this->assertSame($source === 'api' ? '127.0.0.1' : null, $entry->ip_address);

        return $entry;
    }

    public function test_the_life_of_an_administrator_account_is_recorded(): void
    {
        $this->withBearer($this->admin)->postJson('/api/users', [
            'name' => 'New', 'email' => 'new-admin@example.com', 'role' => 'admin',
        ])->assertCreated();
        $target = User::where('email', 'new-admin@example.com')->firstOrFail();
        $this->assertRecorded('admin.invited', $this->admin, $target);

        $this->activate($this->activationToken($target->email))->assertOk();
        // The invited person acts, on the authority of the inviter.
        $this->assertSame($this->admin->id, $this->assertRecorded('admin.activated', $target, $target)->context['invited_by']);

        $url = "/api/users/{$target->id}";
        $this->withBearer($this->admin)->putJson($url, ['email' => 'renamed@example.com'])->assertOk();
        $context = $this->assertRecorded('admin.email_changed', $this->admin, $target)->context;
        $this->assertSame(['new-admin@example.com', 'renamed@example.com'], [$context['from'], $context['to']]);

        $this->withBearer($this->admin)->putJson($url, ['password' => 'Replacement-Pass-9'])->assertOk();
        $this->assertRecorded('admin.password_changed', $this->admin, $target->fresh());

        $this->withBearer($this->admin)->postJson("{$url}/deactivate", ['reason' => 'Test reason'])->assertOk();
        $this->assertRecorded('admin.deactivated', $this->admin, $target->fresh());

        $this->withBearer($this->admin)->postJson("{$url}/reactivate", ['reason' => 'Test reason'])->assertOk();
        $this->assertRecorded('admin.reactivated', $this->admin, $target->fresh());

        $this->withBearer($this->admin)->putJson("{$url}/role", ['role' => 'instructor'])->assertOk();
        $context = $this->assertRecorded('admin.demoted', $this->admin, $target->fresh())->context;
        $this->assertSame(['admin', 'instructor'], [$context['from'], $context['to']]);
    }

    public function test_demotion_is_recorded_from_every_route(): void
    {
        $demotions = [
            fn (User $t) => $this->putJson("/api/users/{$t->id}", ['role' => 'student']),
            fn (User $t) => $this->putJson("/api/users/{$t->id}/role", ['role' => 'student']),
            fn (User $t) => $this->postJson('/api/users/bulk-role', ['role' => 'student', 'ids' => [$t->id]]),
        ];

        foreach ($demotions as $demote) {
            $target = $this->makeUser('admin');
            $this->withBearer($this->admin);

            $demote($target)->assertOk();

            $this->assertSame(1, SecurityAuditLog::where(['event' => 'admin.demoted', 'subject_id' => $target->id])->count());
        }
    }

    public function test_deleting_an_administrator_leaves_the_history(): void
    {
        $target = $this->makeUser('admin');

        $this->withBearer($this->admin)->deleteJson("/api/users/{$target->id}")->assertOk();

        $this->assertSame($target->email, $this->assertRecorded('admin.deleted', $this->admin, $target)->subject_email);
    }

    public function test_changes_to_ordinary_accounts_are_not_recorded_as_administrator_events(): void
    {
        $student = $this->makeUser();
        $url = "/api/users/{$student->id}";

        $this->withBearer($this->admin)->putJson($url, ['email' => 'new@example.com', 'password' => 'password2'])->assertOk();
        $this->withBearer($this->admin)->postJson("{$url}/deactivate", ['reason' => 'Test reason'])->assertOk();
        $this->withBearer($this->admin)->postJson("{$url}/reactivate", ['reason' => 'Test reason'])->assertOk();
        $this->withBearer($this->admin)->deleteJson($url)->assertOk();

        // Phase 3 records these changes as `user.*` events (see AuditLogReaderTest), in the order they
        // happened and nothing else. What this test protects is that they are never mistaken for
        // events about administrator accounts, and that no other change is recorded for them.
        $this->assertSame(0, SecurityAuditLog::where('event', 'like', 'admin.%')->count());
        $this->assertSame(
            ['user.updated', 'user.deactivated', 'user.reactivated', 'user.deleted'],
            SecurityAuditLog::query()->orderBy('id')->pluck('event')->all(),
        );
    }

    public function test_invitations_that_are_withdrawn_refused_or_undelivered_are_recorded(): void
    {
        $target = $this->makeUser();
        $this->withBearer($this->admin)->putJson("/api/users/{$target->id}/role", ['role' => 'admin'])->assertStatus(202);
        $this->withBearer($this->admin)->deleteJson("/api/users/{$target->id}/admin-invitation")->assertOk();
        $this->assertRecorded('admin.invitation_revoked', $this->admin, $target);

        $this->activate($this->activationToken($target->email))->assertStatus(422);
        $entry = $this->entry('admin.activation_refused');
        $this->assertSame([null, '127.0.0.1'], [$entry->actor_id, $entry->ip_address]);
    }

    public function test_refused_management_attempts_are_recorded(): void
    {
        $student = $this->makeUser();
        $this->withBearer($student)->postJson('/api/users/bulk-role', ['role' => 'admin', 'ids' => [$student->id]])
            ->assertForbidden();

        $entry = $this->entry('admin.access_refused');
        $this->assertSame($student->id, $entry->actor_id);
        $this->assertSame(
            ['student', 'POST', 'api/users/bulk-role'],
            [$entry->context['actor_role'], $entry->context['method'], $entry->context['path']],
        );

        $listed = $this->makeUser('admin', ['email' => self::LISTED]);
        $this->withBearer($this->admin)->deleteJson("/api/users/{$listed->id}")->assertForbidden();
        $entry = $this->entry('admin.change_refused');
        $this->assertSame(
            [$this->admin->id, $listed->id, 'PROTECTED_ADMIN'],
            [$entry->actor_id, $entry->subject_id, $entry->context['reason']],
        );
    }

    public function test_each_kind_of_refusal_is_recorded_with_its_reason(): void
    {
        $listed = $this->makeUser('admin', ['email' => self::LISTED]);
        $this->withBearer($this->admin)->putJson("/api/users/{$listed->id}/role", ['role' => 'student'])->assertOk();

        $this->withBearer($this->admin)->putJson("/api/users/{$listed->id}", ['password' => 'Replacement-Pass-9'])
            ->assertForbidden();

        $listed->delete();
        $this->withBearer($this->admin)->postJson('/api/users', [
            'name' => 'Claim', 'email' => self::LISTED, 'role' => 'admin',
        ])->assertForbidden();

        // The only administrator cannot give up the role.
        $this->withBearer($this->admin)->putJson("/api/users/{$this->admin->id}/role", ['role' => 'student'])
            ->assertStatus(409);

        $reasons = SecurityAuditLog::where('event', 'admin.change_refused')->orderBy('id')->get()
            ->map(fn (SecurityAuditLog $entry) => $entry->context['reason'])->all();

        $this->assertSame(['PROTECTED_ADMIN', 'PROTECTED_ADMIN', 'PROTECTED_EMAIL', 'LAST_ADMIN'], $reasons);
        // The refused change was rolled back, along with anything it had recorded.
        $this->assertSame(0, SecurityAuditLog::where('event', 'admin.demoted')->count());
        $this->assertSame('admin', $this->admin->fresh()->role);
    }

    public function test_a_change_attempted_by_someone_who_is_no_longer_an_administrator_is_refused_and_recorded(): void
    {
        $former = $this->makeUser('instructor');

        try {
            AccountProtection::change($former, fn () => $this->fail('The change must not run.'));
            $this->fail('The change was accepted.');
        } catch (AccountChangeRefused) {
        }

        $this->assertSame('NOT_AN_ADMIN', $this->entry('admin.change_refused')->context['reason']);
    }

    public function test_server_side_administrator_changes_are_recorded(): void
    {
        $this->artisan('app:bootstrap-admin', ['--email' => 'cli@example.com', '--password' => 'operator-secret-1'])
            ->assertExitCode(0)->run();
        $created = User::where('email', 'cli@example.com')->firstOrFail();
        $this->assertRecorded('admin.created', null, $created, 'console');

        $student = $this->makeUser();
        $this->artisan('app:bootstrap-admin', [
            '--email' => $student->email, '--password' => 'operator-secret-2', '--force' => true,
        ])->assertExitCode(0)->run();
        $this->assertRecorded('admin.promoted', null, $student, 'console');

        $suspended = $this->makeUser('admin', ['status' => 'suspended']);
        $this->artisan('app:bootstrap-admin', [
            '--email' => $suspended->email, '--password' => 'operator-secret-3', '--force' => true,
        ])->assertExitCode(0)->run();
        $this->assertRecorded('admin.password_changed', null, $suspended, 'console');
        $this->assertRecorded('admin.reactivated', null, $suspended, 'console');
    }

    public function test_a_seeded_administrator_is_recorded(): void
    {
        config(['admin.bootstrap' => ['email' => 'seeded@example.com', 'name' => 'Seeded', 'password' => 'operator-secret-1']]);

        $this->seed(AdminUserSeeder::class);

        $this->assertRecorded('admin.created', null, User::where('email', 'seeded@example.com')->firstOrFail(), 'seeder');
    }

    public function test_no_password_token_or_hash_is_recorded(): void
    {
        $secrets = ['Replacement-Pass-9', 'Fresh-Admin-Pass-1', 'Brand-New-Secret-8', 'operator-secret-1', 'password1'];
        $target = $this->makeUser();

        $this->withBearer($this->admin)->putJson("/api/users/{$target->id}/role", ['role' => 'admin'])->assertStatus(202);
        $secrets[] = $invitation = $this->activationToken($target->email);
        $secrets[] = hash('sha256', $invitation);
        $this->activate($invitation)->assertOk();
        $this->activate($invitation)->assertStatus(422);
        $this->withBearer($this->admin)->putJson("/api/users/{$target->id}", ['password' => 'Replacement-Pass-9'])->assertOk();

        $secrets[] = $reset = Password::broker()->createToken($target->fresh());
        $this->asGuest()->postJson('/api/password/reset', [
            'email' => $target->email, 'token' => $reset,
            'password' => 'Brand-New-Secret-8', 'password_confirmation' => 'Brand-New-Secret-8',
        ])->assertOk();
        $this->artisan('app:bootstrap-admin', ['--email' => 'cli@example.com', '--password' => 'operator-secret-1'])
            ->assertExitCode(0)->run();
        $secrets[] = $bearer = $this->admin->createToken('auth_token')->plainTextToken;
        $secrets[] = explode('|', $bearer)[1];
        $secrets = array_merge($secrets, User::pluck('password')->all());

        $history = json_encode(SecurityAuditLog::all()->toArray(), JSON_UNESCAPED_SLASHES);

        $this->assertGreaterThanOrEqual(5, SecurityAuditLog::count());
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $history);
        }
    }

    public function test_context_named_like_a_credential_is_dropped(): void
    {
        AuditTrail::record('test.event', $this->admin, null, [
            'password' => 'x', 'new_password' => 'x', 'reset_token' => 'x', 'client_secret' => 'x',
            'Authorization' => 'x', 'signature' => 'x', 'reason' => 'kept',
        ]);

        $this->assertSame(['reason' => 'kept'], $this->entry('test.event')->context);
    }

    public function test_records_cannot_be_changed_or_deleted_through_the_application(): void
    {
        AuditTrail::record('test.event', $this->admin, null);
        $entry = $this->entry('test.event');

        foreach ([fn () => $entry->update(['event' => 'edited']), fn () => $entry->delete()] as $tamper) {
            try {
                $tamper();
                $this->fail('The record was altered.');
            } catch (LogicException $e) {
                $this->assertSame('Audit records cannot be changed or deleted.', $e->getMessage());
            }
        }

        $this->entry('test.event');
        // Phase 3 added read-only audit endpoints (see AuditLogReaderTest). What this protects is that no route
        // can change or remove the history, so every route that reaches it may only read.
        $tampering = collect(Route::getRoutes())
            ->filter(fn ($route) => str_contains($route->uri(), 'audit'))
            ->flatMap(fn ($route) => collect($route->methods())
                ->reject(fn (string $method) => in_array($method, ['GET', 'HEAD'], true))
                ->map(fn (string $method) => "{$method} /{$route->uri()}"));
        $this->assertCount(0, $tampering, 'No route may change or remove the audit history: ' . $tampering->implode(', '));
    }

    public function test_an_administrator_change_is_not_kept_without_its_record(): void
    {
        $target = $this->makeUser('admin');
        $target->createToken('auth_token');
        Schema::drop('security_audit_logs');

        $this->withBearer($this->admin)->putJson("/api/users/{$target->id}/role", ['role' => 'student'])
            ->assertStatus(500);

        $this->assertSame('admin', $target->fresh()->role);
        $this->assertSame(1, $target->tokens()->count());
    }

    public function test_a_refusal_still_applies_when_it_cannot_be_recorded(): void
    {
        $student = $this->makeUser();
        $listed = $this->makeUser('admin', ['email' => self::LISTED]);
        Schema::drop('security_audit_logs');

        $this->withBearer($student)->getJson('/api/users')->assertForbidden();
        $this->withBearer($this->admin)->deleteJson("/api/users/{$listed->id}")->assertForbidden();

        $this->assertNotNull($listed->fresh());
    }
}
