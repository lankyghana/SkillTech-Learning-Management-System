<?php

namespace Tests\Feature\Admin;

use App\Models\Enrollment;
use App\Models\SecurityAuditLog;
use Illuminate\Support\Facades\DB;

class EnrollmentManagementTest extends AdminTestCase
{
    // ---- Authorisation ------------------------------------------------------------------

    public function test_guests_students_and_instructors_cannot_use_the_admin_enrolment_endpoints(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $id = $this->enrolment($student, $course);

        foreach ([null, $student, $this->makeUser('instructor')] as $user) {
            $client = $user ? $this->withBearer($user) : $this->asGuest();
            $expected = $user ? 403 : 401;

            $client->getJson('/api/enrollments')->assertStatus($expected);
            $client->getJson("/api/enrollments/{$id}")->assertStatus($expected);
            $client->postJson('/api/enrollments', ['student_id' => $student->id, 'course_id' => $course->id, 'reason' => 'test'])->assertStatus($expected);
            $client->putJson("/api/enrollments/{$id}", ['status' => 'withdrawn', 'reason' => 'test'])->assertStatus($expected);
            $client->deleteJson("/api/enrollments/{$id}")->assertStatus($expected);
        }

        $this->assertSame('active', DB::table('enrollments')->where('id', $id)->value('status'));
    }

    // ---- Listing, search, filters -------------------------------------------------------

    public function test_listing_is_paginated_and_carries_student_course_and_money(): void
    {
        $course = $this->priced(['title' => 'Data Analysis']);
        foreach (['Ama', 'Kofi', 'Yaw'] as $name) {
            $this->enrolment($this->makeUser('student', ['name' => $name]), $course);
        }

        $response = $this->asAdmin()->getJson('/api/enrollments?per_page=2&sort=student&direction=asc')->assertOk();

        $response->assertJsonPath('total', 3)->assertJsonPath('per_page', 2)->assertJsonPath('last_page', 2)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.student.name', 'Ama')
            ->assertJsonPath('data.0.course.title', 'Data Analysis')
            ->assertJsonPath('data.0.status', 'active');
    }

