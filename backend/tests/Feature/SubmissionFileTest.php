<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Course;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class SubmissionFileTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const CONTENT = "%PDF-1.4\nmy coursework\n%%EOF\n";

    private User $instructor;

    private Course $course;

    private Assignment $assignment;

    private User $student;

    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->configurePaystack();
        $this->instructor = $this->makeUser('instructor');
        $this->course = $this->makeCourse($this->instructor);
        $this->assignment = $this->makeAssignment($this->course, $this->instructor);
        $this->student = $this->enrolled();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    private function enrolled(array $enrollment = [], array $user = []): User
    {
        $student = $this->makeUser('student', $user);
        $this->makeEnrollment($student, $this->course, $enrollment);

        return $student;
    }

    private function upload(string $name = 'My Work.pdf', string $content = self::CONTENT): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $content);
        $this->temporary[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    private function submit(array $data, ?User $student = null, ?Assignment $assignment = null): TestResponse
    {
        $assignment ??= $this->assignment;

        return $this->withBearer($student ?? $this->student)->post(
            "/api/student/assignments/{$assignment->id}/submissions",
            $data,
            ['Accept' => 'application/json'],
        );
    }

    private function assertNothingStored(): void
    {
        $this->assertDatabaseCount('submissions', 0);
        $this->assertDatabaseCount('submission_files', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_a_file_is_stored_privately_and_linked_to_the_student_and_assignment(): void
    {
        $response = $this->submit(['file' => $this->upload()])
            ->assertCreated()
            ->assertJsonPath('submission_files.0.original_name', 'My Work.pdf')
            ->assertJsonPath('submission_files.0.mime_type', 'application/pdf')
            ->assertJsonPath('submission_files.0.file_size', strlen(self::CONTENT))
            ->assertJsonMissingPath('submission_files.0.storage_path')
            ->assertJsonMissingPath('grade');

        $file = SubmissionFile::firstOrFail();
        $this->assertStringStartsWith("submissions/{$this->assignment->id}/{$this->student->id}/", $file->storage_path);
        Storage::disk('local')->assertExists($file->storage_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertDatabaseHas('submissions', ['user_id' => $this->student->id, 'assignment_id' => $this->assignment->id]);
        $this->asGuest()->get('/storage/' . $file->storage_path)->assertForbidden();

        $download = $this->asGuest()->get($response->json('submission_files.0.download_url'))->assertOk();
        $this->assertSame(self::CONTENT, file_get_contents($download->baseResponse->getFile()->getPathname()));
        $this->assertStringContainsString('my-work.pdf', $download->headers->get('Content-Disposition'));
    }

    public function test_text_only_submissions_still_work(): void
    {
        $this->submit(['body' => 'My answer'])->assertCreated()->assertJsonPath('body', 'My answer');

        $this->assertDatabaseCount('submission_files', 0);
    }

    public function test_invalid_submissions_are_explained_and_stored_nowhere(): void
    {
        $this->submit([])->assertStatus(422)->assertJsonPath('errors.body.0', 'Add some text or attach a file.');
        $this->submit(['body' => ''])->assertStatus(422);
        $this->submit(['body' => 'x', 'file_url' => 'https://example.org/work.pdf'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file_url');

        $disallowed = [
            $this->upload('page.html', '<!DOCTYPE html><html></html>'),
            $this->upload('script.php', "<?php echo 'x';"),
            $this->upload('disguised.pdf', '<!DOCTYPE html><html></html>'),
            $this->upload('work.exe', self::CONTENT),
            $this->upload('big.pdf', self::CONTENT . str_repeat('a', 10241 * 1024)),
        ];

        foreach ($disallowed as $file) {
            $this->submit(['file' => $file])->assertStatus(422)->assertJsonValidationErrors('file');
        }

        $this->assertNothingStored();
    }

    public function test_students_without_course_access_cannot_submit(): void
    {
        $outsider = $this->makeUser();
        $this->makeEnrollment($outsider, $this->makeCourse());

        $cases = [
            'NOT_ENROLLED' => $outsider,
            'OUTSTANDING_BALANCE' => $this->enrolled(['balance_due' => 50, 'payment_deadline' => now()->subDay()]),
            'ACCESS_RESTRICTED' => $this->enrolled(['access_locked' => true]),
        ];

        foreach ($cases as $code => $student) {
            $this->submit(['file' => $this->upload()], $student)->assertForbidden()->assertJsonPath('code', $code);
        }

        $unattached = $this->makeAssignment(null, $this->instructor);
        $this->submit(['body' => 'x'], null, $unattached)->assertForbidden();

        $this->course->update(['start_date' => now()->addWeek()]);
        $this->submit(['body' => 'x'])->assertForbidden()->assertJsonPath('code', 'COURSE_NOT_STARTED');

        $this->assertNothingStored();
    }

    public function test_only_the_author_course_instructor_and_admins_can_download(): void
    {
        $link = $this->submit(['file' => $this->upload()])->json('submission_files.0.download_url');
        $url = '/api/submission-files/' . SubmissionFile::firstOrFail()->id . '/download';
        $classmate = $this->enrolled();

        foreach ([$this->student, $this->instructor, $this->makeUser('admin')] as $user) {
            $this->withBearer($user)->get($url)->assertOk();
        }

        foreach ([$classmate, $this->makeUser('instructor')] as $user) {
            $this->withBearer($user)->getJson($url)->assertForbidden();
        }

        $this->asGuest()->getJson($url)->assertUnauthorized();
        $this->asGuest()->getJson(str_replace("user={$this->student->id}", "user={$classmate->id}", $link))->assertForbidden();

        $this->student->update(['status' => 'suspended']);
        $this->asGuest()->getJson($link)->assertForbidden();
    }

    public function test_authors_keep_access_to_their_own_work_after_losing_course_access(): void
    {
        $this->submit(['file' => $this->upload()]);
        DB::table('enrollments')->where('student_id', $this->student->id)->update(['access_locked' => true]);

        $this->withBearer($this->student)->get('/api/submission-files/' . SubmissionFile::firstOrFail()->id . '/download')->assertOk();
    }

    public function test_listings_show_files_only_to_the_right_people(): void
    {
        $this->submit(['file' => $this->upload()]);
        $classmate = $this->enrolled();
        $this->submit(['body' => 'Classmate answer'], $classmate);

        $listing = $this->withBearer($this->instructor)->getJson("/api/assignments/{$this->assignment->id}/submissions")
            ->assertOk()->assertJsonCount(2);
        $files = collect($listing->json())->flatMap(fn (array $row) => $row['submission_files']);
        $this->assertCount(1, $files);
        $this->assertArrayNotHasKey('storage_path', $files[0]);
        $this->asGuest()->get($files[0]['download_url'])->assertOk();

        $this->withBearer($this->makeUser('instructor'))->getJson("/api/assignments/{$this->assignment->id}/submissions")->assertForbidden();

        $this->withBearer($classmate)->getJson("/api/student/assignments/{$this->assignment->id}")
            ->assertOk()
            ->assertJsonPath('my_submission.body', 'Classmate answer')
            ->assertJsonCount(0, 'my_submission.submission_files')
            ->assertJsonMissingPath('my_submission.grade');
        $this->withBearer($this->enrolled())->getJson("/api/student/assignments/{$this->assignment->id}")
            ->assertJsonPath('my_submission', null);
    }

    public function test_resubmitting_keeps_earlier_files_text_and_first_timestamp(): void
    {
        $this->submit(['body' => 'First draft', 'file' => $this->upload('one.pdf')]);
        $created = Submission::firstOrFail()->created_at;

        $this->travel(1)->hours();
        $this->submit(['file' => $this->upload('two.pdf')])->assertCreated()->assertJsonCount(2, 'submission_files');

        $submission = Submission::firstOrFail();
        $this->assertDatabaseCount('submissions', 1);
        $this->assertSame('First draft', $submission->body);
        $this->assertEquals($created, $submission->created_at);
        $this->assertTrue($submission->submitted_at->gt($created));
        $this->assertCount(2, Storage::disk('local')->allFiles("submissions/{$this->assignment->id}"));
    }

    /** The current student screen sends JSON text only. */
    public function test_a_json_text_submission_from_the_current_screen_works(): void
    {
        $this->withBearer($this->student)
            ->postJson("/api/student/assignments/{$this->assignment->id}/submissions", ['body' => 'Typed answer'])
            ->assertCreated()
            ->assertJsonPath('body', 'Typed answer');
    }

    public function test_the_number_of_files_on_a_submission_is_capped(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->submit(['file' => $this->upload("part-{$i}.pdf")])->assertCreated();
        }

        $this->submit(['file' => $this->upload('one-too-many.pdf')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');

        $this->assertDatabaseCount('submission_files', 10);
        $this->assertCount(10, Storage::disk('local')->allFiles("submissions/{$this->assignment->id}"));
        // Text can still be changed.
        $this->submit(['body' => 'Notes'])->assertCreated();
    }

    public function test_deactivated_accounts_cannot_submit(): void
    {
        $url = "/api/student/assignments/{$this->assignment->id}/submissions";
        $signedOut = $this->enrolled();
        $oldToken = $signedOut->createToken('auth_token')->plainTextToken;
        $this->withBearer($this->makeUser('admin'))->postJson("/api/users/{$signedOut->id}/deactivate", ['reason' => 'Test reason'])->assertOk();

        // The token was revoked.
        $this->asGuest()->withToken($oldToken)->postJson($url, ['body' => 'x'])->assertUnauthorized();

        // A status changed some other way leaves the token, and is refused all the same.
        $restricted = $this->enrolled();
        $token = $restricted->createToken('auth_token')->plainTextToken;
        DB::table('users')->where('id', $restricted->id)->update(['status' => 'suspended']);

        $this->asGuest()->withToken($token)->postJson($url, ['body' => 'x'])
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_RESTRICTED');

        $this->assertNothingStored();
    }
}
