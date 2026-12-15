<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Grade;
use App\Models\InstallmentPlan;
use App\Models\Payment;
use App\Models\Restriction;
use App\Models\SecurityAuditLog;
use App\Models\StudentInstallment;
use App\Models\User;
use App\Services\RestrictionRelease;
use App\Support\CourseAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * Restrictions come off by themselves when their release condition is true (#48): straight after a
 * confirmed payment, with the trigger recorded and audited, and again on a schedule as a backstop.
 */
class RestrictionReleaseTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $student;

    private Course $course;

    private string $enrollment;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->configurePaystack();
        $this->fakeInitialize();

        $this->student = $this->makeUser();
        $this->course = $this->makeCourse(null, ['price' => 100]);
    }

    // ---------------------------------------------------------------- scenarios

    /** 20 of 100 paid and the deadline passed: the course is paused until the balance is paid. */
    private function overdueBalance(array $enrollment = []): void
    {
        $this->enrollment = $this->makeEnrollment($this->student, $this->course, $enrollment + [
            'payment_status' => 'pending', 'amount_paid' => 20, 'balance_due' => 80, 'payment_deadline' => now()->subDay(),
        ]);
        $this->makePayment($this->student, $this->course, ['status' => 'successful', 'amount' => 20.0, 'amount_minor' => 2000]);
    }

    /**
     * An enrolment of 100 with two installments, the first (40) past its grace period. The deadline is
     * far off, so the overdue-balance pause is not in play and only the restriction record is.
     */
    private function overdueInstallment(array $enrollment = []): StudentInstallment
    {
        $this->enrollment = $this->makeEnrollment($this->student, $this->course, $enrollment + [
            'payment_status' => 'pending', 'amount_paid' => 0, 'balance_due' => 100, 'payment_deadline' => now()->addDays(60),
        ]);

        $plan = InstallmentPlan::query()->create([
            'course_id' => $this->course->id, 'name' => 'Two parts', 'currency' => 'GHS', 'total_minor' => 10000,
            'installment_count' => 2, 'grace_days' => 5, 'status' => InstallmentPlan::ACTIVE,
        ]);

        $first = null;
        foreach ([[1, 4000, now()->subDays(20), now()->subDays(15)], [2, 6000, now()->addDays(30), now()->addDays(35)]] as [$sequence, $amount, $due, $grace]) {
            $row = StudentInstallment::query()->create([
                'enrollment_id' => $this->enrollment, 'plan_id' => $plan->id, 'plan_version' => 1, 'sequence' => $sequence,
                'amount_minor' => $amount, 'currency' => 'GHS', 'due_on' => $due->toDateString(), 'grace_ends_on' => $grace->toDateString(),
            ]);
            $first ??= $row;
        }

        return $first;
    }

    private function restrict(string $condition, array $overrides = []): Restriction
    {
        return Restriction::query()->create($overrides + [
            'user_id' => $this->student->id,
            'scope' => Restriction::SCOPE_ENROLLMENT,
            'enrollment_id' => $this->enrollment,
            'reason' => Restriction::REASON_OVERDUE_INSTALLMENT,
            'release_condition' => $condition,
            'restricted_at' => now()->subDays(10),
        ]);
    }

    // ---------------------------------------------------------------- helpers

    /** A payment of this size made now, confirmed by the provider and verified by the signed-in student. */
    private function pay(int $minor, ?User $as = null): Payment
    {
        $payment = $this->makePayment($this->student, $this->course, [
            'amount' => $minor / 100, 'amount_minor' => $minor, 'payment_type' => 'balance',
        ]);
        // The first matching stub wins, so each payment starts from a clean client.
        Http::swap(new Factory);
        $this->fakeVerify('success', $minor);

        $this->withBearer($as ?? $this->student)->postJson('/api/payments/verify', ['reference' => $payment->reference])->assertOk();

        return $payment->fresh();
    }

    /** The routes that pause for a restriction, as the student sees them: their HTTP status and code. */
    private function surfaces(): array
    {
        $id = (string) $this->course->id;
        $routes = [
            "/api/student/courses/{$id}/dashboard",
            "/api/courses/{$id}/resources",
            "/api/courses/{$id}/sessions",
        ];

        $result = [];
        foreach ($routes as $route) {
            $response = $this->withBearer($this->student)->getJson($route);
            $result[$route] = [$response->status(), $response->json('code')];
        }

        return $result;
    }

    private function released(): Collection
    {
        return SecurityAuditLog::query()->where('event', 'restriction.released')->orderBy('id')->get();
    }

    // ---------------------------------------------------------------- the overdue balance (restrict, pay, release)

    public function test_a_student_paused_for_an_overdue_balance_regains_every_function_as_soon_as_the_balance_is_paid(): void
    {
        $this->overdueBalance();
        $paused = array_fill_keys(array_keys($this->surfaces()), [403, 'OUTSTANDING_BALANCE']);
        $this->assertSame($paused, $this->surfaces());
        $this->assertFalse(CourseAccess::contentAccess($this->student, $this->course)['allowed']);

        // Pay the whole balance the way a student does: start the checkout, then come back from it.
        $this->withBearer($this->student)->postJson('/api/payments/initiate', ['course_id' => (string) $this->course->id, 'payment_type' => 'balance'], ['Origin' => 'http://localhost:5173'])->assertOk();
        $payment = Payment::query()->where('status', 'pending')->firstOrFail();
        $this->fakeVerify('success', 8000);
        $this->withBearer($this->student)->postJson('/api/payments/verify', ['reference' => $payment->reference])->assertOk();

        // Nothing has run since but the payment: no scheduler, no administrator.
        $this->assertSame(array_fill_keys(array_keys($paused), [200, null]), $this->surfaces());
        $this->assertTrue(CourseAccess::contentAccess($this->student, $this->course)['allowed']);
        $this->assertDatabaseHas('enrollments', ['id' => $this->enrollment, 'balance_due' => 0, 'access_locked' => false]);
    }

    public function test_the_release_is_recorded_with_the_payment_that_caused_it(): void
    {
        $this->overdueBalance();

        $payment = $this->pay(8000);

        $entry = $this->released()->sole();
        $this->assertNull($entry->actor_id);
        $this->assertSame($this->student->id, $entry->subject_id);
        $this->assertSame('enrollment', $entry->target_type);
        $this->assertSame($this->enrollment, (string) $entry->target_id);
        $this->assertSame('overdue_balance', $entry->context['restriction_reason']);
        $this->assertSame([], $entry->context['still_restricted_by']);
        $this->assertEquals(['overdue' => true, 'balance_due' => 80], $entry->context['before']);
        $this->assertSame('condition_met', $entry->context['after']['release_type']);
        $this->assertSame(['trigger' => 'payment_confirmed', 'payment_id' => (string) $payment->id], $entry->context['after']['release_trigger']);
    }

    public function test_a_part_payment_does_not_release_and_records_nothing(): void
    {
        $this->overdueBalance();

        $this->pay(3000);

        $this->assertSame([403, 'OUTSTANDING_BALANCE'], $this->surfaces()["/api/student/courses/{$this->course->id}/dashboard"]);
        $this->assertCount(0, $this->released());

        // The rest of it does.
        $this->pay(5000);
        $this->assertSame(200, $this->surfaces()["/api/student/courses/{$this->course->id}/dashboard"][0]);
        $this->assertCount(1, $this->released());
    }

    public function test_an_administrators_hold_is_not_released_by_a_payment_and_the_audit_says_so(): void
    {
        $this->overdueBalance(['access_locked' => true]);

        $this->pay(8000);

        // The balance block is lifted and recorded, the hold is not and stays in force.
        $entry = $this->released()->sole();
        $this->assertSame(['admin_hold'], $entry->context['still_restricted_by']);
        $this->assertSame(array_fill_keys(array_keys($this->surfaces()), [403, 'ACCESS_RESTRICTED']), $this->surfaces());
        $this->assertDatabaseHas('enrollments', ['id' => $this->enrollment, 'access_locked' => true]);
    }

    public function test_paying_again_or_the_provider_notifying_afterwards_records_no_second_release(): void
    {
        $this->overdueBalance();
        $payment = $this->pay(8000);

        // The browser returns a second time, then the provider's own notification arrives.
        Http::swap(new Factory);
        $this->fakeVerify('success', 8000);
        $this->withBearer($this->student)->postJson('/api/payments/verify', ['reference' => $payment->reference])->assertOk();
        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->assertCount(1, $this->released());
    }

    public function test_the_providers_notification_releases_it_too(): void
    {
        $this->overdueBalance();
        $payment = $this->makePayment($this->student, $this->course, ['amount' => 80.0, 'amount_minor' => 8000, 'payment_type' => 'balance']);
        $this->fakeVerify('success', 8000);

        // The student never comes back from the checkout page: only the webhook arrives.
        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->assertSame(200, $this->surfaces()["/api/student/courses/{$this->course->id}/dashboard"][0]);
        $this->assertSame('payment_confirmed', $this->released()->sole()->context['after']['release_trigger']['trigger']);
    }

    public function test_a_student_who_is_not_overdue_gets_no_release_entry_for_paying(): void
    {
        $this->enrollment = $this->makeEnrollment($this->student, $this->course, [
            'payment_status' => 'pending', 'amount_paid' => 20, 'balance_due' => 80, 'payment_deadline' => now()->addWeek(),
        ]);
        $this->makePayment($this->student, $this->course, ['status' => 'successful', 'amount' => 20.0, 'amount_minor' => 2000]);

        $this->pay(8000);

        $this->assertCount(0, $this->released());
    }

    public function test_a_payment_never_brings_back_a_withdrawn_enrolment(): void
    {
        $this->overdueBalance(['status' => 'withdrawn']);

        $this->pay(8000);

        $this->assertCount(0, $this->released());
        $this->withBearer($this->student)->getJson("/api/student/courses/{$this->course->id}/dashboard")->assertForbidden()->assertJsonPath('code', 'ENROLLMENT_WITHDRAWN');
    }

    // ---------------------------------------------------------------- everything the student had is still there

    public function test_enrolment_submissions_grades_and_payment_history_are_intact_after_release(): void
    {
        $this->overdueBalance();
        $teacher = $this->makeUser('instructor');
        $assignment = $this->makeAssignment($this->course, $teacher);
        $submission = $this->makeSubmission($assignment, $this->student);
        Grade::create(['submission_id' => $submission->id, 'score' => 8, 'max_score' => 10, 'feedback' => 'Good', 'graded_by' => $teacher->id, 'released_at' => now()]);

        $earlier = DB::table('payments')->where('status', 'successful')->pluck('id')->all();
        $snapshot = fn () => [
            'submissions' => DB::table('submissions')->get()->map(fn ($row) => (array) $row)->all(),
            'grades' => DB::table('grades')->get()->map(fn ($row) => (array) $row)->all(),
            'enrolment' => (array) DB::table('enrollments')->where('id', $this->enrollment)->first(['id', 'student_id', 'course_id', 'enrolled_at', 'total_price']),
            'earlier_payments' => DB::table('payments')->whereIn('id', $earlier)->get()->map(fn ($row) => (array) $row)->all(),
        ];
        $before = $snapshot();

        $this->pay(8000);

        $this->assertSame($before, $snapshot());
        // And the payment history now has the new payment as well as the old.
        $this->assertSame(2, DB::table('payments')->where('student_id', $this->student->id)->where('status', 'successful')->count());
    }

    // ---------------------------------------------------------------- restriction records

    public function test_a_restriction_on_overdue_installments_is_released_when_they_are_paid_and_the_trigger_is_kept(): void
    {
        $installment = $this->overdueInstallment();
        $restriction = $this->restrict(Restriction::RELEASE_OVERDUE_SETTLED, ['student_installment_id' => $installment->id]);

        $payment = $this->pay(4000);

        $restriction->refresh();
        $this->assertFalse($restriction->isActive());
        $this->assertSame('condition_met', $restriction->release_type);
        $this->assertNull($restriction->released_by);
        $this->assertStringContainsString($payment->reference, $restriction->release_note);

        // The row is kept with what it was; only its release is added.
        $this->assertSame($this->enrollment, (string) $restriction->enrollment_id);
        $this->assertSame(Restriction::REASON_OVERDUE_INSTALLMENT, $restriction->reason);

        $entry = $this->released()->sole();
        $this->assertSame('restriction', $entry->target_type);
        $this->assertSame((string) $restriction->id, (string) $entry->target_id);
        $this->assertNull($entry->actor_id);
        $this->assertSame(['trigger' => 'payment_confirmed', 'payment_id' => (string) $payment->id], $entry->context['after']['release_trigger']);
    }

    public function test_it_stays_while_an_installment_is_still_overdue(): void
    {
        $this->overdueInstallment();
        $restriction = $this->restrict(Restriction::RELEASE_OVERDUE_SETTLED);

        $this->pay(3999);

        $this->assertTrue($restriction->fresh()->isActive());
        $this->assertCount(0, $this->released());

        // The shortfall clears the first installment, and the rest of the schedule is not yet due.
        $this->pay(1);
        $this->assertFalse($restriction->fresh()->isActive());
    }

    public function test_a_restriction_that_needs_the_whole_balance_waits_for_the_whole_balance(): void
    {
        $this->overdueInstallment();
        $restriction = $this->restrict(Restriction::RELEASE_FULLY_SETTLED);

        $this->pay(4000);
        $this->assertTrue($restriction->fresh()->isActive());

        $payment = $this->pay(6000);
        $this->assertFalse($restriction->fresh()->isActive());
        $this->assertStringContainsString('paid in full', $restriction->fresh()->release_note);
        $this->assertSame((string) $payment->id, $this->released()->sole()->context['after']['release_trigger']['payment_id']);
    }

    public function test_a_restriction_only_an_administrator_can_lift_is_never_released_by_paying(): void
    {
        $this->overdueInstallment();
        $account = $this->restrict(Restriction::RELEASE_ADMIN_ONLY);
        $legacy = $this->restrict(Restriction::RELEASE_ADMIN_ONLY, ['reason' => Restriction::REASON_MANUAL]);

        $this->pay(10000);

        $this->assertTrue($account->fresh()->isActive());
        $this->assertTrue($legacy->fresh()->isActive());
        $this->assertCount(0, $this->released());
    }

    public function test_an_account_restriction_is_never_released_by_paying(): void
    {
        $this->overdueInstallment();
        $account = $this->restrict(Restriction::RELEASE_OVERDUE_SETTLED, ['scope' => Restriction::SCOPE_ACCOUNT, 'enrollment_id' => null]);

        $this->pay(10000);

        $this->assertTrue($account->fresh()->isActive());
    }

    public function test_only_the_enrolment_that_was_paid_is_released(): void
    {
        $this->overdueInstallment();
        $mine = $this->restrict(Restriction::RELEASE_FULLY_SETTLED);

        $elsewhere = $this->makeCourse(null, ['price' => 100]);
        $otherEnrolment = $this->makeEnrollment($this->student, $elsewhere, ['payment_status' => 'pending', 'amount_paid' => 0, 'balance_due' => 100, 'payment_deadline' => now()->addDays(60)]);
        $theirs = $this->restrict(Restriction::RELEASE_FULLY_SETTLED, ['enrollment_id' => $otherEnrolment]);

        $this->pay(10000);

        $this->assertFalse($mine->fresh()->isActive());
        $this->assertTrue($theirs->fresh()->isActive());
    }

    public function test_releasing_never_touches_an_administrators_hold_on_the_enrolment(): void
    {
        $this->overdueInstallment(['access_locked' => true]);
        $this->restrict(Restriction::RELEASE_FULLY_SETTLED);

        $this->pay(10000);

        $this->assertDatabaseHas('enrollments', ['id' => $this->enrollment, 'access_locked' => true]);
        $this->withBearer($this->student)->getJson("/api/student/courses/{$this->course->id}/dashboard")->assertForbidden()->assertJsonPath('code', 'ACCESS_RESTRICTED');
    }

    public function test_a_restriction_on_a_withdrawn_enrolment_is_left_alone_by_payments_and_by_the_scheduled_check(): void
    {
        $this->overdueInstallment(['status' => 'withdrawn']);
        $restriction = $this->restrict(Restriction::RELEASE_FULLY_SETTLED);

        $this->pay(10000);
        $this->assertTrue($restriction->fresh()->isActive());

        $this->artisan('restrictions:release-satisfied')->assertExitCode(0);
        $this->assertTrue($restriction->fresh()->isActive());
        $this->assertCount(0, $this->released());
    }

    public function test_a_legacy_enrolment_with_no_recorded_price_is_not_called_settled(): void
    {
        $this->overdueInstallment(['total_price' => 0, 'balance_due' => 0]);
        $restriction = $this->restrict(Restriction::RELEASE_FULLY_SETTLED);

        app(RestrictionRelease::class)->releaseSatisfied($this->enrollment, RestrictionRelease::TRIGGER_SCHEDULED);

        $this->assertTrue($restriction->fresh()->isActive());
    }

    // ---------------------------------------------------------------- the scheduled backstop

    public function test_an_administrators_waiver_is_picked_up_by_the_scheduled_check(): void
    {
        $installment = $this->overdueInstallment();
        $restriction = $this->restrict(Restriction::RELEASE_OVERDUE_SETTLED, ['student_installment_id' => $installment->id]);

        $this->artisan('restrictions:release-satisfied')->expectsOutputToContain('0 restriction(s) were released')->assertExitCode(0);

        $installment->update(['status' => StudentInstallment::STATUS_WAIVED]);

        $this->artisan('restrictions:release-satisfied', ['--dry-run' => true])->expectsOutputToContain('1 restriction(s) would be released')->assertExitCode(0);
        $this->assertTrue($restriction->fresh()->isActive());

        $this->artisan('restrictions:release-satisfied')->expectsOutputToContain('1 restriction(s) were released')->assertExitCode(0);

        $this->assertFalse($restriction->fresh()->isActive());
        $this->assertSame(['trigger' => 'scheduled_check'], $this->released()->sole()->context['after']['release_trigger']);

        // Safe to repeat.
        $this->artisan('restrictions:release-satisfied')->expectsOutputToContain('0 restriction(s) were released')->assertExitCode(0);
        $this->assertCount(1, $this->released());
    }

    public function test_a_failure_in_the_release_never_affects_the_payment_and_the_scheduled_check_makes_it_good(): void
    {
        Exceptions::fake();
        $this->overdueInstallment();
        $restriction = $this->restrict(Restriction::RELEASE_FULLY_SETTLED);
        $this->app->bind(RestrictionRelease::class, fn () => throw new RuntimeException('release is down'));

        $payment = $this->pay(10000);

        $this->assertSame('successful', $payment->status);
        $this->assertDatabaseHas('enrollments', ['id' => $this->enrollment, 'balance_due' => 0]);
        $this->assertTrue($restriction->fresh()->isActive());
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'release is down');

        $this->app->bind(RestrictionRelease::class, fn () => new RestrictionRelease);
        $this->artisan('restrictions:release-satisfied')->assertExitCode(0);

        $this->assertFalse($restriction->fresh()->isActive());
    }

    public function test_the_scheduled_check_counts_what_it_released_and_then_finds_nothing_left(): void
    {
        $this->overdueInstallment();
        $this->restrict(Restriction::RELEASE_FULLY_SETTLED);
        DB::table('enrollments')->where('id', $this->enrollment)->update(['balance_due' => 0]);

        $this->assertSame(['enrolments' => 1, 'released' => 1, 'failed' => 0], app(RestrictionRelease::class)->run());
        $this->assertSame(['enrolments' => 0, 'released' => 0, 'failed' => 0], app(RestrictionRelease::class)->run());
    }

    public function test_the_release_conditions_are_the_ones_the_model_defines(): void
    {
        $this->assertSame(
            [Restriction::RELEASE_OVERDUE_SETTLED, Restriction::RELEASE_FULLY_SETTLED],
            RestrictionRelease::AUTOMATIC
        );
        $this->assertSame([], array_diff(RestrictionRelease::AUTOMATIC, Restriction::RELEASE_CONDITIONS));
        $this->assertNotContains(Restriction::RELEASE_ADMIN_ONLY, RestrictionRelease::AUTOMATIC);
        Http::assertNothingSent();
    }
}
