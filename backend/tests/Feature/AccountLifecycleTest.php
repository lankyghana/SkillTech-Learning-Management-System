<?php

namespace Tests\Feature;

use App\Models\Restriction;
use App\Models\SecurityAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Deactivating and reactivating from the admin portal (#30): the reason, the record, and what is
 * kept. Protection rules are also covered by AdminProtectionTest and UserDeletionTest.
 */
class AccountLifecycleTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private function act(User $actor, User $target, string $action, ?string $reason = 'Left the programme')
    {
        return $this->withBearer($actor)->postJson("/api/users/{$target->id}/{$action}", array_filter(['reason' => $reason], fn ($value) => $value !== null));
    }

    public function test_both_actions_need_a_reason(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser();
        $student->createToken('auth_token');

        foreach ([null, '', '  ', 'no', str_repeat('a', 501)] as $reason) {
            $this->act($admin, $student, 'deactivate', $reason)->assertStatus(422)->assertJsonValidationErrors('reason');
            $this->act($admin, $student, 'reactivate', $reason)->assertStatus(422);
        }

        $this->assertSame('active', $student->fresh()->status);
        $this->assertSame(1, DB::table('personal_access_tokens')->where('tokenable_id', $student->id)->count());
        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'like', 'user.%')->count());
    }

    public function test_a_student_is_closed_and_reopened_with_every_record_kept_and_each_step_recorded(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $enrollment = $this->makeEnrollment($student, $course);
        $payment = $this->makePayment($student, $course, ['status' => 'successful']);
        $submission = $this->makeSubmission($this->makeAssignment($course, $this->makeUser('instructor')), $student);
        $token = $student->createToken('auth_token')->plainTextToken;
        $records = fn () => [
            (array) DB::table('enrollments')->where('id', $enrollment)->first(),
            (array) DB::table('payments')->where('id', $payment->id)->first(),
            (array) DB::table('submissions')->where('id', $submission->id)->first(),
        ];
        $before = $records();

        $this->act($admin, $student, 'deactivate')->assertOk()->assertJsonPath('user.status', 'suspended');

        $this->asGuest()->withToken($token)->getJson('/api/user')->assertUnauthorized();
        $this->asGuest()->postJson('/api/login', ['email' => $student->email, 'password' => 'password1', 'login_as' => 'student'])
            ->assertForbidden()->assertJsonPath('code', 'ACCOUNT_RESTRICTED');

        $this->act($admin, $student, 'reactivate', 'Returned to study')->assertOk()->assertJsonPath('user.status', 'active');

        $this->assertSame($before, $records());
        $this->assertSame('student', $student->fresh()->role);
        // Closing an account is not a course restriction: no record of one is made.
        $this->assertDatabaseCount('restrictions', 0);
        $this->asGuest()->postJson('/api/login', ['email' => $student->email, 'password' => 'password1', 'login_as' => 'student'])->assertOk();
        $this->withBearer($student->fresh())->getJson('/api/student/enrollments')->assertOk()->assertSee($enrollment);

        $entries = SecurityAuditLog::query()->whereIn('event', ['user.deactivated', 'user.reactivated'])->orderBy('id')->get();
        $this->assertSame(
            [['user.deactivated', $admin->id, $student->id, 'Left the programme'], ['user.reactivated', $admin->id, $student->id, 'Returned to study']],
            $entries->map(fn ($entry) => [$entry->event, $entry->actor_id, $entry->subject_id, $entry->reason])->all(),
        );
        $this->assertNotNull($entries->first()->created_at);
    }

    public function test_an_instructor_keeps_the_role(): void
    {
        $admin = $this->makeUser('admin');
        $instructor = $this->makeUser('instructor');

        $this->act($admin, $instructor, 'deactivate')->assertOk();
        $this->act($admin, $instructor, 'reactivate')->assertOk()->assertJsonPath('user.role', 'instructor');
    }

    public function test_the_protected_flag_is_shown_and_protected_or_own_accounts_stay_open(): void
    {
        config(['admin.protected_emails' => 'owner@example.com']);
        $admin = $this->makeUser('admin');
        $protected = $this->makeUser('admin', ['email' => 'owner@example.com']);

        $this->withBearer($admin)->getJson("/api/users/{$protected->id}")->assertOk()->assertJsonPath('is_protected', true);
        $this->withBearer($admin)->getJson("/api/users/{$admin->id}")->assertOk()->assertJsonPath('is_protected', false);

        $this->act($admin, $protected, 'deactivate')->assertStatus(400)->assertJsonPath('code', 'PROTECTED_ADMIN');
        $this->act($admin, $admin, 'deactivate')->assertStatus(400)->assertJsonPath('code', 'SELF_DEACTIVATION');

        $this->assertSame(['active', 'active'], [$protected->fresh()->status, $admin->fresh()->status]);
        $this->assertSame(
            ['PROTECTED_ADMIN', 'SELF_DEACTIVATION'],
            SecurityAuditLog::query()->where('event', 'admin.change_refused')->orderBy('id')->get()->map(fn ($entry) => $entry->context['reason'])->all(),
        );
    }

    public function test_the_last_active_administrator_cannot_be_deactivated(): void
    {
        $last = $this->makeUser('admin');
        $closed = $this->makeUser('admin', ['status' => 'suspended']);

        $this->act($last, $last, 'deactivate')->assertStatus(400);
        // An administrator who is not active cannot close the one who is.
        $this->act($closed, $last, 'deactivate')->assertForbidden();

        $this->assertSame('active', $last->fresh()->status);
    }

    public function test_only_administrators_may_do_either(): void
    {
        $target = $this->makeUser();

        foreach (['student', 'instructor'] as $role) {
            $this->act($this->makeUser($role), $target, 'deactivate')->assertForbidden();
            $this->act($this->makeUser($role), $target, 'reactivate')->assertForbidden();
        }
        $this->asGuest()->postJson("/api/users/{$target->id}/deactivate", ['reason' => 'Test reason'])->assertUnauthorized();

        $this->assertSame('active', $target->fresh()->status);
    }

    public function test_a_restriction_already_on_record_is_released_and_keeps_the_account_from_being_deleted(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser('student', ['status' => 'suspended', 'has_active_enrollment' => false]);
        // As the #18 backfill leaves an account that was already suspended.
        $restriction = Restriction::create([
            'user_id' => $student->id, 'scope' => Restriction::SCOPE_ACCOUNT, 'reason' => Restriction::REASON_LEGACY_FLAG,
            'release_condition' => Restriction::RELEASE_ADMIN_ONLY, 'restricted_at' => now()->subWeek(),
        ]);

        $this->act($admin, $student, 'reactivate', 'Returned to study')->assertOk()->assertJsonPath('user.status', 'pending');

        $restriction->refresh();
        $this->assertSame([$admin->id, 'admin_override', 'Returned to study'], [$restriction->released_by, $restriction->release_type, $restriction->release_note]);
        $this->withBearer($admin)->deleteJson("/api/users/{$student->id}")
            ->assertStatus(409)->assertJsonPath('records.restrictions', 1);
    }
}
