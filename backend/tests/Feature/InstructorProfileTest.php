<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseInstructor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * An instructor's own profile (#77). The self-editable fields are full name, phone, biography and
 * photo; the password has its own endpoint; nothing that decides what the account can do is theirs
 * to change. The biography is what students read on the course page.
 */
class InstructorProfileTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $instructor;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['admin.protected_emails' => '']);
        RateLimiter::clear('password-change');

        $this->instructor = $this->makeUser('instructor', ['phone' => '+233200000000']);
        $this->course = $this->makeCourse($this->instructor, ['slug' => 'web-basics']);
    }

    private function save(array $fields, ?User $as = null)
    {
        return $this->withBearer($as ?? $this->instructor)->postJson('/api/user/profile', $fields);
    }

    public function test_an_instructor_updates_the_permitted_fields(): void
    {
        $this->save(['full_name' => 'Dr Efua Mensah', 'phone' => '+233244111222', 'bio' => 'Twelve years teaching web development.'])
            ->assertOk()
            ->assertJsonPath('full_name', 'Dr Efua Mensah')
            ->assertJsonPath('name', 'Dr Efua Mensah')
            ->assertJsonPath('role', 'instructor');

        $fresh = $this->instructor->fresh();
        $this->assertSame('Twelve years teaching web development.', $fresh->bio);
        $this->assertSame('+233244111222', $fresh->phone);
    }

    public function test_the_photo_can_be_set_and_removed(): void
    {
        $file = UploadedFile::fake()->image('me.png', 200, 200);

        $this->withBearer($this->instructor)->post('/api/user/profile', ['avatar' => $file], ['Accept' => 'application/json'])->assertOk();
        $this->assertNotNull($this->instructor->fresh()->avatar_url);

        $this->withBearer($this->instructor)->post('/api/user/profile', ['remove_avatar' => 'true'], ['Accept' => 'application/json'])->assertOk();
        $this->assertNull($this->instructor->fresh()->avatar_url);
    }

    public static function forbiddenFields(): array
    {
        return [
            'role' => ['role', 'admin'],
            'account status' => ['status', 'active'],
            'email address' => ['email', 'someone-else@example.com'],
            'password' => ['password', 'Another-Pass-9'],
            'enrolment flag' => ['has_active_enrollment', true],
            'course assignment by instructor' => ['instructor_id', 1],
            'course assignment by course' => ['course_id', '00000000-0000-4000-8000-000000000000'],
            'course assignment list' => ['course_ids', ['00000000-0000-4000-8000-000000000000']],
            'courses' => ['courses', ['x']],
        ];
    }

    #[DataProvider('forbiddenFields')]
    public function test_a_change_to_role_or_course_assignment_is_rejected_and_nothing_else_is_saved(string $field, mixed $value): void
    {
        $before = $this->instructor->only(['role', 'email', 'status', 'bio', 'full_name']);
        $assignments = CourseInstructor::query()->count();

        $this->save(['bio' => 'Slipped in alongside', $field => $value])
            ->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertSame($before, $this->instructor->fresh()->only(['role', 'email', 'status', 'bio', 'full_name']));
        $this->assertSame($assignments, CourseInstructor::query()->count());
    }

    public function test_the_biography_is_shown_to_students_on_the_course_page(): void
    {
        $lead = $this->makeUser('instructor');
        CourseInstructor::query()->create(['course_id' => $this->course->id, 'instructor_id' => $lead->id, 'role' => 'lead', 'starts_on' => now()->subDay()->toDateString()]);
        $assistant = $this->makeUser('instructor', ['name' => 'Aaron Assistant']);
        CourseInstructor::query()->create(['course_id' => $this->course->id, 'instructor_id' => $assistant->id, 'role' => 'assistant', 'starts_on' => now()->subDay()->toDateString()]);
        $ended = $this->makeUser('instructor', ['bio' => 'No longer teaches this']);
        CourseInstructor::query()->create(['course_id' => $this->course->id, 'instructor_id' => $ended->id, 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->subDay()->toDateString()]);

        $this->save(['full_name' => 'Efua Mensah', 'bio' => 'Twelve years teaching.'])->assertOk();

        $page = $this->asGuest()->getJson('/api/courses/web-basics')->assertOk();
        $teachers = collect($page->json('instructors'));

        $this->assertEqualsCanonicalizing(['Efua Mensah', $lead->name, 'Aaron Assistant'], $teachers->pluck('name')->all());
        $this->assertSame('assistant', $teachers->last()['role'], 'leads first, assistants after');
        $mine = $teachers->firstWhere('id', $this->instructor->id);
        $this->assertSame('Twelve years teaching.', $mine['bio']);
        $this->assertSame('Twelve years teaching.', $page->json('instructor.bio'));
        $this->assertNull($teachers->firstWhere('id', $ended->id), 'someone who no longer teaches the course is not shown');
    }

    public function test_the_course_page_names_an_instructor_by_their_full_name_when_the_account_name_differs(): void
    {
        $teacher = $this->makeUser('instructor', ['name' => 'Course instructor', 'full_name' => 'Kofi Boateng']);
        CourseInstructor::query()->create(['course_id' => $this->course->id, 'instructor_id' => $teacher->id, 'role' => 'lead', 'starts_on' => now()->subDay()->toDateString()]);

        $names = collect($this->asGuest()->getJson('/api/courses/web-basics')->assertOk()->json('instructors'))->pluck('name')->all();

        $this->assertContains('Kofi Boateng', $names);
        $this->assertNotContains('Course instructor', $names);
    }

    public function test_the_course_page_shows_no_contact_details_of_its_instructors(): void
    {
        $this->save(['phone' => '+233244999888', 'bio' => 'Hello'])->assertOk();

        $teacher = $this->asGuest()->getJson('/api/courses/web-basics')->assertOk()->json('instructors.0');

        $this->assertSame(['id', 'name', 'avatar_url', 'bio', 'role'], array_keys($teacher));
        $this->assertStringNotContainsString('+233244999888', json_encode($teacher));
        $this->assertStringNotContainsString($this->instructor->email, json_encode($teacher));
    }

    public function test_the_password_changes_only_with_the_current_password(): void
    {
        $change = fn (array $over = []) => $this->withBearer($this->instructor)->postJson('/api/user/password', $over + [
            'current_password' => 'password1', 'password' => 'Brand-New-Secret-8', 'password_confirmation' => 'Brand-New-Secret-8',
        ]);

        $change(['current_password' => 'not-it'])->assertUnprocessable();
        $change(['current_password' => ''])->assertUnprocessable();
        $this->assertTrue(Hash::check('password1', $this->instructor->fresh()->password));

        $change()->assertOk();
        $this->assertTrue(Hash::check('Brand-New-Secret-8', $this->instructor->fresh()->password));
        $this->asGuest()->postJson('/api/login', ['email' => $this->instructor->email, 'password' => 'Brand-New-Secret-8', 'login_as' => 'instructor'])->assertOk();
    }
}
