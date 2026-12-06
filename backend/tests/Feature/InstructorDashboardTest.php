<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Grade;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The instructor dashboard shows only the courses taught today, with counts that match the
 * enrolment and submission records (#65).
 */
class InstructorDashboardTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $instructor;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        // A Wednesday, so the week runs Sunday 29 Nov to Saturday 5 Dec 2026.
        $this->travelTo('2026-12-02 10:00:00');
        $this->instructor = $this->makeUser('instructor');
        $this->course = $this->makeCourse($this->instructor, ['title' => 'Web Development']);
    }

    private function dashboard()
    {
        return $this->withBearer($this->instructor)->getJson('/api/instructor/dashboard')->assertOk();
    }

    private function submit(string $assignmentId, User $student, string $at): Submission
    {
        $submission = Submission::create([
            'assignment_id' => $assignmentId,
            'user_id' => $student->id,
            'body' => 'Work',
            'submitted_at' => $at,
        ]);

        return $submission;
    }

    private function liveSession(Course $course, array $overrides = []): void
    {
        DB::table('course_sessions')->insert([
            'id' => (string) Str::uuid(),
            'course_id' => $course->id,
            'title' => 'CSS Grid in practice',
            'scheduled_at' => '2026-12-02 18:00:00',
            'duration_minutes' => 90,
            'status' => 'scheduled',
            'meeting_link' => 'https://meet.example.com/grid',
            'created_at' => now(),
            'updated_at' => now(),
            ...$overrides,
        ]);
    }

    public function test_it_lists_only_the_courses_taught_today_with_matching_student_counts(): void
    {
        $other = $this->makeCourse(overrides: ['title' => 'Not mine']);
        $ended = $this->makeCourse(overrides: ['title' => 'Ended']);
        $ended->instructorAssignments()->create([
            'instructor_id' => $this->instructor->id, 'starts_on' => '2026-09-01', 'ends_on' => '2026-11-30',
        ]);

        $shared = $this->makeUser();
        $this->makeEnrollment($shared, $this->course, ['status' => 'active']);
        $this->makeEnrollment($this->makeUser(), $this->course, ['status' => 'active']);
        $this->makeEnrollment($this->makeUser(), $this->course, ['status' => 'withdrawn']);
        $this->makeEnrollment($this->makeUser(), $other, ['status' => 'active']);
        $this->makeEnrollment($this->makeUser(), $ended, ['status' => 'active']);

        $second = $this->makeCourse($this->instructor, ['title' => 'Accessibility']);
        $this->makeEnrollment($shared, $second, ['status' => 'active']);

        $this->dashboard()
            ->assertJsonCount(2, 'courses')
            ->assertJsonPath('courses.0.title', 'Accessibility')
            ->assertJsonPath('courses.0.students_count', 1)
            ->assertJsonPath('courses.1.title', 'Web Development')
            ->assertJsonPath('courses.1.students_count', 2)
            ->assertJsonPath('stats.courses', 2)
            // The same student in two courses is one student.
            ->assertJsonPath('stats.students', 2);
    }

    public function test_the_grading_queue_holds_only_ungraded_work_oldest_first_with_lateness(): void
    {
        $assignment = $this->makeAssignment($this->course, $this->instructor, ['title' => 'Semantic HTML page', 'due_at' => '2026-12-01 12:00:00']);
        $late = $this->submit($assignment->id, $this->makeUser('student', ['name' => 'Nana Ama Ofori']), '2026-12-01 14:00:00');
        $onTime = $this->submit($assignment->id, $this->makeUser('student', ['name' => 'Akosua Mensah']), '2026-11-30 09:00:00');
        $graded = $this->submit($assignment->id, $this->makeUser(), '2026-11-29 09:00:00');
        Grade::create(['submission_id' => $graded->id, 'score' => 80, 'graded_by' => $this->instructor->id]);

        $elsewhere = $this->makeAssignment($this->makeCourse(), $this->makeUser('instructor'));
        $this->submit($elsewhere->id, $this->makeUser(), '2026-12-02 08:00:00');

        $this->dashboard()
            ->assertJsonPath('stats.waiting_to_grade', 2)
            ->assertJsonCount(2, 'grading_queue')
            ->assertJsonPath('grading_queue.0.submission_id', (string) $onTime->id)
            ->assertJsonPath('grading_queue.0.student.name', 'Akosua Mensah')
            ->assertJsonPath('grading_queue.0.late_by_minutes', 0)
            ->assertJsonPath('grading_queue.1.submission_id', (string) $late->id)
            ->assertJsonPath('grading_queue.1.late_by_minutes', 120)
            ->assertJsonPath('grading_queue.1.assignment_title', 'Semantic HTML page')
            ->assertJsonPath('grading_queue.1.course_title', 'Web Development');
    }

    public function test_the_week_chart_today_count_and_marking_progress(): void
    {
        $assignment = $this->makeAssignment($this->course, $this->instructor);
        $this->submit($assignment->id, $this->makeUser(), '2026-11-28 23:00:00'); // last week
        $graded = $this->submit($assignment->id, $this->makeUser(), '2026-11-30 09:00:00');
        Grade::create(['submission_id' => $graded->id, 'score' => 80, 'graded_by' => $this->instructor->id]);
        $this->submit($assignment->id, $this->makeUser(), '2026-12-02 08:00:00');
        $this->submit($assignment->id, $this->makeUser(), '2026-12-02 09:30:00');

        $response = $this->dashboard()
            ->assertJsonPath('stats.submitted_today', 2)
            ->assertJsonPath('marking.marked', 1)
            ->assertJsonPath('marking.waiting', 2);

        $this->assertSame([
            ['date' => '2026-11-29', 'count' => 0],
            ['date' => '2026-11-30', 'count' => 1],
            ['date' => '2026-12-01', 'count' => 0],
            ['date' => '2026-12-02', 'count' => 2],
            ['date' => '2026-12-03', 'count' => 0],
            ['date' => '2026-12-04', 'count' => 0],
            ['date' => '2026-12-05', 'count' => 0],
        ], $response->json('submissions_this_week'));
    }

    public function test_deadlines_are_the_upcoming_assignments_of_the_courses_taught(): void
    {
        $this->makeAssignment($this->course, $this->instructor, ['title' => 'Past', 'due_at' => '2026-12-01 12:00:00']);
        $this->makeAssignment($this->course, $this->instructor, ['title' => 'Later', 'due_at' => '2026-12-20 12:00:00']);
        $soon = $this->makeAssignment($this->course, $this->instructor, ['title' => 'Portfolio landing page', 'due_at' => '2026-12-03 12:00:00']);
        $this->makeAssignment($this->makeCourse(), $this->makeUser('instructor'), ['title' => 'Not mine', 'due_at' => '2026-12-03 12:00:00']);
        $this->submit($soon->id, $this->makeUser(), '2026-12-02 08:00:00');

        $this->dashboard()
            ->assertJsonPath('stats.due_this_week', 1)
            ->assertJsonCount(2, 'deadlines')
            ->assertJsonPath('deadlines.0.title', 'Portfolio landing page')
            ->assertJsonPath('deadlines.0.course_title', 'Web Development')
            ->assertJsonPath('deadlines.0.submissions_count', 1)
            ->assertJsonPath('deadlines.1.title', 'Later');
    }

    public function test_next_session_is_the_live_or_next_one_in_the_courses_taught(): void
    {
        $this->liveSession($this->makeCourse(), ['title' => 'Not mine', 'scheduled_at' => '2026-12-02 11:00:00']);
        $this->liveSession($this->course, ['title' => 'Finished', 'scheduled_at' => '2026-12-02 07:00:00', 'duration_minutes' => 60]);
        $this->liveSession($this->course, ['title' => 'Cancelled', 'scheduled_at' => '2026-12-02 12:00:00', 'status' => 'cancelled']);
        $this->liveSession($this->course);
        $this->liveSession($this->course, ['title' => 'Running now', 'scheduled_at' => '2026-12-02 09:30:00', 'duration_minutes' => 60, 'status' => 'live']);

        $this->dashboard()
            ->assertJsonPath('next_session.title', 'Running now')
            ->assertJsonPath('next_session.course_title', 'Web Development');

        $this->travelTo('2026-12-02 11:00:00');
        $this->dashboard()
            ->assertJsonPath('next_session.title', 'CSS Grid in practice')
            ->assertJsonPath('next_session.duration_minutes', 90)
            ->assertJsonPath('next_session.meeting_link', 'https://meet.example.com/grid');
    }

    public function test_an_instructor_without_assignments_gets_an_empty_dashboard_not_an_error(): void
    {
        $this->course->instructorAssignments()->update(['ends_on' => '2026-12-01']);
        $this->makeAssignment($this->course, $this->instructor, ['due_at' => '2026-12-03 12:00:00']);

        $this->dashboard()
            ->assertJsonPath('courses', [])
            ->assertJsonPath('stats', ['courses' => 0, 'students' => 0, 'waiting_to_grade' => 0, 'submitted_today' => 0, 'due_this_week' => 0])
            ->assertJsonPath('deadlines', [])
            ->assertJsonPath('grading_queue', [])
            ->assertJsonPath('next_session', null);
    }

    public function test_only_instructors_can_open_it(): void
    {
        foreach ([$this->makeUser(), $this->makeUser('admin')] as $user) {
            $this->withBearer($user)->getJson('/api/instructor/dashboard')->assertForbidden();
        }
        $this->asGuest()->getJson('/api/instructor/dashboard')->assertUnauthorized();
    }
}
