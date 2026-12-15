<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Course;
use App\Models\CourseInstructor;
use App\Models\Grade;
use App\Models\SecurityAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The assignment lifecycle (#69): draft, published, closed, archived, and what each means for
 * students and for work already handed in.
 */
class AssignmentLifecycleTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $instructor;

    private User $student;

    private Course $course;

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
    }

    private function create(array $fields = []): string
    {
        return (string) $this->withBearer($this->instructor)->postJson('/api/assignments', $fields + [
            'title' => 'Essay', 'instructions' => 'Write it', 'course_id' => (string) $this->course->id,
        ])->assertCreated()->json('id');
    }

    private function move(string $id, string $action, ?User $by = null)
    {
        return $this->withBearer($by ?? $this->instructor)->postJson("/api/assignments/{$id}/{$action}");
    }

    private function studentSees(): array
    {
        return collect($this->withBearer($this->student)->getJson('/api/student/assignments')->assertOk()->json())->pluck('id')->all();
    }

    // Creating

    public function test_an_assignment_carries_instructions_marks_deadline_and_submission_type_and_starts_as_a_draft(): void
    {
        $due = now()->addWeek()->startOfSecond();

        $response = $this->withBearer($this->instructor)->postJson('/api/assignments', [
            'title' => 'Report', 'instructions' => 'Two pages', 'course_id' => (string) $this->course->id,
            'max_marks' => 40, 'due_at' => $due->toIso8601String(), 'submission_type' => 'file', 'allow_late' => false,
            // A client cannot skip the lifecycle by naming a status.
            'status' => 'published',
        ])->assertCreated();

        $response->assertJsonPath('status', 'draft')->assertJsonPath('submission_type', 'file')->assertJsonPath('allow_late', false);
        $this->assertEquals(40, $response->json('max_marks'));
        $this->assertDatabaseHas('assignments', ['id' => $response->json('id'), 'status' => 'draft', 'created_by' => $this->instructor->id]);
    }

    public function test_the_fields_are_validated(): void
    {
        foreach ([
            ['max_marks' => 0], ['max_marks' => -5], ['max_marks' => 'many'], ['max_marks' => 10000],
            ['submission_type' => 'carrier-pigeon'],
            ['opens_at' => now()->addDays(3)->toIso8601String(), 'due_at' => now()->addDay()->toIso8601String()],
        ] as $bad) {
            $this->withBearer($this->instructor)->postJson('/api/assignments', $bad + ['title' => 'X', 'course_id' => (string) $this->course->id])
                ->assertUnprocessable();
        }

        $this->assertSame(0, Assignment::query()->count());
    }

    public function test_an_instructor_can_create_and_edit_only_on_an_assigned_course(): void
    {
        $foreign = $this->makeCourse($this->makeUser('instructor'));

        $this->withBearer($this->instructor)->postJson('/api/assignments', ['title' => 'X', 'course_id' => (string) $foreign->id])->assertForbidden();

        $theirs = $this->makeAssignment($foreign, $foreign->instructor ?? $this->makeUser('instructor'));
        $this->withBearer($this->instructor)->putJson("/api/assignments/{$theirs->id}", ['title' => 'Mine now'])->assertForbidden();
        foreach (['publish', 'close', 'archive'] as $action) {
            $this->move((string) $theirs->id, $action)->assertForbidden();
        }
        $this->assertSame('published', $theirs->refresh()->status);
    }

    public function test_an_instructor_can_edit_a_draft_and_a_published_assignment(): void
    {
        $id = $this->create();

        $this->withBearer($this->instructor)->putJson("/api/assignments/{$id}", ['title' => 'Retitled', 'max_marks' => 25, 'submission_type' => 'text'])
            ->assertOk()->assertJsonPath('title', 'Retitled')->assertJsonPath('submission_type', 'text');

        $this->move($id, 'publish')->assertOk();
        $this->withBearer($this->instructor)->putJson("/api/assignments/{$id}", ['instructions' => 'Clearer'])->assertOk();
        $this->assertSame('published', Assignment::query()->findOrFail($id)->status, 'editing never changes the state');
    }

    // Students and drafts

    public function test_a_draft_is_not_reachable_by_a_student_including_by_direct_link(): void
    {
        $id = $this->create();

        $this->assertNotContains($id, $this->studentSees());
        $this->withBearer($this->student)->getJson("/api/student/assignments/{$id}")->assertNotFound();
        $this->withBearer($this->student)->postJson("/api/student/assignments/{$id}/submissions", ['body' => 'Sneaky'])->assertNotFound();
        $this->assertDatabaseCount('submissions', 0);
    }

    public function test_publishing_shows_it_to_students_and_tells_them_once(): void
    {
        $id = $this->create();
        $other = $this->makeUser();

        $this->move($id, 'publish')->assertOk()->assertJsonPath('status', 'published');

        $this->assertContains($id, $this->studentSees());
        $this->withBearer($this->student)->getJson("/api/student/assignments/{$id}")->assertOk()->assertJsonPath('accepts_submissions', true);
        $this->assertSame(1, DB::table('notifications')->where('type', 'assignment.published')->where('notifiable_id', $this->student->id)->count());
        $this->assertSame(0, DB::table('notifications')->where('type', 'assignment.published')->where('notifiable_id', $other->id)->count(), 'only the course');

        // Closing and reopening does not tell them again, and publishing twice changes nothing.
        $this->move($id, 'close')->assertOk();
        $this->move($id, 'publish')->assertOk();
        $this->move($id, 'publish')->assertOk();
        $this->assertSame(1, DB::table('notifications')->where('type', 'assignment.published')->count());
    }

    public function test_an_assignment_without_a_course_cannot_be_published(): void
    {
        $this->withBearer($this->instructor)->postJson('/api/assignments', ['title' => 'Loose', 'publish' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('course_id');
        $this->assertDatabaseCount('assignments', 0);

        $loose = $this->makeAssignment(null, $this->instructor, ['status' => 'draft']);
        $this->move((string) $loose->id, 'publish')->assertStatus(409)->assertJsonPath('code', 'ASSIGNMENT_NEEDS_COURSE');
    }

    public function test_it_can_be_created_and_published_in_one_step(): void
    {
        $id = $this->create(['publish' => true]);

        $this->assertContains($id, $this->studentSees());
    }

    // Closing

    public function test_closing_stops_new_submissions_and_keeps_the_work_handed_in(): void
    {
        $id = $this->create(['publish' => true]);
        $other = $this->makeUser();
        $this->makeEnrollment($other, $this->course, ['status' => 'active']);

        $this->withBearer($this->student)->postJson("/api/student/assignments/{$id}/submissions", ['body' => 'On time'])->assertCreated();

        $this->move($id, 'close')->assertOk()->assertJsonPath('status', 'closed');

        $this->withBearer($other)->postJson("/api/student/assignments/{$id}/submissions", ['body' => 'Too late'])
            ->assertStatus(422)->assertJsonPath('code', 'ASSIGNMENT_CLOSED');
        $this->withBearer($this->student)->postJson("/api/student/assignments/{$id}/submissions", ['body' => 'Changed my mind'])
            ->assertStatus(422)->assertJsonPath('code', 'ASSIGNMENT_CLOSED');

        $this->assertDatabaseCount('submissions', 1);
        $this->assertSame('On time', DB::table('submissions')->value('body'));

        // Still listed, with the work and the instructor's view intact.
        $this->assertContains($id, $this->studentSees());
        $this->withBearer($this->student)->getJson("/api/student/assignments/{$id}")
            ->assertOk()->assertJsonPath('accepts_submissions', false)->assertJsonPath('my_submission.body', 'On time');
        $this->withBearer($this->instructor)->getJson("/api/assignments/{$id}/submissions")->assertOk()->assertJsonCount(1);
    }

    public function test_a_closed_assignment_can_be_reopened(): void
    {
        $id = $this->create(['publish' => true]);
        $this->move($id, 'close')->assertOk();
        $this->assertNotNull(Assignment::query()->findOrFail($id)->closed_at);

        $this->move($id, 'publish')->assertOk()->assertJsonPath('status', 'published');
        $this->assertNull(Assignment::query()->findOrFail($id)->closed_at);
        $this->withBearer($this->student)->postJson("/api/student/assignments/{$id}/submissions", ['body' => 'Back in'])->assertCreated();
    }

    // Archiving

    public function test_archiving_removes_it_from_active_lists_and_keeps_every_submission_and_grade(): void
    {
        $assignment = $this->makeAssignment($this->course, $this->instructor);
        $submission = $this->makeSubmission($assignment, $this->student);
        $grade = Grade::create(['submission_id' => $submission->id, 'score' => 70, 'max_score' => 100, 'graded_by' => $this->instructor->id, 'released_at' => now()]);
        $untouched = $this->makeAssignment($this->course, $this->instructor);
        $id = (string) $assignment->id;

        $this->move($id, 'archive')->assertOk()->assertJsonPath('status', 'archived');

        $this->assertNotContains($id, $this->studentSees());
        $active = collect($this->withBearer($this->instructor)->getJson('/api/assignments')->json())->pluck('id');
        $this->assertNotContains($id, $active->all());
        $this->assertContains((string) $untouched->id, $active->all());
        $archived = collect($this->withBearer($this->instructor)->getJson('/api/assignments?status=archived')->json())->pluck('id');
        $this->assertSame([$id], $archived->all());

        // Nothing handed in or marked is touched, and the student who has work there still reaches it.
        $this->assertDatabaseHas('submissions', ['id' => $submission->id]);
        $this->assertDatabaseHas('grades', ['id' => $grade->id, 'released_at' => $grade->fresh()->released_at]);
        $this->withBearer($this->student)->getJson("/api/student/assignments/{$id}")->assertOk()->assertJsonPath('my_submission.grade.feedback', null);
        $this->withBearer($this->student)->getJson('/api/student/results')->assertOk()->assertJsonPath('0.results.0.score', '70.00');
        $this->withBearer($this->instructor)->getJson("/api/assignments/{$id}/submissions")->assertOk()->assertJsonCount(1);

        // A student with nothing there does not find it, and nobody can edit or submit to it.
        $newcomer = $this->makeUser();
        $this->makeEnrollment($newcomer, $this->course, ['status' => 'active']);
        $this->withBearer($newcomer)->getJson("/api/student/assignments/{$id}")->assertNotFound();
        $this->withBearer($newcomer)->postJson("/api/student/assignments/{$id}/submissions", ['body' => 'x'])->assertStatus(422)->assertJsonPath('code', 'ASSIGNMENT_CLOSED');
        $this->withBearer($this->instructor)->putJson("/api/assignments/{$id}", ['title' => 'Edit'])->assertStatus(409)->assertJsonPath('code', 'ASSIGNMENT_ARCHIVED');
        $this->withBearer($this->instructor)->deleteJson("/api/assignments/{$id}")->assertStatus(409);
    }

    public function test_moves_that_make_no_sense_are_refused_and_archived_is_final(): void
    {
        $draft = $this->create();
        $this->move($draft, 'close')->assertStatus(409)->assertJsonPath('code', 'ASSIGNMENT_STATE_INVALID');

        $this->move($draft, 'archive')->assertOk();
        foreach (['publish', 'close'] as $action) {
            $this->move($draft, $action)->assertStatus(409)->assertJsonPath('code', 'ASSIGNMENT_STATE_INVALID');
        }
        $this->move($draft, 'archive')->assertOk();
        $this->assertSame('archived', Assignment::query()->findOrFail($draft)->status);
    }

    public function test_students_and_unrelated_roles_cannot_move_an_assignment(): void
    {
        $id = $this->create();

        foreach (['publish', 'close', 'archive'] as $action) {
            $this->move($id, $action, $this->student)->assertForbidden();
            $this->move($id, $action, $this->makeUser('instructor'))->assertForbidden();
            $this->asGuest()->postJson("/api/assignments/{$id}/{$action}")->assertUnauthorized();
        }
        $this->assertSame('draft', Assignment::query()->findOrFail($id)->status);

        $this->move($id, 'publish', $this->makeUser('admin'))->assertOk();
    }

    public function test_every_change_of_state_is_recorded(): void
    {
        $id = $this->create();
        $this->move($id, 'publish')->assertOk();
        $this->move($id, 'publish')->assertOk();
        $this->move($id, 'close')->assertOk();
        $this->move($id, 'archive')->assertOk();

        foreach (['assignment.published' => 1, 'assignment.closed' => 1, 'assignment.archived' => 1] as $event => $count) {
            $this->assertSame($count, SecurityAuditLog::query()->where('event', $event)->count(), $event);
        }
        $entry = SecurityAuditLog::query()->where('event', 'assignment.closed')->firstOrFail();
        $this->assertSame($this->instructor->id, (int) $entry->actor_id);
    }

    // The rules a student meets when submitting

    public function test_a_student_cannot_submit_before_the_opening_time_or_after_a_deadline_that_refuses_late_work(): void
    {
        $early = $this->makeAssignment($this->course, $this->instructor, ['opens_at' => now()->addDay()]);
        $late = $this->makeAssignment($this->course, $this->instructor, ['due_at' => now()->subHour(), 'allow_late' => false]);
        $lateOk = $this->makeAssignment($this->course, $this->instructor, ['due_at' => now()->subHour(), 'allow_late' => true]);

        $this->withBearer($this->student)->postJson("/api/student/assignments/{$early->id}/submissions", ['body' => 'x'])
            ->assertStatus(422)->assertJsonPath('code', 'ASSIGNMENT_NOT_OPEN');
        $this->withBearer($this->student)->postJson("/api/student/assignments/{$late->id}/submissions", ['body' => 'x'])
            ->assertStatus(422)->assertJsonPath('code', 'ASSIGNMENT_PAST_DUE');
        $this->withBearer($this->student)->postJson("/api/student/assignments/{$lateOk->id}/submissions", ['body' => 'x'])->assertCreated();
        $this->assertDatabaseCount('submissions', 1);
    }

    public function test_the_submission_type_decides_whether_text_or_a_file_is_taken(): void
    {
        $textOnly = $this->makeAssignment($this->course, $this->instructor, ['submission_type' => 'text']);
        $fileOnly = $this->makeAssignment($this->course, $this->instructor, ['submission_type' => 'file']);
        $pdf = fn () => UploadedFile::fake()->createWithContent('work.pdf', "%PDF-1.4\nwork\n%%EOF\n");

        $this->withBearer($this->student)->post("/api/student/assignments/{$textOnly->id}/submissions", ['file' => $pdf()], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('file');
        $this->withBearer($this->student)->postJson("/api/student/assignments/{$textOnly->id}/submissions", ['body' => 'Words'])->assertCreated();

        $this->withBearer($this->student)->postJson("/api/student/assignments/{$fileOnly->id}/submissions", ['body' => 'Words'])
            ->assertStatus(422)->assertJsonValidationErrors('body');
        $this->withBearer($this->student)->post("/api/student/assignments/{$fileOnly->id}/submissions", ['file' => $pdf()], ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_one_assignment_reports_how_much_work_it_holds_so_an_edit_screen_knows_what_is_locked(): void
    {
        $assignment = $this->makeAssignment($this->course, $this->instructor);
        $graded = $this->makeSubmission($assignment, $this->student);
        Grade::create(['submission_id' => $graded->id, 'score' => 70, 'max_score' => 100, 'graded_by' => $this->instructor->id]);
        $this->makeSubmission($assignment, $this->makeUser());

        $this->withBearer($this->instructor)->getJson("/api/assignments/{$assignment->id}")
            ->assertOk()->assertJsonPath('submissions_count', 2)->assertJsonPath('graded_count', 1);

        $empty = $this->makeAssignment($this->course, $this->instructor);
        $this->withBearer($this->instructor)->getJson("/api/assignments/{$empty->id}")
            ->assertOk()->assertJsonPath('submissions_count', 0)->assertJsonPath('graded_count', 0);
    }

    public function test_the_maximum_marks_cannot_change_once_work_has_been_graded(): void
    {
        $id = $this->create(['publish' => true, 'max_marks' => 50]);
        $submission = $this->makeSubmission(Assignment::query()->findOrFail($id), $this->student);

        $this->withBearer($this->instructor)->putJson("/api/assignments/{$id}", ['max_marks' => 60])->assertOk();
        $this->withBearer($this->instructor)->postJson("/api/submissions/{$submission->id}/grade", ['score' => 55])->assertOk();

        $this->withBearer($this->instructor)->putJson("/api/assignments/{$id}", ['max_marks' => 10])
            ->assertStatus(409)->assertJsonPath('code', 'ASSIGNMENT_HAS_GRADES');
        $this->withBearer($this->instructor)->putJson("/api/assignments/{$id}", ['max_marks' => 60, 'title' => 'Same maximum'])->assertOk();
    }

    public function test_instructors_hear_about_each_submission(): void
    {
        $id = $this->create(['publish' => true]);
        $assistant = $this->makeUser('instructor');
        CourseInstructor::query()->create([
            'course_id' => $this->course->id, 'instructor_id' => $assistant->id, 'starts_on' => now()->subDay()->toDateString(),
        ]);
        $outsider = $this->makeUser('instructor');

        $this->withBearer($this->student)->postJson("/api/student/assignments/{$id}/submissions", ['body' => 'Done'])->assertCreated();

        $told = DB::table('notifications')->where('type', 'submission.received')->pluck('notifiable_id')->map(fn ($v) => (int) $v)->all();
        $this->assertEqualsCanonicalizing([$this->instructor->id, $assistant->id], $told);
        $this->assertNotContains($outsider->id, $told);
    }
}
