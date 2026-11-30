<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EnrollmentContentAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['platform.default_currency' => 'GHS']);
    }

    private function makeStudent(string $email = 'student@example.com'): User
    {
        return User::create([
            'name' => 'Student',
            'email' => $email,
            'password' => 'password',
            'role' => 'student',
            'status' => 'active',
            'has_active_enrollment' => true,
        ]);
    }

    private function makeCourse($startDate = null): Course
    {
        return Course::create([
            'id' => (string) Str::uuid(),
            'title' => 'Content Access Course',
            'description' => 'Route restriction test course',
            'instructor_id' => $this->makeInstructor()->id,
            'price' => 100,
            'currency' => 'GHS',
            'duration_weeks' => 4,
            'start_date' => $startDate ?? now()->subDay(),
            'status' => 'published',
            'published' => true,
        ]);
    }

    private function makeInstructor(): User
    {
        return User::create([
            'name' => 'Instructor',
            'email' => 'instructor-' . Str::uuid() . '@example.com',
            'password' => 'password',
            'role' => 'instructor',
            'status' => 'active',
            'has_active_enrollment' => false,
        ]);
    }

    private function enroll(User $student, Course $course, float $balanceDue = 0, $deadline = null, bool $locked = false): void
    {
        Enrollment::create([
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

    private function makeSession(Course $course): string
    {
        $id = (string) Str::uuid();

        DB::table('course_sessions')->insert([
            'id' => $id,
            'course_id' => (string) $course->id,
            'title' => 'Live Session',
            'scheduled_at' => now()->addDay(),
            'status' => 'scheduled',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function contentUrls(Course $course, string $sessionId): array
    {
        return [
            '/api/student/courses/' . $course->id . '/dashboard',
            '/api/courses/' . $course->id . '/resources',
            '/api/courses/' . $course->id . '/sessions',
            '/api/sessions/' . $sessionId,
        ];
    }

    public function test_outstanding_balance_blocks_all_student_content_routes(): void
    {
        $student = $this->makeStudent();
        $course = $this->makeCourse();
        $sessionId = $this->makeSession($course);
        $this->enroll($student, $course, 40, now()->subMinute());

        Sanctum::actingAs($student);

        foreach ($this->contentUrls($course, $sessionId) as $url) {
            $this->getJson($url)
                ->assertStatus(403)
                ->assertJsonPath('code', 'OUTSTANDING_BALANCE');
        }
    }

    public function test_manual_access_lock_blocks_all_student_content_routes(): void
    {
        $student = $this->makeStudent();
        $course = $this->makeCourse();
        $sessionId = $this->makeSession($course);
        $this->enroll($student, $course, 0, null, true);

        Sanctum::actingAs($student);

        foreach ($this->contentUrls($course, $sessionId) as $url) {
            $this->getJson($url)
                ->assertStatus(403)
                ->assertJsonPath('code', 'OUTSTANDING_BALANCE');
        }
    }

    public function test_course_start_restriction_is_applied_to_all_student_content_routes(): void
    {
        $student = $this->makeStudent();
        $course = $this->makeCourse(now()->addDay());
        $sessionId = $this->makeSession($course);
        $this->enroll($student, $course);

        Sanctum::actingAs($student);

        foreach ($this->contentUrls($course, $sessionId) as $url) {
            $this->getJson($url)
                ->assertStatus(403)
                ->assertJsonPath('code', 'COURSE_NOT_STARTED');
        }
    }

    public function test_restricted_student_can_still_sign_in_and_reach_payment_information(): void
    {
        $student = $this->makeStudent();
        $course = $this->makeCourse();
        $this->enroll($student, $course, 40, now()->subMinute());

        $this->postJson('/api/login', [
            'email' => $student->email,
            'password' => 'password',
            'login_as' => 'student',
        ])->assertOk();

        Sanctum::actingAs($student);

        $this->getJson('/api/user')->assertOk();
        $this->getJson('/api/student/payments')->assertOk();
        $this->getJson('/api/courses/' . $course->id . '/balance-summary')->assertOk();
    }

    public function test_student_with_cleared_balance_can_access_all_student_content_routes(): void
    {
        $student = $this->makeStudent();
        $course = $this->makeCourse();
        $sessionId = $this->makeSession($course);
        $this->enroll($student, $course);

        Sanctum::actingAs($student);

        foreach ($this->contentUrls($course, $sessionId) as $url) {
            $this->getJson($url)->assertOk();
        }
    }
}
