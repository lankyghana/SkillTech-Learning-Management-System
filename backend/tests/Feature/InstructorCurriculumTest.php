<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\CourseModule;
use App\Models\SecurityAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Instructors build the modules and lessons of the courses they teach (#68). Drafts never reach
 * students, reordering is what students see, and removing archives instead of erasing.
 */
class InstructorCurriculumTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $instructor;

    private User $student;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->instructor = $this->makeUser('instructor');
        $this->course = $this->makeCourse($this->instructor, ['title' => 'Web Development']);
        $this->student = $this->makeUser();
        $this->makeEnrollment($this->student, $this->course);
    }

    private function url(string $suffix = ''): string
    {
        return "/api/courses/{$this->course->id}{$suffix}";
    }

    private function addModule(string $title, ?User $as = null): string
    {
        $modules = $this->withBearer($as ?? $this->instructor)
            ->postJson($this->url('/modules'), ['title' => $title])
            ->assertCreated()
            ->json('data.modules');

        return collect($modules)->firstWhere('title', $title)['id'];
    }

    private function addLesson(string $moduleId, string $title, bool $published = false): string
    {
        $modules = $this->withBearer($this->instructor)
            ->postJson($this->url("/modules/{$moduleId}/lessons"), ['title' => $title, 'content' => "<p>{$title}</p>", 'published' => $published])
            ->assertCreated()
            ->json('data.modules');

        return collect(collect($modules)->firstWhere('id', $moduleId)['lessons'])->firstWhere('title', $title)['id'];
    }

    private function publishModule(string $moduleId, bool $published = true): void
    {
        $this->withBearer($this->instructor)->putJson($this->url("/modules/{$moduleId}"), ['published' => $published])->assertOk();
    }

    /** What a student sees in the public outline: module titles with their lesson titles. */
    private function studentOutline(): array
    {
        return collect($this->withBearer($this->student)->getJson($this->url('/curriculum'))->assertOk()->json('modules'))
            ->mapWithKeys(fn (array $module) => [$module['title'] => array_column($module['lessons'], 'title')])
            ->all();
    }

    public function test_an_instructor_builds_a_module_and_lesson_that_start_as_drafts(): void
    {
        $module = $this->addModule('Layout');
        $this->addLesson($module, 'The box model');

        $outline = $this->withBearer($this->instructor)->getJson($this->url('/modules'))->assertOk()->json('data.modules');
        $this->assertCount(1, $outline);
        $this->assertFalse($outline[0]['published']);
        $this->assertSame('The box model', $outline[0]['lessons'][0]['title']);
        $this->assertFalse($outline[0]['lessons'][0]['published']);
        $this->assertFalse($outline[0]['lessons'][0]['visible_to_students']);

        $this->assertTrue(SecurityAuditLog::query()->where('event', 'course.module.added')->exists());
        $this->assertTrue(SecurityAuditLog::query()->where('event', 'course.lesson.added')->exists());
    }

    public function test_students_see_a_lesson_only_when_it_and_its_module_are_published(): void
    {
        $module = $this->addModule('Layout');
        $lesson = $this->addLesson($module, 'The box model');
        $this->addLesson($module, 'Positioning');

        $this->assertSame([], $this->studentOutline());

        // A published lesson in a draft module is still hidden.
        $this->withBearer($this->instructor)->putJson($this->url("/lessons/{$lesson}"), ['published' => true])->assertOk();
        $this->assertSame([], $this->studentOutline());

        $this->publishModule($module);
        $this->assertSame(['Layout' => ['The box model']], $this->studentOutline());

        // The student dashboard lists published modules only.
        $this->addModule('Responsive design');
        $dashboard = $this->withBearer($this->student)->getJson("/api/student/courses/{$this->course->id}/dashboard")->assertOk();
        $this->assertSame(['Layout'], array_column($dashboard->json('modules'), 'title'));

        // Unpublishing hides it again, and nothing in the response mentions publication.
        $this->publishModule($module, false);
        $response = $this->withBearer($this->student)->getJson($this->url('/curriculum'))->assertOk();
        $this->assertSame([], $response->json('modules'));
        $this->assertSame(['Layout', 'Responsive design'], array_column(
            $this->withBearer($this->instructor)->getJson($this->url('/curriculum'))->json('modules'), 'title'
        ));
    }

    public function test_drafts_stay_hidden_from_guests_and_students_by_any_route(): void
    {
        $module = $this->addModule('Layout');
        $lesson = $this->addLesson($module, 'Secret draft');

        $this->assertStringNotContainsString('Secret draft', $this->asGuest()->getJson($this->url('/curriculum'))->assertOk()->getContent());
        $this->assertStringNotContainsString('Secret draft', $this->withBearer($this->student)->getJson($this->url('/curriculum'))->getContent());

        // The editing routes are not open to students at all.
        $this->withBearer($this->student)->getJson($this->url('/modules'))->assertForbidden();
        $this->withBearer($this->student)->putJson($this->url("/lessons/{$lesson}"), ['published' => true])->assertForbidden();
        $this->assertFalse(CourseLesson::query()->findOrFail($lesson)->published);
    }

    public function test_reordering_modules_and_lessons_is_what_students_see(): void
    {
        $first = $this->addModule('HTML');
        $second = $this->addModule('CSS');
        $a = $this->addLesson($second, 'Selectors', true);
        $b = $this->addLesson($second, 'Cascade', true);
        $this->publishModule($first);
        $this->publishModule($second);

        $this->withBearer($this->instructor)->putJson($this->url('/modules/order'), ['ids' => [$second, $first]])->assertOk();
        $this->withBearer($this->instructor)->putJson($this->url("/modules/{$second}/lessons/order"), ['ids' => [$b, $a]])->assertOk();

        $this->assertSame(['CSS' => ['Cascade', 'Selectors'], 'HTML' => []], $this->studentOutline());
        $this->assertSame(['CSS', 'HTML'], array_keys($this->studentOutline()));
    }

    public function test_a_reorder_must_list_every_item_exactly_once(): void
    {
        $first = $this->addModule('HTML');
        $this->addModule('CSS');

        $this->withBearer($this->instructor)->putJson($this->url('/modules/order'), ['ids' => [$first]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids');
    }

    public function test_an_instructor_edits_a_lesson(): void
    {
        $module = $this->addModule('Layout');
        $lesson = $this->addLesson($module, 'Grid');

        $this->withBearer($this->instructor)->putJson($this->url("/lessons/{$lesson}"), [
            'title' => 'CSS Grid basics',
            'content' => '<h2>What Grid solves</h2>',
        ])->assertOk();

        $saved = CourseLesson::query()->findOrFail($lesson);
        $this->assertSame('CSS Grid basics', $saved->title);
        $this->assertSame('<h2>What Grid solves</h2>', $saved->content);

        $log = SecurityAuditLog::query()->where('event', 'course.lesson.updated')->latest('id')->firstOrFail();
        $this->assertContains('content', $log->context['after']['changed']);
        // The lesson text is not copied into the audit log.
        $this->assertStringNotContainsString('What Grid solves', json_encode($log->context));
    }

    public function test_removing_a_lesson_archives_it_and_keeps_its_record(): void
    {
        $module = $this->addModule('Layout');
        $lesson = $this->addLesson($module, 'The box model', true);
        $this->publishModule($module);

        $this->withBearer($this->instructor)->deleteJson($this->url("/lessons/{$lesson}"))->assertOk()->assertJsonPath('data.modules.0.lessons', []);

        // Gone for students and for the editor, but the row and its id remain for progress (#55).
        $this->assertSame(['Layout' => []], $this->studentOutline());
        $this->assertSoftDeleted('course_lessons', ['id' => $lesson]);
        $this->assertSame('The box model', CourseLesson::withTrashed()->findOrFail($lesson)->title);
        $this->assertTrue(SecurityAuditLog::query()->where('event', 'course.lesson.removed')->exists());
    }

    public function test_removing_a_module_archives_it_with_its_lessons(): void
    {
        $module = $this->addModule('Layout');
        $lesson = $this->addLesson($module, 'The box model');

        $this->withBearer($this->instructor)->deleteJson($this->url("/modules/{$module}"))->assertOk()->assertJsonPath('data.modules', []);

        $this->assertSoftDeleted('course_modules', ['id' => $module]);
        $this->assertSoftDeleted('course_lessons', ['id' => $lesson]);
        $this->assertSame(0, $this->course->modules()->count());
    }

    public function test_an_instructor_cannot_change_a_course_they_do_not_teach(): void
    {
        $module = $this->addModule('Layout');
        $other = $this->makeUser('instructor');

        $this->withBearer($other)->getJson($this->url('/modules'))->assertForbidden();
        $this->withBearer($other)->postJson($this->url('/modules'), ['title' => 'Mine'])->assertForbidden();
        $this->withBearer($other)->putJson($this->url("/modules/{$module}"), ['published' => true])->assertForbidden();
        $this->withBearer($other)->deleteJson($this->url("/modules/{$module}"))->assertForbidden();

        $this->assertFalse(CourseModule::query()->findOrFail($module)->published);
    }

    public function test_items_of_another_course_are_not_found_through_this_one(): void
    {
        $otherCourse = $this->makeCourse($this->instructor, ['title' => 'Data Analysis']);
        $foreign = CourseModule::query()->create(['course_id' => $otherCourse->id, 'title' => 'Elsewhere', 'order_index' => 1]);

        $this->withBearer($this->instructor)->putJson($this->url("/modules/{$foreign->id}"), ['title' => 'Taken'])->assertNotFound();
        $this->assertSame('Elsewhere', $foreign->fresh()->title);
    }

    public function test_an_administrator_saving_the_whole_curriculum_keeps_drafts_as_drafts(): void
    {
        $admin = $this->makeUser('admin');
        $module = $this->addModule('Layout');
        $this->addLesson($module, 'Draft lesson');

        // The administrator page loads the outline (with publication state) and saves it back.
        $loaded = $this->withBearer($admin)->getJson($this->url('/curriculum'))->assertOk()->json('modules');
        $this->assertFalse($loaded[0]['published']);

        $this->withBearer($admin)->postJson("/api/admin/courses/{$this->course->id}/curriculum", ['modules' => $loaded])->assertOk();

        $this->assertSame([], $this->studentOutline());
        // The replaced rows are archived, not erased.
        $this->assertSame(1, CourseModule::onlyTrashed()->where('course_id', $this->course->id)->count());
        $this->assertSame(1, CourseLesson::onlyTrashed()->count());
    }
}
