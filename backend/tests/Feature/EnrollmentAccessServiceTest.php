<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\EnrollmentAccessService;
use App\Support\EnrollmentAccess\InstallmentEligibilityContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class EnrollmentAccessServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['platform.default_currency' => 'GHS']);
    }

    private function makeUser(string $role, string $email): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $email,
            'password' => 'password',
            'role' => $role,
            'status' => 'active',
            'has_active_enrollment' => $role !== 'admin' && $role !== 'instructor',
        ]);
    }

    private function makeCourse(int $instructorId, $startDate = null): Course
    {
        return Course::create([
            'id' => (string) Str::uuid(),
            'title' => 'Access Course',
            'description' => 'Enrollment access test course',
            'instructor_id' => $instructorId,
            'price' => 100,
            'currency' => 'GHS',
            'duration_weeks' => 4,
            'start_date' => $startDate ?? now()->subDay(),
            'status' => 'published',
            'published' => true,
        ]);
    }

    private function enroll(User $student, Course $course, float $balanceDue = 0, $deadline = null, bool $locked = false): Enrollment
    {
        return Enrollment::create([
            'id' => (string) Str::uuid(),
            'student_id' => $student->id,
            'course_id' => (string) $course->id,
            'payment_status' => $balanceDue > 0 ? 'pending' : 'paid',
            'amount_paid' => 100 - $balanceDue,
            'total_price' => 100,
            'balance_due' => $balanceDue,
            'payment_deadline' => $deadline,
            'access_locked' => $locked,
            'enrolled_at' => now(),
        ]);
    }

    public function test_student_without_enrollment_is_allowed(): void
    {
        $instructor = $this->makeUser('instructor', 'instructor@example.com');
        $student = $this->makeUser('student', 'student@example.com');
        $course = $this->makeCourse($instructor->id);

        $decision = $this->app->make(EnrollmentAccessService::class)->decisionFor($student, $course);

        $this->assertTrue($decision->allowed);
    }

    public function test_manual_lock_without_an_overdue_balance_does_not_ask_for_payment(): void
    {
        $instructor = $this->makeUser('instructor', 'instructor@example.com');
        $student = $this->makeUser('student', 'student@example.com');
        $course = $this->makeCourse($instructor->id);
        $this->enroll($student, $course, 25, null, true);

        $decision = $this->app->make(EnrollmentAccessService::class)->decisionFor($student, $course);

        $this->assertFalse($decision->allowed);
        $this->assertSame(403, $decision->status);
        $this->assertSame('ACCESS_RESTRICTED', $decision->payload['code']);
        $this->assertArrayNotHasKey('balance_due', $decision->payload);
    }

    public function test_manual_lock_on_an_overdue_balance_reports_both(): void
    {
        $instructor = $this->makeUser('instructor', 'instructor@example.com');
        $student = $this->makeUser('student', 'student@example.com');
        $course = $this->makeCourse($instructor->id);
        $this->enroll($student, $course, 25, now()->subMinute(), true);

        $decision = $this->app->make(EnrollmentAccessService::class)->decisionFor($student, $course);

        $this->assertSame('OUTSTANDING_BALANCE', $decision->payload['code']);
        $this->assertTrue($decision->payload['manually_restricted']);
        $this->assertSame(25.0, $decision->payload['balance_due']);
        $this->assertSame('GHS', $decision->payload['currency']);
    }

    public function test_overdue_balance_returns_standard_outstanding_balance_payload(): void
    {
        $instructor = $this->makeUser('instructor', 'instructor@example.com');
        $student = $this->makeUser('student', 'student@example.com');
        $course = $this->makeCourse($instructor->id);
        $this->enroll($student, $course, 40, now()->subMinute());

        $decision = $this->app->make(EnrollmentAccessService::class)->decisionFor($student, $course);

        $this->assertFalse($decision->allowed);
        $this->assertSame('OUTSTANDING_BALANCE', $decision->payload['code']);
    }

    public function test_course_start_date_is_enforced_by_the_same_service(): void
    {
        $instructor = $this->makeUser('instructor', 'instructor@example.com');
        $student = $this->makeUser('student', 'student@example.com');
        $course = $this->makeCourse($instructor->id, now()->addDay());
        $this->enroll($student, $course);

        $decision = $this->app->make(EnrollmentAccessService::class)->decisionFor($student, $course);

        $this->assertFalse($decision->allowed);
        $this->assertSame('COURSE_NOT_STARTED', $decision->payload['code']);
    }

    public function test_admin_and_instructor_bypass_restrictions(): void
    {
        $instructor = $this->makeUser('instructor', 'instructor@example.com');
        $admin = $this->makeUser('admin', 'admin@example.com');
        $student = $this->makeUser('student', 'student@example.com');
        $course = $this->makeCourse($instructor->id, now()->addDay());
        $this->enroll($student, $course, 40, now()->subMinute(), true);

        $service = $this->app->make(EnrollmentAccessService::class);

        $this->assertTrue($service->decisionFor($instructor, $course)->allowed);
        $this->assertTrue($service->decisionFor($admin, $course)->allowed);
    }

    public function test_installment_eligibility_is_evaluated_server_side(): void
    {
        $instructor = $this->makeUser('instructor', 'instructor@example.com');
        $student = $this->makeUser('student', 'student@example.com');
        $course = $this->makeCourse($instructor->id);
        $this->enroll($student, $course);

        $this->app->bind(InstallmentEligibilityContract::class, static fn () => new class implements InstallmentEligibilityContract
        {
            public function blockingPayload(Enrollment $enrollment, Course $course): ?array
            {
                return ['installment_id' => 'installment-1'];
            }
        });

        $decision = $this->app->make(EnrollmentAccessService::class)->decisionFor($student, $course);

        $this->assertFalse($decision->allowed);
        $this->assertSame('INSTALLMENT_RESTRICTED', $decision->payload['code']);
        $this->assertSame('installment-1', $decision->payload['installment_id']);
    }
}
