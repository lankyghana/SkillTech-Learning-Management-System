<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Course;
use App\Models\Payment;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['platform.default_currency' => 'GHS']);
    }

    private function makeUser(string $role, string $email, bool $active = true): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $email,
            'password' => 'password',
            'role' => $role,
            'status' => $active ? 'active' : 'pending',
            'has_active_enrollment' => $active,
        ]);
    }

    private function makeCourse(int $instructorId, string $title = 'Access Course'): Course
    {
        return Course::create([
            'id' => (string) Str::uuid(),
            'title' => $title,
            'description' => 'RBAC test course',
            'instructor_id' => $instructorId,
            'price' => 100,
            'currency' => 'GHS',
            'duration_weeks' => 4,
            'start_date' => now()->subDay(),
            'status' => 'published',
            'published' => true,
        ]);
    }

    private function enroll(int $studentId, string $courseId, float $balanceDue = 0): string
    {
        $id = (string) Str::uuid();
        DB::table('enrollments')->insert([
            'id' => $id,
            'student_id' => $studentId,
            'course_id' => $courseId,
            'payment_status' => $balanceDue > 0 ? 'pending' : 'paid',
            'amount_paid' => $balanceDue > 0 ? 50 : 100,
            'total_price' => 100,
            'balance_due' => $balanceDue,
            'enrolled_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function makeAssignment(Course $course, int $createdBy): Assignment
    {
        return Assignment::create([
            'id' => (string) Str::uuid(),
            'course_id' => (string) $course->id,
            'title' => 'Weekly task',
            'instructions' => 'Submit your work.',
            'created_by' => $createdBy,
        ]);
    }

    private function makeSubmission(Assignment $assignment, int $userId): Submission
    {
        return Submission::create([
            'id' => (string) Str::uuid(),
            'assignment_id' => (string) $assignment->id,
            'user_id' => $userId,
            'body' => 'My submission',
            'submitted_at' => now(),
        ]);
    }

    private function makePayment(User $student, Course $course): Payment
    {
        $payment = new Payment;
        $payment->id = (string) Str::uuid();
        $payment->student_id = $student->id;
        $payment->course_id = (string) $course->id;
        $payment->amount = 20;
        $payment->currency = 'GHS';
        $payment->status = 'successful';
        $payment->gateway = 'paystack';
        $payment->payment_method = 'paystack';
        $payment->reference = (string) Str::uuid();
        $payment->paystack_reference = $payment->reference;
        $payment->payment_type = 'enrollment_fee';
        $payment->amount_minor = 2000;
        $payment->save();

        return $payment;
    }

    private function assertForbidden($response): void
    {
        $response->assertStatus(403)->assertExactJson([
            'code' => 'FORBIDDEN',
            'message' => 'Forbidden.',
        ]);
    }

    private function assertNotFound($response): void
    {
        $response->assertStatus(404)->assertExactJson([
            'code' => 'NOT_FOUND',
            'message' => 'Resource not found.',
        ]);
    }

    public function test_student_portal_allows_students_and_denies_instructors_and_admins(): void
    {
        $student = $this->makeUser('student', 'rbac-student@example.com');
        $instructor = $this->makeUser('instructor', 'rbac-instructor@example.com');
        $admin = $this->makeUser('admin', 'rbac-admin@example.com');

        Sanctum::actingAs($student);
        $this->getJson('/api/student/dashboard')->assertOk();

        Sanctum::actingAs($instructor);
        $this->assertForbidden($this->getJson('/api/student/dashboard'));

        Sanctum::actingAs($admin);
        $this->assertForbidden($this->getJson('/api/student/dashboard'));
    }

    public function test_students_read_only_their_own_enrollments(): void
    {
        $instructor = $this->makeUser('instructor', 'enroll-instructor@example.com');
        $course = $this->makeCourse($instructor->id);
        $student = $this->makeUser('student', 'enroll-student-a@example.com');
        $other = $this->makeUser('student', 'enroll-student-b@example.com');

        $own = $this->enroll($student->id, (string) $course->id);
        $foreign = $this->enroll($other->id, (string) $course->id);

        Sanctum::actingAs($student);
        $response = $this->getJson('/api/student/enrollments');
        $response->assertOk()->assertJsonFragment(['id' => $own])->assertJsonMissing(['id' => $foreign]);

        Sanctum::actingAs($instructor);
        $this->assertForbidden($this->getJson('/api/student/enrollments'));

        Sanctum::actingAs($this->makeUser('admin', 'enroll-admin@example.com'));
        $this->assertForbidden($this->getJson('/api/student/enrollments'));
    }

    public function test_submissions_and_grades_are_owner_and_course_scoped(): void
    {
        $instructor = $this->makeUser('instructor', 'grade-instructor-a@example.com');
        $otherInstructor = $this->makeUser('instructor', 'grade-instructor-b@example.com');
        $course = $this->makeCourse($instructor->id, 'Owned Course');
        $otherCourse = $this->makeCourse($otherInstructor->id, 'Other Course');
        $student = $this->makeUser('student', 'grade-student-a@example.com');
        $otherStudent = $this->makeUser('student', 'grade-student-b@example.com');
        $admin = $this->makeUser('admin', 'grade-admin@example.com');

        $assignment = $this->makeAssignment($course, $instructor->id);
        $submission = $this->makeSubmission($assignment, $student->id);
        $foreignSubmission = $this->makeSubmission($assignment, $otherStudent->id);

        Sanctum::actingAs($student);
        $this->getJson('/api/student/submissions/' . $submission->id)->assertOk();
        $this->assertNotFound($this->getJson('/api/student/submissions/' . $foreignSubmission->id));
        $this->assertForbidden($this->postJson('/api/submissions/' . $submission->id . '/grade', ['score' => 90]));

        Sanctum::actingAs($instructor);
        $this->getJson('/api/assignments/' . $assignment->id . '/submissions')->assertOk();
        $this->postJson('/api/submissions/' . $submission->id . '/grade', ['score' => 90])->assertOk();

        $otherAssignment = $this->makeAssignment($otherCourse, $otherInstructor->id);
        $otherSubmission = $this->makeSubmission($otherAssignment, $student->id);
        $this->assertForbidden($this->postJson('/api/submissions/' . $otherSubmission->id . '/grade', ['score' => 50]));
        $this->assertForbidden($this->getJson('/api/assignments/' . $otherAssignment->id));

        Sanctum::actingAs($admin);
        $this->getJson('/api/assignments/' . $otherAssignment->id)->assertOk();
        $this->postJson('/api/submissions/' . $otherSubmission->id . '/grade', ['score' => 70])->assertOk();
    }

    public function test_financial_records_are_student_only(): void
    {
        $instructor = $this->makeUser('instructor', 'finance-instructor@example.com');
        $course = $this->makeCourse($instructor->id, 'Finance Course');
        $student = $this->makeUser('student', 'finance-student-a@example.com');
        $other = $this->makeUser('student', 'finance-student-b@example.com');
        $admin = $this->makeUser('admin', 'finance-admin@example.com');
        $otherCourse = $this->makeCourse($instructor->id, 'Not Enrolled Course');

        $this->enroll($student->id, (string) $course->id, 50);
        $ownPayment = $this->makePayment($student, $course);
        $foreignPayment = $this->makePayment($other, $course);

        Sanctum::actingAs($student);
        $payments = $this->getJson('/api/student/payments');
        $payments->assertOk()->assertJsonFragment(['id' => $ownPayment->id])->assertJsonMissing(['id' => $foreignPayment->id]);
        $this->getJson('/api/courses/' . $course->id . '/balance-summary')
            ->assertOk()
            ->assertJsonPath('balance_due', 50);
        $this->assertNotFound($this->getJson('/api/courses/' . $otherCourse->id . '/balance-summary'));
        $this->assertForbidden($this->getJson('/api/admin/payments'));

        Sanctum::actingAs($instructor);
        $this->assertForbidden($this->getJson('/api/student/payments'));
        $this->assertForbidden($this->getJson('/api/courses/' . $course->id . '/balance-summary'));
        $this->assertForbidden($this->getJson('/api/admin/payments'));

        Sanctum::actingAs($admin);
        $this->assertForbidden($this->getJson('/api/student/payments'));
        $this->assertForbidden($this->getJson('/api/courses/' . $course->id . '/balance-summary'));
        $this->getJson('/api/admin/payments')->assertOk();
    }

    public function test_teaching_resources_allow_instructors_and_admins_but_deny_students(): void
    {
        $instructor = $this->makeUser('instructor', 'teach-instructor-a@example.com');
        $otherInstructor = $this->makeUser('instructor', 'teach-instructor-b@example.com');
        $course = $this->makeCourse($instructor->id, 'Taught Course');
        $otherCourse = $this->makeCourse($otherInstructor->id, 'Other Taught Course');
        $assignment = $this->makeAssignment($course, $instructor->id);
        $foreignAssignment = $this->makeAssignment($otherCourse, $otherInstructor->id);
        $student = $this->makeUser('student', 'teach-student@example.com');
        $admin = $this->makeUser('admin', 'teach-admin@example.com');

        Sanctum::actingAs($instructor);
        $list = $this->getJson('/api/assignments');
        $list->assertOk()->assertJsonFragment(['id' => $assignment->id])->assertJsonMissing(['id' => $foreignAssignment->id]);
        $this->getJson('/api/assignments/' . $assignment->id)->assertOk();
        $this->assertForbidden($this->getJson('/api/assignments/' . $foreignAssignment->id));

        Sanctum::actingAs($admin);
        $this->getJson('/api/assignments/' . $foreignAssignment->id)->assertOk();

        Sanctum::actingAs($student);
        $this->assertForbidden($this->getJson('/api/assignments'));
        $this->assertForbidden($this->postJson('/api/assignments', ['title' => 'Nope']));
    }

    public function test_administrative_operations_deny_students_and_instructors(): void
    {
        $student = $this->makeUser('student', 'ops-student@example.com');
        $instructor = $this->makeUser('instructor', 'ops-instructor@example.com');
        $admin = $this->makeUser('admin', 'ops-admin@example.com');

        foreach (['/api/users', '/api/admin/metrics', '/api/admin/certificates', '/api/payment-gateway'] as $endpoint) {
            Sanctum::actingAs($student);
            $this->assertForbidden($this->getJson($endpoint));

            Sanctum::actingAs($instructor);
            $this->assertForbidden($this->getJson($endpoint));

            Sanctum::actingAs($admin);
            $this->getJson($endpoint)->assertOk();
        }
    }

    public function test_certificates_are_owner_scoped_and_not_instructor_accessible(): void
    {
        $instructor = $this->makeUser('instructor', 'cert-instructor@example.com');
        $course = $this->makeCourse($instructor->id, 'Certificate Course');
        $student = $this->makeUser('student', 'cert-student-a@example.com');
        $other = $this->makeUser('student', 'cert-student-b@example.com');
        $admin = $this->makeUser('admin', 'cert-admin@example.com');

        $ownId = (string) Str::uuid();
        $foreignId = (string) Str::uuid();
        DB::table('certificates')->insert([
            [
                'id' => $ownId,
                'student_id' => $student->id,
                'course_id' => (string) $course->id,
                'issued_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => $foreignId,
                'student_id' => $other->id,
                'course_id' => (string) $course->id,
                'issued_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        Sanctum::actingAs($student);
        $certificates = $this->getJson('/api/student/certificates');
        $certificates->assertOk()->assertJsonFragment(['id' => $ownId])->assertJsonMissing(['id' => $foreignId]);
        $this->assertNotFound($this->getJson('/api/student/certificates/' . $foreignId . '/pdf'));

        Sanctum::actingAs($instructor);
        $this->assertForbidden($this->getJson('/api/student/certificates'));

        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/certificates')->assertOk();
    }

    public function test_env_allowlisted_instructor_does_not_gain_admin_on_login(): void
    {
        $email = 'env-allowlisted-instructor@example.com';
        putenv('ADMIN_EMAILS=' . $email);

        try {
            $instructor = $this->makeUser('instructor', $email);

            $login = $this->postJson('/api/login', [
                'email' => $email,
                'password' => 'password',
                'login_as' => 'instructor',
            ]);
            $login->assertOk()->assertJsonPath('user.role', 'instructor');
            $this->assertSame('instructor', $instructor->fresh()->role);

            $token = (string) $login->json('token');
            $this->assertForbidden($this->withToken($token)->getJson('/api/admin/metrics'));
        } finally {
            putenv('ADMIN_EMAILS');
        }
    }
}
