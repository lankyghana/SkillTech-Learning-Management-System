<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use App\Rules\FileContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;
use ZipArchive;

/**
 * Size limits per kind of upload, and content that must match the file's name.
 */
class UploadHardeningTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    private const OLE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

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

    /** @param list<string> $entries */
    private function zip(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $this->temporary[] = $path;
        $archive = new ZipArchive;
        $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($entries as $entry) {
            $archive->addFromString($entry, '<?xml version="1.0"?><x/>');
        }

        $archive->close();

        return file_get_contents($path);
    }

    private function png(int $kilobytes = 0): string
    {
        return base64_decode(self::PNG) . str_repeat('a', $kilobytes * 1024);
    }

    private function material(UploadedFile $file): TestResponse
    {
        return $this->withBearer($this->instructor)->post(
            '/api/uploads',
            ['file' => $file, 'course_id' => (string) $this->course->id],
            ['Accept' => 'application/json'],
        );
    }

    private function publicImage(UploadedFile $file): TestResponse
    {
        return $this->withBearer($this->instructor)->post('/api/uploads', ['file' => $file], ['Accept' => 'application/json']);
    }

    public function test_genuine_course_files_of_each_kind_are_accepted(): void
    {
        $office = ['[Content_Types].xml'];
        $files = [
            'notes.pdf' => self::PDF,
            'essay.docx' => $this->zip([...$office, 'word/document.xml']),
            'marks.xlsx' => $this->zip([...$office, 'xl/workbook.xml']),
            'slides.pptx' => $this->zip([...$office, 'ppt/presentation.xml']),
            'bundle.zip' => $this->zip(['readme.txt']),
            'diagram.png' => $this->png(),
            'clip.mp4' => "\0\0\0\x18ftypmp42\0\0\0\0mp42isom" . str_repeat("\0", 512),
        ];

        foreach ($files as $name => $content) {
            $response = $this->material($this->upload($name, $content));

            $this->assertSame(200, $response->getStatusCode(), $name . ' ' . $response->getContent());
        }
    }

    /**
     * Only the content check: the type detection used by the other rules needs a complete
     * legacy Office file, which cannot be generated here.
     */
    public function test_legacy_office_files_need_the_compound_document_signature(): void
    {
        foreach (['old.doc', 'old.xls', 'old.ppt'] as $name) {
            $check = fn (string $content) => Validator::make(
                ['file' => $this->upload($name, $content)],
                ['file' => new FileContent],
            )->passes();

            $this->assertTrue($check(self::OLE . str_repeat("\0", 512)), $name);
            $this->assertFalse($check(self::PDF), $name);
        }
    }

    public function test_content_that_does_not_match_the_name_is_refused(): void
    {
        $files = [
            'plain-zip.docx' => $this->zip(['readme.txt']),
            'spreadsheet.docx' => $this->zip(['[Content_Types].xml', 'xl/workbook.xml']),
            'photo.pdf' => $this->png(),
            'document.png' => self::PDF,
            'text.zip' => 'not an archive',
            'empty.pdf' => '',
            'fake.mp4' => 'not a video',
            'page.pdf' => '<!DOCTYPE html><html></html>',
        ];

        foreach ($files as $name => $content) {
            $response = $this->material($this->upload($name, $content));

            $this->assertSame(422, $response->getStatusCode(), $name);
            $response->assertJsonValidationErrors('file');
        }

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_message_says_what_is_wrong(): void
    {
        $this->material($this->upload('plain-zip.docx', $this->zip(['readme.txt'])))
            ->assertJsonPath('errors.file.0', "The file's content does not match its name. Check that it is a genuine .docx file.");
        $this->publicImage($this->upload('huge.png', $this->png(5121)))
            ->assertJsonPath('errors.file.0', 'The file may be at most 5 MB.');
        $this->material($this->upload('run.exe', 'MZ'))
            ->assertStatus(422);
    }

    public function test_images_and_documents_have_different_size_limits(): void
    {
        $this->publicImage($this->upload('ok.png', $this->png(5000)))->assertOk();
        $this->publicImage($this->upload('big.png', $this->png(5121)))->assertStatus(422);

        // The same size is fine as course material, which allows 10 MB.
        $this->material($this->upload('big.png', $this->png(5121)))->assertOk();
        $this->material($this->upload('huge.pdf', self::PDF . str_repeat('a', 10241 * 1024)))->assertStatus(422);
    }

    public function test_thumbnails_and_avatars_must_be_real_images_within_the_limit(): void
    {
        $student = $this->makeUser();
        $send = fn (UploadedFile $file) => [
            'avatar' => $this->withBearer($student)->post('/api/user/profile', ['avatar' => $file], ['Accept' => 'application/json']),
            'thumbnail' => $this->withBearer($this->instructor)->post(
                "/api/courses/{$this->course->id}",
                ['_method' => 'PUT', 'thumbnail' => $file],
                ['Accept' => 'application/json'],
            ),
        ];

        foreach ([$this->upload('big.png', $this->png(5121)), $this->upload('page.png', '<!DOCTYPE html><html></html>')] as $file) {
            foreach ($send($file) as $field => $response) {
                $response->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }

        $this->assertSame([], Storage::disk('public')->allFiles());

        // The stored name comes from the content, so a mislabelled or unnamed image is accepted.
        foreach ($send($this->upload('blob', $this->png())) as $response) {
            $response->assertOk();
        }

        foreach (Storage::disk('public')->allFiles() as $path) {
            $this->assertStringEndsWith('.png', $path);
        }
    }

    public function test_a_failed_transfer_is_explained(): void
    {
        $failed = new UploadedFile($this->upload('a.pdf', self::PDF)->getPathname(), 'a.pdf', null, UPLOAD_ERR_INI_SIZE, true);

        $this->material($failed)
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'The upload failed. The file may be too large. The limit is 10 MB.');
    }
}
