<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseModule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * An instructor sees and opens exactly the courses they hold a current assignment for (#66).
 */
class InstructorCoursesTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $instructor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->instructor = $this->makeUser('instructor');
    }

    /** A course created by someone else, with the instructor assigned for the given period. */
    private function assign(array $period = [], array $course = [], string $role = 'assistant'): Course
    {
        $created = $this->makeCourse($this->makeUser('instructor'), $course);
        $created->instructorAssignments()->create([
            'instructor_id' => $this->instructor->id,
            'role' => $role,
            'starts_on' => now()->subWeek()->toDateString(),
            ...$period,
        ]);

        return $created;
    }

    private function listedIds(): array
    {
        return collect($this->withBearer($this->instructor)->getJson('/api/instructor/courses')->assertOk()->json('data'))
            ->pluck('id')->sort()->values()->all();
    }

    public function test_the_listing_matches_the_current_assignments_exactly(): void
    {
        $current = $this->assign(['ends_on' => now()->addMonth()->toDateString()]);
        $openEnded = $this->assign();
        $draft = $this->assign(course: ['status' => 'draft', 'published' => false]);
        $own = $this->makeCourse($this->instructor);

        $this->assign(['ends_on' => now()->subDay()->toDateString()]);
        $this->assign(['starts_on' => now()->addDay()->toDateString()]);
        $this->makeCourse();

        $expected = collect([$current, $openEnded, $draft, $own])->map(fn (Course $c) => (string) $c->id)->sort()->values()->all();
        $this->assertSame($expected, $this->listedIds());
    }

    public function test_each_course_carries_the_instructors_role_period_and_counts(): void
    {
        $course = $this->assign(['starts_on' => '2026-09-14', 'ends_on' => now()->addMonth()->toDateString()]);
        CourseModule::create(['course_id' => $course->id, 'title' => 'Week 1', 'order_index' => 1]);
        $this->makeEnrollment($this->makeUser(), $course, ['status' => 'active']);
        $this->makeEnrollment($this->makeUser(), $course, ['status' => 'withdrawn']);

        $this->travelTo('2026-12-05');
        $this->withBearer($this->instructor)->getJson('/api/instructor/courses')
            ->assertOk()
            ->assertJsonPath('data.0.id', (string) $course->id)
            ->assertJsonPath('data.0.assignment.role', 'assistant')
            ->assertJsonPath('data.0.assignment.starts_on', '2026-09-14')
            ->assertJsonPath('data.0.modules_count', 1)
            ->assertJsonPath('data.0.students_count', 1)
            ->assertJsonMissingPath('data.0.description');
    }

    public function test_an_assigned_course_opens_by_id(): void
    {
        $course = $this->assign(course: ['status' => 'draft', 'published' => false]);

        $this->withBearer($this->instructor)->getJson("/api/instructor/courses/{$course->id}")
            ->assertOk()
            ->assertJsonPath('data.id', (string) $course->id)
            ->assertJsonPath('data.description', 'Test description')
            ->assertJsonPath('data.status', 'draft');
    }

    public function test_an_unassigned_course_is_refused_by_id(): void
    {
        $other = $this->makeCourse();
        $ended = $this->assign(['ends_on' => now()->subDay()->toDateString()]);
        $upcoming = $this->assign(['starts_on' => now()->addDay()->toDateString()]);

        foreach ([$other, $ended, $upcoming] as $course) {
            $this->withBearer($this->instructor)->getJson("/api/instructor/courses/{$course->id}")
                ->assertForbidden()
                ->assertJsonMissing(['title' => $course->title]);
        }

        $this->withBearer($this->instructor)->getJson('/api/instructor/courses/' . fake()->uuid())->assertNotFound();
    }

    public function test_ending_the_assignment_removes_the_course_from_the_listing_and_the_api(): void
    {
        $course = $this->assign();
        $assignment = $course->instructorAssignments()->where('instructor_id', $this->instructor->id)->firstOrFail();
        $taught = $this->makeAssignment($course, $this->makeUser('instructor'));
        $this->assertSame([(string) $course->id], $this->listedIds());

        $this->withBearer($this->makeUser('admin'))
            ->postJson("/api/admin/course-instructors/{$assignment->id}/end", ['reason' => 'Term over'])
            ->assertOk();

        $this->assertSame([], $this->listedIds());
        $this->withBearer($this->instructor)->getJson("/api/instructor/courses/{$course->id}")->assertForbidden();
        $this->withBearer($this->instructor)->getJson('/api/assignments')->assertOk()->assertExactJson([]);
        $this->withBearer($this->instructor)->getJson("/api/assignments/{$taught->id}")->assertForbidden();
    }

    public function test_access_follows_the_period_without_a_redeploy(): void
    {
        $course = $this->assign(['starts_on' => now()->addDays(2)->toDateString(), 'ends_on' => now()->addDays(4)->toDateString()]);

        $this->assertSame([], $this->listedIds());
        $this->travel(3)->days();
        $this->assertSame([(string) $course->id], $this->listedIds());
        $this->travel(2)->days();
        $this->assertSame([], $this->listedIds());
    }

    public function test_assignment_listing_follows_assignments_not_the_course_creator(): void
    {
        $course = $this->assign();
        $work = $this->makeAssignment($course, $course->instructor);

        $this->withBearer($this->instructor)->getJson('/api/assignments')
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $work->id);

        // The creator's own lead assignment ends: they no longer see the course's work.
        $course->instructorAssignments()->where('instructor_id', $course->instructor_id)
            ->update(['ends_on' => now()->subDay()->toDateString()]);
        $this->withBearer($course->instructor)->getJson('/api/assignments')->assertOk()->assertExactJson([]);
    }

    public function test_the_catalogue_instructor_filter_uses_current_assignments(): void
    {
        $teaching = $this->assign();
        $this->makeCourse($this->makeUser('instructor'));
        $created = $this->makeCourse($this->instructor);
        $created->instructorAssignments()->update(['ends_on' => now()->subDay()->toDateString()]);

        $this->getJson("/api/courses?instructor_id={$this->instructor->id}")
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', (string) $teaching->id);
    }

    public function test_only_instructors_use_the_portal_endpoints(): void
    {
        $course = $this->assign();

        foreach ([$this->makeUser(), $this->makeUser('admin')] as $user) {
            $this->withBearer($user)->getJson('/api/instructor/courses')->assertForbidden();
            $this->withBearer($user)->getJson("/api/instructor/courses/{$course->id}")->assertForbidden();
        }

        $this->asGuest()->getJson('/api/instructor/courses')->assertUnauthorized();
    }
}
