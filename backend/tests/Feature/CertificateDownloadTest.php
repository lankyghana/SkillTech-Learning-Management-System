<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Certificate PDFs are private. The frontend fetches them with a bearer token (a plain link cannot
 * send one), so these routes must work with a token and refuse everyone else.
 */
class CertificateDownloadTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private function certificateFor(User $student): Certificate
    {
        $course = $this->makeCourse();

        return Certificate::query()->create([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'certificate_url' => null,
            'issued_at' => now(),
        ]);
    }

    public function test_a_student_downloads_their_own_certificate_with_a_bearer_token(): void
    {
        $student = $this->makeUser('student');
        $certificate = $this->certificateFor($student);

        $response = $this->withBearer($student)->get("/api/student/certificates/{$certificate->id}/pdf");

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $response->headers->get('content-type'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('content-disposition'));
    }

    public function test_the_list_gives_a_link_to_the_same_route(): void
    {
        $student = $this->makeUser('student');
        $certificate = $this->certificateFor($student);

        $this->withBearer($student)->getJson('/api/student/certificates')
            ->assertOk()
            ->assertJsonPath('0.id', (string) $certificate->id)
            ->assertJsonPath('0.certificate_url', url("/api/student/certificates/{$certificate->id}/pdf"));
    }

    public function test_a_student_cannot_download_someone_elses_certificate(): void
    {
        $owner = $this->makeUser('student');
        $other = $this->makeUser('student');
        $certificate = $this->certificateFor($owner);

        $this->withBearer($other)->get("/api/student/certificates/{$certificate->id}/pdf")->assertNotFound();
    }

    public function test_a_visitor_without_a_token_is_refused(): void
    {
        $student = $this->makeUser('student');
        $certificate = $this->certificateFor($student);

        $this->asGuest()->getJson("/api/student/certificates/{$certificate->id}/pdf")->assertUnauthorized();
    }

    public function test_an_administrator_downloads_any_certificate_and_a_student_cannot_use_that_route(): void
    {
        $student = $this->makeUser('student');
        $admin = $this->makeUser('admin');
        $certificate = $this->certificateFor($student);

        $this->withBearer($admin)->get("/api/admin/certificates/{$certificate->id}/pdf")->assertOk();
        $this->withBearer($student)->getJson("/api/admin/certificates/{$certificate->id}/pdf")->assertForbidden();
    }
}
