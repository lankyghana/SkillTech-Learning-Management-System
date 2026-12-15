<?php

namespace Tests\Feature;

use App\Models\SecurityAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Creating and editing accounts from the admin portal (#30), with who may do it and what is
 * recorded. Deactivation and reactivation are in AccountLifecycleTest; role rules are in
 * RoleAssignmentTest and AdminPrivilegeTest.
 */
class AccountManagementTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser('admin');
    }

    /** @return array<string, mixed> */
    private function payload(array $changes = []): array
    {
        return array_merge(['name' => 'Ama Mensah', 'email' => 'ama.new@example.com', 'password' => 'Secret-pass-1', 'role' => 'student'], $changes);
    }

    private function entries(string $event)
    {
        return SecurityAuditLog::query()->where('event', $event)->orderBy('id')->get();
    }

    public function test_an_administrator_creates_an_account_with_its_initial_role_and_the_person_can_sign_in(): void
    {
        foreach (['student', 'instructor'] as $role) {
            $email = "new-{$role}@example.com";

            $this->withBearer($this->admin)->postJson('/api/users', $this->payload(['email' => $email, 'role' => $role, 'phone' => '0200000000']))
                ->assertCreated()->assertJsonPath('role', $role)->assertJsonMissingPath('password');

            $this->assertSame($role, User::where('email', $email)->value('role'));
            $this->asGuest()->postJson('/api/login', ['email' => $email, 'password' => 'Secret-pass-1', 'login_as' => $role])->assertOk();
        }
    }

    public function test_creating_an_account_is_recorded_without_the_password(): void
    {
        $id = $this->withBearer($this->admin)->postJson('/api/users', $this->payload())->assertCreated()->json('id');

        $entry = $this->entries('user.created')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$this->admin->id, $id], [$entry->actor_id, (int) $entry->subject_id]);
        $this->assertStringNotContainsString('Secret-pass-1', json_encode($entry->toArray()));
        $this->assertSame(['name', 'email', 'role', 'status'], array_keys($entry->context['after']));
    }

    public function test_a_second_account_cannot_take_an_address_already_in_use(): void
    {
        $existing = $this->makeUser();

        $this->withBearer($this->admin)->postJson('/api/users', $this->payload(['email' => $existing->email]))
            ->assertStatus(422)->assertJsonValidationErrors('email');

        $this->assertSame(0, $this->entries('user.created')->count());
    }

    public function test_an_account_needs_a_valid_role(): void
    {
        foreach ([null, 'owner', 'superadmin'] as $role) {
            $this->withBearer($this->admin)->postJson('/api/users', $this->payload(['role' => $role]))->assertStatus(422)->assertJsonValidationErrors('role');
        }

        $this->assertDatabaseMissing('users', ['email' => 'ama.new@example.com']);
    }

    public function test_only_an_administrator_can_create_edit_or_open_accounts_and_nothing_changes_when_refused(): void
    {
        $target = $this->makeUser('student', ['name' => 'Original', 'phone' => '0111111111']);

        $attempts = [
            fn () => $this->postJson('/api/users', $this->payload()),
            fn () => $this->putJson("/api/users/{$target->id}", ['name' => 'Changed', 'phone' => '0999999999']),
            fn () => $this->getJson("/api/users/{$target->id}"),
        ];

        foreach (['student', 'instructor'] as $role) {
            $this->withBearer($this->makeUser($role));
            foreach ($attempts as $attempt) {
                $attempt()->assertForbidden();
            }
        }
        foreach ($attempts as $attempt) {
            $this->asGuest();
            $attempt()->assertUnauthorized();
        }

        $this->assertSame(['Original', '0111111111'], [$target->fresh()->name, $target->fresh()->phone]);
        $this->assertDatabaseMissing('users', ['email' => 'ama.new@example.com']);
        $this->assertSame(0, $this->entries('user.updated')->count() + $this->entries('user.created')->count());
    }

    public function test_an_administrator_edits_the_profile_of_another_user_and_the_change_is_recorded(): void
    {
        $target = $this->makeUser('student', ['name' => 'Original', 'phone' => '0111111111']);

        $this->withBearer($this->admin)->putJson("/api/users/{$target->id}", ['name' => 'Corrected Name', 'full_name' => 'Corrected Full Name', 'phone' => '0222222222', 'bio' => 'Updated bio'])
            ->assertOk()->assertJsonPath('name', 'Corrected Name');

        $fresh = $target->fresh();
        $this->assertSame(['Corrected Name', 'Corrected Full Name', '0222222222', 'Updated bio'], [$fresh->name, $fresh->full_name, $fresh->phone, $fresh->bio]);
        // Editing never changes who they are or whether they can sign in.
        $this->assertSame(['student', 'active'], [$fresh->role, $fresh->status]);

        $entry = $this->entries('user.updated')->last();
        $this->assertSame([$this->admin->id, $target->id], [$entry->actor_id, (int) $entry->subject_id]);
        $this->assertSame('Original', $entry->context['before']['name']);
        $this->assertSame('Corrected Name', $entry->context['after']['name']);
        $this->assertContains('bio', $entry->context['fields']);
        // The biography is named as a changed field, never copied into the record.
        $this->assertStringNotContainsString('Updated bio', json_encode($entry->toArray()));
    }

    public function test_an_edit_cannot_reopen_or_close_an_account(): void
    {
        $closed = $this->makeUser('student', ['status' => 'suspended']);
        $open = $this->makeUser();

        $this->withBearer($this->admin)->putJson("/api/users/{$closed->id}", ['name' => 'Still closed', 'status' => 'active'])->assertOk();
        $this->withBearer($this->admin)->putJson("/api/users/{$open->id}", ['status' => 'suspended'])->assertOk();

        $this->assertSame(['suspended', 'active'], [$closed->fresh()->status, $open->fresh()->status]);
    }

    public function test_changing_an_email_address_means_it_must_be_proved_again(): void
    {
        $target = $this->makeUser('student', ['email_verified_at' => now()]);

        $this->withBearer($this->admin)->putJson("/api/users/{$target->id}", ['email' => 'moved@example.com'])->assertOk();

        $fresh = $target->fresh();
        $this->assertSame('moved@example.com', $fresh->email);
        $this->assertNull($fresh->email_verified_at);
    }

    public function test_an_edit_that_changes_nothing_leaves_no_record_and_a_duplicate_address_is_refused(): void
    {
        $target = $this->makeUser('student', ['name' => 'Same']);
        $other = $this->makeUser();

        $this->withBearer($this->admin)->putJson("/api/users/{$target->id}", ['name' => 'Same'])->assertOk();
        $this->assertSame(0, $this->entries('user.updated')->count());

        $this->withBearer($this->admin)->putJson("/api/users/{$target->id}", ['email' => $other->email])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_editing_leaves_enrolments_and_history_alone(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $enrollment = $this->makeEnrollment($student, $course);
        $before = (array) DB::table('enrollments')->where('id', $enrollment)->first();

        $this->withBearer($this->admin)->putJson("/api/users/{$student->id}", ['name' => 'Renamed'])->assertOk();

        $this->assertSame($before, (array) DB::table('enrollments')->where('id', $enrollment)->first());
    }
}
