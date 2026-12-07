<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * A paused course and a deactivated account are different things (#3, #30), and a verified or
 * unverified email address changes neither.
 */
class AccountAccessRulesTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    /** @return array<string, array{bool}> */
    public static function verification(): array
    {
        return ['unverified address' => [false], 'verified address' => [true]];
    }

    private function student(bool $verified): User
    {
        $student = $this->makeUser();
        if ($verified) {
            $student->forceFill(['email_verified_at' => now()])->save();
        }

        return $student;
    }

    private function signIn(User $user)
    {
        return $this->asGuest()->postJson('/api/login', ['email' => $user->email, 'password' => 'password1', 'login_as' => 'student']);
    }

    #[DataProvider('verification')]
    public function test_a_course_restricted_student_signs_in_and_pays_but_cannot_open_the_course(bool $verified): void
    {
        $this->configurePaystack();
        $this->fakeInitialize();
        $student = $this->student($verified);
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, ['payment_status' => 'pending', 'amount_paid' => 40, 'balance_due' => 60, 'access_locked' => true]);

        $token = $this->signIn($student)->assertOk()->json('token');
        $as = fn () => $this->asGuest()->withToken($token);

        $as()->getJson('/api/user')->assertOk();
        $as()->getJson('/api/student/payments')->assertOk();
        $as()->getJson("/api/courses/{$course->id}/balance-summary")->assertOk();
        $as()->postJson('/api/payments/initiate', ['course_id' => (string) $course->id, 'payment_type' => 'balance'])->assertOk();

        foreach (["/api/courses/{$course->id}/resources", "/api/courses/{$course->id}/sessions", "/api/student/courses/{$course->id}/dashboard"] as $content) {
            $as()->getJson($content)->assertForbidden()->assertJsonPath('code', 'ACCESS_RESTRICTED');
        }
    }

    #[DataProvider('verification')]
    public function test_a_deactivated_account_cannot_sign_in_or_use_an_earlier_session(bool $verified): void
    {
        $student = $this->student($verified);
        $token = $this->signIn($student)->assertOk()->json('token');

        $this->withBearer($this->makeUser('admin'))->postJson("/api/users/{$student->id}/deactivate", ['reason' => 'Test reason'])->assertOk();

        $this->signIn($student)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_RESTRICTED')->assertJsonMissingPath('token');
        $this->asGuest()->withToken($token)->getJson('/api/user')->assertUnauthorized();
        $this->asGuest()->withToken($token)->getJson('/api/student/payments')->assertUnauthorized();
        $this->assertSame(0, $student->tokens()->count());
    }
}
