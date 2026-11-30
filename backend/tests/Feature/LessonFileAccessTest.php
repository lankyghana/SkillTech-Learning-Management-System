<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\CourseModule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class LessonFileAccessTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const CONTENT = '%PDF-1.4 paid lesson handout';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private User $instructor;

    private Course $course;

    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->configurePaystack();
        $this->instructor = $this->makeUser('instructor');
        $this->course = $this->makeCourse($this->instructor);
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    private function upload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $content);
        $this->temporary[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    private function sendUpload(User $user, UploadedFile $file, ?Course $course = null): TestResponse
    {
        return $this->withBearer($user)->post(
            '/api/uploads',
            array_filter(['file' => $file, 'course_id' => $course ? (string) $course->id : null]),
            ['Accept' => 'application/json'],
        );
    }

    /** Uploads a handout for the course and returns its stable reference. */
    private function courseUpload(?Course $course = null): string
    {
        return $this->sendUpload($this->makeUser('admin'), $this->upload('handout.pdf', self::CONTENT), $course ?? $this->course)
            ->assertOk()
            ->json('reference');
    }

    private function lesson(string $content, ?Course $course = null): CourseLesson
    {
        $module = CourseModule::create(['course_id' => (string) ($course ?? $this->course)->id, 'title' => 'Module']);

        return CourseLesson::create(['module_id' => $module->id, 'title' => 'Lesson', 'content' => $content]);
    }

    private function student(array $enrollment = []): User
    {
        $student = $this->makeUser();
        $this->makeEnrollment($student, $this->course, $enrollment);

        return $student;
    }

    private function deliveredContent(User $user): ?string
    {
        return $this->withBearer($user)->getJson("/api/courses/{$this->course->id}/curriculum")
            ->assertOk()
            ->json('modules.0.lessons.0.content');
    }

    /** @return list<string> */
    private function links(string $content): array
    {
        preg_match_all('#https?://[^\s"<>]+#', $content, $matches);

        return $matches[0];
    }

    private function path(string $reference): string
    {
        return 'course-files/' . $this->course->id . '/' . basename($reference);
    }

    private function assertServes(string $expected, TestResponse $response): void
    {
        $response->assertOk();
        $this->assertSame($expected, file_get_contents($response->baseResponse->getFile()->getPathname()));
    }

    public function test_course_material_is_private_from_the_moment_it_is_uploaded(): void
    {
        $response = $this->sendUpload($this->instructor, $this->upload('handout.pdf', self::CONTENT), $this->course)
            ->assertOk()
            ->assertJsonPath('visibility', 'private');

        $this->assertSame([], Storage::disk('public')->allFiles());
        Storage::disk('local')->assertExists($response->json('path'));
        $this->assertStringNotContainsString('/storage/', $response->json('url'));
        $this->assertServes(self::CONTENT, $this->asGuest()->get($response->json('url')));
        $this->asGuest()->get('/storage/' . $response->json('path'))->assertForbidden();
        $this->asGuest()->getJson($response->json('reference'))->assertUnauthorized();
    }

    public function test_course_images_are_private_too(): void
    {
        $this->sendUpload($this->instructor, $this->upload('diagram.png', base64_decode(self::PNG)), $this->course)
            ->assertOk()
            ->assertJsonPath('visibility', 'private');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_only_images_may_be_uploaded_without_a_course(): void
    {
        $this->sendUpload($this->instructor, $this->upload('notes.pdf', self::CONTENT))
            ->assertStatus(422)
            ->assertJsonValidationErrors('course_id');
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles());

        // Existing thumbnail uploads send no course and keep working.
        $this->sendUpload($this->instructor, $this->upload('cover.png', base64_decode(self::PNG)))
            ->assertOk()
            ->assertJsonPath('visibility', 'public');
    }

    public function test_instructors_cannot_upload_into_another_instructors_course(): void
    {
        $this->sendUpload($this->makeUser('instructor'), $this->upload('handout.pdf', self::CONTENT), $this->course)
            ->assertForbidden();
        $this->sendUpload($this->student(), $this->upload('handout.pdf', self::CONTENT), $this->course)
            ->assertForbidden();

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_an_entitled_student_receives_working_signed_links(): void
    {
        Storage::disk('public')->put('uploads/old.pdf', 'older upload');
        $reference = $this->courseUpload();
        $this->lesson('<a href="' . $reference . '">New</a> <a href="' . config('app.url') . '/storage/uploads/old.pdf">Old</a>'
            . ' <a href="https://example.org/page">Elsewhere</a>');

        $content = $this->deliveredContent($this->student());
        $links = $this->links($content);

        $this->assertStringNotContainsString('/storage/', $content);
        $this->assertStringContainsString('https://example.org/page', $content);
        $this->assertCount(3, $links);
        $this->assertServes(self::CONTENT, $this->asGuest()->get($links[0]));
        $this->assertServes('older upload', $this->asGuest()->get($links[1]));
    }

    public function test_unentitled_users_get_neither_content_nor_files(): void
    {
        $reference = $this->courseUpload();
        $this->lesson("Read {$reference}.");
        $outsider = $this->makeUser();
        $this->makeEnrollment($outsider, $this->makeCourse());

        $this->asGuest()->getJson("/api/courses/{$this->course->id}/curriculum")->assertJsonPath('modules.0.lessons.0.content', null);
        $this->asGuest()->getJson($reference)->assertUnauthorized();

        $cases = [
            'NOT_ENROLLED' => $outsider,
            'OUTSTANDING_BALANCE' => $this->student(['balance_due' => 50, 'payment_deadline' => now()->subDay()]),
            'ACCESS_RESTRICTED' => $this->student(['access_locked' => true]),
        ];

        foreach ($cases as $code => $user) {
            $this->assertNull($this->deliveredContent($user));
            $this->withBearer($user)->getJson($reference)->assertForbidden()->assertJsonPath('code', $code);
        }

        $this->withBearer($this->makeUser('instructor'))->getJson($reference)->assertForbidden();
    }

    public function test_a_lesson_file_link_expires_and_follows_later_restrictions(): void
    {
        $this->lesson($this->courseUpload());
        $student = $this->student();
        $link = $this->links($this->deliveredContent($student))[0];

        $this->asGuest()->getJson(str_replace("user={$student->id}", "user={$this->instructor->id}", $link))->assertForbidden();

        \Illuminate\Support\Facades\DB::table('enrollments')->where('student_id', $student->id)->update(['access_locked' => true]);
        $this->asGuest()->getJson($link)->assertForbidden()->assertJsonPath('code', 'ACCESS_RESTRICTED');

        $this->travel(11)->minutes();
        $this->asGuest()->getJson($link)->assertForbidden()->assertJsonPath('code', 'DOWNLOAD_LINK_INVALID');
    }

    public function test_students_cannot_fetch_uploads_that_no_lesson_uses(): void
    {
        $reference = $this->courseUpload();

        $this->withBearer($this->student())->getJson($reference)->assertNotFound();
        $this->assertServes(self::CONTENT, $this->withBearer($this->instructor)->get($reference));
    }

    public function test_a_lesson_cannot_unlock_another_courses_file_or_student_work(): void
    {
        $other = $this->makeCourse();
        $foreign = $this->courseUpload($other);
        Storage::disk('local')->put('submissions/a/1/work.pdf', 'student work');
        $this->lesson("{$foreign} /storage/submissions/a/1/work.pdf");
        $student = $this->student();

        $content = $this->deliveredContent($student);
        $this->assertStringNotContainsString('signature=', $content);

        $name = basename($foreign);
        $this->withBearer($student)->getJson("/api/course-files/{$this->course->id}/{$name}")->assertNotFound();
        $this->withBearer($student)->getJson($foreign)->assertForbidden();
        $this->withBearer($this->instructor)->getJson("/api/course-files/{$this->course->id}/legacy/submissions/a/1/work.pdf")->assertNotFound();
        $this->withBearer($this->instructor)->getJson("/api/course-files/{$this->course->id}/legacy/uploads/../submissions/a/1/work.pdf")->assertNotFound();
    }

    public function test_saving_the_curriculum_never_stores_signed_links(): void
    {
        Storage::disk('public')->put('uploads/old.pdf', 'older upload');
        $reference = $this->courseUpload();
        $this->lesson("[new]({$reference}) [old](/storage/uploads/old.pdf)");
        $admin = $this->makeUser('admin');
        $edited = $this->deliveredContent($admin);
        $this->assertStringContainsString('signature=', $edited);

        $saved = $this->withBearer($admin)->postJson("/api/admin/courses/{$this->course->id}/curriculum", [
            'modules' => [['title' => 'Module', 'lessons' => [['title' => 'Lesson', 'content' => $edited]]]],
        ])->assertOk();

        $this->assertSame(
            "[new]({$reference}) [old](/storage/uploads/old.pdf)",
            CourseLesson::firstOrFail()->content,
        );
        $this->assertStringContainsString('signature=', $saved->json('modules.0.lessons.0.content'));
    }

    public function test_the_command_moves_lesson_files_and_they_stay_readable(): void
    {
        Storage::disk('public')->put('uploads/old.pdf', 'older upload');
        $this->lesson('See ' . config('app.url') . '/storage/uploads/old.pdf');
        $student = $this->student();

        $this->artisan('resources:secure-files')->expectsOutputToContain('Dry run: 1 file(s) to move')->assertSuccessful();
        Storage::disk('public')->assertExists('uploads/old.pdf');

        $this->artisan('resources:secure-files', ['--apply' => true])->expectsOutputToContain('Moved 1 file(s)')->assertSuccessful();
        Storage::disk('public')->assertMissing('uploads/old.pdf');

        $this->artisan('resources:secure-files', ['--apply' => true])->expectsOutputToContain('Already private: 1')->assertSuccessful();
        $this->assertServes('older upload', $this->asGuest()->get($this->links($this->deliveredContent($student))[0]));
        $this->assertSame('older upload', Storage::disk('local')->get('uploads/old.pdf'));
    }

    public function test_the_command_reports_missing_files(): void
    {
        $this->lesson('/storage/uploads/gone.pdf');

        $this->artisan('resources:secure-files', ['--apply' => true])->expectsOutputToContain('Missing: 1')->assertSuccessful();
    }

    public function test_the_command_reports_conflicts_during_a_dry_run(): void
    {
        Storage::disk('public')->put('uploads/old.pdf', 'public version');
        Storage::disk('local')->put('uploads/old.pdf', 'different private version');
        $this->lesson('/storage/uploads/old.pdf');

        $this->artisan('resources:secure-files')->expectsOutputToContain('Conflict')->assertSuccessful();

        $this->assertSame('public version', Storage::disk('public')->get('uploads/old.pdf'));
        $this->assertSame('different private version', Storage::disk('local')->get('uploads/old.pdf'));
    }

    public function test_the_command_keeps_files_whose_lesson_link_it_cannot_rewrite(): void
    {
        Storage::disk('public')->put('uploads/old.pdf', 'older upload');
        $this->lesson('/storage/uploads/old.pdf and also uploads/old.pdf written another way');

        $this->artisan('resources:secure-files', ['--apply' => true])->assertFailed();

        Storage::disk('public')->assertExists('uploads/old.pdf');
    }
}
