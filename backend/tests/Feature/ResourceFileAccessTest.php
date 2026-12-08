<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class ResourceFileAccessTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const CONTENT = '%PDF-1.4 protected course handout';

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

    private function makeResource(array $overrides = [], string $disk = 'local'): string
    {
        $id = (string) Str::uuid();
        $row = array_merge([
            'id' => $id,
            'course_id' => (string) $this->course->id,
            'title' => 'Week 1 Handout',
            'type' => 'file',
            'url' => null,
            'storage_path' => 'uploads/handout.pdf',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides);
        DB::table('resources')->insert($row);

        if ($row['storage_path'] === 'uploads/handout.pdf') {
            Storage::disk($disk)->put('uploads/handout.pdf', self::CONTENT);
        }

        return $id;
    }

    private function enrolledStudent(array $enrollment = [], array $user = []): User
    {
        $student = $this->makeUser('student', $user);
        $this->makeEnrollment($student, $this->course, $enrollment);

        return $student;
    }

    private function listAs(User $user): TestResponse
    {
        return $this->withBearer($user)->getJson("/api/courses/{$this->course->id}/resources");
    }

    private function downloadUrl(string $resourceId): string
    {
        return "/api/resources/{$resourceId}/download";
    }

    private function assertServesHandout(TestResponse $response): void
    {
        $response->assertOk();
        $this->assertSame(self::CONTENT, file_get_contents($response->baseResponse->getFile()->getPathname()));
    }

    public function test_the_listing_never_exposes_a_storage_url(): void
    {
        $this->makeResource();
        $this->makeResource(['url' => config('app.url') . '/storage/uploads/handout.pdf', 'storage_path' => null]);
        Storage::disk('public')->put('uploads/handout.pdf', self::CONTENT);

        $response = $this->listAs($this->enrolledStudent())->assertOk()->assertJsonCount(2);

        foreach ($response->json() as $resource) {
            $this->assertStringContainsString($this->downloadUrl($resource['id']), $resource['file_url']);
            $this->assertStringNotContainsString('/storage/', $resource['file_url']);
            $this->assertStringNotContainsString('handout.pdf', $resource['file_url']);
        }
    }

    public function test_an_entitled_student_downloads_with_the_listed_link_or_a_token(): void
    {
        $id = $this->makeResource();
        $student = $this->enrolledStudent();
        $link = $this->listAs($student)->json('0.file_url');

        // A plain browser link carries no bearer token.
        $response = $this->asGuest()->get($link);
        $this->assertServesHandout($response);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('week-1-handout.pdf', $response->headers->get('Content-Disposition'));

        $this->assertServesHandout($this->withBearer($student)->get($this->downloadUrl($id)));
    }

    public function test_guests_and_altered_or_expired_links_are_refused(): void
    {
        $id = $this->makeResource();
        $student = $this->enrolledStudent();
        $link = $this->listAs($student)->json('0.file_url');
        $outsider = $this->makeUser();

        $this->asGuest()->getJson($this->downloadUrl($id))->assertUnauthorized();
        $this->asGuest()->getJson(str_replace("user={$student->id}", "user={$outsider->id}", $link))
            ->assertForbidden()
            ->assertJsonPath('code', 'DOWNLOAD_LINK_INVALID');

        $other = $this->makeResource(['title' => 'Other']);
        $this->asGuest()->getJson(str_replace($id, $other, $link))->assertForbidden();

        $this->travel(11)->minutes();
        $this->asGuest()->getJson($link)->assertForbidden()->assertJsonPath('code', 'DOWNLOAD_LINK_INVALID');
    }

    public function test_students_outside_the_course_cannot_list_or_download(): void
    {
        $id = $this->makeResource();
        $outsider = $this->makeUser();
        $this->makeEnrollment($outsider, $this->makeCourse());

        $this->listAs($outsider)->assertForbidden();
        $this->withBearer($outsider)->getJson($this->downloadUrl($id))
            ->assertForbidden()
            ->assertJsonPath('code', 'NOT_ENROLLED');
    }

    public function test_restricted_and_unpaid_students_cannot_download(): void
    {
        $id = $this->makeResource();
        $overdue = ['balance_due' => 50, 'payment_deadline' => now()->subDay()];
        $cases = [
            'OUTSTANDING_BALANCE' => $this->enrolledStudent($overdue),
            'ACCESS_RESTRICTED' => $this->enrolledStudent(['access_locked' => true]),
        ];

        foreach ($cases as $code => $student) {
            $this->listAs($student)->assertForbidden();
            $this->withBearer($student)->getJson($this->downloadUrl($id))->assertForbidden()->assertJsonPath('code', $code);
        }

        $suspended = $this->enrolledStudent([], ['status' => 'suspended']);
        $this->withBearer($suspended)->getJson($this->downloadUrl($id))->assertForbidden();

        $pending = $this->enrolledStudent([], ['status' => 'pending', 'has_active_enrollment' => false]);
        $this->withBearer($pending)->getJson($this->downloadUrl($id))
            ->assertForbidden()
            ->assertJsonPath('code', 'ENROLLMENT_INCOMPLETE');
    }

    public function test_a_balance_that_is_not_yet_due_does_not_block_downloads(): void
    {
        $id = $this->makeResource();
        $student = $this->enrolledStudent(['balance_due' => 50, 'payment_deadline' => now()->addWeek()]);

        $this->assertServesHandout($this->withBearer($student)->get($this->downloadUrl($id)));
    }

    public function test_resources_stay_closed_until_the_course_starts(): void
    {
        $id = $this->makeResource();
        $student = $this->enrolledStudent();
        $this->course->update(['start_date' => now()->addWeek()]);

        $this->listAs($student)->assertForbidden();
        $this->withBearer($student)->getJson($this->downloadUrl($id))
            ->assertForbidden()
            ->assertJsonPath('code', 'COURSE_NOT_STARTED');
    }

    public function test_a_link_stops_working_as_soon_as_access_is_restricted(): void
    {
        $this->makeResource();
        $student = $this->enrolledStudent();
        $link = $this->listAs($student)->json('0.file_url');

        DB::table('enrollments')->where('student_id', $student->id)->update(['access_locked' => true]);

        $this->asGuest()->getJson($link)->assertForbidden()->assertJsonPath('code', 'ACCESS_RESTRICTED');
    }

    public function test_administrators_and_the_course_instructor_have_access(): void
    {
        $id = $this->makeResource();

        foreach ([$this->instructor, $this->makeUser('admin')] as $user) {
            $link = $this->listAs($user)->assertOk()->json('0.file_url');
            $this->assertServesHandout($this->asGuest()->get($link));
            $this->assertServesHandout($this->withBearer($user)->get($this->downloadUrl($id)));
        }
    }

    public function test_a_staff_link_stops_working_once_the_account_is_deactivated(): void
    {
        $this->makeResource();
        $link = $this->listAs($this->instructor)->json('0.file_url');

        $this->withBearer($this->makeUser('admin'))->postJson("/api/users/{$this->instructor->id}/deactivate", ['reason' => 'Test reason'])->assertOk();

        $this->asGuest()->getJson($link)->assertForbidden()->assertJsonPath('code', 'ACCESS_RESTRICTED');
    }

    public function test_an_unrelated_instructor_has_no_access(): void
    {
        $id = $this->makeResource();
        $other = $this->makeUser('instructor');
        $this->makeEnrollment($other, $this->course);

        $this->listAs($other)->assertForbidden();
        $this->withBearer($other)->getJson($this->downloadUrl($id))->assertForbidden();
    }

    public function test_a_resource_may_use_the_reference_of_a_course_upload(): void
    {
        $path = "course-files/{$this->course->id}/upload.pdf";
        Storage::disk('local')->put($path, self::CONTENT);
        $id = $this->makeResource(['url' => "/api/course-files/{$this->course->id}/upload.pdf", 'storage_path' => null]);
        $student = $this->enrolledStudent();

        $this->assertStringContainsString($this->downloadUrl($id), $this->listAs($student)->json('0.file_url'));
        $this->assertServesHandout($this->withBearer($student)->get($this->downloadUrl($id)));
    }

    public function test_a_resource_cannot_expose_student_work_or_another_courses_upload(): void
    {
        $student = $this->enrolledStudent();
        $other = $this->makeCourse();

        foreach (['submissions/a/1/work.pdf', 'submission-history/a/copy.json', "course-files/{$other->id}/theirs.pdf"] as $path) {
            Storage::disk('local')->put($path, 'private');
            $id = $this->makeResource(['storage_path' => $path]);

            $this->withBearer($student)->getJson($this->downloadUrl($id))->assertNotFound();
        }
    }

    public function test_that_protection_cannot_be_bypassed_by_respelling_the_path(): void
    {
        $student = $this->enrolledStudent();
        $other = $this->makeCourse();
        Storage::disk('local')->put('submissions/a/1/work.pdf', 'private');
        Storage::disk('local')->put("course-files/{$other->id}/theirs.pdf", 'private');
        $base = config('app.url');

        $spellings = [
            ['storage_path' => './submissions/a/1/work.pdf'],
            ['storage_path' => 'Submissions/a/1/work.pdf'],
            ['storage_path' => 'submissions./a/1/work.pdf'],
            ['storage_path' => "./course-files/{$other->id}/theirs.pdf"],
            ['url' => "{$base}/storage//submissions/a/1/work.pdf", 'storage_path' => null],
            ['url' => "{$base}/storage/./submissions/a/1/work.pdf", 'storage_path' => null],
        ];

        foreach ($spellings as $attributes) {
            $id = $this->makeResource($attributes);
            $response = $this->withBearer($student)->getJson($this->downloadUrl($id));

            $this->assertSame(404, $response->getStatusCode(), json_encode($attributes, JSON_UNESCAPED_SLASHES));
        }
    }

    public function test_external_links_are_passed_through(): void
    {
        $external = 'https://videos.example.org/storage/lesson-1';
        $id = $this->makeResource(['type' => 'link', 'url' => $external, 'storage_path' => null]);
        $student = $this->enrolledStudent();

        $this->listAs($student)->assertOk()->assertJsonPath('0.file_url', $external);
        $this->withBearer($student)->getJson($this->downloadUrl($id))->assertNotFound();
    }

    public function test_a_file_still_on_the_public_disk_remains_downloadable(): void
    {
        $id = $this->makeResource([], 'public');

        $this->assertServesHandout($this->withBearer($this->enrolledStudent())->get($this->downloadUrl($id)));
    }

    public function test_missing_files_and_traversal_paths_are_not_found(): void
    {
        $student = $this->enrolledStudent();

        foreach (['uploads/absent.pdf', '../../../.env', 'uploads/../../private.txt'] as $path) {
            $id = $this->makeResource(['storage_path' => $path]);
            $this->withBearer($student)->getJson($this->downloadUrl($id))->assertNotFound();
        }

        $this->withBearer($student)->getJson($this->downloadUrl((string) Str::uuid()))->assertNotFound();
    }

    public function test_active_content_is_only_offered_as_a_download(): void
    {
        Storage::disk('local')->put('uploads/page.html', '<script>alert(1)</script>');
        $id = $this->makeResource(['storage_path' => 'uploads/page.html']);

        $response = $this->withBearer($this->enrolledStudent())->get($this->downloadUrl($id))->assertOk();

        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', $response->headers->get('Content-Disposition'));
    }

    public function test_private_files_are_not_served_by_the_storage_route(): void
    {
        $this->makeResource();

        $this->asGuest()->get('/storage/uploads/handout.pdf')->assertForbidden();
    }

    public function test_securing_files_is_a_dry_run_by_default(): void
    {
        $this->makeResource([], 'public');

        $this->artisan('resources:secure-files')->assertSuccessful();

        Storage::disk('public')->assertExists('uploads/handout.pdf');
        Storage::disk('local')->assertMissing('uploads/handout.pdf');
    }

    public function test_securing_files_moves_them_off_the_public_disk(): void
    {
        $id = $this->makeResource([], 'public');
        Storage::disk('public')->put('uploads/unrelated.png', 'not a resource');

        $this->artisan('resources:secure-files', ['--apply' => true])->assertSuccessful();

        Storage::disk('public')->assertMissing('uploads/handout.pdf');
        Storage::disk('public')->assertExists('uploads/unrelated.png');
        $this->assertSame(self::CONTENT, Storage::disk('local')->get('uploads/handout.pdf'));
        $this->assertServesHandout($this->withBearer($this->enrolledStudent())->get($this->downloadUrl($id)));

        // Running it again is harmless.
        $this->artisan('resources:secure-files', ['--apply' => true])->assertSuccessful();
    }

    public function test_securing_files_leaves_files_used_by_public_pages(): void
    {
        $this->makeResource([], 'public');
        $this->course->update(['thumbnail_path' => 'uploads/handout.pdf']);

        $this->artisan('resources:secure-files', ['--apply' => true])->assertFailed();

        Storage::disk('public')->assertExists('uploads/handout.pdf');
    }

    public function test_securing_files_never_overwrites_a_different_private_file(): void
    {
        $this->makeResource([], 'public');
        Storage::disk('local')->put('uploads/handout.pdf', 'a different file');

        $this->artisan('resources:secure-files', ['--apply' => true])->assertFailed();

        Storage::disk('public')->assertExists('uploads/handout.pdf');
        $this->assertSame('a different file', Storage::disk('local')->get('uploads/handout.pdf'));
    }
}
