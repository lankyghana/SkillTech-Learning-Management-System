<?php

namespace Tests\Feature;

use App\Models\Grade;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class UserDeletionTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private function assertDeletionRefused(User $target, string $recordType): void
    {
        $response = $this->withBearer($this->makeUser('admin'))
            ->deleteJson("/api/users/{$target->id}")
            ->assertStatus(409)
            ->assertJsonPath('code', 'USER_HAS_RECORDS');

        $this->assertGreaterThan(0, $response->json("records.{$recordType}"));
        $this->assertStringContainsString('cannot be deleted', $response->json('message'));
        $this->assertDatabaseHas('users', ['id' => $target->id]);
    }

    public function test_a_student_with_a_payment_cannot_be_deleted(): void
    {
        $student = $this->makeUser();
        $payment = $this->makePayment($student, $this->makeCourse(), ['status' => 'successful']);

        $this->assertDeletionRefused($student, 'payments');
        $this->assertDatabaseHas('payments', ['id' => $payment->id]);
    }

    public function test_a_student_with_an_enrollment_cannot_be_deleted(): void
    {
        $student = $this->makeUser();
        $enrollmentId = $this->makeEnrollment($student, $this->makeCourse());

        $this->assertDeletionRefused($student, 'enrollments');
        $this->assertDatabaseHas('enrollments', ['id' => $enrollmentId]);
    }

    public function test_a_student_with_a_certificate_cannot_be_deleted(): void
    {
        $student = $this->makeUser();
        DB::table('certificates')->insert([
            'id' => (string) Str::uuid(),
            'student_id' => $student->id,
            'course_id' => (string) $this->makeCourse()->id,
            'issued_at' => now(),
        ]);

        $this->assertDeletionRefused($student, 'certificates');
        $this->assertDatabaseCount('certificates', 1);
    }

    public function test_submitted_and_graded_work_survives_a_refused_deletion(): void
    {
        $instructor = $this->makeUser('instructor');
        $course = $this->makeCourse($instructor);
        $student = $this->makeUser();
        $submission = $this->makeSubmission($this->makeAssignment($course, $instructor), $student);
        Grade::create(['submission_id' => $submission->id, 'score' => 80, 'graded_by' => $instructor->id]);

        $this->assertDeletionRefused($student, 'submissions');
        $this->assertDatabaseCount('submissions', 1);
        $this->assertDatabaseCount('grades', 1);
    }

    public function test_an_instructor_who_owns_a_course_gets_an_explanation_instead_of_an_error(): void
    {
        $instructor = $this->makeUser('instructor');
        $this->makeCourse($instructor);

        $this->assertDeletionRefused($instructor, 'courses');
    }

    public function test_staff_who_created_assignments_or_grades_cannot_be_deleted(): void
    {
        $owner = $this->makeUser('instructor');
        $course = $this->makeCourse($owner);

        $author = $this->makeUser('instructor');
        $assignment = $this->makeAssignment($course, $author);
        $this->assertDeletionRefused($author, 'assignments');
        $this->assertDatabaseHas('assignments', ['id' => $assignment->id]);

        $grader = $this->makeUser('admin');
        $submission = $this->makeSubmission($this->makeAssignment($course, $owner), $this->makeUser());
        Grade::create(['submission_id' => $submission->id, 'score' => 70, 'graded_by' => $grader->id]);
        $this->assertDeletionRefused($grader, 'grades_given');
        $this->assertDatabaseCount('grades', 1);
    }

    public function test_message_and_announcement_history_blocks_deletion(): void
    {
        $recipient = $this->makeUser();
        DB::table('messages')->insert([
            'id' => (string) Str::uuid(),
            'sender_id' => $this->makeUser('admin')->id,
            'recipient_id' => $recipient->id,
            'subject' => 'Hello',
            'content' => 'Body',
        ]);
        $this->assertDeletionRefused($recipient, 'messages');

        $author = $this->makeUser('admin');
        DB::table('announcements')->insert([
            'id' => (string) Str::uuid(),
            'author_id' => $author->id,
            'course_id' => (string) $this->makeCourse()->id,
            'title' => 'Notice',
            'content' => 'Body',
        ]);
        $this->assertDeletionRefused($author, 'announcements');
    }

    public function test_a_user_without_records_can_still_be_deleted(): void
    {
        foreach (['student', 'instructor', 'admin'] as $role) {
            $target = $this->makeUser($role);
            $target->createToken('auth_token');

            $this->withBearer($this->makeUser('admin'))->deleteJson("/api/users/{$target->id}")->assertOk();

            $this->assertDatabaseMissing('users', ['id' => $target->id]);
            $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $target->id]);
        }
    }

    public function test_an_unfinished_registration_can_be_deleted(): void
    {
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        DB::table('enrollment_intents')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $student->id,
            'state' => 'awaiting_course',
        ]);

        $this->withBearer($this->makeUser('admin'))->deleteJson("/api/users/{$student->id}")->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $student->id]);
    }

    public function test_only_administrators_can_delete_and_never_themselves(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser();

        $this->withBearer($admin)->deleteJson("/api/users/{$admin->id}")->assertStatus(400);

        foreach (['student', 'instructor'] as $role) {
            $this->withBearer($this->makeUser($role))->deleteJson("/api/users/{$target->id}")->assertForbidden();
        }

        $this->assertDatabaseHas('users', ['id' => $target->id]);
    }

    public function test_deactivation_removes_access_and_keeps_history(): void
    {
        $student = $this->makeUser();
        $course = $this->makeCourse();
        $this->makeEnrollment($student, $course);
        $this->makePayment($student, $course, ['status' => 'successful']);
        $token = $student->createToken('auth_token')->plainTextToken;
        $admin = $this->makeUser('admin');

        $this->withBearer($admin)->postJson("/api/users/{$student->id}/deactivate", ['reason' => 'Test reason'])
            ->assertOk()
            ->assertJsonPath('user.status', 'suspended');

        // The session opened before deactivation no longer works, and a new one cannot be opened.
        $this->asGuest()->withToken($token)->getJson('/api/user')->assertUnauthorized();
        $this->asGuest()->postJson('/api/login', ['email' => $student->email, 'password' => 'password1', 'login_as' => 'student'])
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_RESTRICTED');

        $this->withBearer($admin)->getJson("/api/users/{$student->id}/enrollments")->assertOk()->assertJsonCount(1);
        $this->withBearer($admin)->getJson('/api/admin/payments')->assertOk()->assertJsonPath('data.0.student.id', $student->id);
    }

    public function test_deactivation_also_applies_to_staff(): void
    {
        $instructor = $this->makeUser('instructor');
        $this->makeCourse($instructor);

        $this->withBearer($this->makeUser('admin'))->postJson("/api/users/{$instructor->id}/deactivate", ['reason' => 'Test reason'])->assertOk();

        $this->asGuest()->postJson('/api/login', ['email' => $instructor->email, 'password' => 'password1', 'login_as' => 'instructor'])
            ->assertForbidden();
        $this->assertDatabaseCount('courses', 1);
    }

    public function test_a_wrong_password_does_not_reveal_that_an_account_is_restricted(): void
    {
        $student = $this->makeUser('student', ['status' => 'suspended']);

        $this->asGuest()->postJson('/api/login', ['email' => $student->email, 'password' => 'wrong', 'login_as' => 'student'])
            ->assertUnauthorized();
    }

    public function test_reactivation_does_not_skip_the_enrollment_payment(): void
    {
        $admin = $this->makeUser('admin');
        $enrolled = $this->makeUser('student', ['status' => 'suspended']);
        $unpaid = $this->makeUser('student', ['status' => 'suspended', 'has_active_enrollment' => false]);

        $this->withBearer($admin)->postJson("/api/users/{$enrolled->id}/reactivate", ['reason' => 'Test reason'])->assertOk();
        $this->withBearer($admin)->postJson("/api/users/{$unpaid->id}/reactivate", ['reason' => 'Test reason'])->assertOk();

        $this->assertSame('active', $enrolled->fresh()->status);
        $this->assertSame('pending', $unpaid->fresh()->status);
    }

    public function test_deactivation_is_restricted(): void
    {
        $admin = $this->makeUser('admin');
        $target = $this->makeUser();

        $this->withBearer($admin)->postJson("/api/users/{$admin->id}/deactivate", ['reason' => 'Test reason'])->assertStatus(400);

        foreach (['student', 'instructor'] as $role) {
            $this->withBearer($this->makeUser($role))->postJson("/api/users/{$target->id}/deactivate", ['reason' => 'Test reason'])->assertForbidden();
            $this->withBearer($this->makeUser($role))->postJson("/api/users/{$target->id}/reactivate", ['reason' => 'Test reason'])->assertForbidden();
        }

        $protected = $this->makeUser('admin', ['email' => 'owner@example.com']);
        config(['admin.protected_emails' => 'owner@example.com']);

        $this->withBearer($admin)->postJson("/api/users/{$protected->id}/deactivate", ['reason' => 'Test reason'])->assertStatus(400);

        $this->assertSame('active', $target->fresh()->status);
        $this->assertSame('active', $protected->fresh()->status);
    }
}
