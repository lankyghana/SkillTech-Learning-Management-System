<?php

namespace Tests\Feature\Admin;

use App\Models\Course;
use App\Models\EnrollmentIntent;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A course's price and currency are guarded by its own row: an edit of the course takes it
 * exclusively; creating a payment, enrolling a student, settling a payment and issuing a schedule
 * take it shared (see CourseLock).
 *
 * These tests run on SQLite, one connection, where a lock statement is accepted and ignored. So they
 * show WHICH locks each path takes, in WHICH order, that none is held while the payment provider is
 * asked, and what the pricing does. They cannot show one request waiting for another: that is
 * tests/Concurrency/CourseLockConcurrencyTest.php, on MySQL, and it has to be run there.
 */
class CourseLockTest extends AdminTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:5173'];

    /** @var list<string>|null what the spy has seen; null while no test is spying */
    private static ?array $seen = null;

    protected function tearDown(): void
    {
        self::$seen = null; // the scopes stay registered for the process, and then do nothing

        parent::tearDown();
    }

    // ---- Helpers -------------------------------------------------------------------------

    /** Records every locking query on the rows that matter, as "<row>:<exclusive|shared>", in order. */
    private function spyOnLocks(): void
    {
        self::$seen = [];

        $record = function (string $name, ?callable $only = null) {
            return function (Builder $builder) use ($name, $only) {
                $lock = $builder->getQuery()->lock;
                if (self::$seen === null || $lock === null || ($only && ! $only($builder))) {
                    return;
                }
                self::$seen[] = $name . ':' . ($lock === true ? 'exclusive' : 'shared');
            };
        };

        User::addGlobalScope('lock-spy', $record('student'));
        EnrollmentIntent::addGlobalScope('lock-spy', $record('intent'));
        Course::addGlobalScope('lock-spy', $record('course'));
        Payment::addGlobalScope('lock-spy', $record('payment'));
        Setting::addGlobalScope('lock-spy', $record('currency', fn (Builder $b) => ($b->getQuery()->wheres[0]['value'] ?? null) === 'platform_currency'));
    }

    /** @return array{User, EnrollmentIntent} */
    private function pendingStudentWithIntent(): array
    {
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $intent = EnrollmentIntent::create(['id' => (string) Str::uuid(), 'user_id' => $student->id, 'state' => 'awaiting_course']);

        return [$student, $intent];
    }

    /** The provider answers; what a test wants to know about that moment is recorded. */
    private function fakeProvider(?callable $during = null): void
    {
        Http::fake(['https://api.paystack.co/transaction/initialize' => function () use ($during) {
            self::$seen !== null && self::$seen[] = 'PROVIDER';
            $during && $during();

            return Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.example.test/pay']]);
        }]);
    }

    private function planFor(Course $course): string
    {
        $items = [];
        foreach ([40000, 30000, 30000] as $index => $amount) {
            $items[] = ['amount_minor' => $amount, 'due_on' => Carbon::today()->addDays(30 + $index * 30)->toDateString()];
        }
        $id = $this->asAdmin()->postJson('/api/admin/installment-plans', [
            'course_id' => (string) $course->id, 'name' => 'Three part plan', 'grace_days' => 5, 'items' => $items,
        ])->assertCreated()->json('data.id');
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$id}/activate")->assertOk();

        return $id;
    }

    // ---- The order of the locks ----------------------------------------------------------

    public function test_a_payment_locks_student_intent_currency_course_in_that_order_and_none_is_held_during_the_provider_call(): void
    {
        $course = $this->priced();
        [, $intent] = $this->pendingStudentWithIntent();
        $levels = [];
        $base = DB::transactionLevel();
        $this->fakeProvider(function () use (&$levels, $base) {
            $levels[] = DB::transactionLevel() - $base;
        });
        $this->spyOnLocks();

        $this->postJson('/api/payments/initiate', ['enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $course->id], self::ORIGIN)->assertOk();

        $order = ['student:exclusive', 'intent:exclusive', 'currency:shared', 'course:shared'];
        $provider = array_search('PROVIDER', self::$seen, true);
        $this->assertNotFalse($provider, 'The provider was asked.');

        $this->assertSame($order, array_slice(self::$seen, 0, 4), 'Planning takes the locks in the documented order.');
        $this->assertSame($order, array_slice(self::$seen, $provider - 4, 4), 'The step before the provider call is that plan and nothing else.');
        $this->assertSame($order, array_slice(self::$seen, $provider + 1, 4), 'Recording takes them again, in the same order.');
        $this->assertSame([0], $levels, 'No transaction is open, so no lock is held, while the provider is asked.');
        $this->assertSame(0, count(array_diff(array_slice(self::$seen, $provider + 5), ['payment:exclusive'])), 'Nothing else is locked after the course: ' . json_encode(self::$seen));
    }

    public function test_an_enrolment_locks_student_currency_course_in_that_order(): void
    {
        $course = $this->priced();
        $student = $this->makeUser('student');
        $this->spyOnLocks();

        $this->asAdmin()->postJson('/api/enrollments', ['student_id' => $student->id, 'course_id' => (string) $course->id, 'reason' => 'test'])->assertCreated();

        $this->assertSame(['student:exclusive', 'currency:shared', 'course:shared'], self::$seen);
    }

    public function test_settling_a_payment_locks_student_then_course_then_payment(): void
    {
        $course = $this->priced();
        $student = $this->makeUser('student');
        $payment = $this->makePayment($student, $course, ['amount' => 100, 'amount_minor' => 10000]);
        $this->fakeVerify('success', 10000);
        $this->spyOnLocks();

        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->assertSame('successful', $payment->fresh()->status);
        $this->assertSame(['student:exclusive', 'course:shared', 'payment:exclusive'], array_slice(self::$seen, 0, 3), json_encode(self::$seen));
        $this->assertNotContains('course:exclusive', self::$seen);
    }

    public function test_issuing_a_schedule_locks_student_then_course_then_nothing_exclusive_on_the_course(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $enrolment = $this->enrolment($student, $course);
        $plan = $this->planFor($course);
        $this->spyOnLocks();

        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", ['plan_id' => $plan, 'reason' => 'Student asked to pay monthly'])->assertCreated();

        $this->assertSame(['student:exclusive', 'course:shared'], array_slice(self::$seen, 0, 2), json_encode(self::$seen));
        $this->assertNotContains('course:exclusive', self::$seen);
    }

    public function test_editing_a_course_takes_its_row_exclusively_and_nothing_else(): void
    {
        $course = $this->priced();
        $this->spyOnLocks();

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['price' => 1500])->assertOk();

        $this->assertSame(['course:exclusive'], self::$seen, 'It holds no other lock, so it can never be one end of a cycle.');
    }

    // ---- What a payment reads under the lock ----------------------------------------------

    public function test_a_payment_is_priced_with_the_course_as_it_is_when_the_course_is_locked(): void
    {
        $course = $this->priced(['price' => 1000, 'price_minor' => 100000]);
        [, $intent] = $this->pendingStudentWithIntent();
        $this->fakeProvider();
        // An edit that has committed, while the copy of the course a caller might hold is stale.
        $stale = Course::query()->findOrFail($course->id);
        DB::table('courses')->where('id', $course->id)->update(['price' => 1500, 'currency' => 'USD']);
        $this->assertEquals(1000, $stale->price);

        $this->postJson('/api/payments/initiate', ['enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $course->id, 'payment_type' => 'full'], self::ORIGIN)->assertOk();

        $payment = Payment::query()->firstOrFail();
        $this->assertSame(150000, (int) $payment->amount_minor, 'Priced at what the course says now.');
        $this->assertSame('USD', $payment->currency, 'In the course currency now, not the one it had.');
    }

    public function test_a_price_edit_between_planning_and_recording_stops_the_payment(): void
    {
        $course = $this->priced(['price' => 1000, 'price_minor' => 100000]);
        [, $intent] = $this->pendingStudentWithIntent();
        // The edit commits while the provider is being asked: no lock is held then.
        $this->fakeProvider(fn () => $this->asAdmin()->putJson("/api/courses/{$course->id}", ['price' => 1500])->assertOk());

        $this->postJson('/api/payments/initiate', ['enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $course->id, 'payment_type' => 'full'], self::ORIGIN)
            ->assertStatus(409)->assertJsonPath('code', 'BALANCE_CHANGED');

        $this->assertSame(0, Payment::query()->count(), 'Nothing is recorded at the price that was shown.');
        $this->assertSame('awaiting_course', $intent->fresh()->state);
    }

    public function test_a_currency_edit_between_planning_and_recording_stops_the_payment(): void
    {
        $course = $this->priced();
        [, $intent] = $this->pendingStudentWithIntent();
        $this->fakeProvider(fn () => DB::table('courses')->where('id', $course->id)->update(['currency' => 'USD']));

        $this->postJson('/api/payments/initiate', ['enrollment_intent_id' => (string) $intent->id, 'course_id' => (string) $course->id], self::ORIGIN)
            ->assertStatus(409)->assertJsonPath('code', 'BALANCE_CHANGED');

        $this->assertSame(0, Payment::query()->count());
    }

    // ---- Pricing: unchanged by this work ---------------------------------------------------

    public function test_an_existing_enrolment_keeps_its_agreed_price_through_a_price_edit_and_its_next_payment(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced(['price' => 1000, 'price_minor' => 100000]);
        $enrolment = $this->enrolment($student, $course, ['total_price' => 1000, 'amount_paid' => 400, 'balance_due' => 600]);
        $this->makePayment($student, $course, ['amount' => 400, 'amount_minor' => 40000, 'status' => 'successful']);
        $before = (array) DB::table('enrollments')->where('id', $enrolment)->first();

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['price' => 1500])->assertOk();
        $this->assertEquals(1500, $course->fresh()->price);
        $this->assertEquals($before, (array) DB::table('enrollments')->where('id', $enrolment)->first(), 'The edit does not touch the enrolment.');

        // The student pays what the enrolment says is due, not what the course now costs.
        $this->fakeInitialize();
        $this->withBearer($student)->postJson('/api/payments/initiate', ['course_id' => (string) $course->id, 'payment_type' => 'balance'], self::ORIGIN)->assertOk();
        $payment = Payment::query()->where('status', 'pending')->firstOrFail();
        $this->assertSame(60000, (int) $payment->amount_minor);

        $this->fakeVerify('success', 60000);
        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $row = DB::table('enrollments')->where('id', $enrolment)->first();
        $this->assertEquals(1000, $row->total_price, 'Still the agreed price.');
        $this->assertEquals(1000, $row->amount_paid);
        $this->assertEquals(0, $row->balance_due);
        $this->assertSame('paid', $row->payment_status);
    }

    public function test_only_a_new_enrolment_takes_the_course_price_as_it_is_then(): void
    {
        $course = $this->priced(['price' => 1000, 'price_minor' => 100000]);
        $first = $this->makeUser('student');
        $second = $this->makeUser('student');

        $this->asAdmin()->postJson('/api/enrollments', ['student_id' => $first->id, 'course_id' => (string) $course->id, 'reason' => 'test'])->assertCreated();
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['price' => 1500])->assertOk();
        $this->asAdmin()->postJson('/api/enrollments', ['student_id' => $second->id, 'course_id' => (string) $course->id, 'reason' => 'test'])->assertCreated();

        $this->assertEquals(1000, DB::table('enrollments')->where('student_id', $first->id)->value('total_price'));
        $this->assertEquals(1500, DB::table('enrollments')->where('student_id', $second->id)->value('total_price'));
    }

    public function test_a_confirmed_payment_is_not_changed_by_a_price_or_currency_edit(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $this->enrolment($student, $course);
        $payment = $this->makePayment($student, $course, ['amount' => 100, 'amount_minor' => 10000, 'status' => 'successful']);
        $before = (array) DB::table('payments')->where('id', $payment->id)->first();

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['price' => 1500])->assertOk();
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['currency' => 'USD'])->assertStatus(409)->assertJsonPath('code', 'COURSE_CURRENCY_LOCKED');

        $this->assertEquals($before, (array) DB::table('payments')->where('id', $payment->id)->first());
    }
}
