<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * A lesson carries formatted text and one YouTube video. The video is stored in one canonical form,
 * is part of the paid content (only entitled people receive it), and survives the administrator's
 * save-everything screen.
 */
class LessonVideoTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const CANONICAL = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';

    private User $instructor;

    private User $student;

    private Course $course;

    private string $moduleId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->instructor = $this->makeUser('instructor');
        $this->course = $this->makeCourse($this->instructor, ['title' => 'Graphic Design']);
        $this->student = $this->makeUser();
        $this->makeEnrollment($this->student, $this->course);

        $modules = $this->withBearer($this->instructor)->postJson($this->url('/modules'), ['title' => 'Colour'])->assertCreated()->json('data.modules');
        $this->moduleId = $modules[0]['id'];
        $this->withBearer($this->instructor)->putJson($this->url("/modules/{$this->moduleId}"), ['published' => true])->assertOk();
    }

    private function url(string $suffix = ''): string
    {
        return "/api/courses/{$this->course->id}{$suffix}";
    }

    private function addLesson(array $extra = []): array
    {
        $modules = $this->withBearer($this->instructor)
            ->postJson($this->url("/modules/{$this->moduleId}/lessons"), ['title' => 'Colour theory', 'published' => true] + $extra)
            ->assertCreated()
            ->json('data.modules');

        return $modules[0]['lessons'][0];
    }

    public function test_a_lesson_keeps_its_formatted_text_and_a_youtube_video_with_a_title(): void
    {
        $lesson = $this->addLesson([
            'content' => '<h2>Hue</h2><p>Learn <strong>colour</strong> and <em>tone</em>.</p>',
            'video_url' => 'https://youtu.be/dQw4w9WgXcQ?t=5',
            'video_title' => '  Colour in ten minutes ',
        ]);

        $this->assertSame('<h2>Hue</h2><p>Learn <strong>colour</strong> and <em>tone</em>.</p>', $lesson['content']);
        $this->assertSame(self::CANONICAL, $lesson['video_url']);
        $this->assertSame('Colour in ten minutes', $lesson['video_title']);
    }

    public function test_the_video_can_be_changed_and_removed(): void
    {
        $lesson = $this->addLesson(['video_url' => self::CANONICAL, 'video_title' => 'Intro']);

        $changed = $this->withBearer($this->instructor)
            ->putJson($this->url("/lessons/{$lesson['id']}"), ['video_url' => 'https://www.youtube.com/embed/9bZkp7q19f0'])
            ->assertOk()->json('data.modules.0.lessons.0');
        $this->assertSame('https://www.youtube.com/watch?v=9bZkp7q19f0', $changed['video_url']);
        $this->assertSame('Intro', $changed['video_title'], 'the title is untouched when only the link is sent');

        $removed = $this->withBearer($this->instructor)
            ->putJson($this->url("/lessons/{$lesson['id']}"), ['video_url' => '', 'video_title' => ''])
            ->assertOk()->json('data.modules.0.lessons.0');
        $this->assertNull($removed['video_url']);
        $this->assertNull($removed['video_title']);
    }

    public function test_only_a_youtube_link_is_accepted(): void
    {
        foreach (['https://vimeo.com/123', 'javascript:alert(1)', 'not a link', 'https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ'] as $bad) {
            $this->withBearer($this->instructor)
                ->postJson($this->url("/modules/{$this->moduleId}/lessons"), ['title' => 'Bad', 'video_url' => $bad])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('video_url');
        }

        $this->assertSame(0, CourseLesson::query()->count());
    }

    public function test_lesson_text_is_cleaned_when_saved_but_keeps_links(): void
    {
        $lesson = $this->addLesson(['content' => '<p onclick="x()">Hi <script>alert(1)</script><a href="javascript:alert(1)">bad</a> <a href="https://example.com">good</a></p>']);

        $this->assertSame('<p>Hi bad <a href="https://example.com" target="_blank" rel="noopener noreferrer">good</a></p>', $lesson['content']);
    }

    public function test_an_enrolled_student_receives_the_video_and_a_stranger_does_not(): void
    {
        $this->addLesson(['content' => '<p>Body</p>', 'video_url' => self::CANONICAL, 'video_title' => 'Intro']);

        $mine = $this->withBearer($this->student)->getJson($this->url('/curriculum'))->assertOk()->json('modules.0.lessons.0');
        $this->assertSame(self::CANONICAL, $mine['video_url']);
        $this->assertSame('Intro', $mine['video_title']);

        $outsider = $this->makeUser();
        $theirs = $this->withBearer($outsider)->getJson($this->url('/curriculum'))->assertOk()->json('modules.0.lessons.0');
        $this->assertNull($theirs['video_url']);
        $this->assertNull($theirs['video_title']);
        $this->assertNull($theirs['content']);

        $guest = $this->asGuest()->getJson($this->url('/curriculum'))->assertOk()->json('modules.0.lessons.0');
        $this->assertNull($guest['video_url']);
    }

    public function test_a_lesson_still_saves_without_any_video(): void
    {
        $lesson = $this->addLesson(['content' => '<p>Just text</p>']);

        $this->assertNull($lesson['video_url']);
        $this->assertNull($lesson['video_title']);
    }

    public function test_the_administrator_save_everything_screen_keeps_the_video(): void
    {
        $admin = $this->makeUser('admin');
        $this->addLesson(['video_url' => self::CANONICAL, 'video_title' => 'Intro', 'content' => '<p>Body</p>']);

        $loaded = $this->withBearer($admin)->getJson($this->url('/curriculum'))->assertOk()->json('modules');
        $this->assertSame(self::CANONICAL, $loaded[0]['lessons'][0]['video_url']);

        $saved = $this->withBearer($admin)->postJson("/api/admin/courses/{$this->course->id}/curriculum", ['modules' => $loaded])->assertOk()->json('modules.0.lessons.0');

        $this->assertSame(self::CANONICAL, $saved['video_url']);
        $this->assertSame('Intro', $saved['video_title']);
        $this->assertSame('<p>Body</p>', $saved['content']);
    }

    public function test_the_save_everything_screen_refuses_a_bad_video_link(): void
    {
        $admin = $this->makeUser('admin');
        $modules = [['title' => 'M', 'lessons' => [['title' => 'L', 'video_url' => 'https://vimeo.com/1']]]];

        $this->withBearer($admin)->postJson("/api/admin/courses/{$this->course->id}/curriculum", ['modules' => $modules])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('modules.0.lessons.0.video_url');
    }
}