    public function test_search_matches_student_name_email_and_course_title(): void
    {
        $python = $this->priced(['title' => 'Python Foundations']);
        $design = $this->priced(['title' => 'Graphic Design']);
        $ama = $this->makeUser('student', ['name' => 'Ama Mensah', 'email' => 'ama.mensah@example.com']);
        $kofi = $this->makeUser('student', ['name' => 'Kofi Boateng', 'email' => 'kofi@example.com']);
        $this->enrolment($ama, $python);
        $this->enrolment($kofi, $design);

        $this->asAdmin()->getJson('/api/enrollments?search=Mensah')->assertOk()->assertJsonPath('total', 1);
        $this->asAdmin()->getJson('/api/enrollments?search=kofi@example')->assertOk()->assertJsonPath('total', 1);
        $this->asAdmin()->getJson('/api/enrollments?search=Python')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.student.name', 'Ama Mensah');
        $this->asAdmin()->getJson('/api/enrollments?search=nobody-matches-this')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_search_treats_wildcards_literally(): void
    {
        $this->enrolment($this->makeUser('student', ['name' => 'Plain Name']), $this->priced());

        $this->asAdmin()->getJson('/api/enrollments?search=%25')->assertOk()->assertJsonPath('total', 0);
        $this->asAdmin()->getJson('/api/enrollments?search=_____')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_filters_narrow_by_course_student_status_payment_status_and_balance(): void
    {
        $a = $this->priced();
        $b = $this->priced();
        $s1 = $this->makeUser('student');
        $s2 = $this->makeUser('student');
        $this->enrolment($s1, $a);
        $this->enrolment($s2, $a, ['payment_status' => 'paid', 'amount_paid' => 1000, 'balance_due' => 0]);
        $this->enrolment($s1, $b, ['status' => 'withdrawn', 'withdrawn_at' => now()]);

        $this->asAdmin()->getJson("/api/enrollments?course_id={$a->id}")->assertJsonPath('total', 2);
        $this->asAdmin()->getJson("/api/enrollments?student_id={$s1->id}")->assertJsonPath('total', 2);
        $this->asAdmin()->getJson('/api/enrollments?status=withdrawn')->assertJsonPath('total', 1);
        $this->asAdmin()->getJson('/api/enrollments?payment_status=paid')->assertJsonPath('total', 1);
        $this->asAdmin()->getJson('/api/enrollments?balance=outstanding')->assertJsonPath('total', 2);
        $this->asAdmin()->getJson('/api/enrollments?balance=settled')->assertJsonPath('total', 1);
    }

    public function test_listing_rejects_unknown_sort_columns_and_oversized_pages(): void
    {
        $this->asAdmin()->getJson('/api/enrollments?sort=password')->assertStatus(422);
        $this->asAdmin()->getJson('/api/enrollments?direction=sideways')->assertStatus(422);
        $this->asAdmin()->getJson('/api/enrollments?status=bogus')->assertStatus(422);
        $this->asAdmin()->getJson('/api/enrollments?per_page=100000')->assertStatus(422);
    }

    public function test_detail_returns_payments_and_installments_and_404s_for_unknown_ids(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $id = $this->enrolment($student, $course, ['amount_paid' => 400, 'balance_due' => 600]);
        $this->paid($student, $course, 400);

        $this->asAdmin()->getJson("/api/enrollments/{$id}")->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonCount(1, 'data.payments')
            ->assertJsonPath('data.installments', []);

        $this->asAdmin()->getJson('/api/enrollments/' . \Illuminate\Support\Str::uuid())->assertNotFound();
    }

    // ---- Creating -----------------------------------------------------------------------

    public function test_admin_can_enrol_a_student_and_amounts_come_from_the_course(): void
    {
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $course = $this->priced();

        $response = $this->asAdmin()->postJson('/api/enrollments', [
            'student_id' => $student->id, 'course_id' => $course->id, 'reason' => 'Paid by bank transfer, approved by the registrar',
        ])->assertCreated();

        $response->assertJsonPath('data.status', 'active')->assertJsonPath('data.student.id', $student->id);

        $row = DB::table('enrollments')->where('student_id', $student->id)->first();
        $this->assertEqualsWithDelta(1000.0, (float) $row->total_price, 0.001);
        $this->assertEqualsWithDelta(1000.0, (float) $row->balance_due, 0.001);
        $this->assertSame('pending', $row->payment_status);
        $this->assertTrue((bool) $student->fresh()->has_active_enrollment);

        $log = SecurityAuditLog::query()->where('event', 'enrollment.created')->first();
        $this->assertNotNull($log);
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertSame('Paid by bank transfer, approved by the registrar', $log->reason);
    }

    public function test_enrolment_counts_existing_successful_payments(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $this->paid($student, $course, 300);

        $this->asAdmin()->postJson('/api/enrollments', [
            'student_id' => $student->id, 'course_id' => $course->id, 'reason' => 'Payment already on file',
        ])->assertCreated();

        $row = DB::table('enrollments')->where('student_id', $student->id)->first();
        $this->assertEqualsWithDelta(300.0, (float) $row->amount_paid, 0.001);
        $this->assertEqualsWithDelta(700.0, (float) $row->balance_due, 0.001);
    }

    // ---- Currencies are never combined ----------------------------------------------------

    private function enrolOnFile(\App\Models\User $student, \App\Models\Course $course): array
    {
        $this->asAdmin()->postJson('/api/enrollments', [
            'student_id' => $student->id, 'course_id' => $course->id, 'reason' => 'Payment already on file',
        ])->assertCreated();

        $row = DB::table('enrollments')->where('student_id', $student->id)->first();

        return [(float) $row->amount_paid, (float) $row->balance_due, $row->payment_status];
    }

    public function test_enrolment_does_not_count_a_payment_in_another_currency(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();                                       // 1,000.00 GHS
        $this->paid($student, $course, 1000, ['currency' => 'USD']);    // 1,000.00 USD is not 1,000.00 GHS

        [$paid, $balance, $status] = $this->enrolOnFile($student, $course);

        $this->assertEqualsWithDelta(0.0, $paid, 0.001);
        $this->assertEqualsWithDelta(1000.0, $balance, 0.001);
        $this->assertSame('pending', $status);

        // Nothing converts it and nothing hides it: reconciliation lists the disagreement for an administrator.
        $items = $this->asAdmin()->getJson('/api/admin/payments/reconciliation')->assertOk()->json('data.enrolment_amount_mismatches.items');
        $this->assertCount(1, $items);
        $this->assertSame(100000, $items[0]['payments_total_minor'], 'The dollars are reported as they are, not converted.');
        $this->assertSame(0, $items[0]['recorded_paid_minor']);
    }

    public function test_enrolment_counts_only_the_payments_in_the_courses_currency_when_both_exist(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $this->paid($student, $course, 300, ['currency' => 'GHS']);
        $this->paid($student, $course, 5000, ['currency' => 'USD']);
        $this->paid($student, $course, 200, ['currency' => 'ghs']);      // case does not matter

        [$paid, $balance, $status] = $this->enrolOnFile($student, $course);

        $this->assertEqualsWithDelta(500.0, $paid, 0.001);
        $this->assertEqualsWithDelta(500.0, $balance, 0.001);
        $this->assertSame('pending', $status);
    }

    public function test_enrolment_with_payments_in_the_right_currency_is_unchanged(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $this->paid($student, $course, 600);
        $this->paid($student, $course, 400);

        [$paid, $balance, $status] = $this->enrolOnFile($student, $course);

        $this->assertEqualsWithDelta(1000.0, $paid, 0.001);
        $this->assertEqualsWithDelta(0.0, $balance, 0.001);
        $this->assertSame('paid', $status);
    }

    public function test_a_payment_without_a_currency_counts_as_the_courses_and_a_course_without_one_uses_the_platforms(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced(['currency' => null]);                   // priced in the platform currency, GHS
        $this->paid($student, $course, 250, ['currency' => null]);
        $this->paid($student, $course, 250, ['currency' => 'GHS']);
        $this->paid($student, $course, 250, ['currency' => 'EUR']);

        [$paid, $balance] = $this->enrolOnFile($student, $course);

        $this->assertEqualsWithDelta(500.0, $paid, 0.001);
        $this->assertEqualsWithDelta(500.0, $balance, 0.001);
    }

    // ---- A course's currency is fixed once anyone has paid or enrolled ---------------------

    public function test_a_course_with_an_enrolment_or_a_payment_keeps_its_currency(): void
    {
        $enrolled = $this->priced();
        $this->enrolment($this->makeUser('student'), $enrolled);
        $paidFor = $this->priced();
        $this->makePayment($this->makeUser('student'), $paidFor, ['status' => 'failed']);   // any payment, whatever its status

        foreach ([$enrolled, $paidFor] as $course) {
            $this->asAdmin()->putJson("/api/courses/{$course->id}", ['currency' => 'USD'])
                ->assertStatus(409)->assertJsonPath('code', 'COURSE_CURRENCY_LOCKED')->assertJsonPath('currency', 'GHS');
            $this->assertSame('GHS', $course->fresh()->currency);
        }
        $this->asAdmin()->putJson("/api/courses/{$enrolled->id}", ['currency' => 'USD'])->assertJsonPath('records.enrollments', 1);
        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'course.updated')->count(), 'A refused change is not recorded as a change.');

        // The instructor of the course cannot change it either.
        $instructor = $this->makeUser('instructor');
        $own = $this->priced(['instructor_id' => $instructor->id]);
        $this->enrolment($this->makeUser('student'), $own);
        // Currency is for administrators only (#67).
        $this->withBearer($instructor)->putJson("/api/courses/{$own->id}", ['currency' => 'EUR'])->assertForbidden()->assertJsonPath('code', 'ADMIN_ONLY_FIELDS');
        $this->assertSame('GHS', $own->fresh()->currency);
    }

