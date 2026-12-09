<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Grade;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Approved rule: once work is graded, the student cannot change it.
 */
class GradedSubmissionTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $instructor;

    private User $student;

    private Assignment $assignment;

    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->configurePaystack();
        $this->instructor = $this->makeUser('instructor');
        $course = $this->makeCourse($this->instructor);
        $this->assignment = $this->makeAssignment($course, $this->instructor);
        $this->student = $this->makeUser();
        $this->makeEnrollment($this->student, $course);
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    private function pdf(string $name = 'work.pdf'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, "%PDF-1.4\ncoursework\n%%EOF\n");
        $this->temporary[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    private function submit(array $data): TestResponse
    {
        return $this->withBearer($this->student)->post(
            "/api/student/assignments/{$this->assignment->id}/submissions",
            $data,
            ['Accept' => 'application/json'],
        );
    }

    private function grade(Submission $submission, array $values = ['score' => 81, 'feedback' => 'Good']): TestResponse
    {
        return $this->withBearer($this->instructor)->postJson("/api/submissions/{$submission->id}/grade", $values);
    }

    private function snapshot(): array
    {
        return [
            'submissions' => DB::table('submissions')->get()->toJson(),
            'files' => DB::table('submission_files')->orderBy('id')->get()->toJson(),
            'grades' => DB::table('grades')->get()->toJson(),
            'stored' => Storage::disk('local')->allFiles(),
        ];
    }

    public function test_work_can_be_changed_until_it_is_graded(): void
    {
        $this->submit(['body' => 'First'])->assertCreated();
        $this->submit(['body' => 'Second', 'file' => $this->pdf()])->assertCreated();

        $this->assertSame('Second', Submission::firstOrFail()->body);
        $this->grade(Submission::firstOrFail())->assertOk();
    }

    public function test_graded_work_cannot_be_changed_in_any_way(): void
    {
        $this->submit(['body' => 'Graded answer', 'file' => $this->pdf()]);
        $this->grade(Submission::firstOrFail())->assertOk();
        $before = $this->snapshot();
        $this->travel(1)->hours();

        $attempts = [
            ['body' => 'Replacement'],
            ['file' => $this->pdf('another.pdf')],
            ['body' => 'Both', 'file' => $this->pdf('both.pdf')],
            ['body' => 'Graded answer'],
            // Refused as graded before anything else is looked at.
            [],
            ['file_url' => 'https://example.org/work.pdf'],
        ];

        foreach ($attempts as $data) {
            $this->submit($data)
                ->assertStatus(422)
                ->assertJsonPath('code', 'SUBMISSION_ALREADY_GRADED')
                ->assertJsonValidationErrors('submission');
        }

        $this->withBearer($this->student)
            ->postJson("/api/student/assignments/{$this->assignment->id}/submissions", ['body' => 'Direct JSON'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SUBMISSION_ALREADY_GRADED');

        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_grade_arriving_while_the_file_is_uploading_still_blocks_the_change(): void
    {
        $this->submit(['body' => 'Original']);
        $submission = Submission::firstOrFail();

        // The grade appears after the first check and before the locked one.
        Submission::retrieved(function (Submission $found) {
            if (! Grade::query()->where('submission_id', $found->id)->exists()) {
                Grade::create(['submission_id' => $found->id, 'score' => 40, 'graded_by' => $this->instructor->id]);
            }
        });

        $this->submit(['body' => 'Too late', 'file' => $this->pdf()])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SUBMISSION_ALREADY_GRADED');

        $this->assertSame('Original', $submission->fresh()->body);
        $this->assertDatabaseCount('submission_files', 0);
        $this->assertSame([], Storage::disk('local')->allFiles("submissions/{$this->assignment->id}"));
    }

    public function test_the_block_does_not_affect_other_students_or_assignments(): void
    {
        $this->submit(['body' => 'Graded']);
        $this->grade(Submission::firstOrFail())->assertOk();

        $classmate = $this->makeUser();
        $this->makeEnrollment($classmate, $this->assignment->course);
        $this->withBearer($classmate)
            ->postJson("/api/student/assignments/{$this->assignment->id}/submissions", ['body' => 'Mine'])
            ->assertCreated();

        $next = $this->makeAssignment($this->assignment->course, $this->instructor);
        $this->withBearer($this->student)
            ->postJson("/api/student/assignments/{$next->id}/submissions", ['body' => 'Next task'])
            ->assertCreated();
    }

    public function test_the_student_sees_a_grade_only_after_it_is_released(): void
    {
        $url = "/api/student/assignments/{$this->assignment->id}";
        $this->submit(['body' => 'Answer']);

        $this->withBearer($this->student)->getJson($url)->assertJsonPath('my_submission.is_graded', false);
        $this->grade(Submission::firstOrFail())->assertOk();

        $this->withBearer($this->student)->getJson($url)
            ->assertJsonPath('my_submission.is_graded', true)
            ->assertJsonMissingPath('my_submission.grade');

        Grade::firstOrFail()->release($this->instructor);
        $this->withBearer($this->student)->getJson($url)
            ->assertJsonPath('my_submission.grade.score', '81.00')
            ->assertJsonPath('my_submission.grade.feedback', 'Good');
    }

    public function test_instructors_can_still_correct_a_grade(): void
    {
        $this->submit(['body' => 'Answer']);
        $submission = Submission::firstOrFail();
        $first = $this->grade($submission)->assertOk()->json('id');

        $this->grade($submission, ['score' => 90, 'feedback' => 'Better on a second look'])
            ->assertOk()
            ->assertJsonPath('id', $first);

        $this->assertDatabaseCount('grades', 1);
        $this->assertDatabaseHas('grades', ['submission_id' => $submission->id, 'score' => 90]);
    }

    /** Work resubmitted before the rule existed keeps its warning until it is reviewed. */
    public function test_outdated_grades_are_still_flagged(): void
    {
        $this->submit(['body' => 'Answer']);
        $submission = Submission::firstOrFail();
        $this->grade($submission)->assertOk();
        $listing = "/api/assignments/{$this->assignment->id}/submissions";
        $this->withBearer($this->instructor)->getJson($listing)->assertJsonPath('0.grade_outdated', false);

        $this->travel(1)->hours();
        DB::table('submissions')->where('id', $submission->id)->update(['submitted_at' => now()]);
        $this->withBearer($this->instructor)->getJson($listing)->assertJsonPath('0.grade_outdated', true);

        // Confirming the same grade counts as a review. The student stays blocked.
        $this->travel(1)->hours();
        $this->grade($submission)->assertOk();
        $this->withBearer($this->instructor)->getJson($listing)->assertJsonPath('0.grade_outdated', false);
        $this->submit(['body' => 'Again'])->assertStatus(422);
    }
}
