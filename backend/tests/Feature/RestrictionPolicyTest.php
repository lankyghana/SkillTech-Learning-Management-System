<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Quiz;
use App\Models\QuizQuestion;
use App\Models\Restriction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The critical payment rule (#33, #83): a restricted student can still sign in, see their payment
 * information, read notices and pay, and is refused exactly the learning functions listed in
 * docs/RESTRICTION_POLICY.md, at the API. Nothing they own is deleted, and when the restriction is
 * lifted every function comes back with their data as it was.
 *
 * Each cause of a pause is run through the same lists: an administrator's hold (applied through
 * the admin API, as an administrator does) and an overdue balance.
 */
class RestrictionPolicyTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $admin;

    private User $student;

    private User $instructor;

    private Course $course;

    private string $enrolment;

    private string $assignment;

    private string $quiz;

    private string $session;

    private string $lesson = '00000000-0000-4000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePaystack();
        $this->fakeInitialize();

        $this->admin = $this->makeUser('admin');
        $this->instructor = $this->makeUser('instructor');
        $this->student = $this->makeUser();
        $this->course = $this->makeCourse($this->instructor, ['start_date' => '2020-01-01', 'price' => 100, 'price_minor' => 10000]);
        $this->enrolment = $this->makeEnrollment($this->student, $this->course, [
            'payment_status' => 'pending', 'amount_paid' => 40, 'total_price' => 100, 'balance_due' => 60,
        ]);

        $this->assignment = (string) $this->makeAssignment($this->course, $this->instructor)->id;
        $quiz = Quiz::query()->create(['course_id' => $this->course->id, 'created_by' => $this->instructor->id, 'title' => 'Week one', 'status' => Quiz::STATUS_PUBLISHED, 'max_attempts' => 1]);
        QuizQuestion::query()->create(['quiz_id' => $quiz->id, 'type' => 'essay', 'prompt' => 'Why?', 'marks' => 5, 'order_index' => 1]);
        $quiz->recalculateTotalMarks();
        $this->quiz = (string) $quiz->id;
        $this->session = (string) CourseSession::query()->create([
            'course_id' => $this->course->id, 'title' => 'Live class', 'meeting_link' => 'https://meet.example/x',
            'scheduled_at' => now()->addDay(), 'duration_minutes' => 60, 'status' => 'scheduled',
        ])->id;
    }

    /** Puts the course on hold the way an administrator does. */
    protected function holdByAdministrator(): void
    {
        $this->withBearer($this->admin)->postJson('/api/admin/restrictions', ['enrollment_id' => $this->enrolment, 'reason' => 'Fees unresolved'])->assertCreated();
    }

    protected function overdue(): void
    {
        DB::table('enrollments')->where('id', $this->enrolment)->update(['payment_deadline' => now()->subDay()]);
    }

    /** @return array<string, array{string, string}> */
    public static function causes(): array
    {
        return [
            'an administrator’s hold' => ['holdByAdministrator', 'ACCESS_RESTRICTED'],
            'an overdue balance' => ['overdue', 'OUTSTANDING_BALANCE'],
        ];
    }

    /** @return array<string, array{string, string}> what a restricted student can still do */
    private function stillAllowed(): array
    {
        return [
            'identify themselves' => ['GET', '/api/user'],
            'see the student dashboard' => ['GET', '/api/student/dashboard'],
            'list their courses' => ['GET', '/api/student/courses'],
            'list their enrolments' => ['GET', '/api/student/enrollments'],
            'see an enrolment’s status' => ['GET', '/api/enrollment-status/{course}'],
            'see their installment schedule' => ['GET', '/api/student/enrollments/{enrolment}/installments'],
            'see their payments' => ['GET', '/api/student/payments'],
            'see the balance owed' => ['GET', '/api/courses/{course}/balance-summary'],
            'see why a course is paused' => ['GET', '/api/student/restrictions'],
            'read their notices' => ['GET', '/api/student/notices'],
            'read announcements' => ['GET', '/api/student/announcements'],
            'read their notifications' => ['GET', '/api/notifications'],
            'see their results' => ['GET', '/api/student/results'],
            'list their certificates' => ['GET', '/api/student/certificates'],
        ];
    }

    /** @return array<string, array{string, string}> the learning functions the policy blocks */
    private function blocked(): array
    {
        return [
            'open the course resources' => ['GET', '/api/courses/{course}/resources'],
            'open the course sessions' => ['GET', '/api/courses/{course}/sessions'],
            'open one live session and its link' => ['GET', '/api/sessions/{session}'],
            'open the course dashboard' => ['GET', '/api/student/courses/{course}/dashboard'],
            'mark a lesson complete' => ['PUT', '/api/student/courses/{course}/lessons/{lesson}/completion'],
            'mark a lesson not complete' => ['DELETE', '/api/student/courses/{course}/lessons/{lesson}/completion'],
            'submit an assignment' => ['POST', '/api/student/assignments/{assignment}/submissions'],
            'start a quiz attempt' => ['POST', '/api/student/quizzes/{quiz}/attempts'],
        ];
    }

    private function hit(string $method, string $path, ?User $as = null)
    {
        $path = strtr($path, [
            '{course}' => (string) $this->course->id, '{enrolment}' => $this->enrolment, '{assignment}' => $this->assignment,
            '{quiz}' => $this->quiz, '{session}' => $this->session, '{lesson}' => $this->lesson,
        ]);
        $body = str_contains($path, '/submissions') ? ['body' => 'my answer'] : [];

        return $this->withBearer($as ?? $this->student)->json($method, $path, $body);
    }

    /** What is stored for the student, apart from the access flag and timestamps a restriction changes. */
    private function ownedRecords(): array
    {
        $strip = fn (array $rows) => array_map(fn ($row) => array_diff_key((array) $row, ['access_locked' => 1, 'updated_at' => 1]), $rows);

        return [
            'enrollments' => $strip(DB::table('enrollments')->where('student_id', $this->student->id)->get()->all()),
            'payments' => $strip(DB::table('payments')->where('user_id', $this->student->id)->get()->all()),
            'submissions' => $strip(DB::table('submissions')->where('user_id', $this->student->id)->get()->all()),
            'grades' => $strip(DB::table('grades')->get()->all()),
            'installments' => $strip(DB::table('student_installments')->where('user_id', $this->student->id)->get()->all()),
        ];
    }

    #[DataProvider('causes')]
    public function test_a_restricted_student_can_sign_in_and_still_use_everything_outside_the_list(string $cause, string $code): void
    {
        $this->{$cause}();

        $this->asGuest()->postJson('/api/login', ['email' => $this->student->email, 'password' => 'password1', 'login_as' => 'student'])->assertOk();

        foreach ($this->stillAllowed() as $name => [$method, $path]) {
            $this->assertSame(200, $this->hit($method, $path)->status(), "A restricted student should still be able to {$name} ({$method} {$path}).");
        }

        // Paying is the way out, so it must never be blocked.
        $this->withBearer($this->student)->postJson('/api/payments/initiate', ['course_id' => (string) $this->course->id, 'payment_type' => 'balance'])->assertOk();
    }

    #[DataProvider('causes')]
    public function test_a_restricted_student_is_refused_each_blocked_function_at_the_api(string $cause, string $code): void
    {
        $this->{$cause}();

        foreach ($this->blocked() as $name => [$method, $path]) {
            $response = $this->hit($method, $path);
            $this->assertSame(403, $response->status(), "A restricted student must not be able to {$name} ({$method} {$path}).");
            $this->assertSame($code, $response->json('code'), "{$name}: wrong reason.");
        }
    }

    #[DataProvider('causes')]
    public function test_the_blocked_functions_are_open_before_a_restriction_and_only_to_the_restricted_student(string $cause, string $code): void
    {
        // Before: none of them is a 403 (some are a 404 or 422 because the fixture is minimal, which is not a refusal).
        foreach ($this->blocked() as $name => [$method, $path]) {
            $this->assertNotSame(403, $this->hit($method, $path)->status(), "{$name} should be open before any restriction.");
        }

        $this->{$cause}();
        $this->assertSame(403, $this->hit('GET', '/api/courses/{course}/resources')->status());

        // Another student on the same course is unaffected.
        $other = $this->makeUser();
        $this->makeEnrollment($other, $this->course, ['payment_status' => 'completed', 'amount_paid' => 100, 'total_price' => 100, 'balance_due' => 0]);
        $this->assertNotSame(403, $this->hit('GET', '/api/courses/{course}/resources', $other)->status());
    }

    public function test_lifting_a_hold_brings_every_function_back_and_the_data_is_as_it_was(): void
    {
        $submission = $this->makeSubmission($this->makeAssignment($this->course, $this->instructor), $this->student);
        $this->assertNotNull($submission);
        $before = $this->ownedRecords();

        $this->holdByAdministrator();
        $this->assertSame(403, $this->hit('GET', '/api/courses/{course}/sessions')->status());
        $this->assertSame($before, $this->ownedRecords(), 'Restricting must not change anything the student owns.');

        $id = Restriction::query()->active()->value('id');
        $this->withBearer($this->admin)->postJson("/api/admin/restrictions/{$id}/release", ['reason' => 'Arrangement agreed'])->assertOk();

        $this->assertSame($before, $this->ownedRecords(), 'Lifting must not change anything the student owns.');

        foreach ($this->blocked() as $name => [$method, $path]) {
            $this->assertNotSame(403, $this->hit($method, $path)->status(), "{$name} should be open again.");
        }
        // Using the functions again adds to what the student owns; it never removes what was there.
        $this->assertSame($before['submissions'][0], $this->ownedRecords()['submissions'][0]);
    }

    public function test_paying_the_balance_does_not_lift_an_administrators_hold(): void
    {
        $this->holdByAdministrator();
        $this->overdue();
        DB::table('enrollments')->where('id', $this->enrolment)->update(['amount_paid' => 100, 'balance_due' => 0]);

        // Paid in full: the overdue cause is gone, the hold is still there.
        $this->assertSame('ACCESS_RESTRICTED', $this->hit('GET', '/api/courses/{course}/sessions')->json('code'));
    }

    public function test_no_restriction_operation_deletes_a_record(): void
    {
        $this->holdByAdministrator();
        $restriction = Restriction::query()->firstOrFail();
        $counts = fn () => [DB::table('enrollments')->count(), DB::table('users')->count(), DB::table('restrictions')->count()];
        $before = $counts();

        $this->withBearer($this->admin)->postJson("/api/admin/restrictions/{$restriction->id}/release", ['reason' => 'Sorted out'])->assertOk();

        $this->assertSame($before, $counts(), 'Releasing keeps the restriction record as history.');
        $this->expectException(LogicException::class);
        $restriction->fresh()->delete();
    }
}
