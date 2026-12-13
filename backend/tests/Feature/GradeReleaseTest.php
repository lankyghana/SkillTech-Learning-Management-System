<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Course;
use App\Models\Grade;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Marking, feedback and releasing grades (#71), and the submission list an instructor marks from (#70).
 */
class GradeReleaseTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $instructor;

    private User $student;

    private Course $course;

    private Assignment $assignment;

    private Submission $submission;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        $this->configurePaystack();

        $this->instructor = $this->makeUser('instructor');
        $this->course = $this->makeCourse($this->instructor);
        $this->student = $this->makeUser();
        $this->makeEnrollment($this->student, $this->course, ['status' => 'active']);
        $this->assignment = $this->makeAssignment($this->course, $this->instructor, ['max_marks' => 50]);
        $this->submission = $this->makeSubmission($this->assignment, $this->student);
    }

    private function grade(array $data, ?Submission $submission = null, ?User $by = null)
    {
        return $this->withBearer($by ?? $this->instructor)->postJson('/api/submissions/' . ($submission ?? $this->submission)->id . '/grade', $data);
    }

    /** Every student-facing place a grade could appear. */
    private function studentView(?User $student = null): string
    {
        $student ??= $this->student;
        $calls = [
            '/api/student/assignments',
            "/api/student/assignments/{$this->assignment->id}",
            "/api/student/submissions/{$this->submission->id}",
            '/api/student/results',
            '/api/student/dashboard',
            '/api/notifications',
        ];

        return collect($calls)->map(fn (string $url) => $this->withBearer($student)->getJson($url)->getContent())->implode("\n");
    }

    // Marks are bounded

    public function test_marks_above_the_maximum_or_below_zero_are_rejected(): void
    {
        foreach ([50.01, 51, 1000, -1, -0.5] as $score) {
            $this->grade(['score' => $score])->assertUnprocessable()->assertJsonValidationErrors('score');
        }
        $this->grade(['score' => 'lots'])->assertUnprocessable();
        $this->grade([])->assertUnprocessable();

        $this->assertDatabaseCount('grades', 0);
        $this->grade(['score' => 0])->assertOk();
        $this->grade(['score' => 50])->assertOk();
        $this->assertSame(1, Grade::query()->count());
    }

    public function test_the_grade_is_always_out_of_the_assignments_own_maximum(): void
    {
        // A client cannot award "100 out of 100" on a 50-mark assignment.
        $this->grade(['score' => 40, 'max_score' => 1000])->assertOk();

        $grade = Grade::query()->firstOrFail();
        $this->assertEquals(50, $grade->max_score);
        $this->assertEquals(40, $grade->score);
        $this->assertSame($this->instructor->id, (int) $grade->graded_by);
    }

    // Unreleased grades stay hidden

    public function test_an_unreleased_grade_and_its_feedback_are_returned_to_the_student_by_no_endpoint(): void
    {
        $this->grade(['score' => 41.5, 'feedback' => 'SECRET-FEEDBACK'])->assertOk();

        $seen = $this->studentView();
        $this->assertStringNotContainsString('SECRET-FEEDBACK', $seen);
        $this->assertStringNotContainsString('41.5', $seen);
        $this->assertNull(Grade::query()->firstOrFail()->released_at);
        $this->assertSame(0, DB::table('notifications')->where('type', 'grade.released')->count());

        // Still hidden after an edit of the marks.
        $this->grade(['score' => 42, 'feedback' => 'SECRET-FEEDBACK-2'])->assertOk();
        $this->assertStringNotContainsString('SECRET-FEEDBACK-2', $this->studentView());

        // A graded submission still reads as final to the student, whose form is locked.
        $this->withBearer($this->student)->getJson("/api/student/assignments/{$this->assignment->id}")
            ->assertOk()->assertJsonPath('my_submission.is_graded', true)->assertJsonMissingPath('my_submission.grade');
    }

    public function test_releasing_shows_the_grade_and_feedback_and_tells_the_student(): void
    {
        $this->grade(['score' => 41.5, 'feedback' => 'Strong argument'])->assertOk();

        $this->withBearer($this->instructor)->postJson("/api/submissions/{$this->submission->id}/grade/release")
            ->assertOk()->assertJsonPath('feedback', 'Strong argument');

        $this->withBearer($this->student)->getJson('/api/student/results')->assertOk()
            ->assertJsonPath('0.results.0.score', '41.50')->assertJsonPath('0.results.0.max_score', '50.00')
            ->assertJsonPath('0.results.0.feedback', 'Strong argument')->assertJsonPath('0.results.0.amended', false);
        $this->withBearer($this->student)->getJson("/api/student/assignments/{$this->assignment->id}")
            ->assertJsonPath('my_submission.grade.feedback', 'Strong argument');
        $this->assertSame(1, DB::table('notifications')->where('type', 'grade.released')->where('notifiable_id', $this->student->id)->count());
        $this->assertNotNull(Grade::query()->firstOrFail()->released_by);

        // Releasing again changes and sends nothing.
        $this->withBearer($this->instructor)->postJson("/api/submissions/{$this->submission->id}/grade/release")->assertOk();
        $this->assertSame(1, DB::table('notifications')->where('type', 'grade.released')->count());
    }

    public function test_marks_can_be_released_in_the_same_step(): void
    {
        $this->grade(['score' => 30, 'feedback' => 'Good', 'release' => true])->assertOk();

        $this->withBearer($this->student)->getJson('/api/student/results')->assertJsonPath('0.results.0.score', '30.00');
        $this->assertCount(1, Grade::query()->firstOrFail()->revisions, 'grading and releasing together is one version');
    }

    public function test_releasing_work_that_is_not_graded_is_refused(): void
    {
        $this->withBearer($this->instructor)->postJson("/api/submissions/{$this->submission->id}/grade/release")
            ->assertUnprocessable()->assertJsonValidationErrors('grade');
    }

    // Bulk release

    public function test_every_graded_submission_of_an_assignment_can_be_released_at_once(): void
    {
        $second = $this->makeUser();
        $third = $this->makeUser();
        $fourth = $this->makeUser();
        foreach ([$second, $third, $fourth] as $student) {
            $this->makeEnrollment($student, $this->course, ['status' => 'active']);
        }
        $b = $this->makeSubmission($this->assignment, $second);
        $c = $this->makeSubmission($this->assignment, $third);
        $this->makeSubmission($this->assignment, $fourth); // handed in, not graded yet

        $elsewhere = $this->makeAssignment($this->course, $this->instructor);
        $other = $this->makeSubmission($elsewhere, $this->student);

        foreach ([[$this->submission, 10], [$b, 20], [$c, 30]] as [$submission, $score]) {
            $this->grade(['score' => $score], $submission)->assertOk();
        }
        $this->grade(['score' => 5], $other)->assertOk();

        $this->withBearer($this->instructor)->postJson("/api/assignments/{$this->assignment->id}/grades/release")
            ->assertOk()->assertJsonPath('released', 3);

        $this->assertSame(3, Grade::query()->whereNotNull('released_at')->count());
        $this->assertNull(Grade::query()->where('submission_id', $other->id)->value('released_at'), 'another assignment is untouched');
        $this->assertSame(3, DB::table('notifications')->where('type', 'grade.released')->count());

        // Running it again finds nothing left.
        $this->withBearer($this->instructor)->postJson("/api/assignments/{$this->assignment->id}/grades/release")->assertJsonPath('released', 0);
    }

    // Amending

    public function test_an_amended_grade_after_release_updates_what_the_student_sees_and_keeps_the_history(): void
    {
        $this->grade(['score' => 30, 'feedback' => 'First view', 'release' => true])->assertOk();
        $this->grade(['score' => 36, 'feedback' => 'Second look'])->assertOk();

        $this->withBearer($this->student)->getJson('/api/student/results')
            ->assertJsonPath('0.results.0.score', '36.00')->assertJsonPath('0.results.0.feedback', 'Second look')
            ->assertJsonPath('0.results.0.amended', true);
        $this->withBearer($this->student)->getJson("/api/student/assignments/{$this->assignment->id}")
            ->assertJsonPath('my_submission.grade.score', '36.00')->assertJsonPath('my_submission.grade.amended', true);

        // It stays released without being released again, and the student is told of the change.
        $grade = Grade::query()->firstOrFail();
        $this->assertNotNull($grade->released_at);
        $this->assertSame(['30.00', '36.00'], $grade->revisions->map(fn ($revision) => (string) $revision->score)->all());
        $this->assertSame(1, DB::table('notifications')->where('type', 'grade.released')->where('data->title', 'Your grade was updated')->count());
    }

    public function test_grading_again_with_nothing_changed_does_not_tell_the_student_again(): void
    {
        $this->grade(['score' => 30, 'feedback' => 'Same', 'release' => true])->assertOk();
        $this->grade(['score' => 30, 'feedback' => 'Same'])->assertOk();

        $this->assertSame(1, DB::table('notifications')->where('type', 'grade.released')->count());
        $this->assertFalse($this->withBearer($this->student)->getJson('/api/student/results')->json('0.results.0.amended'));
    }

    // Who may do it

    public function test_only_the_courses_current_instructor_or_an_admin_may_grade_or_release(): void
    {
        $outsider = $this->makeUser('instructor');
        $this->grade(['score' => 10])->assertOk();

        foreach ([$outsider, $this->student] as $user) {
            $this->grade(['score' => 20], null, $user)->assertForbidden();
            $this->withBearer($user)->postJson("/api/submissions/{$this->submission->id}/grade/release")->assertForbidden();
            $this->withBearer($user)->postJson("/api/assignments/{$this->assignment->id}/grades/release")->assertForbidden();
        }

        $this->assertEquals(10, Grade::query()->firstOrFail()->score);
        $this->assertNull(Grade::query()->firstOrFail()->released_at);
        $this->grade(['score' => 15], null, $this->makeUser('admin'))->assertOk();
    }

    // The list an instructor marks from (#70)

    public function test_the_submission_list_marks_late_ungraded_and_released_work(): void
    {
        $this->assignment->update(['due_at' => now()->subDay()]);
        $onTime = $this->makeUser();
        $this->makeEnrollment($onTime, $this->course, ['status' => 'active']);
        $early = Submission::create(['assignment_id' => $this->assignment->id, 'user_id' => $onTime->id, 'body' => 'Early', 'submitted_at' => now()->subDays(2)]);
        $this->submission->update(['submitted_at' => now()->subHour()]);
        $this->grade(['score' => 20, 'release' => true], $early)->assertOk();

        $rows = collect($this->withBearer($this->instructor)->getJson("/api/assignments/{$this->assignment->id}/submissions")->assertOk()->json())->keyBy('id');

        $this->assertTrue($rows[$this->submission->id]['is_late']);
        $this->assertFalse($rows[$this->submission->id]['is_graded']);
        $this->assertFalse($rows[$early->id]['is_late']);
        $this->assertTrue($rows[$early->id]['is_graded']);
        $this->assertTrue($rows[$early->id]['grade_released']);
        $this->assertSame('Early', $rows[$early->id]['body'], 'text is shown inline');
    }

    public function test_the_missing_list_names_enrolled_students_who_handed_nothing_in(): void
    {
        $absent = $this->makeUser('student', ['name' => 'Absent Student']);
        $withdrawn = $this->makeUser();
        $this->makeEnrollment($absent, $this->course, ['status' => 'active']);
        $this->makeEnrollment($withdrawn, $this->course, ['status' => 'withdrawn']);
        $this->assignment->update(['due_at' => now()->subDay()]);

        $response = $this->withBearer($this->instructor)->getJson("/api/assignments/{$this->assignment->id}/missing")->assertOk();

        $response->assertJsonPath('past_deadline', true)->assertJsonCount(1, 'students')->assertJsonPath('students.0.name', 'Absent Student');
        $this->assertSame(['id', 'name', 'email'], array_keys($response->json('students.0')));

        $this->withBearer($this->makeUser('instructor'))->getJson("/api/assignments/{$this->assignment->id}/missing")->assertForbidden();
    }
}
