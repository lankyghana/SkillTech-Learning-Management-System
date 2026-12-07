<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Basic deactivation and reactivation behaviour is covered by UserDeletionTest.
 */
class AccountStatusTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePaystack();
        Mail::fake();
    }

    public function test_deactivation_and_reactivation_do_not_lift_another_restriction(): void
    {
        $admin = $this->makeUser('admin');
        $banned = $this->makeUser('student', ['status' => 'banned']);
        $banned->createToken('auth_token');

        $this->withBearer($admin)->postJson("/api/users/{$banned->id}/deactivate", ['reason' => 'Test reason'])->assertOk();
        $this->assertSame('banned', $banned->fresh()->status);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $banned->id]);

        $this->withBearer($admin)->postJson("/api/users/{$banned->id}/reactivate", ['reason' => 'Test reason'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'STATUS_NOT_REACTIVATABLE');
        $this->assertSame('banned', $banned->fresh()->status);
    }

    public function test_reactivation_leaves_a_manual_course_restriction_in_place(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course, ['access_locked' => true]);

        $this->withBearer($admin)->postJson("/api/users/{$student->id}/deactivate", ['reason' => 'Test reason'])->assertOk();
        $this->withBearer($admin)->postJson("/api/users/{$student->id}/reactivate", ['reason' => 'Test reason'])->assertOk();

        $this->assertDatabaseHas('enrollments', ['student_id' => $student->id, 'access_locked' => true]);
        $this->withBearer($student->fresh())->getJson("/api/courses/{$course->id}/resources")
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCESS_RESTRICTED');
    }

    public function test_a_restricted_account_cannot_keep_using_an_older_session(): void
    {
        foreach (['student', 'instructor', 'admin'] as $role) {
            $user = $this->makeUser($role);
            $token = $user->createToken('auth_token')->plainTextToken;
            // Changed directly, so the token was not revoked.
            DB::table('users')->where('id', $user->id)->update(['status' => 'suspended']);

            $this->asGuest()->withToken($token)->getJson('/api/user')
                ->assertForbidden()
                ->assertJsonPath('code', 'ACCOUNT_RESTRICTED');
        }
    }

    public function test_payment_fulfilment_does_not_reactivate_a_deactivated_account(): void
    {
        $this->fakeVerify();
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $payment = $this->makePayment($student, $this->makeCourse(), ['verify_token_hash' => hash('sha256', 'state-abc')]);
        $this->withBearer($this->makeUser('admin'))->postJson("/api/users/{$student->id}/deactivate", ['reason' => 'Test reason'])->assertOk();
        $tokens = DB::table('personal_access_tokens')->where('tokenable_id', $student->id);

        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $this->asGuest()->postJson('/api/payments/verify', ['reference' => $payment->reference, 'state' => 'state-abc'])
            ->assertOk()
            ->assertJsonPath('token', null);

        // The money and enrollment are recorded; the account stays closed.
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'successful']);
        $this->assertDatabaseHas('enrollments', ['student_id' => $student->id]);
        $this->assertSame('suspended', $student->fresh()->status);
        $this->assertSame(0, $tokens->count());
        $this->asGuest()->postJson('/api/login', ['email' => $student->email, 'password' => 'password1', 'login_as' => 'student'])
            ->assertForbidden();
    }
}
