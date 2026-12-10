<?php

namespace Tests\Feature;

use App\Models\SecurityAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * POST /api/user/password: a signed-in person changes their own password (student profile page).
 */
class PasswordChangeTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const OLD = 'password1';

    private const NEW = 'Brand-New-Secret-8';

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin.protected_emails' => '']);
        RateLimiter::clear('password-change');
    }

    private function change(User $user, array $overrides = [])
    {
        return $this->withBearer($user)->postJson('/api/user/password', $overrides + [
            'current_password' => self::OLD,
            'password' => self::NEW,
            'password_confirmation' => self::NEW,
        ]);
    }

    private function passwordIs(string $password, User $user): bool
    {
        return Hash::check($password, $user->fresh()->password);
    }

    private function tokenCount(User $user): int
    {
        return PersonalAccessToken::query()->where('tokenable_id', $user->id)->count();
    }

    // ---- Success ------------------------------------------------------------------------

    public function test_a_student_changes_their_own_password(): void
    {
        $student = $this->makeUser('student');

        $this->change($student)
            ->assertOk()
            ->assertExactJson(['message' => 'Your password has been changed.']);

        $this->assertTrue($this->passwordIs(self::NEW, $student));
        $this->assertFalse($this->passwordIs(self::OLD, $student));

        // The new password signs in; the old one no longer does.
        $login = fn (string $password) => $this->asGuest()->postJson('/api/login', [
            'email' => $student->email, 'password' => $password, 'login_as' => 'student',
        ]);
        $login(self::NEW)->assertOk();
        $login(self::OLD)->assertUnauthorized();
    }

    public function test_the_password_is_stored_hashed_and_never_returned(): void
    {
        $student = $this->makeUser('student');

        $response = $this->change($student)->assertOk();

        $this->assertStringNotContainsString(self::NEW, (string) $response->getContent());
        $this->assertStringNotContainsString(self::OLD, (string) $response->getContent());
        $this->assertNotSame(self::NEW, $student->fresh()->password);
        $this->assertTrue(Hash::isHashed($student->fresh()->password));
    }

    public function test_instructors_can_change_their_own_password_too(): void
    {
        $instructor = $this->makeUser('instructor');

        $this->change($instructor)->assertOk();

        $this->assertTrue($this->passwordIs(self::NEW, $instructor));
    }

    public function test_other_sessions_end_but_the_one_in_use_stays(): void
    {
        $student = $this->makeUser('student');
        $student->createToken('phone');
        $student->createToken('laptop');

        // withBearer() adds the token this request is made with.
        $this->change($student)->assertOk();

        $this->assertSame(1, $this->tokenCount($student), 'Only the session that made the change should remain.');
        // And that session still works.
        $this->getJson('/api/user')->assertOk()->assertJsonPath('id', $student->id);
    }

    public function test_someone_elses_sessions_are_not_touched(): void
    {
        $student = $this->makeUser('student');
        $other = $this->makeUser('student');
        $other->createToken('other-device');

        $this->change($student)->assertOk();

        $this->assertSame(1, $this->tokenCount($other));
    }

    // ---- Incorrect current password -----------------------------------------------------

    public function test_a_wrong_current_password_is_refused_and_nothing_changes(): void
    {
        $student = $this->makeUser('student');
        $student->createToken('other-device');

        // 422 on the field, never 401: a 401 would sign the person out of the app.
        $this->change($student, ['current_password' => 'not-my-password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('current_password')
            ->assertJsonMissingValidationErrors('password');

        $this->assertTrue($this->passwordIs(self::OLD, $student));
        $this->assertFalse($this->passwordIs(self::NEW, $student));
        $this->assertSame(2, $this->tokenCount($student), 'A refused change must not sign anything out.');
    }

    // ---- Unauthorised access ------------------------------------------------------------

    public function test_a_guest_cannot_change_a_password(): void
    {
        $student = $this->makeUser('student');

        $this->asGuest()->postJson('/api/user/password', [
            'current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW,
            'email' => $student->email, 'user_id' => $student->id,
        ])->assertUnauthorized();

        $this->assertTrue($this->passwordIs(self::OLD, $student));
    }

    public function test_a_bad_token_cannot_change_a_password(): void
    {
        $student = $this->makeUser('student');

        $this->asGuest()->withToken('1|not-a-real-token')->postJson('/api/user/password', [
            'current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW,
        ])->assertUnauthorized();

        $this->assertTrue($this->passwordIs(self::OLD, $student));
    }

    public function test_the_request_cannot_name_another_account(): void
    {
        $attacker = $this->makeUser('student', ['password' => 'attacker-pass1']);
        $victim = $this->makeUser('student', ['password' => 'victim-pass1']);

        // Every way a request might point at someone else. Only the caller's own account is ever read.
        $this->withBearer($attacker)->postJson('/api/user/password', [
            'current_password' => 'victim-pass1',
            'password' => self::NEW,
            'password_confirmation' => self::NEW,
            'user_id' => $victim->id,
            'id' => $victim->id,
            'email' => $victim->email,
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

        $this->assertTrue($this->passwordIs('victim-pass1', $victim));
        $this->assertTrue($this->passwordIs('attacker-pass1', $attacker));

        // With the attacker's own password the change lands on the attacker, still not the victim.
        $this->withBearer($attacker)->postJson('/api/user/password', [
            'current_password' => 'attacker-pass1',
            'password' => self::NEW,
            'password_confirmation' => self::NEW,
            'user_id' => $victim->id,
            'email' => $victim->email,
        ])->assertOk();

        $this->assertTrue($this->passwordIs(self::NEW, $attacker));
        $this->assertTrue($this->passwordIs('victim-pass1', $victim));
    }

    public function test_there_is_no_route_that_changes_another_users_password(): void
    {
        $student = $this->makeUser('student');
        $victim = $this->makeUser('student');

        // Nothing like /users/{id}/password exists, whatever the method.
        foreach (['post', 'put', 'patch'] as $method) {
            $this->withBearer($student)->json($method, "/api/users/{$victim->id}/password", [
                'current_password' => self::OLD, 'password' => self::NEW, 'password_confirmation' => self::NEW,
            ])->assertNotFound();
        }

        $this->assertTrue($this->passwordIs(self::OLD, $victim));
    }

    public function test_a_restricted_account_cannot_change_its_password(): void
    {
        $student = $this->makeUser('student', ['status' => 'suspended']);

        $this->change($student)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_RESTRICTED');

        $this->assertTrue($this->passwordIs(self::OLD, $student));
    }

    // ---- Validation ---------------------------------------------------------------------

    public function test_every_field_is_required(): void
    {
        $student = $this->makeUser('student');

        $this->withBearer($student)->postJson('/api/user/password', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password', 'password']);
    }

    public static function unacceptablePasswords(): array
    {
        return [
            'too short' => ['abc123'],
            'no digit' => ['onlyletterspassword'],
            'no letter' => ['1234567890'],
            'same as the current one' => [self::OLD],
        ];
    }

    #[DataProvider('unacceptablePasswords')]
    public function test_a_password_that_breaks_the_rules_is_refused(string $new): void
    {
        $student = $this->makeUser('student');

        $this->change($student, ['password' => $new, 'password_confirmation' => $new])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertTrue($this->passwordIs(self::OLD, $student));
    }

    public function test_the_confirmation_must_match(): void
    {
        $student = $this->makeUser('student');

        $this->change($student, ['password_confirmation' => 'Something-Else-9'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertTrue($this->passwordIs(self::OLD, $student));
    }

    public function test_an_array_or_oversized_value_is_refused_not_an_error(): void
    {
        $student = $this->makeUser('student');

        $this->change($student, ['current_password' => ['x']])->assertUnprocessable();
        $this->change($student, ['password' => str_repeat('a1', 200), 'password_confirmation' => str_repeat('a1', 200)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    // ---- Administrators -----------------------------------------------------------------

    public function test_an_administrator_cannot_choose_a_weak_password(): void
    {
        $admin = $this->makeUser('admin', ['password' => 'Admin-Current-Pass-1']);

        // Eight characters is enough for a student, not for an administrator.
        $this->change($admin, [
            'current_password' => 'Admin-Current-Pass-1', 'password' => 'Abcdefg1', 'password_confirmation' => 'Abcdefg1',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->assertTrue($this->passwordIs('Admin-Current-Pass-1', $admin));
        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'admin.password_changed')->count());
    }

    public function test_an_administrators_change_is_recorded_without_the_password(): void
    {
        $admin = $this->makeUser('admin', ['password' => 'Admin-Current-Pass-1']);

        $this->change($admin, [
            'current_password' => 'Admin-Current-Pass-1', 'password' => 'Admin-Fresh-Pass-22', 'password_confirmation' => 'Admin-Fresh-Pass-22',
        ])->assertOk();

        $entry = SecurityAuditLog::query()->where('event', 'admin.password_changed')->firstOrFail();
        $this->assertSame([$admin->id, $admin->id], [$entry->actor_id, $entry->subject_id]);
        $this->assertStringNotContainsString('Admin-Fresh-Pass-22', (string) json_encode($entry->toArray()));
        $this->assertStringNotContainsString('Admin-Current-Pass-1', (string) json_encode($entry->toArray()));
    }

    public function test_a_students_change_writes_no_administrator_audit_entry(): void
    {
        $this->change($this->makeUser('student'))->assertOk();

        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'admin.password_changed')->count());
    }

    // ---- Guessing -----------------------------------------------------------------------

    public function test_the_current_password_cannot_be_guessed_without_limit(): void
    {
        $student = $this->makeUser('student');

        for ($i = 0; $i < 5; $i++) {
            $this->change($student, ['current_password' => "guess-{$i}"])->assertUnprocessable();
        }

        // The sixth is refused before the password is looked at, even with the right one.
        $this->change($student)->assertStatus(429);
        $this->assertTrue($this->passwordIs(self::OLD, $student));
    }

    public function test_the_limit_is_per_account(): void
    {
        $guessed = $this->makeUser('student');
        $bystander = $this->makeUser('student');

        for ($i = 0; $i < 6; $i++) {
            $this->change($guessed, ['current_password' => "guess-{$i}"]);
        }

        $this->change($bystander)->assertOk();
    }
}
