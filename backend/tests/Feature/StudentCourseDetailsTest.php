<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseInstructor;
use App\Models\CourseLesson;
use App\Models\CourseModule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The course page an enrolled student opens from "My courses" (#53): description, the instructors
 * assigned today, and the published outline.
 */
class StudentCourseDetailsTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private Course $course;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();

        // Creating a course makes its creator the lead instructor.
        $creator = $this->makeUser('instructor', ['name' => 'Akua Creator', 'full_name' => 'Akua Creator']);
        $this->course = $this->makeCourse($creator, ['description' => 'Build responsive sites.', 'duration_value' => 16, 'duration_unit' => 'weeks']);
        $this->student = $this->makeUser();
        $this->makeEnrollment($this->student, $this->course);
    }

    private function assign(string $name, string $role, string $startsOn, ?string $endsOn = null, ?Course $course = null): User
    {
        $instructor = $this->makeUser('instructor', ['name' => $name, 'full_name' => $name, 'email' => str_replace(' ', '.', strtolower($name)) . '@example.test']);
        CourseInstructor::create([
            'course_id' => ($course ?? $this->course)->id,
            'instructor_id' => $instructor->id,
            'role' => $role,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
        ]);

        return $instructor;
    }

    private function module(string $title, bool $published, int $order): CourseModule
    {
        return CourseModule::create(['course_id' => $this->course->id, 'title' => $title, 'order_index' => $order, 'published' => $published]);
    }

    private function lesson(CourseModule $module, string $title, bool $published, int $order): CourseLesson
    {
        return CourseLesson::create(['module_id' => $module->id, 'title' => $title, 'order_index' => $order, 'published' => $published]);
    }

    private function details()
    {
        return $this->withBearer($this->student)->getJson("/api/student/courses/{$this->course->id}/dashboard");
    }

    public function test_an_enrolled_student_sees_the_description_and_duration(): void
    {
        $this->details()
            ->assertOk()
            ->assertJsonPath('course.description', 'Build responsive sites.')
            ->assertJsonPath('course.duration_value', 16)
            ->assertJsonPath('course.duration_unit', 'weeks');
    }

    public function test_only_instructors_assigned_today_are_listed_leads_first_without_contact_details(): void
    {
        $this->assign('Zara Assistant', 'assistant', now()->subWeek()->toDateString());
        $this->assign('Kwabena Lead', 'lead', now()->subMonth()->toDateString(), now()->addMonth()->toDateString());
        $this->assign('Ended Instructor', 'lead', now()->subMonths(3)->toDateString(), now()->subDay()->toDateString());
        $this->assign('Future Instructor', 'assistant', now()->addWeek()->toDateString());
        $this->assign('Other Course Instructor', 'lead', now()->subWeek()->toDateString(), null, $this->makeCourse());

        $response = $this->details()->assertOk();

        $this->assertSame(['Akua Creator', 'Kwabena Lead', 'Zara Assistant'], array_column($response->json('instructors'), 'name'));
        $this->assertSame(['lead', 'lead', 'assistant'], array_column($response->json('instructors'), 'role'));
        $this->assertArrayNotHasKey('email', $response->json('instructors.0'));
        $response->assertJsonMissing(['name' => 'Ended Instructor']);
    }

    public function test_the_outline_shows_published_modules_and_lessons_in_order(): void
    {
        $layout = $this->module('Layout', true, 2);
        $html = $this->module('HTML that holds up', true, 1);
        $draft = $this->module('Draft module', false, 3);
        $this->lesson($layout, 'Positioning', true, 2);
        $this->lesson($layout, 'The box model', true, 1);
        $this->lesson($layout, 'Unfinished lesson', false, 3);
        $this->lesson($html, 'Semantic structure', true, 1);
        $this->lesson($draft, 'Lesson in a draft module', true, 1);
        $this->lesson($layout, 'Archived lesson', true, 4)->delete();

        $modules = $this->details()->assertOk()->json('modules');

        $this->assertSame(['HTML that holds up', 'Layout'], array_column($modules, 'title'));
        $this->assertSame(['Semantic structure'], array_column($modules[0]['lessons'], 'title'));
        $this->assertSame(['The box model', 'Positioning'], array_column($modules[1]['lessons'], 'title'));
        $this->assertStringNotContainsString('published', json_encode($modules));
    }

    public function test_students_who_are_not_enrolled_get_nothing(): void
    {
        $this->assign('Kwabena Lead', 'lead', now()->subMonth()->toDateString());
        $outsider = $this->makeUser();

        $this->withBearer($outsider)->getJson("/api/student/courses/{$this->course->id}/dashboard")
            ->assertNotFound()
            ->assertJsonMissing(['name' => 'Kwabena Lead']);
        $this->asGuest()->getJson("/api/student/courses/{$this->course->id}/dashboard")->assertUnauthorized();
    }
}
