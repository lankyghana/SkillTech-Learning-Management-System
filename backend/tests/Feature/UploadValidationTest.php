<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Files on the public disk are served directly by the web server, so what may be written there
 * has to be limited by both content and extension.
 */
class UploadValidationTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->configurePaystack();
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    /**
     * A real upload: Laravel's fake files report a type based on the name, which would hide
     * exactly what these tests check.
     */
    private function upload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $content);
        $this->temporary[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    private function courseFields(): array
    {
        return [
            'title' => 'Upload course',
            'description' => 'Description',
            'start_date' => now()->addWeek()->toISOString(),
        ];
    }

    public function test_a_script_cannot_be_stored_as_a_new_course_thumbnail(): void
    {
        foreach (['shell.php', 'photo.png'] as $name) {
            $this->withBearer($this->makeUser('instructor'))->post(
                '/api/courses',
                $this->courseFields() + ['thumbnail' => $this->upload($name, "<?php echo 'marker';")],
                ['Accept' => 'application/json'],
            )->assertStatus(422)->assertJsonValidationErrors('thumbnail');
        }

        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertDatabaseCount('courses', 0);
    }

    public function test_a_web_page_cannot_replace_a_course_thumbnail(): void
    {
        $instructor = $this->makeUser('instructor');
        $course = $this->makeCourse($instructor);

        $this->withBearer($instructor)->post(
            "/api/courses/{$course->id}",
            ['_method' => 'PUT', 'thumbnail' => $this->upload('page.html', '<!DOCTYPE html><html><body>marker</body></html>')],
            ['Accept' => 'application/json'],
        )->assertStatus(422)->assertJsonValidationErrors('thumbnail');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_image_thumbnails_are_still_accepted(): void
    {
        $instructor = $this->makeUser('instructor');

        $this->withBearer($instructor)->post(
            '/api/courses',
            $this->courseFields() + ['thumbnail' => $this->upload('cover.png', base64_decode(self::PNG))],
            ['Accept' => 'application/json'],
        )->assertCreated();

        $course = \App\Models\Course::firstOrFail();
        $this->assertStringEndsWith('.png', $course->thumbnail_path);
        Storage::disk('public')->assertExists($course->thumbnail_path);

        $this->withBearer($instructor)->post(
            "/api/courses/{$course->id}",
            ['_method' => 'PUT', 'thumbnail' => $this->upload('new.png', base64_decode(self::PNG))],
            ['Accept' => 'application/json'],
        )->assertOk();

        $this->assertNotSame($course->thumbnail_path, $course->fresh()->thumbnail_path);
    }

    public function test_the_upload_endpoint_rejects_a_disallowed_extension_on_allowed_content(): void
    {
        foreach (['page.html', 'vector.svg', 'run.php'] as $name) {
            $this->withBearer($this->makeUser('instructor'))->post(
                '/api/uploads',
                ['file' => $this->upload($name, base64_decode(self::PNG))],
                ['Accept' => 'application/json'],
            )->assertStatus(422);
        }

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_the_upload_endpoint_still_accepts_images_and_documents(): void
    {
        Storage::fake('local');
        $instructor = $this->makeUser('instructor');
        $course = $this->makeCourse($instructor);

        // A public page image needs no course; a document is course material.
        $uploads = [
            ['PHOTO.PNG', base64_decode(self::PNG), []],
            ['notes.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n", ['course_id' => (string) $course->id]],
        ];

        foreach ($uploads as [$name, $content, $fields]) {
            $this->withBearer($instructor)->post(
                '/api/uploads',
                $fields + ['file' => $this->upload($name, $content)],
                ['Accept' => 'application/json'],
            )->assertOk()->assertJsonStructure(['url', 'path']);
        }

        $this->assertCount(1, Storage::disk('public')->allFiles());
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }
}
