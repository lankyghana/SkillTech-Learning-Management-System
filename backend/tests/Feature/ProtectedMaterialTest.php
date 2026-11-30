<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\CourseModule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Assignment files, session recordings and files linked in descriptions.
 * Lesson content is covered by LessonFileAccessTest.
 */
class ProtectedMaterialTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const EXTERNAL = 'https://videos.example.org/watch?v=abc';

    private User $instructor;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->configurePaystack();
        $this->instructor = $this->makeUser('instructor');
        $this->course = $this->makeCourse($this->instructor);
    }

    /** A private upload for a course, returned as its stable reference. */
    private function upload(?Course $course = null, string $content = 'private file'): string
    {
        $courseId = (string) ($course ?? $this->course)->id;
        $name = Str::uuid() . '.pdf';
        Storage::disk('local')->put("course-files/{$courseId}/{$name}", $content);

        return "/api/course-files/{$courseId}/{$name}";
    }

    private function olderUpload(string $content = 'older file'): string
    {
        $path = 'uploads/' . Str::uuid() . '.pdf';
        Storage::disk('public')->put($path, $content);

        return config('app.url') . "/storage/{$path}";
    }

    private function student(array $enrollment = [], ?Course $course = null): User
    {
        $student = $this->makeUser();
        $this->makeEnrollment($student, $course ?? $this->course, $enrollment);

        return $student;
    }

    private function overdue(): User
    {
        return $this->student(['balance_due' => 50, 'payment_deadline' => now()->subDay()]);
    }

    private function assignment(array $values): Assignment
    {
        return $this->makeAssignment($this->course, $this->instructor, $values);
    }

    private function link(string $text): string
    {
        $this->assertSame(1, preg_match('#https?://[^\s"<>]*signature=[^\s"<>]+#', $text, $match), $text);

        return $match[0];
    }

    private function assertServes(string $expected, string $url): void
    {
        $response = $this->asGuest()->get($url)->assertOk();
        $this->assertSame($expected, file_get_contents($response->baseResponse->getFile()->getPathname()));
    }

    private function createAssignment(User $user, array $values): TestResponse
    {
        return $this->withBearer($user)->postJson('/api/assignments', $values + [
            'title' => 'Task',
            'course_id' => (string) $this->course->id,
        ]);
    }

    public function test_an_instructor_can_attach_a_private_upload_to_an_assignment(): void
    {
        $reference = $this->upload();

        $created = $this->createAssignment($this->instructor, ['attachment_url' => $reference])->assertCreated();

        $this->assertDatabaseHas('assignments', ['attachment_url' => $reference]);
        $this->assertServes('private file', $created->json('attachment_url'));

        // Sending the signed link back stores the stable reference again.
        $this->withBearer($this->instructor)
            ->putJson('/api/assignments/' . $created->json('id'), ['attachment_url' => $created->json('attachment_url')])
            ->assertOk();
        $this->assertDatabaseHas('assignments', ['attachment_url' => $reference]);
    }

    public function test_only_uploads_of_the_same_course_can_be_attached(): void
    {
        $other = $this->makeCourse($this->instructor);

        foreach ([self::EXTERNAL, $this->olderUpload(), $this->upload($other), '/api/course-files/' . $this->course->id . '/missing.pdf', 'javascript:alert(1)'] as $value) {
            $this->createAssignment($this->instructor, ['attachment_url' => $value])
                ->assertStatus(422)
                ->assertJsonValidationErrors('attachment_url');
        }

        $this->assertDatabaseCount('assignments', 0);

        // Moving an assignment would strand its attachment.
        $assignment = $this->assignment(['attachment_url' => $this->upload()]);
        $this->withBearer($this->instructor)
            ->putJson("/api/assignments/{$assignment->id}", ['course_id' => (string) $other->id])
            ->assertStatus(422);
    }

    public function test_an_older_attachment_value_does_not_block_other_edits(): void
    {
        $assignment = $this->assignment(['attachment_url' => self::EXTERNAL]);

        $this->withBearer($this->instructor)
            ->putJson("/api/assignments/{$assignment->id}", ['title' => 'Renamed', 'attachment_url' => self::EXTERNAL])
            ->assertOk()
            ->assertJsonPath('attachment_url', self::EXTERNAL);
    }

    public function test_entitled_students_receive_assignment_files(): void
    {
        $assignment = $this->assignment([
            'attachment_url' => $this->upload(content: 'brief'),
            'instructions' => 'Read ' . $this->olderUpload('reading') . ' and ' . self::EXTERNAL,
        ]);
        $student = $this->student();

        $shown = $this->withBearer($student)->getJson("/api/student/assignments/{$assignment->id}")
            ->assertOk()
            ->assertJsonPath('file_access.allowed', true);

        $this->assertServes('brief', $shown->json('attachment_url'));
        $this->assertServes('reading', $this->link($shown->json('instructions')));
        $this->assertStringContainsString(self::EXTERNAL, $shown->json('instructions'));
        $this->assertServes('brief', $this->withBearer($student)->getJson('/api/student/assignments')->json('0.attachment_url'));
    }

    public function test_blocked_students_receive_no_assignment_files(): void
    {
        $private = $this->upload();
        $older = $this->olderUpload();
        $assignment = $this->assignment(['attachment_url' => $private, 'instructions' => "Read {$older} and " . self::EXTERNAL]);

        $cases = [
            'OUTSTANDING_BALANCE' => $this->overdue(),
            'ACCESS_RESTRICTED' => $this->student(['access_locked' => true]),
        ];

        foreach ($cases as $reason => $student) {
            foreach (["/api/student/assignments/{$assignment->id}", '/api/student/assignments'] as $url) {
                $body = $this->withBearer($student)->getJson($url)->assertOk()->json();
                $row = $body['id'] ?? null ? $body : $body[0];

                $this->assertNull($row['attachment_url']);
                $this->assertSame('Read (file unavailable) and ' . self::EXTERNAL, $row['instructions']);
                $this->assertSame($reason, $row['file_access']['reason']);
            }

            $this->withBearer($student)->getJson($private)->assertForbidden()->assertJsonPath('code', $reason);
        }

        // Withholding changes the response only.
        $this->assertDatabaseHas('assignments', ['id' => $assignment->id, 'attachment_url' => $private]);
    }

    public function test_assignment_files_are_refused_to_outsiders_and_other_instructors(): void
    {
        $private = $this->upload();
        $this->assignment(['attachment_url' => $private]);
        $outsider = $this->student(course: $this->makeCourse());

        $this->asGuest()->getJson($private)->assertUnauthorized();
        $this->withBearer($outsider)->getJson($private)->assertForbidden();
        $this->withBearer($this->makeUser('instructor'))->getJson($private)->assertForbidden();
        $this->withBearer($this->instructor)->get($private)->assertOk();
    }

    public function test_an_instructor_cannot_reach_another_courses_file_by_linking_it(): void
    {
        $theirs = $this->makeCourse($this->makeUser('instructor'));
        $older = $this->olderUpload('their material');
        $module = CourseModule::create(['course_id' => (string) $theirs->id, 'title' => 'Module']);
        CourseLesson::create(['module_id' => $module->id, 'title' => 'Lesson', 'content' => $older]);

        $this->createAssignment($this->instructor, ['instructions' => "See {$older}"])
            ->assertStatus(422)
            ->assertJsonValidationErrors('instructions');
        $assignment = $this->assignment([]);
        $this->withBearer($this->instructor)
            ->putJson("/api/assignments/{$assignment->id}", ['instructions' => "See {$older}"])
            ->assertStatus(422);

        // A file nobody else uses may be linked, and an administrator may share material.
        $this->createAssignment($this->instructor, ['instructions' => 'See ' . $this->olderUpload()])->assertCreated();
        $this->createAssignment($this->makeUser('admin'), ['instructions' => "See {$older}"])->assertCreated();
    }

    public function test_session_recordings_we_host_are_protected(): void
    {
        $hosted = $this->makeSession($this->olderUpload('recording'));
        $external = $this->makeSession(self::EXTERNAL);
        $student = $this->student();

        $shown = $this->withBearer($student)->getJson("/api/sessions/{$hosted}")->assertOk();
        $this->assertServes('recording', $shown->json('recording_url'));

        $listed = collect($this->withBearer($student)->getJson("/api/courses/{$this->course->id}/sessions")->assertOk()->json())
            ->pluck('recording_url', 'id');
        $this->assertStringContainsString('signature=', $listed[$hosted]);
        $this->assertSame(self::EXTERNAL, $listed[$external]);

        $this->withBearer($this->overdue())->getJson("/api/sessions/{$hosted}")->assertForbidden();
        $this->withBearer($this->student(course: $this->makeCourse()))->getJson("/api/sessions/{$hosted}")->assertForbidden();
    }

    private function makeSession(string $recording): string
    {
        $id = (string) Str::uuid();
        DB::table('course_sessions')->insert([
            'id' => $id,
            'course_id' => (string) $this->course->id,
            'title' => 'Session',
            'scheduled_at' => now()->subDay(),
            'recording_url' => $recording,
        ]);

        return $id;
    }

    public function test_private_uploads_linked_in_descriptions_follow_course_access(): void
    {
        $private = $this->upload(content: 'handout');
        $public = $this->olderUpload();
        $module = CourseModule::create(['course_id' => (string) $this->course->id, 'title' => 'Module', 'description' => "Handout {$private}"]);
        CourseLesson::create(['module_id' => $module->id, 'title' => 'Lesson', 'description' => "Preview {$public}"]);
        $url = "/api/courses/{$this->course->id}/curriculum";
        $student = $this->student();

        $shown = $this->withBearer($student)->getJson($url)->assertOk();
        $this->assertServes('handout', $this->link($shown->json('modules.0.description')));
        // Older files in a public description stay as they are.
        $this->assertSame("Preview {$public}", $shown->json('modules.0.lessons.0.description'));

        $dashboard = "/api/student/courses/{$this->course->id}/dashboard";
        $this->assertServes('handout', $this->link(
            $this->withBearer($student)->getJson($dashboard)->assertOk()->json('modules.0.description'),
        ));
        // The dashboard is learning content, so a restricted student is refused all of it.
        $this->withBearer($this->overdue())->getJson($dashboard)
            ->assertForbidden()
            ->assertJsonPath('code', 'OUTSTANDING_BALANCE');

        $this->asGuest()->getJson($url)->assertJsonPath('modules.0.description', "Handout {$private}");
        $this->asGuest()->getJson($private)->assertUnauthorized();
        $this->withBearer($this->overdue())->getJson($private)->assertForbidden();

        $this->artisan('resources:secure-files', ['--apply' => true])->assertSuccessful();
        Storage::disk('public')->assertExists(Str::after($public, '/storage/'));
    }

    public function test_saving_descriptions_never_stores_signed_links(): void
    {
        $private = $this->upload();
        $module = CourseModule::create(['course_id' => (string) $this->course->id, 'title' => 'Module', 'description' => $private]);
        CourseLesson::create(['module_id' => $module->id, 'title' => 'Lesson']);
        $admin = $this->makeUser('admin');
        $signed = $this->withBearer($admin)->getJson("/api/courses/{$this->course->id}/curriculum")->json('modules.0.description');

        $this->withBearer($admin)->postJson("/api/admin/courses/{$this->course->id}/curriculum", [
            'modules' => [['title' => 'Module', 'description' => $signed, 'lessons' => [['title' => 'Lesson', 'description' => $signed]]]],
        ])->assertOk();

        $this->assertSame($private, CourseModule::firstOrFail()->description);
        $this->assertSame($private, CourseLesson::firstOrFail()->description);
    }

    public function test_the_move_command_covers_assignments_and_recordings(): void
    {
        $inInstructions = $this->olderUpload('reading');
        $attached = $this->olderUpload('brief');
        $recording = $this->olderUpload('recording');
        $assignment = $this->assignment(['instructions' => "Read {$inInstructions}", 'attachment_url' => $attached]);
        $session = $this->makeSession($recording);

        $this->artisan('resources:secure-files', ['--apply' => true])->expectsOutputToContain('Moved 3 file(s)')->assertSuccessful();
        $this->assertSame([], Storage::disk('public')->allFiles());

        $student = $this->student();
        $shown = $this->withBearer($student)->getJson("/api/student/assignments/{$assignment->id}");
        $this->assertServes('brief', $shown->json('attachment_url'));
        $this->assertServes('reading', $this->link($shown->json('instructions')));
        $this->assertServes('recording', $this->withBearer($student)->getJson("/api/sessions/{$session}")->json('recording_url'));
    }

    public function test_the_move_command_leaves_files_of_assignments_without_a_course(): void
    {
        $older = $this->olderUpload();
        $this->makeAssignment(null, $this->instructor, ['instructions' => $older]);
        $this->assignment(['instructions' => $older]);

        $this->artisan('resources:secure-files', ['--apply' => true])->assertFailed();

        Storage::disk('public')->assertExists(Str::after($older, '/storage/'));
    }
}
