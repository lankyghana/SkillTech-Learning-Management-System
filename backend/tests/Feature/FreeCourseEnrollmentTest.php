<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\EnrollmentIntent;
use App\Models\SecurityAuditLog;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * An administrator can tag a course free, and a student enrols in it without a payment page.
 */
class FreeCourseEnrollmentTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::setValue('platform_currency', 'GHS');
        Setting::setValue('enrollment_fee', '20');
    }

    private function pendingStudent(array $overrides = []): User
    {
        return $this->makeUser('student', array_merge(['has_active_enrollment' => false, 'status' => 'pending'], $overrides));
    }

    private function freeCourse(array $overrides = []): Course
    {
        return $this->makeCourse(null, array_merge(['price' => 0, 'is_free' => true], $overrides));
    }

    /** A new student has an intent and no session: the intent says who is enrolling. */
    private function enrolByIntent(EnrollmentIntent $intent, Course $course)
    {
        return $this->asGuest()->postJson('/api/enrollment/free', [
            'course_id' => (string) $course->id,
            'enrollment_intent_id' => (string) $intent->id,
        ]);
    }

    private function enrol(User $student, Course $course, ?EnrollmentIntent $intent = null)
    {
        return $this->withBearer($student)->postJson('/api/enrollment/free', array_filter([
            'course_id' => (string) $course->id,
            'enrollment_intent_id' => $intent ? (string) $intent->id : null,
        ]));
    }

    // ---- the admin tag -------------------------------------------------------------------------

    public function test_an_administrator_can_create_a_course_tagged_free(): void
    {
        $admin = $this->makeUser('admin');

        $this->withBearer($admin)->postJson('/api/courses', [
            'title' => 'Free intro ' . uniqid(),
            'description' => 'Open to everyone',
            'duration_weeks' => 2,
            'start_date' => now()->addWeek()->toDateString(),
            'is_free' => true,
            'price' => 0,
        ])->assertCreated();

        $this->assertTrue(Course::query()->latest('created_at')->firstOrFail()->is_free);
    }

    public function test_a_free_course_cannot_also_carry_a_price(): void
    {
        $admin = $this->makeUser('admin');

        $this->withBearer($admin)->postJson('/api/courses', [
            'title' => 'Free with price ' . uniqid(),
            'description' => 'Contradiction',
            'duration_weeks' => 2,
            'start_date' => now()->addWeek()->toDateString(),
            'is_free' => true,
            'price' => 50,
        ])->assertStatus(422)->assertJsonValidationErrors('price');
    }

    public function test_tagging_an_existing_course_free_sets_its_price_to_zero_and_untagging_keeps_it_unpriced(): void
    {
        $admin = $this->makeUser('admin');
        $course = $this->makeCourse(null, ['price' => 0]);

        $this->withBearer($admin)->putJson('/api/courses/' . $course->id, ['is_free' => true])->assertOk();
        $this->assertTrue($course->fresh()->is_free);
        $this->assertEquals(0, (float) $course->fresh()->price);

        $this->withBearer($admin)->putJson('/api/courses/' . $course->id, ['is_free' => false])->assertOk();
        $this->assertFalse($course->fresh()->is_free);
    }

    public function test_a_price_cannot_be_set_on_a_course_that_is_already_free(): void
    {
        $admin = $this->makeUser('admin');
        $course = $this->freeCourse();

        $this->withBearer($admin)->putJson('/api/courses/' . $course->id, ['price' => 80])
            ->assertStatus(422)
            ->assertJsonValidationErrors('price');
    }

    public function test_an_instructor_cannot_set_the_free_tag(): void
    {
        $instructor = $this->makeUser('instructor');
        $course = $this->makeCourse($instructor, ['price' => 0]);

        $this->withBearer($instructor)->putJson('/api/courses/' . $course->id, ['is_free' => true])
            ->assertStatus(403)
            ->assertJsonPath('code', 'ADMIN_ONLY_FIELDS');

        $this->assertFalse($course->fresh()->is_free);
    }

    // ---- enrolling -----------------------------------------------------------------------------

    public function test_a_student_enrols_in_a_free_course_without_paying(): void
    {
        Mail::fake();
        $student = $this->pendingStudent();
        $course = $this->freeCourse();
        $intent = EnrollmentIntent::create(['user_id' => $student->id, 'state' => 'awaiting_course']);

        $this->enrol($student, $course, $intent)
            ->assertCreated()
            ->assertJsonPath('course.id', (string) $course->id);

        $row = DB::table('enrollments')->where('student_id', $student->id)->where('course_id', $course->id)->first();
        $this->assertNotNull($row);
        $this->assertSame('paid', $row->payment_status);
        $this->assertEquals(0, (float) $row->amount_paid);
        $this->assertEquals(0, (float) $row->total_price);
        $this->assertEquals(0, (float) $row->balance_due);
        $this->assertNull($row->payment_deadline);
        $this->assertFalse((bool) $row->access_locked);
        $this->assertSame(0, DB::table('payments')->count());

        $fresh = $student->fresh();
        $this->assertSame('active', $fresh->status);
        $this->assertTrue((bool) $fresh->has_active_enrollment);
        $this->assertNotSame('awaiting_course', $intent->fresh()->state);

        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'enrollment.free_enrolled')->count());
    }

    public function test_a_new_student_with_only_an_intent_enrols_and_gets_no_session(): void
    {
        Mail::fake();
        $student = $this->pendingStudent();
        $course = $this->freeCourse();
        $intent = EnrollmentIntent::create(['user_id' => $student->id, 'state' => 'awaiting_course']);

        $this->enrolByIntent($intent, $course)
            ->assertCreated()
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('user')
            ->assertJsonPath('course.id', (string) $course->id);

        $this->assertSame('active', $student->fresh()->status);
        $this->assertTrue((bool) $student->fresh()->has_active_enrollment);
        $this->assertSame('completed', $intent->fresh()->state);
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    public function test_repeating_with_a_finished_intent_returns_the_existing_enrolment(): void
    {
        Mail::fake();
        $student = $this->pendingStudent();
        $course = $this->freeCourse();
        $intent = EnrollmentIntent::create(['user_id' => $student->id, 'state' => 'awaiting_course']);

        $this->enrolByIntent($intent, $course)->assertCreated();
        $this->enrolByIntent($intent, $course)->assertOk();

        $this->assertSame(1, DB::table('enrollments')->count());
    }

    public function test_an_unknown_intent_is_refused(): void
    {
        $course = $this->freeCourse();

        $this->asGuest()->postJson('/api/enrollment/free', [
            'course_id' => (string) $course->id,
            'enrollment_intent_id' => (string) Str::uuid(),
        ])->assertStatus(404)->assertJsonPath('code', 'INTENT_NOT_FOUND');
    }

    public function test_a_signed_in_student_cannot_use_someone_elses_intent(): void
    {
        $course = $this->freeCourse();
        $owner = $this->pendingStudent();
        $intent = EnrollmentIntent::create(['user_id' => $owner->id, 'state' => 'awaiting_course']);

        $this->withBearer($this->makeUser('student'))->postJson('/api/enrollment/free', [
            'course_id' => (string) $course->id,
            'enrollment_intent_id' => (string) $intent->id,
        ])->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_MISMATCH');

        $this->assertSame(0, DB::table('enrollments')->count());
    }

    public function test_an_intent_that_is_already_used_cannot_start_a_new_enrolment(): void
    {
        $student = $this->pendingStudent();
        $course = $this->freeCourse();
        $intent = EnrollmentIntent::create(['user_id' => $student->id, 'state' => 'completed']);

        $this->enrolByIntent($intent, $course)->assertStatus(422)->assertJsonPath('code', 'INTENT_NOT_AVAILABLE');
    }

    public function test_enrolling_twice_is_safe_and_does_not_duplicate_anything(): void
    {
        Mail::fake();
        $student = $this->pendingStudent();
        $course = $this->freeCourse();

        $this->enrol($student, $course)->assertCreated();
        $this->enrol($student, $course)->assertOk();

        $this->assertSame(1, DB::table('enrollments')->where('student_id', $student->id)->count());
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'enrollment.free_enrolled')->count());
    }

    public function test_a_course_with_price_zero_but_no_free_tag_is_not_free(): void
    {
        $student = $this->pendingStudent();
        $course = $this->makeCourse(null, ['price' => 0]);

        $this->enrol($student, $course)->assertStatus(422)->assertJsonPath('code', 'COURSE_NOT_FREE');

        $this->assertSame(0, DB::table('enrollments')->count());
    }

    public function test_an_unpublished_free_course_cannot_be_enrolled_in(): void
    {
        $student = $this->pendingStudent();
        $course = $this->freeCourse(['status' => 'draft', 'published' => false]);

        $this->enrol($student, $course)->assertStatus(422)->assertJsonPath('code', 'COURSE_NOT_AVAILABLE');
    }

    public function test_a_request_naming_no_student_is_refused(): void
    {
        $course = $this->freeCourse();

        $this->asGuest()->postJson('/api/enrollment/free', ['course_id' => (string) $course->id])->assertStatus(401);
    }

    public function test_a_guest_with_a_course_but_no_intent_is_refused_not_enrolled(): void
    {
        $course = $this->freeCourse();

        $this->asGuest()->postJson('/api/enrollment/free', ['course_id' => (string) $course->id])->assertStatus(401);
        $this->assertSame(0, DB::table('enrollments')->count());
    }

    public function test_only_students_can_enrol(): void
    {
        $course = $this->freeCourse();

        foreach (['instructor', 'admin'] as $role) {
            $this->enrol($this->makeUser($role), $course)->assertStatus(403);
        }

        $this->assertSame(0, DB::table('enrollments')->count());
    }

    public function test_a_restricted_student_cannot_enrol(): void
    {
        $student = $this->pendingStudent(['status' => 'restricted']);
        $course = $this->freeCourse();

        $this->enrol($student, $course)->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_RESTRICTED');
    }

    public function test_a_withdrawn_student_is_not_silently_re_enrolled(): void
    {
        $student = $this->pendingStudent();
        $course = $this->freeCourse();
        $this->makeEnrollment($student, $course, ['status' => 'withdrawn', 'amount_paid' => 0, 'total_price' => 0]);

        $this->enrol($student, $course)->assertStatus(422)->assertJsonPath('code', 'ENROLLMENT_WITHDRAWN');
    }

    // ---- the payment routes --------------------------------------------------------------------

    public function test_the_payment_route_says_a_free_course_needs_no_payment(): void
    {
        $student = $this->pendingStudent();
        $course = $this->freeCourse();
        $this->configurePaystack();
        $intent = EnrollmentIntent::create(['user_id' => $student->id, 'state' => 'awaiting_course']);

        $this->withBearer($student)->postJson('/api/payments/initiate', [
            'course_id' => (string) $course->id,
            'payment_type' => 'full',
            'enrollment_intent_id' => (string) $intent->id,
        ], ['Origin' => 'http://localhost:5173'])->assertStatus(422)->assertJsonPath('code', 'COURSE_IS_FREE');
    }

    public function test_the_quote_reports_a_free_course_with_zero_amounts(): void
    {
        $student = $this->pendingStudent();
        $course = $this->freeCourse();
        $intent = EnrollmentIntent::create(['user_id' => $student->id, 'state' => 'pending']);

        $this->asGuest()->postJson('/api/enrollment/quote', [
            'enrollment_intent_id' => (string) $intent->id,
            'course_id' => (string) $course->id,
        ])->assertOk()->assertJsonPath('is_free', true)->assertJsonPath('total_price', 0);
    }

    public function test_the_quote_for_a_priced_course_is_not_free(): void
    {
        $student = $this->pendingStudent();
        $course = $this->makeCourse(null, ['price' => 300]);
        $intent = EnrollmentIntent::create(['user_id' => $student->id, 'state' => 'pending']);

        $this->asGuest()->postJson('/api/enrollment/quote', [
            'enrollment_intent_id' => (string) $intent->id,
            'course_id' => (string) $course->id,
        ])->assertOk()->assertJsonPath('is_free', false);
    }
}
