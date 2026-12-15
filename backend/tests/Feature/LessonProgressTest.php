<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\CourseModule;
use App\Models\User;
use App\Services\CourseProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Lesson completion and course progress (#55): one recorded fact per student per lesson, one
 * definition of progress, the same figure on the dashboard, the course list and the course page.
 */
class LessonProgressTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private Course $course;

    private User $student;

    private CourseModule $module;

    /** @var list<CourseLesson> */
    private array $lessons = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->course = $this->makeCourse();
        $this->student = $this->makeUser();
        $this->makeEnrollment($this->student, $this->course);
        $this->module = $this->module($this->course);
        foreach (['One', 'Two', 'Three', 'Four'] as $i => $title) {
            $this->lessons[] = $this->lesson($this->module, $title, $i + 1);
        }
    }

    private function module(Course $course, bool $published = true): CourseModule
    {
        return CourseModule::create(['course_id' => $course->id, 'title' => 'Module ' . uniqid(), 'order_index' => 1, 'published' => $published]);
    }

    private function lesson(CourseModule $module, string $title, int $order, bool $published = true): CourseLesson
    {
        return CourseLesson::create(['module_id' => $module->id, 'title' => $title, 'order_index' => $order, 'published' => $published]);
    }

    private function path(CourseLesson $lesson, ?Course $course = null): string
    {
        return '/api/student/courses/' . ($course ?? $this->course)->id . '/lessons/' . $lesson->id . '/completion';
    }

    private function complete(CourseLesson $lesson, ?User $as = null, ?Course $course = null)
    {
        return $this->withBearer($as ?? $this->student)->putJson($this->path($lesson, $course));
    }

    private function uncomplete(CourseLesson $lesson, ?User $as = null)
    {
        return $this->withBearer($as ?? $this->student)->deleteJson($this->path($lesson));
    }

    /** The figure as each of the three screens reports it. @return array{dashboard: int, list: int, course: int} */
    private function figures(?User $as = null, ?Course $course = null): array
    {
        $as ??= $this->student;
        $course ??= $this->course;

        $dashboard = collect($this->withBearer($as)->getJson('/api/student/dashboard')->assertOk()->json('enrollments'))
            ->firstWhere('course_id', (string) $course->id);
        $list = collect($this->withBearer($as)->getJson('/api/student/courses')->assertOk()->json())
            ->firstWhere('id', (string) $course->id);
        $page = $this->withBearer($as)->getJson("/api/student/courses/{$course->id}/dashboard")->assertOk()->json('enrollment');

        return [
            'dashboard' => $dashboard['progress_percentage'],
            'list' => $list['progress_percentage'],
            'course' => $page['progress_percentage'],
        ];
    }

    public function test_a_new_enrolment_has_no_progress_on_every_screen(): void
    {
        $this->assertSame(['dashboard' => 0, 'list' => 0, 'course' => 0], $this->figures());
    }

    public function test_completing_a_lesson_is_recorded_and_the_response_carries_the_new_progress(): void
    {
        $this->complete($this->lessons[0])
            ->assertOk()
            ->assertJsonPath('data.lesson_id', (string) $this->lessons[0]->id)
            ->assertJsonPath('data.completed', true)
            ->assertJsonPath('data.progress', ['progress_percentage' => 25, 'completed_lessons' => 1, 'total_lessons' => 4]);

        $this->assertDatabaseHas('lesson_completions', [
            'student_id' => $this->student->id,
            'course_id' => (string) $this->course->id,
            'lesson_id' => (string) $this->lessons[0]->id,
        ]);
    }

    public function test_the_same_figure_appears_on_the_dashboard_the_list_and_the_course_page(): void
    {
        $this->complete($this->lessons[0]);
        $this->assertSame(['dashboard' => 25, 'list' => 25, 'course' => 25], $this->figures());

        $this->complete($this->lessons[1]);
        $this->complete($this->lessons[2]);
        $this->assertSame(['dashboard' => 75, 'list' => 75, 'course' => 75], $this->figures());

        $this->complete($this->lessons[3]);
        $this->assertSame(['dashboard' => 100, 'list' => 100, 'course' => 100], $this->figures());
    }

    public function test_the_course_page_marks_which_lessons_are_complete(): void
    {
        $this->complete($this->lessons[1]);

        $lessons = $this->withBearer($this->student)->getJson("/api/student/courses/{$this->course->id}/dashboard")
            ->assertOk()->json('modules.0.lessons');

        $this->assertSame([false, true, false, false], array_column($lessons, 'completed'));
    }

    public function test_progress_survives_signing_out_and_back_in(): void
    {
        $student = User::factory()->create([
            'email' => 'progress@example.com',
            'password' => bcrypt('password1'),
            'role' => 'student',
            'status' => 'active',
            'has_active_enrollment' => true,
        ]);
        $this->makeEnrollment($student, $this->course);

        $first = $this->asGuest()->postJson('/api/login', ['email' => $student->email, 'password' => 'password1', 'login_as' => 'student'])->assertOk()->json('token');
        $this->withToken($first)->putJson($this->path($this->lessons[0]))->assertOk();
        $this->withToken($first)->postJson('/api/logout')->assertOk();

        $second = $this->asGuest()->postJson('/api/login', ['email' => $student->email, 'password' => 'password1', 'login_as' => 'student'])->assertOk()->json('token');
        $this->assertNotSame($first, $second);

        $this->app['auth']->forgetGuards();
        $this->assertSame(
            ['dashboard' => 25, 'list' => 25, 'course' => 25],
            [
                'dashboard' => collect($this->withToken($second)->getJson('/api/student/dashboard')->json('enrollments'))->firstWhere('course_id', (string) $this->course->id)['progress_percentage'],
                'list' => collect($this->withToken($second)->getJson('/api/student/courses')->json())->firstWhere('id', (string) $this->course->id)['progress_percentage'],
                'course' => $this->withToken($second)->getJson("/api/student/courses/{$this->course->id}/dashboard")->json('enrollment.progress_percentage'),
            ]
        );
    }

    public function test_completing_twice_changes_nothing_and_keeps_the_first_time(): void
    {
        $this->travelTo(now()->setTime(9, 0));
        $first = $this->complete($this->lessons[0])->assertOk()->json('data.completed_at');
        $this->travelTo(now()->addDay());
        $second = $this->complete($this->lessons[0])->assertOk();

        $this->assertSame(1, DB::table('lesson_completions')->count());
        $this->assertSame($first, $second->json('data.completed_at'));
        $second->assertJsonPath('data.progress.progress_percentage', 25);
    }

    public function test_a_lesson_can_be_marked_not_complete_again_and_that_is_repeatable(): void
    {
        $this->complete($this->lessons[0]);

        $this->uncomplete($this->lessons[0])
            ->assertOk()
            ->assertJsonPath('data.completed', false)
            ->assertJsonPath('data.completed_at', null)
            ->assertJsonPath('data.progress.progress_percentage', 0);
        $this->uncomplete($this->lessons[0])->assertOk();

        $this->assertSame(0, DB::table('lesson_completions')->count());
        $this->assertSame(['dashboard' => 0, 'list' => 0, 'course' => 0], $this->figures());
    }

    public function test_progress_is_rounded_down_so_one_hundred_means_every_lesson(): void
    {
        $this->assertSame(0, CourseProgress::percentage(0, 0));
        $this->assertSame(33, CourseProgress::percentage(1, 3));
        $this->assertSame(66, CourseProgress::percentage(2, 3));
        $this->assertSame(99, CourseProgress::percentage(199, 200));
        $this->assertSame(100, CourseProgress::percentage(3, 3));
    }

    public function test_adding_a_lesson_recomputes_progress_for_students_already_enrolled(): void
    {
        foreach ($this->lessons as $lesson) {
            $this->complete($lesson);
        }
        $this->assertSame(['dashboard' => 100, 'list' => 100, 'course' => 100], $this->figures());

        $this->lesson($this->module, 'Five', 5);

        $this->assertSame(['dashboard' => 80, 'list' => 80, 'course' => 80], $this->figures());
        $this->withBearer($this->student)->getJson("/api/student/courses/{$this->course->id}/dashboard")
            ->assertJsonPath('enrollment.completed_lessons', 4)
            ->assertJsonPath('enrollment.total_lessons', 5);
    }

    public function test_a_lesson_added_in_an_unpublished_module_or_as_a_draft_does_not_count_until_published(): void
    {
        $this->complete($this->lessons[0]);
        $draftModule = $this->module($this->course, false);
        $inDraftModule = $this->lesson($draftModule, 'In a draft module', 1);
        $draft = $this->lesson($this->module, 'Draft', 9, false);

        $this->assertSame(['dashboard' => 25, 'list' => 25, 'course' => 25], $this->figures());

        $draft->update(['published' => true]);
        $this->assertSame(['dashboard' => 20, 'list' => 20, 'course' => 20], $this->figures());

        $draftModule->update(['published' => true]);
        $this->assertSame(16, $this->figures()['course']);
        $this->assertNotNull($inDraftModule->id);
    }

    public function test_archiving_or_hiding_a_lesson_stops_it_counting_and_its_completion_is_kept(): void
    {
        $this->complete($this->lessons[0]);
        $this->complete($this->lessons[1]);
        $this->assertSame(50, $this->figures()['course']);

        // The finished lesson is archived: 1 of 3 now.
        $this->lessons[0]->delete();
        $this->assertSame(33, $this->figures()['course']);
        $this->assertSame(2, DB::table('lesson_completions')->count());

        // An unfinished one is hidden: 1 of 2.
        $this->lessons[3]->update(['published' => false]);
        $this->assertSame(50, $this->figures()['course']);

        // Restoring brings the finished lesson back into the count.
        $this->lessons[0]->restore();
        $this->assertSame(66, $this->figures()['course']);
    }

    public function test_a_course_without_lessons_has_zero_progress(): void
    {
        $empty = $this->makeCourse();
        $this->makeEnrollment($this->student, $empty);

        $this->assertSame(['dashboard' => 0, 'list' => 0, 'course' => 0], $this->figures(null, $empty));
    }

    public function test_progress_is_kept_per_course(): void
    {
        $other = $this->makeCourse();
        $this->makeEnrollment($this->student, $other);
        $otherLesson = $this->lesson($this->module($other), 'Only', 1);

        $this->complete($this->lessons[0]);
        $this->complete($otherLesson, null, $other);

        $this->assertSame(25, $this->figures(null, $this->course)['course']);
        $this->assertSame(100, $this->figures(null, $other)['course']);
    }

    public function test_another_students_progress_cannot_be_read(): void
    {
        $other = $this->makeUser();
        $this->makeEnrollment($other, $this->course);
        $this->complete($this->lessons[0]);
        $this->complete($this->lessons[1]);

        $this->assertSame(0, $this->figures($other)['course']);
        $lessons = $this->withBearer($other)->getJson("/api/student/courses/{$this->course->id}/dashboard")->json('modules.0.lessons');
        $this->assertSame([false, false, false, false], array_column($lessons, 'completed'));
        $this->assertSame(50, $this->figures()['course']);
    }

    public function test_another_student_cannot_change_a_students_progress(): void
    {
        $other = $this->makeUser();
        $this->makeEnrollment($other, $this->course);
        $this->complete($this->lessons[0]);

        // Their own calls only ever touch their own record: there is nobody else to name.
        $this->uncomplete($this->lessons[0], $other)->assertOk();
        $this->complete($this->lessons[2], $other)->assertOk();

        $mine = DB::table('lesson_completions')->where('student_id', $this->student->id)->pluck('lesson_id')->all();
        $this->assertSame([(string) $this->lessons[0]->id], $mine);
        $theirs = DB::table('lesson_completions')->where('student_id', $other->id)->pluck('lesson_id')->all();
        $this->assertSame([(string) $this->lessons[2]->id], $theirs);
    }

    public function test_a_student_who_is_not_enrolled_cannot_record_or_read_progress(): void
    {
        $outsider = $this->makeUser();

        // Not found, as the course page is for someone who is not enrolled.
        $this->complete($this->lessons[0], $outsider)->assertNotFound();
        $this->uncomplete($this->lessons[0], $outsider)->assertNotFound();
        $this->assertSame(0, DB::table('lesson_completions')->count());
    }

    public function test_a_withdrawn_student_cannot_record_progress(): void
    {
        $other = $this->makeUser();
        $this->makeEnrollment($other, $this->course, ['status' => 'withdrawn']);

        $this->complete($this->lessons[0], $other)->assertStatus(403);
        $this->assertSame(0, DB::table('lesson_completions')->count());
    }

    public function test_the_lesson_must_be_a_visible_lesson_of_that_course(): void
    {
        $other = $this->makeCourse();
        $foreign = $this->lesson($this->module($other), 'Elsewhere', 1);
        $draft = $this->lesson($this->module($this->course), 'Draft', 1, false);
        $archived = $this->lesson($this->module($this->course), 'Archived', 2);
        $archived->delete();

        $this->complete($foreign)->assertNotFound();
        $this->complete($draft)->assertNotFound();
        $this->complete($archived)->assertNotFound();
        $this->withBearer($this->student)->putJson('/api/student/courses/' . $this->course->id . '/lessons/' . \Illuminate\Support\Str::uuid() . '/completion')->assertNotFound();
        $this->assertSame(0, DB::table('lesson_completions')->count());
    }

    public function test_a_locked_course_does_not_accept_completions_like_it_does_not_show_content(): void
    {
        DB::table('enrollments')->where('student_id', $this->student->id)->update(['access_locked' => true]);

        $this->complete($this->lessons[0])->assertForbidden();
        $this->assertSame(0, DB::table('lesson_completions')->count());
    }

    public function test_a_course_that_has_not_started_does_not_accept_completions(): void
    {
        $this->course->update(['start_date' => now()->addWeek()]);

        $this->complete($this->lessons[0])->assertForbidden();
        $this->assertSame(0, DB::table('lesson_completions')->count());
    }

    public function test_guests_cannot_record_progress(): void
    {
        $this->asGuest()->putJson($this->path($this->lessons[0]))->assertUnauthorized();
        $this->asGuest()->deleteJson($this->path($this->lessons[0]))->assertUnauthorized();
    }

    public function test_staff_accounts_are_not_students_and_cannot_use_the_student_routes(): void
    {
        foreach (['instructor', 'admin'] as $role) {
            $this->complete($this->lessons[0], $this->makeUser($role))->assertForbidden();
        }
        $this->assertSame(0, DB::table('lesson_completions')->count());
    }

    public function test_deleting_a_lesson_for_good_removes_its_completions(): void
    {
        $this->complete($this->lessons[0]);

        $this->lessons[0]->forceDelete();

        $this->assertSame(0, DB::table('lesson_completions')->count());
    }

    public function test_one_completion_per_student_per_lesson_is_enforced_by_the_database(): void
    {
        $this->complete($this->lessons[0]);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('lesson_completions')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'student_id' => $this->student->id,
            'course_id' => (string) $this->course->id,
            'lesson_id' => (string) $this->lessons[0]->id,
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_before_the_migration_has_run_progress_reads_zero_and_completing_says_so(): void
    {
        Schema::drop('lesson_completions');

        $this->assertSame(['dashboard' => 0, 'list' => 0, 'course' => 0], $this->figures());
        $this->complete($this->lessons[0])->assertStatus(503);
    }
}
