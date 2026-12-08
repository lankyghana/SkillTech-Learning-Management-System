<?php

namespace Tests\Feature;

use App\Mail\VerifyEmailAddress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const SEND = '/api/email/verification-notification';

    private const VERIFY = '/api/email/verify';

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableAccountEmails();
    }

    private function unverified(string $role = 'student', array $overrides = []): User
    {
        $user = $this->makeUser($role, $overrides);
        $this->assertNull($user->email_verified_at);

        return $user;
    }

    /** The email and token carried by the newest verification message to this address. */
    private function linkFor(string $email): array
    {
        $mail = Mail::sent(VerifyEmailAddress::class, fn (VerifyEmailAddress $mail) => $mail->hasTo($email))->last();
        $this->assertNotNull($mail, "No verification email was sent to {$email}.");
        $this->assertStringStartsWith('https://app.example.test/verify-email#', $mail->verificationUrl);
        parse_str((string) parse_url($mail->verificationUrl, PHP_URL_FRAGMENT), $values);

        return ['email' => $values['email'], 'token' => $values['token']];
    }

    private function sendAsOwner(User $user): array
    {
        $this->withBearer($user)->postJson(self::SEND)->assertOk()->assertJsonPath('code', 'VERIFICATION_SENT');

        return $this->linkFor($user->email);
    }

    private function register(string $email = 'new@example.com')
    {
        return $this->asGuest()->postJson('/api/register', [
            'full_name' => 'New Student', 'email' => $email, 'phone' => '0240000000', 'password' => 'password1', 'role' => 'admin',
        ]);
    }

    public function test_a_new_registration_is_emailed_a_link_that_verifies_the_address_and_nothing_else(): void
    {
        $this->register()->assertCreated()->assertJsonPath('email_verification', 'requested');

        $link = $this->linkFor('new@example.com');
        $user = User::where('email', 'new@example.com')->sole();
        $before = $user->only(['role', 'status', 'has_active_enrollment', 'password']);
        $this->assertNotSame($link['token'], DB::table('email_verification_tokens')->value('token'), 'Only a hash is stored.');

        $this->asGuest()->postJson(self::VERIFY, $link)->assertOk()->assertJsonPath('code', 'EMAIL_VERIFIED')->assertJsonMissingPath('token');

        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame($before, $user->only(['role', 'status', 'has_active_enrollment', 'password']));
        $this->assertSame('student', $user->role);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_verifying_leaves_every_role_as_it_was(): void
    {
        foreach (['instructor', 'admin'] as $role) {
            $user = $this->unverified($role);
            $before = $user->only(['role', 'status', 'has_active_enrollment', 'password']);

            $this->asGuest()->postJson(self::VERIFY, $this->sendAsOwner($user))->assertOk();

            $this->assertNotNull($user->fresh()->email_verified_at);
            $this->assertSame($before, $user->fresh()->only(['role', 'status', 'has_active_enrollment', 'password']));
        }
    }

    public function test_a_link_works_once(): void
    {
        $link = $this->sendAsOwner($this->unverified());

        $this->asGuest()->postJson(self::VERIFY, $link)->assertOk();
        $this->asGuest()->postJson(self::VERIFY, $link)->assertStatus(422)->assertJsonPath('code', 'INVALID_VERIFICATION_LINK');
        $this->assertDatabaseCount('email_verification_tokens', 0);
    }

    public function test_a_wrong_token_or_another_accounts_token_is_refused(): void
    {
        $user = $this->unverified();
        $other = $this->unverified();
        $link = $this->sendAsOwner($user);

        $this->asGuest()->postJson(self::VERIFY, ['email' => $user->email, 'token' => 'wrong'])->assertStatus(422);
        $this->asGuest()->postJson(self::VERIFY, ['email' => $other->email, 'token' => $link['token']])->assertStatus(422);
        $this->asGuest()->postJson(self::VERIFY, ['email' => 'nobody@example.com', 'token' => $link['token']])->assertStatus(422);

        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertNull($other->fresh()->email_verified_at);
    }

    public function test_an_expired_link_is_refused(): void
    {
        $user = $this->unverified();
        $link = $this->sendAsOwner($user);

        $this->travel((int) config('auth.passwords.email_verification.expire') + 1)->minutes();

        $this->asGuest()->postJson(self::VERIFY, $link)->assertStatus(422)->assertJsonPath('code', 'INVALID_VERIFICATION_LINK');
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_a_newer_link_replaces_the_older_one(): void
    {
        $user = $this->unverified();
        $first = $this->sendAsOwner($user);
        $second = $this->sendAsOwner($user);

        $this->asGuest()->postJson(self::VERIFY, $first)->assertStatus(422);
        $this->asGuest()->postJson(self::VERIFY, $second)->assertOk();
    }

    public function test_a_guest_can_ask_again_and_is_told_nothing_about_the_account(): void
    {
        $user = $this->unverified();
        $verified = $this->makeUser();
        $verified->forceFill(['email_verified_at' => now()])->save();
        $closed = $this->unverified('student', ['status' => 'suspended']);

        $answers = [];
        foreach ([$user->email, $verified->email, $closed->email, 'nobody@example.com'] as $email) {
            $answers[] = $this->asGuest()->postJson(self::SEND, ['email' => $email])->assertOk()->json();
        }

        $this->assertCount(1, array_unique($answers, SORT_REGULAR));
        Mail::assertSent(VerifyEmailAddress::class, 1);
        $this->asGuest()->postJson(self::VERIFY, $this->linkFor($user->email))->assertOk();
    }

    public function test_asking_again_is_rate_limited_for_guests_and_owners(): void
    {
        $user = $this->unverified();

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->asGuest()->postJson(self::SEND, ['email' => $user->email])->assertOk();
        }
        $this->asGuest()->postJson(self::SEND, ['email' => strtoupper($user->email)])->assertStatus(429);

        $owner = $this->unverified();
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->withBearer($owner)->postJson(self::SEND)->assertOk();
        }
        $this->withBearer($owner)->postJson(self::SEND)->assertStatus(429);

        Mail::assertSent(VerifyEmailAddress::class, 6);
    }

    public function test_a_verified_account_is_not_emailed_again(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['email_verified_at' => now()])->save();

        $this->withBearer($user)->postJson(self::SEND)->assertOk()->assertJsonPath('code', 'ALREADY_VERIFIED');
        $this->withBearer($user)->getJson('/api/user')->assertOk()->assertJsonPath('email_verified_at', fn ($at) => $at !== null);

        Mail::assertNothingSent();
    }

    public function test_a_signed_in_owner_cannot_send_a_link_to_another_address(): void
    {
        $user = $this->unverified();
        $other = $this->unverified();

        $this->withBearer($user)->postJson(self::SEND, ['email' => $other->email])->assertOk();

        Mail::assertSent(VerifyEmailAddress::class, fn (VerifyEmailAddress $mail) => $mail->hasTo($user->email));
        Mail::assertSent(VerifyEmailAddress::class, 1);
    }

    /** No operation requires a verified address: existing accounts are all unverified. */
    public function test_an_unverified_account_keeps_sign_in_payment_and_recovery(): void
    {
        $this->configurePaystack();
        $this->fakeInitialize();
        $student = $this->unverified();
        $admin = $this->unverified('admin');

        foreach ([[$student, 'student'], [$admin, 'admin']] as [$user, $role]) {
            $this->asGuest()->postJson('/api/login', ['email' => $user->email, 'password' => 'password1', 'login_as' => $role])
                ->assertOk()->assertJsonPath('user.role', $role);
        }
        $this->withBearer($student)->getJson('/api/student/dashboard')->assertOk();
        $this->withBearer($admin)->getJson('/api/users')->assertOk();
        $this->withBearer($student)->postJson('/api/payments/initiate', [
            'course_id' => (string) $this->makeCourse()->id, 'payment_type' => 'full',
        ])->assertOk();
        $this->asGuest()->postJson('/api/password/reset-request', ['email' => $student->email])->assertOk();
    }

    /** Verification unlocks nothing either: an unpaid registration stays unpaid. */
    public function test_verifying_does_not_open_the_portal_to_an_unpaid_registration(): void
    {
        $user = $this->unverified('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $this->asGuest()->postJson(self::SEND, ['email' => $user->email])->assertOk();
        $this->asGuest()->postJson(self::VERIFY, $this->linkFor($user->email))->assertOk();

        $this->withBearer($user->fresh())->getJson('/api/student/dashboard')->assertForbidden()->assertJsonPath('next_step', 'select-course');
    }

    public function test_a_delivery_failure_does_not_fail_registration_and_is_reported_to_the_owner(): void
    {
        Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp://user:secret@mail refused'));

        $this->register()->assertCreated();
        $user = User::where('email', 'new@example.com')->sole();
        $this->assertNull($user->email_verified_at);
        // The account is the same as one whose email went out.
        $this->assertSame(['student', 'pending', false], [$user->role, $user->status, $user->has_active_enrollment]);
        $this->assertDatabaseHas('enrollment_intents', ['user_id' => $user->id]);

        $this->withBearer($user)->postJson(self::SEND)->assertStatus(502)->assertJsonPath('code', 'EMAIL_NOT_SENT')
            ->assertDontSee('secret');
        // A guest gets the same answer as always.
        $this->asGuest()->postJson(self::SEND, ['email' => $user->email])->assertOk();
    }

    public function test_without_mail_delivery_or_the_table_registration_works_and_verification_says_it_is_unavailable(): void
    {
        config(['mail.default' => 'log']);
        $this->register()->assertCreated()->assertJsonPath('email_verification', 'unavailable');
        $this->asGuest()->postJson(self::SEND, ['email' => 'new@example.com'])->assertStatus(503)
            ->assertJsonPath('code', 'EMAIL_VERIFICATION_UNAVAILABLE');

        config(['mail.default' => 'smtp']);
        Schema::drop('email_verification_tokens');
        $this->register('second@example.com')->assertCreated()->assertJsonPath('email_verification', 'unavailable');
        $this->asGuest()->postJson(self::SEND, ['email' => 'second@example.com'])->assertStatus(503);
        $this->asGuest()->postJson(self::VERIFY, ['email' => 'second@example.com', 'token' => 'x'])->assertStatus(422);

        // Account changes that withdraw links still work before the migration has run.
        $admin = $this->makeUser('admin');
        $id = User::where('email', 'second@example.com')->value('id');
        $this->withBearer($admin)->postJson("/api/users/{$id}/deactivate", ['reason' => 'Test reason'])->assertOk();

        Mail::assertNothingSent();
    }

    public function test_a_closed_account_cannot_use_a_link(): void
    {
        $user = $this->unverified();
        $link = $this->sendAsOwner($user);

        $this->withBearer($this->makeUser('admin'))->postJson("/api/users/{$user->id}/deactivate", ['reason' => 'Test reason'])->assertOk();

        $this->assertDatabaseCount('email_verification_tokens', 0);
        $this->asGuest()->postJson(self::VERIFY, $link)->assertStatus(422);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_changing_the_address_removes_the_verification_and_old_links(): void
    {
        $user = $this->unverified();
        $link = $this->sendAsOwner($user);
        $this->asGuest()->postJson(self::VERIFY, $link)->assertOk();
        $pending = $this->unverified();
        $pendingLink = $this->sendAsOwner($pending);
        $admin = $this->makeUser('admin');

        $this->withBearer($admin)->putJson("/api/users/{$user->id}", ['email' => 'moved@example.com'])->assertOk();
        $this->withBearer($admin)->putJson("/api/users/{$pending->id}", ['email' => 'moved-too@example.com'])->assertOk();

        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertDatabaseCount('email_verification_tokens', 0);
        $this->asGuest()->postJson(self::VERIFY, $pendingLink)->assertStatus(422);
    }

    public function test_a_verification_token_cannot_reset_a_password(): void
    {
        $user = $this->unverified();
        $link = $this->sendAsOwner($user);

        $this->asGuest()->postJson('/api/password/reset', $link + [
            'password' => 'another-Pass-1', 'password_confirmation' => 'another-Pass-1',
        ])->assertStatus(422)->assertJsonPath('code', 'INVALID_RESET_LINK');
    }
}
