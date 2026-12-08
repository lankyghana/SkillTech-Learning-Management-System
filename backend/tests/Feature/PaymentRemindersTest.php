<?php

namespace Tests\Feature;

use App\Models\Notice;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Admin\AdminTestCase;

/**
 * What students are told about payments, and when (#49).
 *
 * The plan: 400, 300 and 300, due 6 January, 5 February and 7 March 2027, with 5 days of grace.
 * So installment 1 is last in grace on 11 January and overdue from 12 January.
 */
class PaymentRemindersTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-07 09:00:00'));
    }

    /** A student enrolled on a course with the plan above and, unless given, no payment deadline. */
    private function scheduled(?string $deadline = null): array
    {
        $course = $this->priced(['title' => 'Data Analysis', 'start_date' => Carbon::parse('2027-06-01')]);
        $planId = $this->asAdmin()->postJson('/api/admin/installment-plans', [
            'course_id' => (string) $course->id,
            'name' => 'Plan ' . Str::random(6),
            'grace_days' => 5,
            'items' => [
                ['amount_minor' => 40000, 'due_on' => '2027-01-06'],
                ['amount_minor' => 30000, 'due_on' => '2027-02-05'],
                ['amount_minor' => 30000, 'due_on' => '2027-03-07'],
            ],
        ])->assertCreated()->json('data.id');
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$planId}/activate")->assertOk();

        $student = $this->makeUser('student');
        $enrollmentId = $this->asAdmin()->postJson('/api/enrollments', [
            'student_id' => $student->id, 'course_id' => (string) $course->id, 'reason' => 'Registered at the office',
        ])->assertCreated()->json('data.id');
        DB::table('enrollments')->where('id', $enrollmentId)->update(['payment_deadline' => $deadline]);

        return [$student, $enrollmentId, $course];
    }

    /** Runs the daily command on a given morning. */
    private function runOn(string $day): void
    {
        $this->travelTo(Carbon::parse("{$day} 07:00:00"));
        $this->artisan('payments:send-reminders')->assertSuccessful();
    }

    /** @return list<string> the titles of every notification the student has, oldest first */
    private function notified(User $student): array
    {
        return $student->notifications()->reorder()->orderBy('created_at')->get()->map(fn ($n) => $n->data['title'])->all();
    }

    /** @return list<string> the notices the student can read now */
    private function notices(User $student): array
    {
        return $this->withBearer($student)->getJson('/api/student/notices')->assertOk()->json('data.*.title');
    }

    public function test_the_documented_schedule_of_one_installment_and_nothing_more(): void
    {
        [$student] = $this->scheduled();
        $due = 'Payment due 6 January 2027: installment 1 for Data Analysis';
        $overdue = 'Payment overdue: installment 1 for Data Analysis';
        $still = 'Payment still overdue: installment 1 for Data Analysis';

        $this->runOn('2026-12-29'); // 8 days before
        $this->assertSame([], $this->notified($student));

        $this->runOn('2026-12-30'); // 7 days before
        $this->assertSame([$due], $this->notified($student));
        $this->assertSame([$due], $this->notices($student));

        $this->runOn('2027-01-04');
        $this->assertCount(1, $this->notified($student));

        $this->runOn('2027-01-05'); // 1 day before
        $this->assertSame([$due, $due], $this->notified($student));
        $this->assertSame([$due], $this->notices($student), 'The later reminder replaces the earlier one.');

        // The due date and the last day of grace: not overdue, and nothing new to say.
        $this->runOn('2027-01-06');
        $this->runOn('2027-01-11');
        $this->assertCount(2, $this->notified($student));
        $this->assertSame([$due], $this->notices($student));

        $this->runOn('2027-01-12'); // first day after grace
        $this->assertSame([$due, $due, $overdue], $this->notified($student));
        $this->assertSame([$overdue], $this->notices($student));

        $this->runOn('2027-01-18');
        $this->assertCount(3, $this->notified($student));
        $this->runOn('2027-01-19'); // 7 days after the first overdue notice
        $this->runOn('2027-01-26'); // 14 days after
        $this->assertSame([$due, $due, $overdue, $still, $still], $this->notified($student));
        $this->assertSame([$still], $this->notices($student));

        // Installment 2 has its own messages; installment 1 gets no more.
        $this->runOn('2027-01-29');
        $this->assertCount(6, $this->notified($student));
        $this->assertStringContainsString('installment 2', $this->notified($student)[5]);
    }

    public function test_the_message_states_the_facts_and_links_to_payment(): void
    {
        [$student, , $course] = $this->scheduled();
        $this->paid($student, $course, 20);

        $this->runOn('2026-12-30');

        $notification = $student->notifications()->sole();
        $this->assertSame('payment.due_soon', $notification->type);
        $this->assertSame("/pay-balance/{$course->id}", $notification->data['link']);
        $this->assertSame(
            'Installment 1 for Data Analysis is due on 6 January 2027. It becomes overdue if it is not paid by 11 January 2027. '
                . 'GHS 380.00 of it was unpaid when this notice was sent. You can pay from your dashboard.',
            $notification->data['body'],
        );

        $notice = Notice::query()->sole();
        $this->assertSame(['payment', 'student', $student->id], [$notice->category, $notice->audience, $notice->user_id]);
    }

    public function test_running_again_sends_nothing_even_after_the_notification_is_dismissed(): void
    {
        [$student] = $this->scheduled();
        $this->runOn('2027-01-12');

        $student->notifications()->delete();
        $this->runOn('2027-01-12');
        $this->runOn('2027-01-13');

        $this->assertSame([], $this->notified($student));
        $this->assertSame(1, Notice::query()->count());
    }

    public function test_issuing_the_same_schedule_again_does_not_repeat_a_message(): void
    {
        [$student, $enrollmentId] = $this->scheduled();
        $this->runOn('2026-12-30');

        // The same installments under new row ids, as a re-issued plan version would leave them.
        $rows = DB::table('student_installments')->where('enrollment_id', $enrollmentId)->get();
        DB::table('student_installments')->where('enrollment_id', $enrollmentId)->update(['superseded_at' => now()]);
        foreach ($rows as $row) {
            DB::table('student_installments')->insert(['id' => (string) Str::uuid()] + (array) $row);
        }
        $this->runOn('2026-12-31');

        $this->assertCount(1, $this->notified($student));
    }

    public function test_a_longer_grace_period_takes_the_overdue_notice_down(): void
    {
        [$student, $enrollmentId] = $this->scheduled();
        $this->runOn('2027-01-12');

        DB::table('student_installments')->where('enrollment_id', $enrollmentId)->where('sequence', 1)
            ->update(['grace_ends_on' => '2027-01-31']);
        $this->runOn('2027-01-13');

        $this->assertSame([], $this->notices($student));
    }

    public function test_missed_runs_send_only_the_latest_message(): void
    {
        [$student] = $this->scheduled();

        $this->runOn('2027-01-28'); // 16 days overdue, nothing sent before

        $this->assertSame(['Payment still overdue: installment 1 for Data Analysis'], $this->notified($student));
    }

    public function test_a_confirmed_payment_takes_the_notice_down_at_once_and_nothing_more_is_sent(): void
    {
        [$student, , $course] = $this->scheduled();
        $this->runOn('2027-01-12');
        $this->assertCount(1, $this->notices($student));

        $payment = $this->makePayment($student, $course, ['amount' => 400, 'amount_minor' => 40000, 'payment_type' => 'balance']);
        $this->fakeVerify('success', 40000);
        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->assertSame([], $this->notices($student));
        $this->assertSame(Notice::ARCHIVED, Notice::query()->sole()->status);

        $this->runOn('2027-01-26');
        $this->assertCount(1, $this->notified($student));
    }

    public function test_a_partial_payment_leaves_the_notice_up(): void
    {
        [$student, , $course] = $this->scheduled();
        $this->runOn('2027-01-12');

        $payment = $this->makePayment($student, $course, ['amount' => 100, 'amount_minor' => 10000, 'payment_type' => 'balance']);
        $this->fakeVerify('success', 10000);
        $this->sendPaystackWebhook($payment->reference)->assertOk();

        $this->assertCount(1, $this->notices($student));
    }

    public function test_the_student_is_warned_before_access_pauses_and_can_still_read_it_afterwards(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced(['title' => 'Web Design']);
        $this->enrolment($student, $course, ['payment_deadline' => '2027-01-20 00:00:00']);
        $warning = 'Course access pauses 20 January 2027: Web Design';

        $this->runOn('2027-01-12');
        $this->assertSame([], $this->notified($student));

        $this->runOn('2027-01-13');
        $this->runOn('2027-01-19');
        $this->assertSame([$warning, $warning], $this->notified($student));
        $this->assertStringContainsString('paused from 20 January 2027, 00:00 UTC', Notice::query()->first()->body);
        $this->assertStringContainsString('GHS 1,000.00', Notice::query()->first()->body);

        // Once the course is paused the warning is no longer true, so it expires without a run.
        $this->travelTo(Carbon::parse('2027-01-20 00:00:00'));
        $this->assertSame([], $this->notices($student));
        $this->runOn('2027-01-20');
        $this->assertCount(2, $this->notified($student));
    }

    public function test_a_student_whose_course_is_paused_can_still_read_payment_messages(): void
    {
        [$student, , $course] = $this->scheduled('2027-01-01 00:00:00');
        // The course has started, so only the balance keeps the student out.
        $course->update(['start_date' => Carbon::parse('2027-01-01')]);
        $this->runOn('2027-01-12');

        $this->withBearer($student)->getJson("/api/courses/{$course->id}/resources")
            ->assertForbidden()->assertJsonPath('code', 'OUTSTANDING_BALANCE');
        $this->assertSame(['Payment overdue: installment 1 for Data Analysis'], $this->notices($student));
        $this->withBearer($student)->getJson('/api/notifications')->assertOk()
            ->assertJsonPath('data.0.type', 'payment.overdue');
    }

    public function test_nobody_is_told_who_owes_nothing_or_has_left(): void
    {
        $course = $this->priced();
        $deadline = '2027-01-02 00:00:00';
        $this->enrolment($this->makeUser('student'), $course, ['payment_deadline' => $deadline, 'balance_due' => 0, 'amount_paid' => 1000]);
        $this->enrolment($this->makeUser('student'), $course, ['payment_deadline' => $deadline, 'status' => 'withdrawn']);
        $this->enrolment($this->makeUser('student'), $course, ['payment_deadline' => $deadline, 'access_locked' => true]);

        $this->runOn('2027-01-01');

        $this->assertSame(0, Notice::query()->count());
    }

    public function test_withdrawing_an_enrolment_takes_its_notices_down(): void
    {
        [$student, $enrollmentId] = $this->scheduled();
        $this->runOn('2027-01-12');

        DB::table('enrollments')->where('id', $enrollmentId)->update(['status' => 'withdrawn']);
        $this->runOn('2027-01-13');

        $this->assertSame(Notice::ARCHIVED, Notice::query()->where('user_id', $student->id)->sole()->status);
    }

    public function test_a_dry_run_reports_and_changes_nothing(): void
    {
        [$student] = $this->scheduled();
        $this->travelTo(Carbon::parse('2027-01-12 07:00:00'));

        $this->artisan('payments:send-reminders', ['--dry-run' => true])
            ->expectsOutputToContain('Would send 1 payment message(s)')
            ->assertSuccessful();

        $this->assertSame([], $this->notified($student));
        $this->assertSame(0, Notice::query()->count());
        $this->assertSame(0, DB::table('payment_reminders')->count());
    }

    public function test_a_message_that_cannot_be_stored_is_tried_again(): void
    {
        [$student] = $this->scheduled();
        $this->travelTo(Carbon::parse('2027-01-12 07:00:00'));

        DB::statement('ALTER TABLE notifications RENAME TO notifications_away');
        $this->artisan('payments:send-reminders')->assertFailed();
        $this->assertSame(0, DB::table('payment_reminders')->count());
        $this->assertSame(0, Notice::query()->count());

        DB::statement('ALTER TABLE notifications_away RENAME TO notifications');
        $this->artisan('payments:send-reminders')->assertSuccessful();
        $this->assertCount(1, $this->notified($student));
    }

    public function test_the_command_is_on_the_daily_schedule(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('payments:send-reminders')->assertSuccessful();
    }
}