    public function test_the_other_fields_and_the_same_currency_can_still_be_saved_on_such_a_course(): void
    {
        $course = $this->priced();
        $this->enrolment($this->makeUser('student'), $course);

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['title' => 'Retitled', 'currency' => 'ghs'])->assertOk();
        $this->assertSame('Retitled', $course->fresh()->title);
        $this->assertSame('GHS', $course->fresh()->currency);
    }

    public function test_an_unused_course_can_change_currency_and_it_is_audited(): void
    {
        $course = $this->priced();

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['currency' => 'usd'])->assertOk();

        $this->assertSame('USD', $course->fresh()->currency);
        $log = SecurityAuditLog::query()->where('event', 'course.updated')->firstOrFail();
        $this->assertSame('GHS', $log->context['before']['currency']);
        $this->assertSame('USD', $log->context['after']['currency']);
    }

    public function test_a_course_without_a_currency_is_held_to_the_platform_currency_once_used(): void
    {
        $course = $this->priced(['currency' => null]);                    // priced in the platform currency, GHS
        $this->paid($this->makeUser('student'), $course, 100);

        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['currency' => 'GHS'])->assertOk();   // what it already is
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['currency' => 'USD'])
            ->assertStatus(409)->assertJsonPath('code', 'COURSE_CURRENCY_LOCKED')->assertJsonPath('currency', 'GHS');
    }

    public function test_enrolment_ignores_money_and_state_sent_by_the_client(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();

        foreach (['total_price' => 1, 'amount_paid' => 1000, 'balance_due' => 0, 'payment_status' => 'paid', 'status' => 'completed', 'access_locked' => true] as $field => $value) {
            $this->asAdmin()->postJson('/api/enrollments', [
                'student_id' => $student->id, 'course_id' => $course->id, 'reason' => 'attempt', $field => $value,
            ])->assertStatus(422)->assertJsonValidationErrors($field);
        }

        $this->assertSame(0, DB::table('enrollments')->count());
    }

    public function test_enrolment_validation_and_refusals(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();

        $this->asAdmin()->postJson('/api/enrollments', [])->assertStatus(422)->assertJsonValidationErrors(['student_id', 'course_id', 'reason']);
        $this->asAdmin()->postJson('/api/enrollments', ['student_id' => 999999, 'course_id' => $course->id, 'reason' => 'abc'])->assertStatus(422);
        $this->asAdmin()->postJson('/api/enrollments', ['student_id' => $student->id, 'course_id' => $course->id, 'reason' => 'abc', 'payment_deadline' => '2001-01-01'])->assertStatus(422);

        $this->asAdmin()->postJson('/api/enrollments', ['student_id' => $this->makeUser('instructor')->id, 'course_id' => $course->id, 'reason' => 'abc'])
            ->assertStatus(422)->assertJsonPath('code', 'NOT_A_STUDENT');

        $draft = $this->priced(['status' => 'draft', 'published' => false]);
        $this->asAdmin()->postJson('/api/enrollments', ['student_id' => $student->id, 'course_id' => $draft->id, 'reason' => 'abc'])
            ->assertStatus(422)->assertJsonPath('code', 'COURSE_NOT_AVAILABLE');

        $suspended = $this->makeUser('student', ['status' => 'suspended']);
        $this->asAdmin()->postJson('/api/enrollments', ['student_id' => $suspended->id, 'course_id' => $course->id, 'reason' => 'abc'])
            ->assertStatus(422)->assertJsonPath('code', 'ACCOUNT_RESTRICTED');

        $this->assertSame(0, DB::table('enrollments')->count());
    }

    public function test_duplicate_enrolment_is_refused_and_a_withdrawn_one_must_be_reinstated(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $id = $this->enrolment($student, $course);
        $body = ['student_id' => $student->id, 'course_id' => $course->id, 'reason' => 'second attempt'];

        $this->asAdmin()->postJson('/api/enrollments', $body)->assertStatus(409)
            ->assertJsonPath('code', 'ALREADY_ENROLLED')->assertJsonPath('enrollment_id', $id);

        DB::table('enrollments')->where('id', $id)->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        $this->asAdmin()->postJson('/api/enrollments', $body)->assertStatus(409)->assertJsonPath('code', 'ENROLLMENT_WITHDRAWN');

        $this->assertSame(1, DB::table('enrollments')->count());
    }

    // ---- Status changes -----------------------------------------------------------------

    public function test_withdrawing_keeps_the_enrolment_and_its_money_and_records_who_and_why(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $id = $this->enrolment($student, $course, ['amount_paid' => 400, 'balance_due' => 600]);

        $this->asAdmin()->putJson("/api/enrollments/{$id}", ['status' => 'withdrawn', 'reason' => 'Student asked to leave'])
            ->assertOk()->assertJsonPath('data.status', 'withdrawn');

        $row = DB::table('enrollments')->where('id', $id)->first();
        $this->assertNotNull($row->withdrawn_at);
        $this->assertEqualsWithDelta(400.0, (float) $row->amount_paid, 0.001);
        $this->assertEqualsWithDelta(600.0, (float) $row->balance_due, 0.001);
        $this->assertFalse((bool) $student->fresh()->has_active_enrollment);

        $log = SecurityAuditLog::query()->where('event', 'enrollment.status_changed')->firstOrFail();
        $this->assertSame($id, $log->target_id);
        $this->assertSame('Student asked to leave', $log->reason);
        $this->assertSame('active', $log->context['before']['status']);
        $this->assertSame('withdrawn', $log->context['after']['status']);
    }

    public function test_a_student_with_another_current_enrolment_keeps_portal_access_after_a_withdrawal(): void
    {
        $student = $this->makeUser('student');
        $first = $this->enrolment($student, $this->priced());
        $this->enrolment($student, $this->priced());

        $this->asAdmin()->putJson("/api/enrollments/{$first}", ['status' => 'withdrawn', 'reason' => 'Moved courses'])->assertOk();

        $this->assertTrue((bool) $student->fresh()->has_active_enrollment);
    }

    public function test_reinstating_a_withdrawn_enrolment_restores_access_without_touching_money(): void
    {
        $student = $this->makeUser('student', ['has_active_enrollment' => false]);
        $id = $this->enrolment($student, $this->priced(), ['status' => 'withdrawn', 'withdrawn_at' => now()->subDay(), 'amount_paid' => 250, 'balance_due' => 750]);

        $this->asAdmin()->putJson("/api/enrollments/{$id}", ['status' => 'active', 'reason' => 'Withdrawn by mistake'])
            ->assertOk()->assertJsonPath('data.status', 'active');

        $row = DB::table('enrollments')->where('id', $id)->first();
        $this->assertNotNull($row->withdrawn_at, 'The withdrawal stays as history.');
        $this->assertEqualsWithDelta(250.0, (float) $row->amount_paid, 0.001);
        $this->assertTrue((bool) $student->fresh()->has_active_enrollment);
    }

    public function test_invalid_transitions_are_refused(): void
    {
        $student = $this->makeUser('student');
        $done = $this->enrolment($student, $this->priced(), ['status' => 'completed', 'completed_at' => now()]);
        $pending = $this->enrolment($student, $this->priced(), ['status' => 'pending']);

        $this->asAdmin()->putJson("/api/enrollments/{$done}", ['status' => 'active', 'reason' => 'reopen'])
            ->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');
        $this->asAdmin()->putJson("/api/enrollments/{$done}", ['status' => 'withdrawn', 'reason' => 'reopen'])->assertStatus(409);
        $this->asAdmin()->putJson("/api/enrollments/{$pending}", ['status' => 'completed', 'reason' => 'skip ahead'])->assertStatus(409);
        $this->asAdmin()->putJson("/api/enrollments/{$pending}", ['status' => 'pending', 'reason' => 'same state'])->assertStatus(422);

        $this->assertSame('completed', DB::table('enrollments')->where('id', $done)->value('status'));
    }

    public function test_status_change_requires_a_valid_status_and_a_reason_and_a_real_enrolment(): void
    {
        $id = $this->enrolment($this->makeUser('student'), $this->priced());

        $this->asAdmin()->putJson("/api/enrollments/{$id}", ['status' => 'withdrawn'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->asAdmin()->putJson("/api/enrollments/{$id}", ['status' => 'vanished', 'reason' => 'abc'])->assertStatus(422);
        $this->asAdmin()->putJson("/api/enrollments/{$id}", ['reason' => 'abc'])->assertStatus(422);
        $this->asAdmin()->putJson('/api/enrollments/' . \Illuminate\Support\Str::uuid(), ['status' => 'withdrawn', 'reason' => 'abc'])->assertNotFound();
    }

    public function test_status_change_cannot_carry_money_fields(): void
    {
        $id = $this->enrolment($this->makeUser('student'), $this->priced());

        $this->asAdmin()->putJson("/api/enrollments/{$id}", ['status' => 'withdrawn', 'reason' => 'abc', 'balance_due' => 0])->assertStatus(422);
        $this->asAdmin()->putJson("/api/enrollments/{$id}", ['status' => 'withdrawn', 'reason' => 'abc', 'amount_paid' => 5000])->assertStatus(422);

        $this->assertEqualsWithDelta(1000.0, (float) DB::table('enrollments')->where('id', $id)->value('balance_due'), 0.001);
    }

    // ---- Deleting -----------------------------------------------------------------------

    public function test_an_unused_enrolment_can_be_deleted_and_the_deletion_is_audited(): void
    {
        $student = $this->makeUser('student');
        // Never took effect: pending, never activated, nothing attached.
        $id = $this->enrolment($student, $this->priced(), ['payment_status' => 'pending', 'status' => 'pending', 'activated_at' => null]);

        $this->asAdmin()->deleteJson("/api/enrollments/{$id}")->assertOk();

        $this->assertSame(0, DB::table('enrollments')->count());
        $this->assertFalse((bool) $student->fresh()->has_active_enrollment);
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'enrollment.deleted')->where('target_id', $id)->count());
    }

    public function test_an_enrolment_with_payments_money_or_history_cannot_be_deleted(): void
    {
        $student = $this->makeUser('student');

        // A payment of any status, including a pending one.
        $course = $this->priced();
        $withPayment = $this->enrolment($student, $course);
        $this->makePayment($student, $course, ['status' => 'pending']);
        $this->asAdmin()->deleteJson("/api/enrollments/{$withPayment}")->assertStatus(409)
            ->assertJsonPath('code', 'ENROLLMENT_HAS_RECORDS')->assertJsonPath('records.payments', 1);

        // Money recorded on the enrolment itself.
        $withMoney = $this->enrolment($student, $this->priced(), ['amount_paid' => 10, 'balance_due' => 990]);
        $this->asAdmin()->deleteJson("/api/enrollments/{$withMoney}")->assertStatus(409)->assertJsonPath('records.paid_amount', 1);

        // A withdrawal on record.
        $withdrawn = $this->enrolment($student, $this->priced(), ['status' => 'withdrawn', 'withdrawn_at' => now()]);
        $this->asAdmin()->deleteJson("/api/enrollments/{$withdrawn}")->assertStatus(409)->assertJsonPath('records.withdrawal_history', 1);

        // Submitted work.
        $workCourse = $this->priced();
        $withWork = $this->enrolment($student, $workCourse);
        $this->makeSubmission($this->makeAssignment($workCourse, $this->admin), $student);
        $this->asAdmin()->deleteJson("/api/enrollments/{$withWork}")->assertStatus(409)->assertJsonPath('records.submissions', 1);

        $this->assertSame(4, DB::table('enrollments')->count());
    }

    public function test_an_enrolment_that_was_ever_activated_or_completed_cannot_be_deleted(): void
    {
        $student = $this->makeUser('student');
        $bare = ['amount_paid' => 0, 'payment_status' => 'pending'];

        // Active with nothing paid and nothing attached: it still gave the student access.
        $active = $this->enrolment($student, $this->priced(), $bare + ['status' => 'active', 'activated_at' => now()]);
        $this->asAdmin()->deleteJson("/api/enrollments/{$active}")->assertStatus(409)
            ->assertJsonPath('code', 'ENROLLMENT_HAS_RECORDS')->assertJsonPath('records.activation_history', 1);

        // A free course that was completed: no payment, no work, no certificate, but a completion record.
        $completed = $this->enrolment($student, $this->priced(), $bare + ['status' => 'completed', 'activated_at' => now()->subWeek(), 'completed_at' => now()]);
        $this->asAdmin()->deleteJson("/api/enrollments/{$completed}")->assertStatus(409)
            ->assertJsonPath('records.completion_history', 1)->assertJsonPath('records.activation_history', 1);

        // The activation date alone is enough, whatever the status says (an old row).
        $reopened = $this->enrolment($student, $this->priced(), $bare + ['status' => 'pending', 'activated_at' => now()->subDay()]);
        $this->asAdmin()->deleteJson("/api/enrollments/{$reopened}")->assertStatus(409)->assertJsonPath('records.activation_history', 1);

        $this->assertSame(3, DB::table('enrollments')->count());
        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'enrollment.deleted')->count());
    }

    public function test_deleting_an_unknown_enrolment_is_a_404(): void
    {
        $this->asAdmin()->deleteJson('/api/enrollments/' . \Illuminate\Support\Str::uuid())->assertNotFound();
    }

    // ---- The dashboard counts what the other admin screens count --------------------------

    public function test_dashboard_metrics_leave_out_withdrawn_enrolments(): void
    {
        $kept = $this->priced(['title' => 'Kept Course']);
        $left = $this->priced(['title' => 'Left Course']);
        $a = $this->makeUser('student');
        $b = $this->makeUser('student');
        $c = $this->makeUser('student');
        $this->enrolment($a, $kept, ['payment_status' => 'paid']);
        $this->enrolment($b, $kept, ['payment_status' => 'paid']);
        $withdrawn = $this->enrolment($c, $left, ['payment_status' => 'paid']);

        $before = $this->asAdmin()->getJson('/api/admin/metrics')->assertOk()->json();
        $this->assertSame(3, $before['metrics']['total_enrollments']);
        $this->assertCount(3, $before['recent_enrollments']);
        $this->assertCount(2, $before['top_courses']);

        $this->asAdmin()->putJson("/api/enrollments/{$withdrawn}", ['status' => 'withdrawn', 'reason' => 'Left the programme'])->assertOk();

        $after = $this->asAdmin()->getJson('/api/admin/metrics')->assertOk()->json();
        $this->assertSame(2, $after['metrics']['total_enrollments']);
        $this->assertCount(2, $after['recent_enrollments']);
        $this->assertNotContains($withdrawn, array_column($after['recent_enrollments'], 'id'));
        $this->assertSame(['Kept Course'], array_column($after['top_courses'], 'title'));
        $this->assertSame(2, $after['top_courses'][0]['enrollment_count']);
        $this->assertSame(2, array_sum(array_column($after['trend'], 'enrollments')));
    }

    // ---- Regression: what withdrawal does to the student's own view ---------------------

    public function test_a_student_withdrawn_from_their_only_course_is_sent_back_to_course_selection(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced(['start_date' => now()->subDay()]);
        $id = $this->enrolment($student, $course, ['payment_status' => 'paid', 'amount_paid' => 1000, 'balance_due' => 0]);

        $this->asAdmin()->putJson("/api/enrollments/{$id}", ['status' => 'withdrawn', 'reason' => 'Left the programme'])->assertOk();

        $this->assertTrue(Enrollment::query()->find($id)->isWithdrawn());
        // The existing portal gate: no current enrolment means no portal.
        $this->withBearer($student->fresh())->getJson('/api/student/courses')
            ->assertStatus(403)->assertJsonPath('next_step', 'select-course');
    }

    public function test_a_withdrawn_course_disappears_from_the_students_own_list_but_other_courses_stay(): void
    {
        $student = $this->makeUser('student');
        $kept = $this->priced(['title' => 'Kept Course', 'start_date' => now()->subDay()]);
        $left = $this->priced(['title' => 'Left Course', 'start_date' => now()->subDay()]);
        $this->enrolment($student, $kept, ['payment_status' => 'paid', 'amount_paid' => 1000, 'balance_due' => 0]);
        $id = $this->enrolment($student, $left, ['payment_status' => 'paid', 'amount_paid' => 1000, 'balance_due' => 0]);

        $this->asAdmin()->putJson("/api/enrollments/{$id}", ['status' => 'withdrawn', 'reason' => 'Left the programme'])->assertOk();

        $response = $this->withBearer($student->fresh())->getJson('/api/student/courses')->assertOk();
        $this->assertStringContainsString('Kept Course', $response->getContent());
        $this->assertStringNotContainsString('Left Course', $response->getContent());
    }
}
