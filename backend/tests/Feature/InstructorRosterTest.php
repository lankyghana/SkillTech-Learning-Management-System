<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseInstructor;
use App\Models\Restriction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The class roster (#74): the students in an assigned course with learning information only.
 */
class InstructorRosterTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    /** Planted in the student's money records. None may appear anywhere in the roster. */
    private const SENTINELS = ['7777.77', '8888.88', '6666.66', 'SENTINEL-INVOICE', 'SENTINEL-RESTRICTED'];

    private User $instructor;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->instructor = $this->makeUser('instructor');
        $this->course = $this->makeCourse($this->instructor);
    }

    private function roster(?User $as = null, ?Course $course = null, string $query = '')
    {
        return $this->withBearer($as ?? $this->instructor)->getJson('/api/instructor/courses/' . ($course ?? $this->course)->id . '/students' . $query);
    }

    private function enrol(string $status = 'active', array $student = [], array $enrolment = []): User
    {
        $user = $this->makeUser('student', $student);
        $this->makeEnrollment($user, $this->course, ['status' => $status] + $enrolment);

        return $user;
    }

    private function lesson(bool $published = true): string
    {
        $module = $this->course->modules()->first() ?? $this->course->modules()->create(['title' => 'Week', 'order_index' => 1, 'published' => true]);
        $id = (string) Str::uuid();
        DB::table('course_lessons')->insert(['id' => $id, 'module_id' => $module->id, 'title' => 'Lesson', 'order_index' => 1, 'published' => $published, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_the_roster_matches_the_enrolment_records(): void
    {
        $active = $this->enrol('active', ['name' => 'Ama Active']);
        $done = $this->enrol('completed', ['name' => 'Kofi Completed']);
        $this->enrol('withdrawn', ['name' => 'Wendy Withdrawn']);
        $this->enrol('pending', ['name' => 'Pat Pending']);
        $elsewhere = $this->makeCourse($this->makeUser('instructor'));
        $this->makeEnrollment($this->makeUser(), $elsewhere, ['status' => 'active']);

        $response = $this->roster()->assertOk();

        $this->assertSame(['Ama Active', 'Kofi Completed'], collect($response->json('data'))->pluck('name')->all());
        $this->assertSame([$active->id, $done->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertSame(['active', 'completed'], collect($response->json('data'))->pluck('status')->all());
        $response->assertJsonPath('meta.total', 2);
        $this->assertNotNull($response->json('data.0.enrolled_at'));
    }

    public function test_progress_and_work_status_are_shown(): void
    {
        $student = $this->enrol();
        $idle = $this->enrol();
        $first = $this->lesson();
        $this->lesson();
        $this->lesson(published: false);
        DB::table('lesson_completions')->insert(['id' => (string) Str::uuid(), 'student_id' => $student->id, 'course_id' => $this->course->id, 'lesson_id' => $first, 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $due = $this->makeAssignment($this->course, $this->instructor, ['due_at' => now()->subDay()]);
        $handedIn = $this->makeAssignment($this->course, $this->instructor, ['due_at' => now()->subDays(2)]);
        $this->makeAssignment($this->course, $this->instructor, ['status' => 'draft', 'due_at' => now()->subDay()]); // not part of anyone's work
        $this->makeSubmission($handedIn, $student)->update(['submitted_at' => now()->subHour()]); // after its deadline: late

        $rows = collect($this->roster()->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(['progress_percentage' => 50, 'completed_lessons' => 1, 'total_lessons' => 2], $rows[$student->id]['progress']);
        $this->assertSame(0, $rows[$idle->id]['progress']['progress_percentage']);
        $this->assertSame(['total' => 2, 'submitted' => 1, 'late' => 1, 'missing' => 1, 'awaiting_grade' => 1], $rows[$student->id]['assignments']);
        $this->assertSame(['total' => 2, 'submitted' => 0, 'late' => 0, 'missing' => 2, 'awaiting_grade' => 0], $rows[$idle->id]['assignments']);
        $this->assertNotNull($due->id);
    }

    public function test_no_payment_balance_or_restriction_data_is_in_the_response(): void
    {
        $student = $this->enrol('active', ['name' => 'Funded Student'], [
            'amount_paid' => 7777.77, 'total_price' => 8888.88, 'balance_due' => 6666.66,
            'payment_status' => 'partial', 'access_locked' => true, 'payment_deadline' => now()->subDay(),
        ]);
        $enrollment = (string) DB::table('enrollments')->where('student_id', $student->id)->value('id');
        $this->makePayment($student, $this->course, ['amount' => 7777.77, 'amount_minor' => 777777, 'status' => 'success', 'reference' => 'SENTINEL-INVOICE', 'paystack_reference' => 'SENTINEL-INVOICE']);
        Restriction::query()->create([
            'user_id' => $student->id, 'scope' => Restriction::SCOPE_ENROLLMENT, 'enrollment_id' => $enrollment,
            'reason' => Restriction::REASON_MANUAL, 'note' => 'SENTINEL-RESTRICTED',
            'release_condition' => Restriction::RELEASE_ADMIN_ONLY, 'restricted_at' => now(),
        ]);

        $response = $this->roster()->assertOk();
        $body = $response->getContent();

        $this->assertSame('Funded Student', $response->json('data.0.name'));
        foreach (self::SENTINELS as $sentinel) {
            $this->assertStringNotContainsString($sentinel, $body);
        }
        // A restricted student is still a student of the class.
        $this->assertSame(['id', 'name', 'email', 'avatar_url', 'enrolled_at', 'status', 'progress', 'assignments'], array_keys($response->json('data.0')));
        $this->assertDoesNotMatchRegularExpression('/payment|balance|amount|paid|installment|invoice|restrict|locked|deadline|price|fee/i', implode(' ', $this->keys($response->json())));
    }

    /** @return list<string> every key at every depth */
    private function keys(mixed $value): array
    {
        $found = [];
        foreach ((array) $value as $key => $child) {
            if (is_string($key)) {
                $found[] = $key;
            }
            if (is_array($child)) {
                $found = array_merge($found, $this->keys($child));
            }
        }

        return $found;
    }

    public function test_an_instructor_cannot_view_the_roster_of_a_course_they_do_not_teach(): void
    {
        $this->enrol();
        $outsider = $this->makeUser('instructor');
        $ended = $this->makeUser('instructor');
        CourseInstructor::query()->create(['course_id' => $this->course->id, 'instructor_id' => $ended->id, 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->subDay()->toDateString()]);
        $future = $this->makeUser('instructor');
        CourseInstructor::query()->create(['course_id' => $this->course->id, 'instructor_id' => $future->id, 'starts_on' => now()->addDay()->toDateString()]);

        foreach ([$outsider, $ended, $future] as $user) {
            $this->roster($user)->assertForbidden();
        }
        $this->roster($this->makeUser('student'))->assertForbidden();
        $this->asGuest()->getJson("/api/instructor/courses/{$this->course->id}/students")->assertUnauthorized();
    }

    public function test_an_assistant_assigned_to_the_course_sees_the_same_class(): void
    {
        $this->enrol();
        $assistant = $this->makeUser('instructor');
        CourseInstructor::query()->create(['course_id' => $this->course->id, 'instructor_id' => $assistant->id, 'starts_on' => now()->subDay()->toDateString()]);

        $this->roster($assistant)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_a_large_class_is_paged_and_searchable(): void
    {
        foreach (range(1, 7) as $i) {
            $this->enrol('active', ['name' => sprintf('Student %02d', $i), 'email' => "student{$i}@example.test"]);
        }

        $page = $this->roster(query: '?per_page=3')->assertOk();
        $page->assertJsonCount(3, 'data')->assertJsonPath('meta.total', 7)->assertJsonPath('meta.last_page', 3);
        $this->assertSame(['Student 01', 'Student 02', 'Student 03'], collect($page->json('data'))->pluck('name')->all());

        $this->roster(query: '?q=student5')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Student 05');
        // Wildcards are text, not patterns.
        $this->roster(query: '?q=%25')->assertOk()->assertJsonCount(0, 'data');
    }
}
