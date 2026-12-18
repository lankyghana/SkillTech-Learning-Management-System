<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/** Course descriptions are rich text, reduced to a safe subset whichever way they are saved. */
class CourseDescriptionTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser('admin');
        Setting::setValue('platform_currency', 'GHS');
    }

    private function newCourse(array $overrides = [])
    {
        return $this->withBearer($this->admin)->postJson('/api/courses', array_merge([
            'title' => 'Rich ' . uniqid(),
            'description' => '<p>Hello</p>',
            'start_date' => now()->addDays(10)->toIso8601String(),
        ], $overrides));
    }

    public function test_formatting_is_stored_and_returned(): void
    {
        $html = '<h2>What you learn</h2><p>Build <strong>real</strong> things</p><ul><li>APIs</li></ul><ol><li>Plan</li></ol>';
        $id = $this->newCourse(['description' => $html])->assertCreated()->json('id');

        $this->assertSame($html, Course::findOrFail($id)->description);
        $this->getJson('/api/courses/' . Course::findOrFail($id)->slug)->assertOk()->assertJsonPath('description', $html);
    }

    public function test_script_is_removed_before_it_is_stored(): void
    {
        $id = $this->newCourse([
            'description' => '<p onclick="x()">Hi</p><script>alert(1)</script><img src=x onerror=alert(2)><a href="javascript:alert(3)">go</a>',
        ])->assertCreated()->json('id');

        $stored = Course::findOrFail($id)->description;
        $this->assertSame('<p>Hi</p>go', $stored);
        $this->assertStringNotContainsString('script', strtolower($stored));
        $this->assertStringNotContainsString('onerror', $stored);
    }

    public function test_an_update_is_cleaned_too(): void
    {
        $course = $this->makeCourse();

        $this->withBearer($this->admin)->putJson("/api/courses/{$course->id}", [
            'description' => '<h2>New</h2><script>alert(1)</script>',
        ])->assertOk();

        $this->assertSame('<h2>New</h2>', $course->fresh()->description);
    }

    public function test_an_instructor_cannot_store_a_script_either(): void
    {
        $instructor = $this->makeUser('instructor');
        $course = $this->makeCourse($instructor);

        $this->withBearer($instructor)->putJson("/api/courses/{$course->id}", [
            'description' => '<p>Mine</p><iframe src="https://evil.test"></iframe>',
        ])->assertOk();

        $this->assertSame('<p>Mine</p>', $course->fresh()->description);
    }

    public function test_a_description_with_nothing_visible_is_refused(): void
    {
        $this->newCourse(['description' => '<p></p>'])->assertStatus(422)->assertJsonValidationErrors('description');
        $this->newCourse(['description' => '<script>alert(1)</script>'])->assertStatus(422)->assertJsonValidationErrors('description');

        $course = $this->makeCourse();
        $this->withBearer($this->admin)->putJson("/api/courses/{$course->id}", ['description' => '<p> </p>'])
            ->assertStatus(422)->assertJsonValidationErrors('description');
        $this->assertSame('Test description', $course->fresh()->description);
    }

    public function test_plain_text_from_before_the_editor_is_unchanged(): void
    {
        $text = "First paragraph.\n\nSecond & last.";
        $id = $this->newCourse(['description' => $text])->assertCreated()->json('id');

        $this->assertSame($text, Course::findOrFail($id)->description);
    }

    public function test_an_oversized_description_is_refused(): void
    {
        $this->newCourse(['description' => '<p>' . str_repeat('a', 12001) . '</p>'])
            ->assertStatus(422)->assertJsonValidationErrors('description');
    }
}
