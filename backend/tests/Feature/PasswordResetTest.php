<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\CapturesMail;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use CapturesMail;
    use CreatesPlatformData;
    use RefreshDatabase;

    private const SENT = 'If an account exists for that address, a password reset link has been sent to it.';

    /** @var list<string> everything written to the application log */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin.protected_emails' => '']);
        $this->enableMail();
        $this->freezeSecond();
        Log::listen(function ($entry) {
            $this->logged[] = $entry->message . ' ' . json_encode($entry->context);
        });
    }

    private function enableMail(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test',
            'mail.from.address' => 'no-reply@example.test',
            'app.frontend_url' => 'https://app.example.test',
        ]);
    }

    private function requestLink(string $email)
    {
        return $this->asGuest()->postJson('/api/password/reset-request', ['email' => $email]);
    }

    private function reset(string $email, string $token, string $password = 'Brand-New-Secret-8')
    {
        return $this->asGuest()->postJson('/api/password/reset', [
            'email' => $email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password,
        ]);
    }

    private function login(User $user, string $password)
    {
        return $this->asGuest()->postJson('/api/login', [
            'email' => $user->email, 'password' => $password, 'login_as' => $user->role,
        ]);
    }

    private function assertPasswordIs(string $password, User $user): void
    {
        $this->assertTrue(Hash::check($password, $user->fresh()->password));
    }

    public function test_the_emailed_link_resets_the_password(): void
    {
        $this->useCapturingTransport();
        $user = $this->makeUser();

        $this->requestLink($user->email)->assertOk()->assertExactJson(['message' => self::SENT]);

        $this->assertCount(1, $this->mailBodies);
        $values = $this->capturedLinkValues();
        $this->assertSame($user->email, $values['email']);
        $this->assertStringContainsString('https://app.example.test/reset-password#', $this->mailBodies[0]);
        // Only a hash of the token is stored.
        $this->assertNotSame($values['token'], DB::table('password_reset_tokens')->value('token'));

        $this->reset($values['email'], $values['token'])->assertOk()->assertJsonMissingPath('token');

        $this->login($user, 'password1')->assertUnauthorized();
        $this->login($user, 'Brand-New-Secret-8')->assertOk()->assertJsonStructure(['token']);
        $this->assertStringNotContainsString($values['token'], implode("\n", $this->logged));
    }

    public function test_the_link_never_follows_the_requests_host(): void
    {
        Notification::fake();
        $user = $this->makeUser();

        $this->asGuest()->postJson(
            'http://attacker.example/api/password/reset-request',
            ['email' => $user->email],
            ['X-Forwarded-Host' => 'attacker.example', 'Origin' => 'https://attacker.example'],
        )->assertOk();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $url = $notification->toMail($user)->actionUrl;
            $this->assertStringStartsWith('https://app.example.test/reset-password#token=', $url);
            $this->assertStringNotContainsString('attacker', $url);
            // Nothing secret is sent to a server when the link is opened.
            $this->assertNull(parse_url($url, PHP_URL_QUERY));

            return true;
        });
    }

    public function test_every_address_gets_the_same_answer_and_only_a_usable_account_gets_mail(): void
    {
        Notification::fake();
        $active = $this->makeUser();
        $suspended = $this->makeUser('student', ['status' => 'suspended']);

        foreach ([$active->email, $suspended->email, 'nobody@example.com'] as $email) {
            $this->requestLink($email)->assertOk()->assertExactJson(['message' => self::SENT]);
        }

        Notification::assertSentToTimes($active, ResetPassword::class, 1);
        Notification::assertNothingSentTo($suspended);
        Notification::assertCount(1);
        $this->assertSame([$active->email], DB::table('password_reset_tokens')->pluck('email')->all());
    }

    public function test_nothing_is_promised_when_mail_cannot_be_delivered(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        Notification::fake();
        $user = $this->makeUser();
        $unusable = [
            'log mailer' => ['mail.default' => 'log'],
            'array mailer' => ['mail.default' => 'array'],
            'smtp without a server' => ['mail.mailers.smtp.host' => null, 'mail.mailers.smtp.url' => null],
            'failover that may log' => ['mail.default' => 'failover', 'mail.mailers.failover.mailers' => ['smtp', 'log']],
            'unknown mailer' => ['mail.default' => 'missing'],
            'no sender' => ['mail.from.address' => ''],
            'no frontend address' => ['app.frontend_url' => ''],
            'frontend address without a scheme' => ['app.frontend_url' => 'app.example.test'],
        ];
        $original = config()->all();

        foreach ($unusable as $description => $settings) {
            config($original);
            config($settings);

            foreach ([$user->email, 'nobody@example.com'] as $email) {
                $this->assertSame(503, $this->requestLink($email)->status(), $description);
            }
        }

        // In production the link must be https.
        config($original);
        config(['app.frontend_url' => 'http://app.example.test']);
        $this->app['env'] = 'production';
        $this->requestLink($user->email)->assertStatus(503)->assertJsonPath('code', 'PASSWORD_RESET_UNAVAILABLE');
        $this->app['env'] = 'testing';

        Notification::assertNothingSent();
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertStringContainsString('Password reset is unavailable', implode("\n", $this->logged));
    }

    public function test_a_delivery_failure_reveals_nothing(): void
    {
        $this->useCapturingTransport(fail: true);
        $user = $this->makeUser();

        $this->requestLink($user->email)->assertOk()->assertExactJson(['message' => self::SENT]);

        $log = implode("\n", $this->logged);
        $this->assertStringContainsString('A password reset email could not be sent.', $log);
        $this->assertStringNotContainsString($this->capturedLinkValues()['token'], $log);
        $this->assertStringNotContainsString($user->email, $log);
    }

    public function test_a_link_works_only_once(): void
    {
        $user = $this->makeUser();
        $token = Password::broker()->createToken($user);

        $this->reset($user->email, $token)->assertOk();
        $this->reset($user->email, $token, 'Another-Secret-99')
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_RESET_LINK');

        $this->assertPasswordIs('Brand-New-Secret-8', $user);
    }

    public function test_a_link_expires_after_an_hour(): void
    {
        $inTime = $this->makeUser();
        $late = $this->makeUser();
        $first = Password::broker()->createToken($inTime);
        $second = Password::broker()->createToken($late);

        $this->travel(59)->minutes();
        $this->reset($inTime->email, $first)->assertOk();

        $this->travel(2)->minutes();
        $this->reset($late->email, $second)->assertStatus(422);
        $this->assertPasswordIs('password1', $late);
    }

    public function test_a_newer_link_replaces_the_earlier_one(): void
    {
        $user = $this->makeUser();
        $older = Password::broker()->createToken($user);
        $newer = Password::broker()->createToken($user);

        $this->reset($user->email, $older)->assertStatus(422);
        $this->reset($user->email, $newer)->assertOk();
    }

    public function test_an_account_change_by_an_administrator_cancels_outstanding_links(): void
    {
        $admin = $this->makeUser('admin');
        $changes = [
            'new password' => fn (User $t) => $this->putJson("/api/users/{$t->id}", ['password' => 'Replacement-Pass-9']),
            'new address' => fn (User $t) => $this->putJson("/api/users/{$t->id}", ['email' => 'moved-' . $t->email]),
            'deactivation' => fn (User $t) => $this->postJson("/api/users/{$t->id}/deactivate", ['reason' => 'Test reason']),
            'deletion' => fn (User $t) => $this->deleteJson("/api/users/{$t->id}"),
        ];

        foreach ($changes as $description => $change) {
            $target = $this->makeUser('instructor');
            Password::broker()->createToken($target);

            $this->withBearer($admin);
            $change($target)->assertOk();

            $this->assertSame(0, DB::table('password_reset_tokens')->count(), $description);
        }

        $unchanged = $this->makeUser();
        $token = Password::broker()->createToken($unchanged);
        $this->withBearer($admin)->putJson("/api/users/{$unchanged->id}", ['name' => 'Renamed'])->assertOk();
        $this->reset($unchanged->email, $token)->assertOk();
    }

    public function test_a_link_cannot_be_used_for_another_account_and_refusals_look_alike(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $token = Password::broker()->createToken($owner);

        $answers = [
            $this->reset($other->email, $token)->assertStatus(422)->json(),
            $this->reset('nobody@example.com', $token)->assertStatus(422)->json(),
            $this->reset($owner->email, 'wrong-token')->assertStatus(422)->json(),
        ];

        $this->assertCount(1, array_unique(array_map('json_encode', $answers)));
        $this->assertPasswordIs('password1', $other);
        $this->assertPasswordIs('password1', $owner);
    }

    public function test_a_weak_password_is_refused_without_using_up_the_link(): void
    {
        $user = $this->makeUser();
        $token = Password::broker()->createToken($user);

        foreach (['short1', 'lettersonly', '123456789'] as $weak) {
            $this->reset($user->email, $token, $weak)->assertStatus(422)->assertJsonValidationErrors('password');
        }
        $this->asGuest()->postJson('/api/password/reset', [
            'email' => $user->email, 'token' => $token,
            'password' => 'Brand-New-Secret-8', 'password_confirmation' => 'different-9',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->reset($user->email, $token)->assertOk();
    }

    public function test_administrators_need_a_stronger_password_and_their_reset_is_recorded(): void
    {
        $admin = $this->makeUser('admin');
        $token = Password::broker()->createToken($admin);

        foreach (['password12', 'ChangeMe-123456'] as $weak) {
            $this->reset($admin->email, $token, $weak)->assertStatus(422)->assertJsonValidationErrors('password');
        }
        $this->assertDatabaseCount('security_audit_logs', 0);

        $this->reset($admin->email, $token)->assertOk();

        $this->assertDatabaseHas('security_audit_logs', [
            'event' => 'admin.password_reset', 'actor_id' => $admin->id, 'subject_id' => $admin->id,
        ]);
        $this->assertSame('admin', $admin->fresh()->role);
    }

    public function test_a_reset_ends_every_session(): void
    {
        $user = $this->makeUser('instructor');
        $tokens = [
            $this->login($user, 'password1')->json('token'),
            $this->login($user, 'password1')->json('token'),
        ];

        $this->reset($user->email, Password::broker()->createToken($user))->assertOk();

        $this->assertSame(0, $user->tokens()->count());
        foreach ($tokens as $token) {
            $this->asGuest()->withToken($token)->getJson('/api/user')->assertUnauthorized();
        }
    }

    public function test_a_reset_changes_the_password_and_nothing_else(): void
    {
        $user = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);

        $this->asGuest()->postJson('/api/password/reset', [
            'email' => $user->email, 'token' => Password::broker()->createToken($user),
            'password' => 'Brand-New-Secret-8', 'password_confirmation' => 'Brand-New-Secret-8',
            'role' => 'admin', 'status' => 'active', 'has_active_enrollment' => true,
        ])->assertOk();

        $fresh = $user->fresh();
        $this->assertSame(['student', 'pending', false], [$fresh->role, $fresh->status, $fresh->has_active_enrollment]);
    }

    public function test_a_restricted_account_cannot_be_reset(): void
    {
        $user = $this->makeUser('student', ['status' => 'suspended']);

        $this->reset($user->email, Password::broker()->createToken($user))
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_RESET_LINK');

        $this->assertPasswordIs('password1', $user);
    }

    public function test_a_reset_lets_a_locked_out_owner_sign_in_at_once(): void
    {
        $user = $this->makeUser();
        for ($i = 0; $i < 5; $i++) {
            $this->login($user, 'wrong-password1')->assertUnauthorized();
        }
        $this->login($user, 'password1')->assertStatus(429);

        $this->reset($user->email, Password::broker()->createToken($user))->assertOk();

        $this->login($user, 'Brand-New-Secret-8')->assertOk();
    }

    public function test_requests_for_one_address_are_limited_however_it_is_written(): void
    {
        Notification::fake();
        $user = $this->makeUser('student', ['email' => 'learner@example.com']);

        foreach (['learner@example.com', 'LEARNER@example.com', 'Learner@Example.Com'] as $email) {
            $this->requestLink($email)->assertOk();
        }
        $this->requestLink('lEARNER@EXAMPLE.COM')->assertStatus(429);
        $this->requestLink('someone-else@example.com')->assertOk();

        $this->travel(16)->minutes();
        $this->requestLink($user->email)->assertOk();
    }

    public function test_requests_from_one_origin_are_limited(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->requestLink("person{$i}@example.com")->assertOk();
        }

        $this->requestLink('person20@example.com')->assertStatus(429);
    }

    public function test_attempts_to_use_a_link_are_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->reset('nobody@example.com', "guess-{$i}")->assertStatus(422);
        }

        $this->reset('nobody@example.com', 'guess-10')->assertStatus(429);
    }

    public function test_input_that_is_not_an_address_is_rejected(): void
    {
        foreach ([[], ['email' => 'not-an-address'], ['email' => ['a@example.com']]] as $body) {
            $this->asGuest()->postJson('/api/password/reset-request', $body)->assertStatus(422);
        }
    }
}
