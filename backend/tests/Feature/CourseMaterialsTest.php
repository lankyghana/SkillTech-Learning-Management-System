<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\SecurityAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Instructors manage the permitted course fields and the learning materials of the courses they
 * are assigned to (#67). Students only see published materials.
 */
class CourseMaterialsTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    private User $instructor;

    private Course $course;

    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        $this->instructor = $this->makeUser('instructor');
        $this->course = $this->makeCourse($this->instructor, ['title' => 'Web Development']);
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    /** A real file on disk, so the type checks see its actual content. */
    private function upload(string $name, string $content = self::PDF): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'mat');
        file_put_contents($path, $content);
        $this->temporary[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    private function materials(string $suffix = ''): string
    {
        return "/api/courses/{$this->course->id}/materials{$suffix}";
    }

    private function add(array $fields, ?User $as = null)
    {
        return $this->withBearer($as ?? $this->instructor)->post($this->materials(), $fields, ['Accept' => 'application/json']);
    }

    private function addFile(string $title, bool $published = true): string
    {
        return $this->add(['title' => $title, 'published' => $published ? '1' : '0', 'file' => $this->upload("{$title}.pdf")])
            ->assertCreated()
            ->json('data.id');
    }

    // Course information

    public function test_an_instructor_edits_the_permitted_course_fields(): void
    {
        $this->withBearer($this->instructor)->putJson("/api/courses/{$this->course->id}", [
            'title' => 'Web Development Foundations',
            'short_description' => 'Build and ship real pages.',
            'description' => 'A practical first course.',
        ])->assertOk();

        $course = $this->course->fresh();
        $this->assertSame('Web Development Foundations', $course->title);
        $this->assertSame('A practical first course.', $course->description);
    }

    public function test_an_instructor_cannot_change_administrator_only_fields(): void
    {
        $refused = [
            'price' => 999,
            'price_minor' => 99900,
            'currency' => 'USD',
            'start_date' => now()->addMonth()->toIso8601String(),
            'end_date' => now()->addMonths(3)->toIso8601String(),
            'duration_weeks' => 12,
            'status' => 'archived',
            'published' => false,
        ];

        foreach ($refused as $field => $value) {
            $this->withBearer($this->instructor)
                ->putJson("/api/courses/{$this->course->id}", ['description' => 'Sneaky', $field => $value])
                ->assertForbidden()
                ->assertJsonPath('code', 'ADMIN_ONLY_FIELDS')
                ->assertJsonPath('fields', [$field]);
        }

        // Nothing was saved, not even the permitted field sent with it.
        $course = $this->course->fresh();
        $this->assertSame('Test description', $course->description);
        $this->assertEquals(100, $course->price);
        $this->assertTrue((bool) $course->published);

        // An administrator still can.
        $this->withBearer($this->makeUser('admin'))->putJson("/api/courses/{$this->course->id}", ['price' => 250])->assertOk();
        $this->assertEquals(250, $this->course->fresh()->price);
    }

    public function test_an_instructor_prepares_a_draft_course_they_are_assigned_to(): void
    {
        $draft = $this->makeCourse($this->instructor, ['status' => 'draft', 'published' => false]);

        $this->withBearer($this->instructor)->putJson("/api/courses/{$draft->id}", ['description' => 'Ready for launch.'])->assertOk();
        $this->assertSame('Ready for launch.', $draft->fresh()->description);
    }

    public function test_an_instructor_cannot_edit_a_course_they_are_not_assigned_to(): void
    {
        $other = $this->makeCourse();

        $this->withBearer($this->instructor)->putJson("/api/courses/{$other->id}", ['description' => 'Not mine'])->assertForbidden();
        $this->withBearer($this->instructor)->getJson("/api/courses/{$other->id}/materials")->assertForbidden();
        $this->withBearer($this->instructor)->post("/api/courses/{$other->id}/materials", [
            'title' => 'Slides', 'file' => $this->upload('slides.pdf'),
        ], ['Accept' => 'application/json'])->assertForbidden();

        $this->assertSame(0, DB::table('resources')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    // Materials

    public function test_an_instructor_uploads_a_file_and_adds_a_link(): void
    {
        $file = $this->add(['title' => 'Grid cheatsheet', 'description' => 'One page.', 'file' => $this->upload('grid-cheatsheet.pdf')])
            ->assertCreated()
            ->assertJsonPath('data.title', 'Grid cheatsheet')
            ->assertJsonPath('data.type', 'file')
            ->assertJsonPath('data.file_name', 'grid-cheatsheet.pdf')
            ->assertJsonPath('data.file_extension', 'pdf')
            ->assertJsonPath('data.size_bytes', strlen(self::PDF))
            // New materials are drafts until published.
            ->assertJsonPath('data.published', false)
            ->assertJsonPath('data.position', 1);

        // Stored privately under the course, with a name that is not the uploaded one.
        $stored = DB::table('resources')->where('id', $file->json('data.id'))->value('storage_path');
        $this->assertStringStartsWith("course-files/{$this->course->id}/", $stored);
        $this->assertStringNotContainsString('grid-cheatsheet', $stored);
        Storage::disk('local')->assertExists($stored);

        $this->add(['title' => 'MDN Grid guide', 'url' => 'https://developer.mozilla.org/docs/Web/CSS/CSS_grid_layout'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'link')
            ->assertJsonPath('data.url', 'https://developer.mozilla.org/docs/Web/CSS/CSS_grid_layout')
            ->assertJsonPath('data.position', 2);

        $this->withBearer($this->instructor)->getJson($this->materials())
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.title', 'Grid cheatsheet');
    }

    public function test_disallowed_and_oversized_files_are_rejected_with_a_clear_message(): void
    {
        foreach (['run.php' => '<?php echo 1;', 'page.html' => '<html></html>', 'fake.pdf' => 'MZ not a pdf'] as $name => $content) {
            $this->add(['title' => 'Bad', 'file' => $this->upload($name, $content)])->assertStatus(422)->assertJsonValidationErrors('file');
        }

        $large = UploadedFile::fake()->create('huge.pdf', 10241, 'application/pdf');
        $this->add(['title' => 'Huge', 'file' => $large])
            ->assertStatus(422)
            ->assertJsonPath('errors.file.0', 'The file may be at most 10 MB.');

        $this->add(['title' => 'Nothing'])->assertStatus(422)->assertJsonPath('errors.url.0', 'Choose a file to upload or enter a link.');
        $this->add(['title' => 'Script link', 'url' => 'javascript:alert(1)'])->assertStatus(422)->assertJsonValidationErrors('url');

        $this->assertSame(0, DB::table('resources')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_students_see_only_published_materials_in_the_instructors_order(): void
    {
        $student = $this->makeUser();
        $this->makeEnrollment($student, $this->course);

        $first = $this->addFile('Week 1 slides');
        $draft = $this->addFile('Week 2 slides', published: false);
        $third = $this->addFile('Week 3 slides');

        $this->withBearer($this->instructor)->putJson($this->materials('/order'), ['ids' => [$third, $draft, $first]])
            ->assertOk()
            ->assertJsonPath('data.0.id', $third)
            ->assertJsonPath('data.1.id', $draft);

        $this->withBearer($student)->getJson("/api/courses/{$this->course->id}/resources")
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.title', 'Week 3 slides')
            ->assertJsonPath('0.file_name', 'Week 3 slides.pdf')
            ->assertJsonPath('1.title', 'Week 1 slides');
        $this->assertGreaterThan(0, $this->withBearer($student)->getJson("/api/courses/{$this->course->id}/resources")->json('0.size_bytes'));

        // A draft cannot be downloaded by a student, even with its id.
        $this->withBearer($student)->get("/api/resources/{$draft}/download")->assertNotFound();
        $this->withBearer($student)->get("/api/resources/{$first}/download")->assertOk();
        // The instructor previews the draft.
        $this->withBearer($this->instructor)->get("/api/resources/{$draft}/download")->assertOk();

        // Publishing it makes it available straight away.
        $this->withBearer($this->instructor)->putJson($this->materials("/{$draft}"), ['published' => true])->assertOk()->assertJsonPath('data.published', true);
        $this->withBearer($student)->getJson("/api/courses/{$this->course->id}/resources")->assertJsonCount(3);
        $this->withBearer($student)->get("/api/resources/{$draft}/download")->assertOk();
    }

    public function test_reordering_must_list_every_material_of_the_course_once(): void
    {
        $a = $this->addFile('A');
        $b = $this->addFile('B');
        $other = (string) \Illuminate\Support\Str::uuid();
        DB::table('resources')->insert(['id' => $other, 'course_id' => $this->makeCourse()->id, 'title' => 'X', 'type' => 'link', 'url' => 'https://example.com']);

        foreach ([[$a], [$a, $b, $other], [$a, $a]] as $ids) {
            $this->withBearer($this->instructor)->putJson($this->materials('/order'), ['ids' => $ids])->assertStatus(422);
        }
    }

    public function test_an_instructor_edits_replaces_and_removes_a_material(): void
    {
        $id = $this->addFile('Slides');
        $old = DB::table('resources')->where('id', $id)->value('storage_path');

        $this->withBearer($this->instructor)->putJson($this->materials("/{$id}"), ['title' => 'Week 1 slides', 'description' => 'Updated'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Week 1 slides');

        $this->withBearer($this->instructor)
            ->post($this->materials("/{$id}/file"), ['file' => $this->upload('week-1-v2.pdf')], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.file_name', 'week-1-v2.pdf')
            ->assertJsonPath('data.title', 'Week 1 slides')
            ->assertJsonPath('data.published', true);
        $this->assertNotSame($old, DB::table('resources')->where('id', $id)->value('storage_path'));

        // A replacement goes through the same checks.
        $this->withBearer($this->instructor)
            ->post($this->materials("/{$id}/file"), ['file' => $this->upload('run.php', '<?php')], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $this->withBearer($this->instructor)->deleteJson($this->materials("/{$id}"))->assertNoContent();
        $this->assertSame(0, DB::table('resources')->count());
        $this->withBearer($this->instructor)->deleteJson($this->materials("/{$id}"))->assertNotFound();
    }

    public function test_a_material_of_another_course_cannot_be_changed_through_this_one(): void
    {
        $otherInstructor = $this->makeUser('instructor');
        $other = $this->makeCourse($otherInstructor);
        $theirs = $this->withBearer($otherInstructor)
            ->post("/api/courses/{$other->id}/materials", ['title' => 'Theirs', 'file' => $this->upload('theirs.pdf')], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');

        $this->withBearer($this->instructor)->putJson($this->materials("/{$theirs}"), ['title' => 'Mine now'])->assertNotFound();
        $this->withBearer($this->instructor)->deleteJson($this->materials("/{$theirs}"))->assertNotFound();
        // A draft of another course does not exist for this instructor; once published it is refused.
        $this->withBearer($this->instructor)->get("/api/resources/{$theirs}/download")->assertNotFound();
        DB::table('resources')->where('id', $theirs)->update(['published' => true]);
        $this->withBearer($this->instructor)->get("/api/resources/{$theirs}/download")->assertForbidden();
        $this->assertSame('Theirs', DB::table('resources')->where('id', $theirs)->value('title'));
    }

    public function test_changes_are_recorded_in_the_audit_log(): void
    {
        $id = $this->addFile('Slides');
        $this->withBearer($this->instructor)->deleteJson($this->materials("/{$id}"))->assertNoContent();

        $this->assertEqualsCanonicalizing(
            ['course.material.added', 'course.material.removed'],
            SecurityAuditLog::query()->where('event', 'like', 'course.material.%')->pluck('event')->all(),
        );
    }

    public function test_students_and_guests_cannot_manage_materials(): void
    {
        $student = $this->makeUser();
        $this->makeEnrollment($student, $this->course);

        $this->withBearer($student)->getJson($this->materials())->assertForbidden();
        $this->add(['title' => 'Nope', 'url' => 'https://example.com'], $student)->assertForbidden();
        $this->asGuest()->getJson($this->materials())->assertUnauthorized();
    }
}
