<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\CourseModule;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class LessonContentAccessTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const BODY = 'PAID LESSON BODY';

    protected function setUp(): void
    {
        parent::setUp();
        // Balance-related responses include the platform currency.
        Setting::setValue('platform_currency', 'GHS');
    }

    private function courseWithLesson(array $overrides = []): Course
    {
        $course = $this->makeCourse($this->makeUser('instructor'), $overrides);
        $module = CourseModule::create(['course_id' => $course->id, 'title' => 'Module 1', 'order_index' => 0]);
        CourseLesson::create([
            'module_id' => $module->id,
            'title' => 'Lesson 1',
            'content' => self::BODY,
            'order_index' => 0,
        ]);

        return $course;
    }

    private function assertWithheld($response, string $reason): void
    {
        $response->assertOk()
            ->assertDontSee(self::BODY)
            ->assertJsonPath('modules.0.lessons.0.title', 'Lesson 1')
            ->assertJsonPath('modules.0.lessons.0.content', null)
            ->assertJsonPath('content_access.allowed', false)
            ->assertJsonPath('content_access.reason', $reason);
    }

    private function assertDelivered($response): void
    {
        $response->assertOk()
            ->assertJsonPath('modules.0.lessons.0.content', self::BODY)
            ->assertJsonPath('content_access.allowed', true);
    }

    public function test_public_sees_the_outline_but_not_lesson_content(): void
    {
        $course = $this->courseWithLesson();
        $url = "/api/courses/{$course->id}/curriculum";

        $this->assertWithheld($this->asGuest()->getJson($url), 'UNAUTHENTICATED');
        $this->assertWithheld($this->asGuest()->getJson("/api/courses/{$course->slug}/curriculum"), 'UNAUTHENTICATED');
        $this->assertWithheld($this->asGuest()->withToken('1|bogus')->getJson($url), 'UNAUTHENTICATED');

        $this->asGuest()->getJson('/api/courses')->assertOk()->assertJsonPath('0.id', $course->id);
        $this->asGuest()->getJson("/api/courses/{$course->slug}")->assertOk();
    }

    public function test_entitled_student_receives_content(): void
    {
        $course = $this->courseWithLesson();
        $student = $this->makeUser();
        $this->makeEnrollment($student, $course);

        $this->assertDelivered($this->withBearer($student)->getJson("/api/courses/{$course->id}/curriculum"));
    }

    public function test_partial_payer_receives_content_until_the_deadline(): void
    {
        $course = $this->courseWithLesson();
        $student = $this->makeUser();
        $this->makeEnrollment($student, $course, [
            'payment_status' => 'pending', 'balance_due' => 80, 'payment_deadline' => now()->addDay(),
        ]);

        $this->assertDelivered($this->withBearer($student)->getJson("/api/courses/{$course->id}/curriculum"));
    }

    public function test_content_is_withheld_from_students_who_are_not_entitled(): void
    {
        $course = $this->courseWithLesson();
        $url = "/api/courses/{$course->id}/curriculum";

        $this->assertWithheld($this->withBearer($this->makeUser())->getJson($url), 'NOT_ENROLLED');

        $overdue = $this->makeUser();
        $this->makeEnrollment($overdue, $course, ['balance_due' => 80, 'payment_deadline' => now()->subDay()]);
        $this->assertWithheld($this->withBearer($overdue)->getJson($url), 'OUTSTANDING_BALANCE');

        $locked = $this->makeUser();
        $this->makeEnrollment($locked, $course, ['access_locked' => true]);
        $this->assertWithheld($this->withBearer($locked)->getJson($url), 'ACCESS_RESTRICTED');

        $suspended = $this->makeUser('student', ['status' => 'suspended']);
        $this->makeEnrollment($suspended, $course);
        $this->assertWithheld($this->withBearer($suspended)->getJson($url), 'ACCESS_RESTRICTED');

        $future = $this->courseWithLesson(['start_date' => now()->addWeek()]);
        $early = $this->makeUser();
        $this->makeEnrollment($early, $future);
        $this->assertWithheld(
            $this->withBearer($early)->getJson("/api/courses/{$future->id}/curriculum"),
            'COURSE_NOT_STARTED'
        );
    }

    public function test_assigned_instructor_and_admin_receive_content_even_when_unpublished(): void
    {
        $course = $this->courseWithLesson(['status' => 'draft', 'published' => false]);
        $url = "/api/courses/{$course->id}/curriculum";

        $this->assertDelivered($this->withBearer($course->instructor)->getJson($url));
        $this->assertDelivered($this->withBearer($this->makeUser('admin'))->getJson($url));

        $this->asGuest()->getJson($url)->assertNotFound();
        $this->withBearer($this->makeUser('instructor'))->getJson($url)->assertNotFound();
    }

    public function test_unassigned_instructor_does_not_receive_content(): void
    {
        $course = $this->courseWithLesson();

        $this->assertWithheld(
            $this->withBearer($this->makeUser('instructor'))->getJson("/api/courses/{$course->id}/curriculum"),
            'NOT_ENROLLED'
        );
    }

    public function test_admin_curriculum_save_returns_content(): void
    {
        $course = $this->courseWithLesson();

        $this->assertDelivered($this->withBearer($this->makeUser('admin'))->postJson(
            "/api/admin/courses/{$course->id}/curriculum",
            ['modules' => [['title' => 'Module 1', 'lessons' => [['title' => 'Lesson 1', 'content' => self::BODY]]]]]
        ));
    }

    public function test_resources_and_sessions_require_authentication_enrollment_and_access(): void
    {
        $course = $this->courseWithLesson();
        $sessionId = (string) Str::uuid();
        DB::table('course_sessions')->insert([
            'id' => $sessionId, 'course_id' => (string) $course->id, 'title' => 'Live',
            'meeting_link' => 'https://example.com/meet', 'scheduled_at' => now()->addDay(),
        ]);
        $urls = ["/api/courses/{$course->id}/resources", "/api/courses/{$course->id}/sessions", "/api/sessions/{$sessionId}"];

        $locked = $this->makeUser();
        $this->makeEnrollment($locked, $course, ['access_locked' => true]);
        $stranger = $this->makeUser();

        foreach ($urls as $url) {
            $this->asGuest()->getJson($url)->assertUnauthorized();
            $this->withBearer($stranger)->getJson($url)->assertForbidden();
            $this->withBearer($locked)->getJson($url)->assertForbidden()->assertJsonPath('code', 'ACCESS_RESTRICTED');
        }
    }
}
