<?php

namespace Tests\Feature;

use App\Models\Restriction;
use App\Models\SecurityAuditLog;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Applying, viewing and lifting restrictions from the admin portal (#33): who may, what is
 * recorded, and what is refused. What a restriction blocks is in RestrictionPolicyTest.
 */
class AdminRestrictionTest extends AdminTestCase
{
    private function apply(array $body)
    {
        return $this->asAdmin()->postJson('/api/admin/restrictions', $body);
    }

    private function lift(string $id, ?string $reason = 'Arrangement agreed')
    {
        return $this->asAdmin()->postJson("/api/admin/restrictions/{$id}/release", array_filter(['reason' => $reason], fn ($value) => $value !== null));
    }

    private function entries(string $event)
    {
        return SecurityAuditLog::query()->where('event', $event)->orderBy('id')->get();
    }

    private function flag(string $enrolment): bool
    {
        return (bool) DB::table('enrollments')->where('id', $enrolment)->value('access_locked');
    }

    public function test_an_administrator_restricts_an_enrolment_and_it_is_recorded_with_who_and_why(): void
    {
        $student = $this->makeUser();
        $enrolment = $this->enrolment($student, $this->priced());

        $response = $this->apply(['enrollment_id' => $enrolment, 'reason' => 'Fees unresolved after two reminders'])->assertCreated();

        $data = $response->json('data.0');
        $this->assertSame(['active', 'enrollment', 'manual', 'admin_only', 'Fees unresolved after two reminders'], [$data['status'], $data['scope'], $data['category'], $data['release_condition'], $data['note']]);
        $this->assertSame($this->admin->id, $data['restricted_by']['id']);
        $this->assertTrue($this->flag($enrolment));
        $this->assertSame($student->id, $data['student']['id']);

        $entry = $this->entries('restriction.applied')->first();
        $this->assertSame([$this->admin->id, $student->id, 'Fees unresolved after two reminders'], [$entry->actor_id, (int) $entry->subject_id, $entry->reason]);
    }

    public function test_every_enrolment_a_student_still_has_can_be_restricted_at_once(): void
    {
        $student = $this->makeUser();
        $open = $this->enrolment($student, $this->priced());
        $second = $this->enrolment($student, $this->priced());
        $ended = $this->enrolment($student, $this->priced(), ['status' => 'withdrawn']);

        $this->apply(['student_id' => $student->id, 'reason' => 'Account review', 'category' => 'policy'])->assertCreated()->assertJsonCount(2, 'data');

        $this->assertSame([true, true, false], [$this->flag($open), $this->flag($second), $this->flag($ended)]);
        $this->assertSame(2, Restriction::query()->where('reason', 'policy')->count());
        $this->assertSame(2, $this->entries('restriction.applied')->count());
    }

    public function test_applying_needs_exactly_one_target_a_reason_and_a_manual_category(): void
    {
        $student = $this->makeUser();
        $enrolment = $this->enrolment($student, $this->priced());

        $this->apply(['reason' => 'No target'])->assertStatus(422);
        $this->apply(['enrollment_id' => $enrolment, 'student_id' => $student->id, 'reason' => 'Two targets'])->assertStatus(422);
        foreach ([null, '', 'ab', str_repeat('x', 501)] as $reason) {
            $this->apply(['enrollment_id' => $enrolment] + ($reason === null ? [] : ['reason' => $reason]))->assertStatus(422)->assertJsonValidationErrors('reason');
        }
        // The system's own categories are not for an administrator to write.
        $this->apply(['enrollment_id' => $enrolment, 'reason' => 'Valid reason', 'category' => 'overdue_installment'])->assertStatus(422)->assertJsonValidationErrors('category');

        $this->assertSame(0, Restriction::query()->count());
        $this->assertFalse($this->flag($enrolment));
    }

    public function test_a_second_restriction_on_the_same_enrolment_is_refused(): void
    {
        $enrolment = $this->enrolment($this->makeUser(), $this->priced());
        $this->apply(['enrollment_id' => $enrolment, 'reason' => 'First hold'])->assertCreated();

        $this->apply(['enrollment_id' => $enrolment, 'reason' => 'Second hold'])->assertStatus(409)->assertJsonPath('code', 'ALREADY_RESTRICTED');

        $this->assertSame(1, Restriction::query()->count());
    }

    public function test_an_ended_enrolment_an_unknown_enrolment_and_a_non_student_are_refused(): void
    {
        $student = $this->makeUser();
        $ended = $this->enrolment($student, $this->priced(), ['status' => 'withdrawn']);

        $this->apply(['enrollment_id' => $ended, 'reason' => 'Too late'])->assertStatus(409)->assertJsonPath('code', 'ENROLLMENT_WITHDRAWN');
        $this->apply(['enrollment_id' => '00000000-0000-4000-8000-000000000009', 'reason' => 'Nothing there'])->assertNotFound();
        $this->apply(['student_id' => $this->makeUser('instructor')->id, 'reason' => 'Not a student'])->assertStatus(422)->assertJsonPath('code', 'NOT_A_STUDENT');
        $this->apply(['student_id' => $this->makeUser()->id, 'reason' => 'No enrolments'])->assertStatus(409)->assertJsonPath('code', 'NOTHING_TO_RESTRICT');

        $this->assertSame(0, Restriction::query()->count());
    }

    public function test_lifting_needs_a_reason_keeps_the_record_and_restores_access(): void
    {
        $student = $this->makeUser();
        $enrolment = $this->enrolment($student, $this->priced());
        $id = $this->apply(['enrollment_id' => $enrolment, 'reason' => 'Fees unresolved'])->json('data.0.id');

        foreach ([null, '', 'no'] as $reason) {
            $this->lift($id, $reason)->assertStatus(422)->assertJsonValidationErrors('reason');
        }
        $this->assertTrue($this->flag($enrolment));
        $this->assertSame(0, $this->entries('restriction.overridden')->count());

        $this->lift($id, 'Payment plan agreed')->assertOk()
            ->assertJsonPath('data.status', 'released')->assertJsonPath('data.release_type', 'admin_override')
            ->assertJsonPath('data.release_note', 'Payment plan agreed')->assertJsonPath('data.released_by.id', $this->admin->id)
            ->assertJsonPath('data.can_release', false);

        $this->assertFalse($this->flag($enrolment));
        $this->assertSame(1, Restriction::query()->count(), 'Lifting keeps the record.');
        $entry = $this->entries('restriction.overridden')->first();
        $this->assertSame([$this->admin->id, $student->id, 'Payment plan agreed'], [$entry->actor_id, (int) $entry->subject_id, $entry->reason]);
    }

    public function test_a_restriction_is_lifted_only_once_and_can_be_applied_again_afterwards(): void
    {
        $enrolment = $this->enrolment($this->makeUser(), $this->priced());
        $id = $this->apply(['enrollment_id' => $enrolment, 'reason' => 'First hold'])->json('data.0.id');
        $this->lift($id)->assertOk();

        $this->lift($id)->assertStatus(409)->assertJsonPath('code', 'ALREADY_RELEASED');
        $this->assertSame(1, $this->entries('restriction.overridden')->count());

        $this->apply(['enrollment_id' => $enrolment, 'reason' => 'Fresh hold'])->assertCreated();
        $this->assertTrue($this->flag($enrolment));
        $this->assertSame(2, Restriction::query()->count());
    }

    public function test_lifting_an_automatic_restriction_leaves_an_administrators_hold_in_force(): void
    {
        $student = $this->makeUser();
        $enrolment = $this->enrolment($student, $this->priced());
        $this->apply(['enrollment_id' => $enrolment, 'reason' => 'Hold'])->assertCreated();
        $automatic = Restriction::query()->create([
            'user_id' => $student->id, 'scope' => 'enrollment', 'enrollment_id' => $enrolment, 'reason' => 'overdue_installment',
            'release_condition' => 'overdue_settled', 'restricted_at' => now(),
        ]);

        $this->lift((string) $automatic->id, 'Waived by finance')->assertOk();

        $this->assertTrue($this->flag($enrolment), 'The hold is still in force.');
        $this->assertTrue(Restriction::query()->active()->where('reason', 'manual')->exists());
    }

    public function test_an_account_wide_restriction_is_lifted_by_reactivating_not_here(): void
    {
        $student = $this->makeUser();
        $account = Restriction::query()->create(['user_id' => $student->id, 'scope' => 'account', 'reason' => 'policy', 'release_condition' => 'admin_only', 'restricted_at' => now()]);

        $this->lift((string) $account->id)->assertStatus(409)->assertJsonPath('code', 'ACCOUNT_RESTRICTION');

        $this->assertTrue($account->fresh()->isActive());
    }

    public function test_the_list_filters_by_state_student_and_search_and_shows_who_acted(): void
    {
        $ama = $this->makeUser('student', ['name' => 'Ama Owusu']);
        $kofi = $this->makeUser('student', ['name' => 'Kofi Adjei']);
        $web = $this->priced(['title' => 'Web Development']);
        $data = $this->priced(['title' => 'Data Basics']);
        $amaWeb = $this->enrolment($ama, $web);
        $this->enrolment($kofi, $data);
        $this->apply(['enrollment_id' => $amaWeb, 'reason' => 'Ama hold'])->assertCreated();
        $this->apply(['student_id' => $kofi->id, 'reason' => 'Kofi hold'])->assertCreated();
        $this->lift((string) Restriction::query()->where('note', 'Kofi hold')->value('id'), 'Kofi paid')->assertOk();

        $notes = fn (string $query) => $this->asAdmin()->getJson("/api/admin/restrictions?{$query}")->assertOk()->json('data.*.note');

        $this->assertSame(['Ama hold'], $notes('status=active'));
        $this->assertSame(['Kofi hold'], $notes('status=released'));
        $this->assertEqualsCanonicalizing(['Ama hold', 'Kofi hold'], $notes(''));
        $this->assertSame(['Ama hold'], $notes("student_id={$ama->id}"));
        $this->assertSame(['Ama hold'], $notes('search=Owusu'));
        $this->assertSame(['Kofi hold'], $notes('search=Data'));
        $this->assertSame(['Ama hold'], $notes("enrollment_id={$amaWeb}"));
        $this->assertEqualsCanonicalizing(['Ama hold', 'Kofi hold'], $notes('category=manual'));
        $this->asAdmin()->getJson('/api/admin/restrictions?status=bogus')->assertStatus(422);

        $row = $this->asAdmin()->getJson('/api/admin/restrictions?status=released')->json('data.0');
        $this->assertSame(['Kofi Adjei', 'Data Basics', 'Kofi paid', $this->admin->id], [$row['student']['name'], $row['course']['title'], $row['release_note'], $row['released_by']['id']]);

        $this->asAdmin()->getJson("/api/admin/restrictions/{$row['id']}")->assertOk()->assertJsonPath('data.status', 'released');
        $this->asAdmin()->getJson('/api/admin/restrictions/00000000-0000-4000-8000-000000000009')->assertNotFound();
    }

    public function test_only_administrators_may_use_any_of_it_and_nothing_changes_when_refused(): void
    {
        $student = $this->makeUser();
        $enrolment = $this->enrolment($student, $this->priced());
        $id = $this->apply(['enrollment_id' => $enrolment, 'reason' => 'A hold'])->json('data.0.id');
        $other = $this->enrolment($student, $this->priced());

        $attempts = [
            fn () => $this->getJson('/api/admin/restrictions'),
            fn () => $this->getJson("/api/admin/restrictions/{$id}"),
            fn () => $this->postJson('/api/admin/restrictions', ['enrollment_id' => $other, 'reason' => 'Sneaky']),
            fn () => $this->postJson("/api/admin/restrictions/{$id}/release", ['reason' => 'Sneaky']),
        ];

        foreach (['student', 'instructor'] as $role) {
            $this->withBearer($this->makeUser($role));
            foreach ($attempts as $attempt) {
                $attempt()->assertForbidden();
            }
        }
        $this->asGuest();
        foreach ($attempts as $attempt) {
            $attempt()->assertUnauthorized();
        }

        $this->assertSame(1, Restriction::query()->count());
        $this->assertTrue(Restriction::query()->findOrFail($id)->isActive());
        $this->assertFalse($this->flag($other));
        $this->assertSame(0, $this->entries('restriction.overridden')->count());
    }

    public function test_applying_and_lifting_do_not_touch_money_status_or_the_account(): void
    {
        $student = $this->makeUser();
        $enrolment = $this->enrolment($student, $this->priced(), ['amount_paid' => 300, 'balance_due' => 700]);
        $snapshot = fn () => [array_diff_key((array) DB::table('enrollments')->where('id', $enrolment)->first(), ['updated_at' => 1]), $student->fresh()->only(['status', 'role', 'has_active_enrollment'])];
        $before = $snapshot();

        $id = $this->apply(['enrollment_id' => $enrolment, 'reason' => 'A hold'])->json('data.0.id');
        $this->lift($id)->assertOk();

        $this->assertSame($before, $snapshot());
    }
}
