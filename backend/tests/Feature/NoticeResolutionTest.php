<?php

namespace Tests\Feature;

use App\Models\Notice;
use App\Models\SecurityAuditLog;
use App\Models\User;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Account notices from placement to resolution and archive (#32): what an administrator can do at
 * each step, what the student sees at each step, and what is recorded. Draft, publish, unpublish
 * and the edit rules are in Admin\NoticeManagementTest; what a student reads is also in
 * StudentNoticesTest.
 */
class NoticeResolutionTest extends AdminTestCase
{
    private function place(User $student, array $overrides = []): string
    {
        $id = (string) $this->asAdmin()->postJson('/api/admin/notices', array_merge([
            'title' => 'Payment overdue', 'body' => 'Please pay the balance.', 'category' => 'payment', 'audience' => 'student', 'user_id' => $student->id,
        ], $overrides))->assertCreated()->json('data.id');
        $this->asAdmin()->postJson("/api/admin/notices/{$id}/publish")->assertOk();

        return $id;
    }

    private function action(string $id, string $action, array $body = [])
    {
        return $this->asAdmin()->postJson("/api/admin/notices/{$id}/{$action}", $body);
    }

    private function active(User $student): array
    {
        return $this->withBearer($student)->getJson('/api/student/notices')->assertOk()->json('data.*.title');
    }

    private function resolvedFor(User $student): array
    {
        return $this->withBearer($student)->getJson('/api/student/notices?state=resolved')->assertOk()->json('data');
    }

    public function test_a_notice_placed_on_an_account_is_read_by_that_student_and_nobody_else(): void
    {
        $student = $this->makeUser('student');
        $other = $this->makeUser('student');

        $this->place($student);

        $this->assertSame(['Payment overdue'], $this->active($student));
        $this->assertSame([], $this->active($other));
    }

    public function test_resolving_moves_it_from_active_to_the_students_history_and_records_it(): void
    {
        $student = $this->makeUser('student');
        $id = $this->place($student);

        $this->action($id, 'resolve', ['reason' => 'Balance paid in full'])
            ->assertOk()->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.phase', 'resolved')
            ->assertJsonPath('data.protected', true);

        $this->assertNotNull($this->asAdmin()->getJson("/api/admin/notices/{$id}")->json('data.resolved_at'));
        $this->assertSame([], $this->active($student));
        $history = $this->resolvedFor($student);
        $this->assertSame(['Payment overdue'], array_column($history, 'title'));
        $this->assertNotNull($history[0]['resolved_at']);

        $entry = SecurityAuditLog::query()->where('event', 'notice.resolved')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$this->admin->id, $student->id, 'Balance paid in full'], [$entry->actor_id, (int) $entry->subject_id, $entry->reason]);
        $this->assertSame(['published'], [$entry->context['before']['status']]);
        $this->assertSame('resolved', $entry->context['after']['status']);
    }

    public function test_only_a_notice_the_student_can_see_can_be_resolved(): void
    {
        $student = $this->makeUser('student');
        $draft = (string) $this->asAdmin()->postJson('/api/admin/notices', ['title' => 'Draft', 'body' => 'x', 'audience' => 'student', 'user_id' => $student->id])->json('data.id');
        $scheduled = $this->place($student, ['title' => 'Later', 'publish_at' => now()->addWeek()->toIso8601String()]);
        $unpublished = $this->place($student, ['title' => 'Withdrawn']);
        $this->action($unpublished, 'unpublish');
        $archived = $this->place($student, ['title' => 'Old']);
        $this->action($archived, 'archive');

        $this->action($draft, 'resolve')->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');
        $this->action($scheduled, 'resolve')->assertStatus(409)->assertJsonPath('code', 'NOT_YET_LIVE');
        $this->action($unpublished, 'resolve')->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');
        $this->action($archived, 'resolve')->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');

        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'notice.resolved')->count());
        $this->assertSame('archived', Notice::query()->whereKey($archived)->value('status'));
    }

    public function test_a_resolved_notice_cannot_be_resolved_again_but_can_be_reopened(): void
    {
        $student = $this->makeUser('student');
        $id = $this->place($student);
        $this->action($id, 'resolve')->assertOk();

        $this->action($id, 'resolve')->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');

        $this->action($id, 'publish')->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.resolved_at', null);
        $this->assertSame(['Payment overdue'], $this->active($student));
        $this->assertSame([], $this->resolvedFor($student));
    }

    public function test_a_resolved_notice_keeps_its_wording_and_only_the_expiry_can_change(): void
    {
        $student = $this->makeUser('student');
        $id = $this->place($student);
        $this->action($id, 'resolve')->assertOk();

        $this->asAdmin()->putJson("/api/admin/notices/{$id}", ['body' => 'Rewritten'])->assertStatus(409)->assertJsonPath('code', 'PUBLICATION_PUBLISHED_IMMUTABLE');
        $this->asAdmin()->putJson("/api/admin/notices/{$id}", ['expires_at' => now()->addMonth()->toIso8601String()])->assertOk();
        $this->assertSame('Please pay the balance.', Notice::query()->whereKey($id)->value('body'));
    }

    public function test_archiving_keeps_the_notice_for_administrators_and_hides_it_from_the_student(): void
    {
        $student = $this->makeUser('student');
        $active = $this->place($student, ['title' => 'Active one']);
        $resolved = $this->place($student, ['title' => 'Resolved one']);
        $this->action($resolved, 'resolve')->assertOk();

        $this->action($active, 'archive', ['reason' => 'Not needed'])->assertOk()->assertJsonPath('data.status', 'archived');
        $this->action($resolved, 'archive')->assertOk()->assertJsonPath('data.status', 'archived');

        $this->assertSame([], $this->active($student));
        $this->assertSame([], $this->resolvedFor($student));

        // Retained, not deleted: administrators can still find and read both.
        $this->assertSame(2, Notice::query()->where('status', 'archived')->count());
        $listed = $this->asAdmin()->getJson('/api/admin/notices?status=archived')->assertOk()->json('data.*.title');
        $this->assertEqualsCanonicalizing(['Active one', 'Resolved one'], $listed);
        $this->asAdmin()->getJson("/api/admin/notices/{$active}")->assertOk()->assertJsonPath('data.body', 'Please pay the balance.');
        $this->asAdmin()->deleteJson("/api/admin/notices/{$active}")->assertStatus(409);
        $this->assertSame(2, SecurityAuditLog::query()->where('event', 'notice.archived')->count());
    }

    public function test_the_admin_list_filters_by_state_and_by_student(): void
    {
        $ama = $this->makeUser('student');
        $kofi = $this->makeUser('student');
        $this->action($this->place($ama, ['title' => 'Ama resolved']), 'resolve')->assertOk();
        $this->place($ama, ['title' => 'Ama active']);
        $this->place($kofi, ['title' => 'Kofi active']);

        $titles = fn (string $query) => $this->asAdmin()->getJson("/api/admin/notices?{$query}")->assertOk()->json('data.*.title');

        $this->assertSame(['Ama resolved'], $titles('status=resolved'));
        $this->assertSame(['Ama resolved'], $titles('phase=resolved'));
        $this->assertEqualsCanonicalizing(['Ama active', 'Kofi active'], $titles('phase=live'));
        $this->assertEqualsCanonicalizing(['Ama resolved', 'Ama active'], $titles("student_id={$ama->id}"));
        $this->assertSame(['Ama active'], $titles("student_id={$ama->id}&phase=live"));
        $this->asAdmin()->getJson('/api/admin/notices?status=bogus')->assertStatus(422);
    }

    public function test_a_restricted_student_reads_active_and_resolved_notices(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $this->enrolment($student, $course, ['payment_deadline' => now()->subWeek()]);
        $this->action($this->place($student, ['title' => 'Older matter']), 'resolve')->assertOk();
        $this->place($student, ['title' => 'Why you are paused']);

        $this->withBearer($student)->getJson("/api/courses/{$course->id}/sessions")->assertForbidden();

        $this->assertSame(['Why you are paused'], $this->active($student));
        $this->assertSame(['Older matter'], array_column($this->resolvedFor($student), 'title'));
    }

    public function test_the_student_endpoint_takes_only_two_states_and_never_shows_another_students_history(): void
    {
        $student = $this->makeUser('student');
        $other = $this->makeUser('student');
        $this->action($this->place($other, ['title' => 'Theirs']), 'resolve')->assertOk();

        $this->withBearer($student)->getJson('/api/student/notices?state=archived')->assertStatus(422);
        $this->withBearer($student)->getJson("/api/student/notices?state=resolved&user_id={$other->id}")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_only_administrators_can_resolve(): void
    {
        $student = $this->makeUser('student');
        $id = $this->place($student);

        $this->asGuest()->postJson("/api/admin/notices/{$id}/resolve")->assertUnauthorized();
        foreach (['student', 'instructor'] as $role) {
            $this->withBearer($this->makeUser($role))->postJson("/api/admin/notices/{$id}/resolve")->assertForbidden();
        }

        $this->assertSame('published', Notice::query()->whereKey($id)->value('status'));
        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'notice.resolved')->count());
    }

    public function test_resolving_does_not_touch_the_account_or_its_enrolments(): void
    {
        $student = $this->makeUser('student');
        $enrolment = $this->enrolment($student, $this->priced());
        $id = $this->place($student);

        $this->action($id, 'resolve')->assertOk();

        $this->assertSame('active', $student->fresh()->status);
        $this->assertDatabaseHas('enrollments', ['student_id' => $student->id]);
        $this->assertNotNull($enrolment);
    }
}
