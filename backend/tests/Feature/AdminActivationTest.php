<?php

namespace Tests\Feature;

use App\Mail\AdminActivation;
use App\Models\AdminInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\CapturesMail;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class AdminActivationTest extends TestCase
{
    use CapturesMail;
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
        // Rate limits have their own test below.
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->admin = $this->makeUser('admin');
    }

    private function invite(User $target, ?User $inviter = null): string
    {
        $this->withBearer($inviter ?? $this->admin)
            ->putJson("/api/users/{$target->id}/role", ['role' => 'admin'])
            ->assertStatus(202);

        return $this->activationToken($target->email);
    }

    private function assertRefused(string $token, User $target, string $role = 'student'): void
    {
        $this->activate($token)->assertStatus(422)->assertJsonPath('code', 'INVALID_ACTIVATION');
        $this->assertSame($role, $target->fresh()?->role);
    }

    private function login(User $user, string $password, string $as = 'admin')
    {
        return $this->asGuest()->postJson('/api/login', ['email' => $user->email, 'password' => $password, 'login_as' => $as]);
    }

    public function test_promoting_an_existing_account_only_sends_an_invitation(): void
    {
        $target = $this->makeUser('instructor');
        $before = $target->fresh()->password;

        $this->withBearer($this->admin)->putJson("/api/users/{$target->id}/role", ['role' => 'admin'])
            ->assertStatus(202)
            ->assertJsonPath('code', 'ADMIN_ACTIVATION_REQUIRED')
            ->assertJsonPath('role', 'instructor')
            ->assertJsonStructure(['admin_invitation' => ['status', 'expires_at']]);

        $this->assertSame(['instructor', $before], [$target->fresh()->role, $target->fresh()->password]);
        Mail::assertSent(AdminActivation::class, 1);
        Mail::assertNothingQueued();

        $token = $this->activationToken($target->email);
        $mail = Mail::sent(AdminActivation::class)->first();
        $this->assertStringStartsWith('https://app.example.test/activate-admin#token=', $mail->activationUrl);
        $this->assertStringContainsString(e($mail->activationUrl), $mail->render());
        // Only a hash of the link is stored.
        $stored = (array) DB::table('admin_invitations')->first();
        $this->assertSame(hash('sha256', $token), $stored['token_hash']);
        $this->assertNotContains($token, $stored);
        $this->assertStringNotContainsString($token, json_encode(DB::table('security_audit_logs')->get()));
    }

    public function test_the_role_is_granted_only_after_a_new_password_is_set(): void
    {
        $target = $this->makeUser('instructor');
        $token = $this->invite($target);

        $this->login($target, 'password1')->assertForbidden()->assertJsonPath('code', 'ROLE_MISMATCH');

        $this->activate($token)->assertOk()->assertJsonMissingPath('token');

        $fresh = $target->fresh();
        $this->assertSame(['admin', 'active'], [$fresh->role, $fresh->status]);
        $this->assertNotNull($fresh->email_verified_at);
        $this->login($target, 'password1')->assertUnauthorized();
        $this->login($target, 'Fresh-Admin-Pass-1')->assertOk()->assertJsonStructure(['token']);
    }

    public function test_whoever_registered_the_address_first_gains_nothing(): void
    {
        $this->asGuest()->postJson('/api/register', [
            'name' => 'Squatter', 'email' => 'colleague@example.com', 'phone' => '+233000000000', 'password' => 'squatter-pass1',
        ])->assertCreated();
        $account = User::where('email', 'colleague@example.com')->firstOrFail();
        $squatterSession = $account->createToken('auth_token')->plainTextToken;

        $ownersToken = $this->invite($account);

        // The squatter knows the password but never sees the email.
        $this->login($account, 'squatter-pass1')->assertForbidden();
        $this->assertRefused(str_repeat('a', 64), $account);

        $this->activate($ownersToken)->assertOk();

        $this->login($account, 'squatter-pass1')->assertUnauthorized();
        $this->asGuest()->withToken($squatterSession)->getJson('/api/users')->assertUnauthorized();
    }

    public function test_activation_requires_the_exact_link(): void
    {
        $target = $this->makeUser();
        $token = $this->invite($target);

        foreach ([str_repeat('b', 64), hash('sha256', $token), substr($token, 0, -1), $token . 'x'] as $wrong) {
            $this->assertRefused($wrong, $target);
        }
        $this->asGuest()->postJson('/api/admin-invitations/accept', [])->assertStatus(422);

        $this->activate($token)->assertOk();
    }

    public function test_an_expired_link_does_not_work(): void
    {
        $inTime = $this->makeUser();
        $late = $this->makeUser();
        $first = $this->invite($inTime);
        $second = $this->invite($late);

        $this->travel(24 * 60 - 1)->minutes();
        $this->activate($first)->assertOk();

        $this->travel(2)->minutes();
        $this->assertRefused($second, $late);
    }

    public function test_a_link_works_only_once(): void
    {
        $target = $this->makeUser();
        $token = $this->invite($target);

        $this->activate($token)->assertOk();
        $this->activate($token, 'Second-Admin-Pass-2')->assertStatus(422)->assertJsonPath('code', 'INVALID_ACTIVATION');
        $this->assertTrue(Hash::check('Fresh-Admin-Pass-1', $target->fresh()->password));

        // Nor does it restore the role after a demotion.
        $this->withBearer($this->admin)->putJson("/api/users/{$target->id}/role", ['role' => 'student'])->assertOk();
        $this->assertRefused($token, $target);
    }

    public function test_a_newer_invitation_replaces_the_earlier_one(): void
    {
        $target = $this->makeUser();
        $older = $this->invite($target);
        $newer = $this->invite($target);

        $this->assertRefused($older, $target);
        $this->activate($newer)->assertOk();
    }

    public function test_links_stop_working_when_the_circumstances_change(): void
    {
        $changes = [
            'cancelled' => fn (User $t) => $this->withBearer($this->admin)
                ->deleteJson("/api/users/{$t->id}/admin-invitation")->assertOk()->assertJsonPath('revoked', 1),
            'another role chosen' => fn (User $t) => $this->withBearer($this->admin)
                ->putJson("/api/users/{$t->id}/role", ['role' => 'student'])->assertOk(),
            'deactivated, then reactivated' => function (User $t) {
                $this->withBearer($this->admin)->postJson("/api/users/{$t->id}/deactivate", ['reason' => 'Test reason'])->assertOk();
                $this->withBearer($this->admin)->postJson("/api/users/{$t->id}/reactivate", ['reason' => 'Test reason'])->assertOk();
            },
            'address changed' => fn (User $t) => $this->withBearer($this->admin)
                ->putJson("/api/users/{$t->id}", ['email' => 'moved-' . $t->email])->assertOk(),
            'address changed on the server' => fn (User $t) => $t->forceFill(['email' => 'direct-' . $t->email])->save(),
            'restricted on the server' => fn (User $t) => $t->forceFill(['status' => 'suspended'])->save(),
            'address added to the protected list' => fn (User $t) => config(['admin.protected_emails' => $t->email]),
        ];

        foreach ($changes as $description => $change) {
            $target = $this->makeUser();
            $token = $this->invite($target);

            $change($target);

            $this->activate($token)->assertStatus(422);
            $this->assertSame('student', $target->fresh()->role, $description);
        }
    }

    public function test_a_link_dies_with_the_authority_of_the_person_who_sent_it(): void
    {
        $changes = [
            'demoted' => fn (User $i) => $this->withBearer($this->admin)
                ->putJson("/api/users/{$i->id}/role", ['role' => 'instructor'])->assertOk(),
            'deactivated' => fn (User $i) => $this->withBearer($this->admin)
                ->postJson("/api/users/{$i->id}/deactivate", ['reason' => 'Test reason'])->assertOk(),
            'deleted' => fn (User $i) => $this->withBearer($this->admin)->deleteJson("/api/users/{$i->id}")->assertOk(),
        ];

        foreach ($changes as $description => $change) {
            $inviter = $this->makeUser('admin');
            $target = $this->makeUser();
            $token = $this->invite($target, $inviter);

            $change($inviter);

            $this->activate($token)->assertStatus(422);
            $this->assertSame('student', $target->fresh()->role, $description);
        }
    }

    public function test_only_administrators_can_invite_or_withdraw(): void
    {
        $target = $this->makeUser();
        $requests = [
            ['postJson', '/api/users', ['name' => 'N', 'email' => 'n@example.com', 'role' => 'admin']],
            ['putJson', "/api/users/{$target->id}", ['role' => 'admin']],
            ['putJson', "/api/users/{$target->id}/role", ['role' => 'admin']],
            ['postJson', '/api/users/bulk-role', ['role' => 'admin', 'ids' => [$target->id]]],
            ['deleteJson', "/api/users/{$target->id}/admin-invitation", []],
        ];

        foreach ($requests as [$method, $url, $body]) {
            $this->asGuest()->{$method}($url, $body)->assertUnauthorized();
            foreach ([$target, $this->makeUser('instructor')] as $actor) {
                $this->withBearer($actor)->{$method}($url, $body)->assertForbidden();
            }
        }

        $this->assertSame(0, AdminInvitation::count());
        Mail::assertNothingSent();
    }

    public function test_a_restricted_account_cannot_be_invited(): void
    {
        $target = $this->makeUser('student', ['status' => 'suspended']);

        $this->withBearer($this->admin)->putJson("/api/users/{$target->id}/role", ['role' => 'admin'])
            ->assertStatus(409)->assertJsonPath('code', 'ACCOUNT_RESTRICTED');

        Mail::assertNothingSent();
    }

    public function test_bulk_promotion_invites_each_account(): void
    {
        $targets = [$this->makeUser(), $this->makeUser('instructor')];

        $this->withBearer($this->admin)
            ->postJson('/api/users/bulk-role', ['role' => 'admin', 'ids' => array_column($targets, 'id')])
            ->assertStatus(202)->assertJsonPath('invited', 2)->assertJsonPath('updated', 0);

        $this->assertSame(1, User::where('role', 'admin')->count());
        Mail::assertSent(AdminActivation::class, 2);
    }

    public function test_the_new_password_must_be_strong_and_unused_and_a_refusal_keeps_the_link(): void
    {
        $target = $this->makeUser('student', ['password' => 'Current-Secret-77']);
        $token = $this->invite($target);

        foreach (['short-1A', 'ChangeMe-123456', 'aaaaaaaaaaaaaaaa', $target->email, 'Current-Secret-77'] as $refused) {
            $this->activate($token, $refused)->assertStatus(422)->assertJsonValidationErrors('password');
        }
        $this->asGuest()->postJson('/api/admin-invitations/accept', [
            'token' => $token, 'password' => 'Fresh-Admin-Pass-1', 'password_confirmation' => 'different-value',
        ])->assertStatus(422);
        $this->assertSame('student', $target->fresh()->role);

        $this->activate($token)->assertOk();
    }

    public function test_activation_ends_sessions_and_outstanding_reset_links(): void
    {
        $target = $this->makeUser('instructor');
        $target->createToken('auth_token');
        $target->createToken('auth_token');
        $reset = Password::broker()->createToken($target);
        $token = $this->invite($target);

        $this->activate($token)->assertOk();

        $this->assertSame(0, $target->tokens()->count());
        $this->assertFalse(Password::broker()->tokenExists($target->fresh(), $reset));
    }

    public function test_nothing_changes_when_the_link_cannot_be_delivered(): void
    {
        config(['mail.default' => 'log']);
        $target = $this->makeUser();
        $users = User::count();
        $requests = [
            ['postJson', '/api/users', ['name' => 'N', 'email' => 'n@example.com', 'role' => 'admin']],
            ['putJson', "/api/users/{$target->id}", ['role' => 'admin', 'name' => 'Edited']],
            ['putJson', "/api/users/{$target->id}/role", ['role' => 'admin']],
            ['postJson', '/api/users/bulk-role', ['role' => 'admin', 'ids' => [$target->id]]],
        ];

        foreach ($requests as [$method, $url, $body]) {
            $this->withBearer($this->admin)->{$method}($url, $body)
                ->assertStatus(503)->assertJsonPath('code', 'MAIL_UNAVAILABLE');
        }

        $this->assertSame($users, User::count());
        $this->assertSame(['student', 'Student'], [$target->fresh()->role, $target->fresh()->name]);
        $this->assertSame(0, AdminInvitation::count());
    }

    public function test_a_failed_send_grants_nothing_and_withdraws_the_link(): void
    {
        $this->useCapturingTransport(fail: true);
        $target = $this->makeUser();

        $this->withBearer($this->admin)->putJson("/api/users/{$target->id}/role", ['role' => 'admin'])
            ->assertStatus(502)->assertJsonPath('code', 'INVITATION_NOT_SENT');

        $this->assertSame('student', $target->fresh()->role);
        $this->assertNotNull(AdminInvitation::sole()->revoked_at);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'admin.invitation_not_delivered', 'subject_id' => $target->id]);
        $this->assertRefused($this->capturedLinkValues()['token'], $target);
    }

    public function test_the_server_command_remains_the_direct_route(): void
    {
        $this->artisan('app:bootstrap-admin', ['--email' => 'new@example.com', '--password' => 'operator-secret-1'])
            ->assertExitCode(0)->run();
        $this->assertSame('admin', User::where('email', 'new@example.com')->value('role'));

        $target = $this->makeUser('student', ['password' => 'registered-pass-1']);
        $token = $this->invite($target);
        $options = ['--email' => $target->email, '--force' => true];

        // Promotion may not keep the password the account already has.
        $this->artisan('app:bootstrap-admin', $options + ['--password' => 'registered-pass-1'])->assertExitCode(1)->run();
        $this->assertSame('student', $target->fresh()->role);

        $this->artisan('app:bootstrap-admin', $options + ['--password' => 'operator-secret-2'])->assertExitCode(0)->run();
        $this->assertSame('admin', $target->fresh()->role);
        $this->assertNotNull(AdminInvitation::sole()->revoked_at);
        $this->activate($token)->assertStatus(422);
    }

    public function test_activation_attempts_are_rate_limited(): void
    {
        $this->withMiddleware(ThrottleRequests::class);

        for ($i = 0; $i < 10; $i++) {
            $this->activate(str_repeat('c', 64))->assertStatus(422);
        }

        $this->activate(str_repeat('c', 64))->assertStatus(429);
    }
}
