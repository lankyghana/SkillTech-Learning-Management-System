<?php

namespace Tests\Feature\Admin;

use App\Models\Course;
use App\Models\EnrollmentIntent;
use App\Models\InstallmentPlan;
use App\Models\Payment;
use App\Models\SecurityAuditLog;
use App\Models\StudentInstallment;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Individual installment schedules (#43): made when an enrolment is created, once; copied from the
 * course's one active plan; unchanged by later plan edits; readable by the student they belong to
 * and by administrators; and never left half made.
 *
 * Everything goes through the real routes; only the payment provider is faked.
 */
class InstallmentScheduleGenerationTest extends AdminTestCase
{
    private const AMOUNTS = [40000, 30000, 30000];

    private const NOW = '2026-12-07 09:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse(self::NOW));

        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.example.test/pay']]),
            'https://api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => ['status' => 'success', 'amount' => 100000000, 'currency' => 'GHS']]),
        ]);
    }

    // ---- Helpers -------------------------------------------------------------------------

    private function items(array $amounts = self::AMOUNTS): array
    {
        return array_map(
            fn (int $amount, int $index) => ['amount_minor' => $amount, 'due_on' => Carbon::today()->addDays(30 + $index * 30)->toDateString()],
            $amounts,
            array_keys($amounts),
        );
    }

    private function plan(Course $course, array $amounts = self::AMOUNTS, bool $activate = true): string
    {
        $id = $this->asAdmin()->postJson('/api/admin/installment-plans', [
            'course_id' => (string) $course->id, 'name' => 'Plan ' . Str::random(6), 'grace_days' => 5, 'items' => $this->items($amounts),
        ])->assertCreated()->json('data.id');

        if ($activate) {
            $this->asAdmin()->postJson("/api/admin/installment-plans/{$id}/activate")->assertOk();
        }

        return $id;
    }

    private function enrol(User $student, Course $course)
    {
        return $this->asAdmin()->postJson('/api/enrollments', [
            'student_id' => $student->id, 'course_id' => (string) $course->id, 'reason' => 'Registered at the office',
        ]);
    }

    private function enrolled(Course $course): array
    {
        $student = $this->makeUser('student');
        $id = $this->enrol($student, $course)->assertCreated()->json('data.id');

        return [$student, $id];
    }

    /** A student who starts a payment for the course through the public flow. */
    private function checkout(Course $course, string $type = 'enrollment_fee'): array
    {
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $intent = EnrollmentIntent::create(['id' => (string) Str::uuid(), 'user_id' => $student->id, 'state' => 'awaiting_course']);
        $this->asGuest()->postJson('/api/payments/initiate', [
            'enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $course->id, 'payment_type' => $type,
        ], ['Origin' => 'http://localhost:5173'])->assertOk();

        return [$student, Payment::query()->where('student_id', $student->id)->sole()];
    }

    private function enrolmentId(User $student): ?string
    {
        $id = DB::table('enrollments')->where('student_id', $student->id)->value('id');

        return $id === null ? null : (string) $id;
    }

    private function rows(string $enrollmentId)
    {
        return StudentInstallment::query()->where('enrollment_id', $enrollmentId)->orderBy('created_at')->orderBy('sequence')->get();
    }

    private function stored(string $enrollmentId): string
    {
        return DB::table('student_installments')->where('enrollment_id', $enrollmentId)->orderBy('id')->get()->toJson();
    }

    private function notGenerated(string $enrollmentId): ?string
    {
        $entry = SecurityAuditLog::query()->where('event', 'enrollment.installments_not_generated')->where('target_id', $enrollmentId)->first();

        return $entry?->context['why'] ?? null;
    }

    private function mine(User $student, string $enrollmentId)
    {
        return $this->withBearer($student)->getJson("/api/student/enrollments/{$enrollmentId}/installments");
    }

    // ---- Generation ------------------------------------------------------------------------

    public function test_an_administrators_enrolment_gets_a_complete_schedule_from_the_active_plan(): void
    {
        $course = $this->priced();
        $plan = $this->plan($course);

        [, $enrolment] = $this->enrolled($course);

        $rows = $this->rows($enrolment);
        $this->assertSame(self::AMOUNTS, $rows->pluck('amount_minor')->all());
        $this->assertSame([1, 2, 3], $rows->pluck('sequence')->all());
        $this->assertSame(array_column($this->items(), 'due_on'), $rows->map(fn ($row) => $row->due_on->toDateString())->all());
        $this->assertSame(Carbon::today()->addDays(35)->toDateString(), $rows[0]->grace_ends_on->toDateString());
        $this->assertSame(['GHS'], $rows->pluck('currency')->unique()->values()->all());
        $this->assertSame([$plan], $rows->pluck('plan_id')->unique()->values()->all());
        $this->assertSame([$this->admin->id], $rows->pluck('issued_by')->unique()->values()->all());

        $row = DB::table('enrollments')->where('id', $enrolment)->first();
        $this->assertSame(array_sum(self::AMOUNTS), (int) round($row->total_price * 100), 'The schedule adds up to the agreed total.');
        $this->assertSame([0.0, 1000.0], [(float) $row->amount_paid, (float) $row->balance_due], 'A schedule changes no balance.');
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'enrollment.installments_issued')->count());
    }

    public function test_a_schedule_uses_the_courses_own_currency(): void
    {
        $course = $this->priced(['currency' => 'USD']);
        $this->plan($course);

        [$student, $enrolment] = $this->enrolled($course);

        $this->assertSame(['USD'], $this->rows($enrolment)->pluck('currency')->unique()->values()->all());
        $this->mine($student, $enrolment)->assertOk()->assertJsonPath('data.currency', 'USD');
    }

    public static function confirmationPaths(): array
    {
        return ['webhook' => ['webhook'], 'browser callback' => ['callback'], 'administrator re-verify' => ['reverify']];
    }

    #[DataProvider('confirmationPaths')]
    public function test_a_confirmation_that_creates_the_enrolment_generates_its_schedule(string $path): void
    {
        $course = $this->priced();
        $this->plan($course);
        [$student, $payment] = $this->checkout($course);
        $this->assertNull($this->enrolmentId($student), 'Nothing exists before the money is confirmed.');

        match ($path) {
            'webhook' => $this->sendPaystackWebhook($payment->reference)->assertOk(),
            'callback' => $this->withBearer($student)->postJson('/api/payments/verify', ['reference' => $payment->reference])->assertOk(),
            'reverify' => $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/reverify", ['reason' => 'No webhook arrived'])->assertOk(),
        };

        $enrolment = $this->enrolmentId($student);
        $rows = $this->rows($enrolment);
        $this->assertSame(self::AMOUNTS, $rows->pluck('amount_minor')->all());
        $this->assertSame([null], $rows->pluck('issued_by')->unique()->values()->all(), 'Made by the system.');

        // The 20.00 enrolment fee counts towards the first installment.
        $this->mine($student, $enrolment)->assertOk()
            ->assertJsonPath('data.installments.0.paid_minor', 2000)
            ->assertJsonPath('data.installments.0.outstanding_minor', 38000)
            ->assertJsonPath('data.balance_minor', 98000);
    }

    public function test_a_payment_in_full_gets_a_schedule_that_is_already_paid(): void
    {
        $course = $this->priced();
        $this->plan($course);
        [$student, $payment] = $this->checkout($course, 'full');

        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $statuses = $this->mine($student, $this->enrolmentId($student))->assertOk()->json('data.installments.*.status');
        $this->assertSame(['paid', 'paid', 'paid'], $statuses);
    }

    public function test_a_payment_on_an_enrolment_that_already_exists_generates_nothing(): void
    {
        $course = $this->priced();
        $student = $this->makeUser('student');
        $enrolment = $this->enrolment($student, $course);
        $this->plan($course);
        $payment = $this->makePayment($student, $course, ['amount' => 100, 'amount_minor' => 10000, 'payment_type' => 'balance']);

        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->assertCount(0, $this->rows($enrolment), 'Schedules are made when an enrolment is created.');
    }

    public function test_a_course_without_an_active_plan_gets_no_schedule(): void
    {
        $course = $this->priced();
        $this->plan($course, activate: false);

        [$student, $enrolment] = $this->enrolled($course);

        $this->assertCount(0, $this->rows($enrolment));
        $this->assertNull($this->notGenerated($enrolment), 'There was nothing to generate.');
        $this->mine($student, $enrolment)->assertOk()->assertJsonPath('data.installments', [])
            ->assertJsonPath('data.currency', 'GHS')->assertJsonPath('data.balance_minor', 100000);
    }

    public static function priceChanges(): array
    {
        return [
            'plan already moved to the new price' => [true, 'PLAN_FEE_MISMATCH'],
            'plan still at the old price' => [false, 'PLAN_OUT_OF_SYNC'],
        ];
    }

    #[DataProvider('priceChanges')]
    public function test_a_price_change_during_checkout_never_produces_a_schedule_for_the_wrong_total(bool $planFollows, string $why): void
    {
        $course = $this->priced();
        $plan = $this->plan($course);
        [$student, $payment] = $this->checkout($course);

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['price' => 1200])->assertOk();
        if ($planFollows) {
            $this->asAdmin()->putJson("/api/admin/installment-plans/{$plan}", ['items' => $this->items([60000, 60000])])->assertOk();
        }
        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $enrolment = $this->enrolmentId($student);
        $this->assertSame('successful', $payment->fresh()->status, 'The money is recorded whatever happens to the schedule.');
        $this->assertSame(1000.0, (float) DB::table('enrollments')->where('id', $enrolment)->value('total_price'));
        $this->assertCount(0, $this->rows($enrolment));
        $this->assertSame($why, $this->notGenerated($enrolment));
    }

    public function test_several_active_plans_left_by_older_data_are_not_guessed_between(): void
    {
        $course = $this->priced();
        $this->plan($course);
        $second = $this->plan($course, [50000, 50000], activate: false);
        InstallmentPlan::query()->whereKey($second)->update(['status' => InstallmentPlan::ACTIVE]);

        [, $enrolment] = $this->enrolled($course);

        $this->assertCount(0, $this->rows($enrolment));
        $this->assertSame('SEVERAL_ACTIVE_PLANS', $this->notGenerated($enrolment));
    }

    public function test_enrolling_still_works_before_the_installment_tables_exist(): void
    {
        $course = $this->priced();
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('restrictions');
        Schema::drop('student_installments');
        [$student, $payment] = $this->checkout($course);

        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->assertNotNull($this->enrolmentId($student));
        $this->enrol($this->makeUser('student'), $course)->assertCreated();
    }

    // ---- One plan per course --------------------------------------------------------------

    public function test_a_course_can_have_only_one_active_plan(): void
    {
        $course = $this->priced();
        $first = $this->plan($course);
        $second = $this->plan($course, [50000, 50000], activate: false);

        $this->asAdmin()->postJson("/api/admin/installment-plans/{$second}/activate")
            ->assertStatus(409)->assertJsonPath('code', 'COURSE_HAS_ACTIVE_PLAN')->assertJsonPath('active_plan_id', $first);
        $this->plan($this->priced()); // another course is not affected

        $this->asAdmin()->postJson("/api/admin/installment-plans/{$first}/deactivate")->assertOk();
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$second}/activate")->assertOk();
        $this->assertSame([$second], InstallmentPlan::query()->where('course_id', $course->id)->where('status', 'active')->pluck('id')->all());
    }

    // ---- Idempotency -----------------------------------------------------------------------

    public function test_confirming_the_same_payment_again_does_not_duplicate_the_schedule(): void
    {
        $course = $this->priced();
        $this->plan($course);
        [$student, $payment] = $this->checkout($course);

        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $before = $this->stored($this->enrolmentId($student));
        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $this->withBearer($student)->postJson('/api/payments/verify', ['reference' => $payment->reference])->assertOk();

        $this->assertSame($before, $this->stored($this->enrolmentId($student)));
        $this->assertCount(3, $this->rows($this->enrolmentId($student)));
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'enrollment.installments_issued')->count());
    }

    public function test_issuing_the_version_an_enrolment_already_has_writes_nothing(): void
    {
        $course = $this->priced();
        $plan = $this->plan($course);
        [$student, $enrolment] = $this->enrolled($course);
        $before = $this->stored($enrolment);
        $issue = fn () => $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", ['plan_id' => $plan, 'reason' => 'Again']);

        $issue()->assertOk()->assertJsonCount(3, 'data');
        $issue()->assertOk();
        $this->assertSame($before, $this->stored($enrolment));
        $this->enrol($student, $course)->assertStatus(409)->assertJsonPath('code', 'ALREADY_ENROLLED');
        $this->assertSame($before, $this->stored($enrolment));

        // A new version of the plan is a different schedule: it replaces this one, once.
        $this->asAdmin()->putJson("/api/admin/installment-plans/{$plan}", ['grace_days' => 10])->assertOk();
        $issue()->assertCreated();
        $issue()->assertOk();
        $rows = $this->rows($enrolment);
        $this->assertCount(6, $rows);
        $this->assertSame(3, $rows->whereNull('superseded_at')->where('plan_version', 2)->count());
        $this->assertSame(3, $rows->whereNotNull('superseded_at')->where('status', 'superseded')->count());
    }

    // ---- Plan edits ------------------------------------------------------------------------

    public function test_plan_edits_leave_issued_schedules_alone_and_shape_new_ones(): void
    {
        $course = $this->priced();
        $plan = $this->plan($course);
        [, $first] = $this->enrolled($course);
        $issued = $this->stored($first);

        $this->asAdmin()->putJson("/api/admin/installment-plans/{$plan}", ['grace_days' => 20, 'items' => $this->items([50000, 50000])])->assertOk();
        [, $second] = $this->enrolled($course);
        $this->assertSame($issued, $this->stored($first));
        $this->assertSame([50000, 50000], $this->rows($second)->pluck('amount_minor')->all());
        $this->assertSame([2], $this->rows($second)->pluck('plan_version')->unique()->values()->all());

        $this->asAdmin()->postJson("/api/admin/installment-plans/{$plan}/deactivate")->assertOk();
        [, $third] = $this->enrolled($course);
        $this->assertSame($issued, $this->stored($first), 'Retiring a plan changes no issued schedule.');
        $this->assertCount(2, $this->rows($second));
        $this->assertCount(0, $this->rows($third));

        $replacement = $this->plan($course, [90000, 10000]);
        [, $fourth] = $this->enrolled($course);
        $this->assertSame([$replacement], $this->rows($fourth)->pluck('plan_id')->unique()->values()->all());
        $this->assertSame($issued, $this->stored($first));
    }

    // ---- Failure leaves nothing half made --------------------------------------------------

    /** Makes writing the second installment fail, until the returned closure is called. */
    private function failOnSecondInstallment(): \Closure
    {
        $failing = true;
        StudentInstallment::creating(function (StudentInstallment $row) use (&$failing) {
            if ($failing && (int) $row->sequence === 2) {
                throw new RuntimeException('The second installment could not be written.');
            }
        });

        return function () use (&$failing) {
            $failing = false;
        };
    }

    public function test_a_failure_while_generating_leaves_no_enrolment_and_no_rows(): void
    {
        $course = $this->priced();
        $this->plan($course);
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $this->failOnSecondInstallment();

        $this->enrol($student, $course)->assertStatus(500);

        $this->assertNull($this->enrolmentId($student));
        $this->assertSame(0, DB::table('student_installments')->count());
        $this->assertSame('pending', $student->fresh()->status);
        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'enrollment.created')->count());
    }

    public function test_a_failure_while_confirming_leaves_the_payment_to_be_confirmed_again(): void
    {
        $course = $this->priced();
        $this->plan($course);
        [$student, $payment] = $this->checkout($course);
        $recover = $this->failOnSecondInstallment();

        // 502 asks the provider to send the notification again.
        $this->sendPaystackWebhook($payment->reference)->assertStatus(502);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertNull($this->enrolmentId($student));
        $this->assertSame(0, DB::table('student_installments')->count());

        $recover();
        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->assertSame('successful', $payment->fresh()->status);
        $this->assertCount(3, $this->rows($this->enrolmentId($student)));
    }

    public function test_a_failed_replacement_keeps_the_current_schedule(): void
    {
        $course = $this->priced();
        $plan = $this->plan($course);
        [, $enrolment] = $this->enrolled($course);
        $before = $this->stored($enrolment);
        $this->asAdmin()->putJson("/api/admin/installment-plans/{$plan}", ['grace_days' => 10])->assertOk();
        $this->failOnSecondInstallment();

        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", ['plan_id' => $plan, 'reason' => 'New terms'])->assertStatus(500);

        $this->assertSame($before, $this->stored($enrolment));
    }

    // ---- The student's own schedule --------------------------------------------------------

    public function test_a_student_reads_their_own_schedule_with_amounts_dates_statuses_and_balance(): void
    {
        $course = $this->priced();
        $this->plan($course);
        [$student, $enrolment] = $this->enrolled($course);

        $data = $this->mine($student, $enrolment)->assertOk()->json('data');

        $this->assertSame(['enrollment_id', 'course', 'currency', 'total_minor', 'paid_minor', 'balance_minor', 'installments', 'overdue'], array_keys($data));
        $this->assertSame([100000, 0, 100000], [$data['total_minor'], $data['paid_minor'], $data['balance_minor']]);
        $this->assertSame(
            ['id', 'sequence', 'amount_minor', 'paid_minor', 'outstanding_minor', 'currency', 'due_on', 'grace_ends_on', 'status', 'overdue', 'days_overdue'],
            array_keys($data['installments'][0]),
            'No plan, issuer or payment details.',
        );
        $this->assertSame(self::AMOUNTS, array_column($data['installments'], 'amount_minor'));
        $this->assertSame(array_column($this->items(), 'due_on'), array_column($data['installments'], 'due_on'));
        $this->assertSame(['upcoming', 'upcoming', 'upcoming'], array_column($data['installments'], 'status'));
    }

    public function test_statuses_follow_the_due_date_and_grace_period_and_stay_readable_when_paused(): void
    {
        $course = $this->priced(['start_date' => now()->addDays(10)]);
        $this->plan($course);
        [$student, $enrolment] = $this->enrolled($course);

        $this->travelTo(Carbon::parse(self::NOW)->addDays(32));
        $this->assertSame(['due', 'upcoming', 'upcoming'], $this->mine($student, $enrolment)->json('data.installments.*.status'));

        // Past the course start with money owing, the course content is paused; the schedule is not.
        $this->travelTo(Carbon::parse(self::NOW)->addDays(40));
        $this->withBearer($student)->getJson("/api/courses/{$course->id}/resources")->assertForbidden();
        $this->assertSame(['overdue', 'upcoming', 'upcoming'], $this->mine($student, $enrolment)->assertOk()->json('data.installments.*.status'));
    }

    public function test_nobody_else_can_read_a_students_schedule(): void
    {
        $course = $this->priced();
        $this->plan($course);
        [$owner, $enrolment] = $this->enrolled($course);
        [$other, $theirs] = $this->enrolled($course);

        $this->mine($other, $enrolment)->assertNotFound()->assertJsonMissingPath('data');
        $this->mine($owner, $theirs)->assertNotFound();
        $this->mine($owner, (string) Str::uuid())->assertNotFound();
        $this->mine($owner, 'not-a-uuid')->assertNotFound();
        $this->asGuest()->getJson("/api/student/enrollments/{$enrolment}/installments")->assertUnauthorized();
        $this->withBearer($this->makeUser('instructor'))->getJson("/api/student/enrollments/{$enrolment}/installments")->assertForbidden();
        $this->asAdmin()->getJson("/api/student/enrollments/{$enrolment}/installments")->assertForbidden();

        $this->asAdmin()->putJson("/api/enrollments/{$enrolment}", ['status' => 'withdrawn', 'reason' => 'Left'])->assertOk();
        $this->mine($owner->fresh(), $enrolment)->assertStatus(403); // no other enrolment, so the portal is closed
        $this->enrol($owner->fresh(), $this->priced())->assertCreated();
        $this->mine($owner->fresh(), $enrolment)->assertNotFound();
    }

    // ---- Administrators --------------------------------------------------------------------

    public function test_administrators_read_one_schedule_and_see_overdue_ones_across_students(): void
    {
        $course = $this->priced();
        $this->plan($course);
        [$first, $firstEnrolment] = $this->enrolled($course);
        [$second] = $this->enrolled($course);

        $this->asAdmin()->getJson("/api/enrollments/{$firstEnrolment}/installments")->assertOk()->assertJsonCount(3, 'data');
        $this->asAdmin()->getJson("/api/enrollments/{$firstEnrolment}")->assertOk()->assertJsonCount(3, 'data.installments');

        $this->travelTo(Carbon::parse(self::NOW)->addDays(40));
        $report = $this->asAdmin()->getJson('/api/admin/payments/overdue-installments')->assertOk()->json();
        $this->assertEqualsCanonicalizing([$first->id, $second->id], array_column(array_column($report['data'], 'student'), 'id'));

        $this->asGuest()->getJson("/api/enrollments/{$firstEnrolment}/installments")->assertUnauthorized();
        $this->withBearer($first)->getJson("/api/enrollments/{$firstEnrolment}/installments")->assertForbidden();
        $this->withBearer($this->makeUser('instructor'))->getJson("/api/enrollments/{$firstEnrolment}/installments")->assertForbidden();
    }
}
