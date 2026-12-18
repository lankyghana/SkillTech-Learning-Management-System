<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * GET /api/courses/{slugOrId}: the slug is the canonical address, a course id redirects to it.
 */
class CourseSlugRedirectTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin.protected_emails' => '']);
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_a_slug_is_generated_from_the_title(): void
    {
        $course = $this->makeCourse(null, ['title' => 'Intro to Web Security']);

        $this->assertSame('intro-to-web-security', $course->fresh()->slug);
    }

    public function test_a_second_course_with_the_same_title_gets_its_own_slug(): void
    {
        $first = $this->makeCourse(null, ['title' => 'Graphic Design']);
        $second = $this->makeCourse(null, ['title' => 'Graphic Design']);
        $third = $this->makeCourse(null, ['title' => 'Graphic  Design!']);

        $this->assertSame('graphic-design', $first->fresh()->slug);
        $this->assertSame('graphic-design-2', $second->fresh()->slug);
        $this->assertSame('graphic-design-3', $third->fresh()->slug);

        $this->asGuest()->getJson('/api/courses/graphic-design-2')->assertOk()->assertJsonPath('id', (string) $second->id);
    }

    public function test_a_title_with_nothing_to_build_a_slug_from_still_saves(): void
    {
        $this->assertSame('course', $this->makeCourse(null, ['title' => '!!!'])->fresh()->slug);
        $this->assertSame('course-2', $this->makeCourse(null, ['title' => '???'])->fresh()->slug);
    }

    public function test_a_slug_that_was_given_is_kept(): void
    {
        $this->assertSame('my-own-address', $this->makeCourse(null, ['title' => 'Anything', 'slug' => 'my-own-address'])->fresh()->slug);
    }

    public function test_a_course_is_served_at_its_slug(): void
    {
        $course = $this->makeCourse(null, ['title' => 'Practical Python']);

        $this->asGuest()->getJson('/api/courses/practical-python')
            ->assertOk()
            ->assertJsonPath('id', (string) $course->id)
            ->assertJsonPath('slug', 'practical-python');
    }

    public function test_a_course_id_redirects_permanently_to_the_slug(): void
    {
        $course = $this->makeCourse(null, ['title' => 'Data Analysis Basics']);

        $response = $this->asGuest()->getJson('/api/courses/' . $course->id);

        $response->assertStatus(301);
        $this->assertSame('/api/courses/data-analysis-basics', parse_url((string) $response->headers->get('Location'), PHP_URL_PATH));
    }

    public function test_following_the_redirect_reaches_the_course(): void
    {
        $course = $this->makeCourse(null, ['title' => 'Cloud Foundations']);

        $location = (string) $this->asGuest()->getJson('/api/courses/' . $course->id)->headers->get('Location');

        $this->asGuest()->getJson((string) parse_url($location, PHP_URL_PATH))
            ->assertOk()
            ->assertJsonPath('id', (string) $course->id);
    }

    public function test_a_course_without_a_slug_is_served_at_its_id(): void
    {
        $course = $this->makeCourse();
        $course->forceFill(['slug' => null])->save();

        $this->asGuest()->getJson('/api/courses/' . $course->id)
            ->assertOk()
            ->assertJsonPath('id', (string) $course->id);
    }

    public function test_an_unknown_slug_or_id_is_not_found(): void
    {
        $this->asGuest()->getJson('/api/courses/no-such-course')->assertNotFound();
        $this->asGuest()->getJson('/api/courses/00000000-0000-4000-8000-000000000000')->assertNotFound();
    }

    public function test_an_unpublished_course_is_hidden_from_the_public_by_slug_and_by_id(): void
    {
        $course = $this->makeCourse(null, ['title' => 'Draft Course', 'published' => false, 'status' => 'draft']);

        $this->asGuest()->getJson('/api/courses/draft-course')->assertNotFound();
        $this->asGuest()->getJson('/api/courses/' . $course->id)->assertNotFound();
    }

    public function test_an_unpublished_course_is_hidden_from_students_and_instructors(): void
    {
        $this->makeCourse(null, ['title' => 'Hidden Draft', 'published' => false, 'status' => 'draft']);

        foreach (['student', 'instructor'] as $role) {
            $this->withBearer($this->makeUser($role))->getJson('/api/courses/hidden-draft')->assertNotFound();
        }
    }

    public function test_an_administrator_can_open_an_unpublished_course(): void
    {
        $course = $this->makeCourse(null, ['title' => 'Staff Preview', 'published' => false, 'status' => 'draft']);

        // Sanctum::actingAs makes Sanctum the default guard, which this public route reads the user from.
        Sanctum::actingAs($this->makeUser('admin'));

        $this->getJson('/api/courses/staff-preview')
            ->assertOk()
            ->assertJsonPath('id', (string) $course->id);
    }
}
