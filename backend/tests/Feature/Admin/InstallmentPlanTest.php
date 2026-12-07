<?php

namespace Tests\Feature\Admin;

use App\Models\Course;
use App\Models\SecurityAuditLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InstallmentPlanTest extends AdminTestCase
{
    /** Three installments adding up to the default 1,000.00 course fee (100000 minor units). */
    private function items(?array $amounts = null, ?int $firstOffsetDays = 30): array
    {
        $amounts ??= [40000, 30000, 30000];
        $items = [];
        foreach ($amounts as $index => $amount) {
            $items[] = [
                'amount_minor' => $amount,
                'due_on' => Carbon::today()->addDays($firstOffsetDays + ($index * 30))->toDateString(),
            ];
        }

        return $items;
    }

    private function body(Course $course, array $overrides = []): array
    {
        return array_merge(['course_id' => (string) $course->id, 'name' => 'Three part plan', 'grace_days' => 5, 'items' => $this->items()], $overrides);
    }

    private function makePlan(Course $course, array $overrides = []): string
    {
        return $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($course, $overrides))->assertCreated()->json('data.id');
    }

    private function activePlan(Course $course, array $overrides = []): string
    {
        $id = $this->makePlan($course, $overrides);
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$id}/activate")->assertOk();

        return $id;
    }

    // ---- Authorisation ------------------------------------------------------------------

    public function test_only_administrators_can_use_the_plan_endpoints(): void
    {
        $course = $this->priced();
        $id = $this->makePlan($course);

        foreach ([null, $this->makeUser('student'), $this->makeUser('instructor')] as $user) {
            $client = $user ? $this->withBearer($user) : $this->asGuest();
            $expected = $user ? 403 : 401;

            $client->getJson('/api/admin/installment-plans')->assertStatus($expected);
            $client->getJson("/api/admin/installment-plans/{$id}")->assertStatus($expected);
            $client->postJson('/api/admin/installment-plans', $this->body($course))->assertStatus($expected);
            $client->putJson("/api/admin/installment-plans/{$id}", ['name' => 'Hijacked'])->assertStatus($expected);
            $client->postJson("/api/admin/installment-plans/{$id}/activate")->assertStatus($expected);
            $client->postJson("/api/admin/installment-plans/{$id}/deactivate")->assertStatus($expected);
        }

        $this->assertSame('draft', DB::table('installment_plans')->where('id', $id)->value('status'));
    }

    // ---- Creating -----------------------------------------------------------------------

    public function test_a_plan_is_created_as_a_draft_with_the_courses_currency_and_a_server_computed_total(): void
    {
        $course = $this->priced();

        $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($course))->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.currency', 'GHS')
            ->assertJsonPath('data.total_minor', 100000)
            ->assertJsonPath('data.installment_count', 3)
            ->assertJsonPath('data.grace_days', 5)
            ->assertJsonPath('data.reconciles', true)
            ->assertJsonPath('data.items.0.sequence', 1)
            ->assertJsonPath('data.items.2.amount_minor', 30000);

        $log = SecurityAuditLog::query()->where('event', 'installment_plan.created')->firstOrFail();
        $this->assertSame($this->admin->id, $log->actor_id);
    }

    public function test_grace_days_default_to_the_platform_setting(): void
    {
        \App\Models\Setting::setValue('default_installment_grace_days', '7');
        $course = $this->priced();
        $body = $this->body($course);
        unset($body['grace_days']);

        $this->asAdmin()->postJson('/api/admin/installment-plans', $body)->assertCreated()->assertJsonPath('data.grace_days', 7);
    }

    public function test_installments_must_add_up_to_the_course_fee(): void
    {
        $course = $this->priced();

        $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($course, ['items' => $this->items([40000, 30000, 29999])]))
            ->assertStatus(422)->assertJsonValidationErrors('items');
        $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($course, ['items' => $this->items([40000, 30000, 30001])]))
            ->assertStatus(422)->assertJsonValidationErrors('items');

        $this->assertSame(0, DB::table('installment_plans')->count());
        $this->assertSame(0, DB::table('installment_plan_items')->count());
    }

    public function test_due_dates_must_strictly_increase_and_the_number_of_installments_is_bounded(): void
    {
        $course = $this->priced();
        $same = $this->items();
        $same[1]['due_on'] = $same[0]['due_on'];
        $backwards = $this->items();
        $backwards[2]['due_on'] = Carbon::today()->addDay()->toDateString();

        $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($course, ['items' => $same]))->assertStatus(422)->assertJsonValidationErrors('items.1.due_on');
        $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($course, ['items' => $backwards]))->assertStatus(422)->assertJsonValidationErrors('items.2.due_on');
        $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($course, ['items' => $this->items([100000])]))->assertStatus(422)->assertJsonValidationErrors('items');
        $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($course, ['items' => $this->items(array_fill(0, 25, 4000))]))->assertStatus(422)->assertJsonValidationErrors('items');
    }

    public function test_request_validation(): void
    {
        $course = $this->priced();

        $this->asAdmin()->postJson('/api/admin/installment-plans', [])->assertStatus(422)->assertJsonValidationErrors(['course_id', 'name', 'items']);
        $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($course, ['course_id' => (string) Str::uuid()]))->assertStatus(422);
        $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($course, ['grace_days' => 91]))->assertStatus(422);
        $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($course, ['grace_days' => -1]))->assertStatus(422);

        $badAmount = $this->items();
        $badAmount[0]['amount_minor'] = 0;
        $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($course, ['items' => $badAmount]))->assertStatus(422);

        $badDate = $this->items();
        $badDate[0]['due_on'] = '31/12/2030';
        $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($course, ['items' => $badDate]))->assertStatus(422);
    }

    public function test_the_client_cannot_set_the_currency_total_or_status(): void
    {
        $course = $this->priced();

        foreach (['currency' => 'USD', 'total_minor' => 1, 'status' => 'active'] as $field => $value) {
            $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($course, [$field => $value]))
                ->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->assertSame(0, DB::table('installment_plans')->count());
    }

    public function test_a_free_course_cannot_have_a_plan(): void
    {
        $free = $this->priced(['price' => 0, 'price_minor' => 0]);

        $this->asAdmin()->postJson('/api/admin/installment-plans', $this->body($free))->assertStatus(422)->assertJsonValidationErrors('course_id');
    }

    // ---- Reading ------------------------------------------------------------------------

    public function test_listing_filters_searches_and_paginates(): void
    {
        $a = $this->priced();
        $b = $this->priced();
        $this->makePlan($a, ['name' => 'Alpha plan']);
        $this->makePlan($a, ['name' => 'Beta plan']);
        $this->makePlan($b, ['name' => 'Gamma plan']);

        $this->asAdmin()->getJson('/api/admin/installment-plans')->assertOk()->assertJsonPath('total', 3);
        $this->asAdmin()->getJson("/api/admin/installment-plans?course_id={$a->id}")->assertJsonPath('total', 2);
        $this->asAdmin()->getJson('/api/admin/installment-plans?search=Gamma')->assertJsonPath('total', 1);
        $this->asAdmin()->getJson('/api/admin/installment-plans?status=active')->assertJsonPath('total', 0);
        $this->asAdmin()->getJson('/api/admin/installment-plans?per_page=2')->assertJsonCount(2, 'data')->assertJsonPath('last_page', 2);
        $this->asAdmin()->getJson('/api/admin/installment-plans?sort=password')->assertStatus(422);
    }

    public function test_show_returns_the_plan_and_404s_for_unknown_or_malformed_ids(): void
    {
        $id = $this->makePlan($this->priced());

        $this->asAdmin()->getJson("/api/admin/installment-plans/{$id}")->assertOk()->assertJsonPath('data.id', $id)->assertJsonCount(3, 'data.items');
        $this->asAdmin()->getJson('/api/admin/installment-plans/' . Str::uuid())->assertNotFound();
        $this->asAdmin()->getJson('/api/admin/installment-plans/not-a-uuid')->assertNotFound();
    }

    // ---- Updating, activating -----------------------------------------------------------

    public function test_a_draft_can_be_edited_without_a_new_version(): void
    {
        $course = $this->priced();
        $id = $this->makePlan($course);

        $this->asAdmin()->putJson("/api/admin/installment-plans/{$id}", [
            'name' => 'Two part plan', 'items' => $this->items([50000, 50000]),
        ])->assertOk()->assertJsonPath('data.name', 'Two part plan')->assertJsonPath('data.installment_count', 2)->assertJsonPath('data.version', 1);

        $this->assertSame(2, DB::table('installment_plan_items')->where('plan_id', $id)->count());
    }

    public function test_an_edit_that_no_longer_adds_up_is_refused_and_leaves_the_plan_unchanged(): void
    {
        $id = $this->makePlan($this->priced());

        $this->asAdmin()->putJson("/api/admin/installment-plans/{$id}", ['items' => $this->items([50000, 40000])])
            ->assertStatus(422)->assertJsonValidationErrors('items');

        $this->assertSame(3, DB::table('installment_plan_items')->where('plan_id', $id)->count());
        $this->assertSame(100000, (int) DB::table('installment_plans')->where('id', $id)->value('total_minor'));
    }

    public function test_the_client_cannot_move_a_plan_to_another_course_or_set_its_status_through_update(): void
    {
        $id = $this->makePlan($this->priced());

        foreach (['course_id' => (string) $this->priced()->id, 'currency' => 'USD', 'total_minor' => 5, 'status' => 'active'] as $field => $value) {
            $this->asAdmin()->putJson("/api/admin/installment-plans/{$id}", [$field => $value])->assertStatus(422)->assertJsonValidationErrors($field);
        }
    }

    public function test_activate_and_deactivate_follow_the_lifecycle(): void
    {
        $id = $this->makePlan($this->priced());

        $this->asAdmin()->postJson("/api/admin/installment-plans/{$id}/deactivate")->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE');
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$id}/activate")->assertOk()->assertJsonPath('data.status', 'active');
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$id}/activate")->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE');
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$id}/deactivate")->assertOk()->assertJsonPath('data.status', 'retired');
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$id}/activate")->assertOk()->assertJsonPath('data.status', 'active');

        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'installment_plan.deactivated')->count());
        $this->assertSame(2, SecurityAuditLog::query()->where('event', 'installment_plan.activated')->count());
        $this->asAdmin()->postJson('/api/admin/installment-plans/' . Str::uuid() . '/activate')->assertNotFound();
    }

    public function test_a_plan_cannot_be_activated_after_the_course_price_changed(): void
    {
        $course = $this->priced();
        $id = $this->makePlan($course);

        $course->forceFill(['price' => 1200, 'price_minor' => 120000])->save();

        $this->asAdmin()->getJson("/api/admin/installment-plans/{$id}")->assertJsonPath('data.reconciles', false);
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$id}/activate")->assertStatus(409)
            ->assertJsonPath('code', 'PLAN_OUT_OF_SYNC')->assertJsonPath('fee_minor', 120000)->assertJsonPath('plan_total_minor', 100000);
        $this->assertSame('draft', DB::table('installment_plans')->where('id', $id)->value('status'));
    }

    public function test_editing_an_active_plan_creates_a_new_version(): void
    {
        $id = $this->activePlan($this->priced());

        $this->asAdmin()->putJson("/api/admin/installment-plans/{$id}", ['grace_days' => 10])->assertOk()
            ->assertJsonPath('data.version', 2)->assertJsonPath('data.grace_days', 10);
        // A rename alone is not a change of terms.
        $this->asAdmin()->putJson("/api/admin/installment-plans/{$id}", ['name' => 'Renamed'])->assertOk()->assertJsonPath('data.version', 2);
    }

    // ---- Issuing a schedule to an enrolment ---------------------------------------------

    public function test_issuing_copies_the_plan_to_the_enrolment_without_changing_any_balance(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $enrolment = $this->enrolment($student, $course);
        $plan = $this->activePlan($course);
        $before = (array) DB::table('enrollments')->where('id', $enrolment)->first();

        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", ['plan_id' => $plan, 'reason' => 'Student asked to pay monthly'])
            ->assertCreated()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.amount_minor', 40000)
            ->assertJsonPath('data.0.status', 'upcoming')
            ->assertJsonPath('data.0.outstanding_minor', 40000);

        $after = (array) DB::table('enrollments')->where('id', $enrolment)->first();
        $this->assertEquals($before, $after, 'Issuing a schedule must not alter the enrolment row at all.');
        $this->assertSame(0, DB::table('payments')->count());

        $log = SecurityAuditLog::query()->where('event', 'enrollment.installments_issued')->firstOrFail();
        $this->assertSame('Student asked to pay monthly', $log->reason);
        $this->assertTrue($log->context['balance_unchanged']);
    }

    public function test_payments_are_applied_oldest_installment_first_and_only_in_the_schedules_currency(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $enrolment = $this->enrolment($student, $course);
        $plan = $this->activePlan($course);
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", ['plan_id' => $plan, 'reason' => 'Monthly'])->assertCreated();

        $this->paid($student, $course, 550);                                   // 55000: first paid, second part paid
        $this->paid($student, $course, 9999, ['currency' => 'USD', 'amount_minor' => 999900]); // never counted, never converted
        $this->makePayment($student, $course, ['status' => 'failed', 'amount' => 300, 'amount_minor' => 30000]);
        $this->makePayment($student, $course, ['status' => 'pending', 'amount' => 300, 'amount_minor' => 30000]);

        $schedule = $this->asAdmin()->getJson("/api/enrollments/{$enrolment}/installments")->assertOk()->json('data');

        $this->assertSame([40000, 15000, 0], array_column($schedule, 'paid_minor'));
        $this->assertSame('paid', $schedule[0]['status']);
        $this->assertSame(15000, $schedule[1]['outstanding_minor']);
        $this->assertSame(30000, $schedule[2]['outstanding_minor']);
    }

    public function test_an_installment_is_overdue_only_after_its_due_date_plus_grace(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $enrolment = $this->enrolment($student, $course);
        $plan = $this->activePlan($course, ['grace_days' => 5, 'items' => [
            ['amount_minor' => 50000, 'due_on' => Carbon::today()->subDays(10)->toDateString()],
            ['amount_minor' => 50000, 'due_on' => Carbon::today()->subDays(3)->toDateString()],
        ]]);
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", ['plan_id' => $plan, 'reason' => 'Catch up'])->assertCreated();

        $statuses = array_column($this->asAdmin()->getJson("/api/enrollments/{$enrolment}/installments")->json('data'), 'status');

        // First: due 10 days ago, grace ended 5 days ago -> overdue. Second: due 3 days ago, grace ends in 2 days -> due, not overdue.
        $this->assertSame(['overdue', 'due'], $statuses);
    }

    public function test_changing_a_plan_later_does_not_change_schedules_already_issued(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $enrolment = $this->enrolment($student, $course);
        $plan = $this->activePlan($course);
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", ['plan_id' => $plan, 'reason' => 'Monthly'])->assertCreated();

        $this->asAdmin()->putJson("/api/admin/installment-plans/{$plan}", ['grace_days' => 30, 'items' => $this->items([50000, 50000], 10)])->assertOk();
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$plan}/deactivate")->assertOk();

        $schedule = $this->asAdmin()->getJson("/api/enrollments/{$enrolment}/installments")->json('data');
        $this->assertCount(3, $schedule);
        $this->assertSame([40000, 30000, 30000], array_column($schedule, 'amount_minor'));
        $this->assertSame(Carbon::today()->addDays(30)->addDays(5)->toDateString(), $schedule[0]['grace_ends_on'], 'Grace was fixed when the schedule was issued.');
        $this->asAdmin()->getJson("/api/admin/installment-plans/{$plan}")->assertJsonPath('data.issued_count', 1);
    }

    public function test_reissuing_replaces_the_current_schedule_and_keeps_the_old_rows_as_history(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $enrolment = $this->enrolment($student, $course);
        $first = $this->activePlan($course, ['name' => 'First']);
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", ['plan_id' => $first, 'reason' => 'Initial'])->assertCreated();

        // A course has one active plan, so the first is retired before the second takes over.
        $this->asAdmin()->postJson("/api/admin/installment-plans/{$first}/deactivate")->assertOk();
        $second = $this->activePlan($course, ['name' => 'Second', 'items' => $this->items([50000, 50000])]);
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", ['plan_id' => $second, 'reason' => 'Student wanted fewer parts'])
            ->assertCreated()->assertJsonCount(2, 'data');

        $this->assertSame(5, DB::table('student_installments')->where('enrollment_id', $enrolment)->count());
        $this->assertSame(2, DB::table('student_installments')->where('enrollment_id', $enrolment)->whereNull('superseded_at')->count());
        $this->assertSame(2, SecurityAuditLog::query()->where('event', 'enrollment.installments_issued')->count());
    }

    public function test_issuing_is_refused_when_it_would_misdescribe_the_debt(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $other = $this->priced();
        $enrolment = $this->enrolment($student, $course);
        $body = fn (string $plan) => ['plan_id' => $plan, 'reason' => 'Try'];

        // A draft is not issuable.
        $draft = $this->makePlan($course);
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", $body($draft))->assertStatus(409)->assertJsonPath('code', 'PLAN_NOT_ACTIVE');

        // A plan for another course.
        $foreign = $this->activePlan($other);
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", $body($foreign))->assertStatus(422)->assertJsonPath('code', 'PLAN_COURSE_MISMATCH');

        // An enrolment that was priced differently from the plan.
        $active = $this->activePlan($course);
        DB::table('enrollments')->where('id', $enrolment)->update(['total_price' => 900]);
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", $body($active))->assertStatus(409)->assertJsonPath('code', 'PLAN_FEE_MISMATCH');
        DB::table('enrollments')->where('id', $enrolment)->update(['total_price' => 1000]);

        // A plan that fell out of step with the course price.
        $course->forceFill(['price' => 1200, 'price_minor' => 120000])->save();
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", $body($active))->assertStatus(409)->assertJsonPath('code', 'PLAN_OUT_OF_SYNC');
        $course->forceFill(['price' => 1000, 'price_minor' => 100000])->save();

        // A withdrawn enrolment.
        DB::table('enrollments')->where('id', $enrolment)->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", $body($active))->assertStatus(409)->assertJsonPath('code', 'ENROLLMENT_NOT_OPEN');

        $this->assertSame(0, DB::table('student_installments')->count());
    }

    public function test_issuing_validates_input_and_unknown_records(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $enrolment = $this->enrolment($student, $course);
        $plan = $this->activePlan($course);

        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", [])->assertStatus(422)->assertJsonValidationErrors(['plan_id', 'reason']);
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", ['plan_id' => $plan])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->asAdmin()->postJson("/api/enrollments/{$enrolment}/installments", ['plan_id' => (string) Str::uuid(), 'reason' => 'abc'])->assertStatus(422);
        $this->asAdmin()->postJson('/api/enrollments/' . Str::uuid() . '/installments', ['plan_id' => $plan, 'reason' => 'abc'])->assertNotFound();
        $this->asAdmin()->getJson('/api/enrollments/' . Str::uuid() . '/installments')->assertNotFound();
    }

    public function test_a_schedule_never_appears_in_another_students_enrolment(): void
    {
        $course = $this->priced();
        $first = $this->enrolment($this->makeUser('student'), $course);
        $second = $this->enrolment($this->makeUser('student'), $course);
        $plan = $this->activePlan($course);
        $this->asAdmin()->postJson("/api/enrollments/{$first}/installments", ['plan_id' => $plan, 'reason' => 'Monthly'])->assertCreated();

        $this->asAdmin()->getJson("/api/enrollments/{$second}/installments")->assertOk()->assertJsonPath('data', []);
    }
}
