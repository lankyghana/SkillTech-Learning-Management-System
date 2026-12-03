<?php

namespace Tests\Feature\Admin;

use App\Models\Notice;
use App\Models\SecurityAuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class NoticeManagementTest extends AdminTestCase
{
    private function body(array $overrides = []): array
    {
        return array_merge(['title' => 'Class moved', 'body' => 'Monday class is moved to Tuesday.', 'audience' => 'all_students'], $overrides);
    }

    private function make(array $overrides = []): string
    {
        return $this->asAdmin()->postJson('/api/admin/notices', $this->body($overrides))->assertCreated()->json('data.id');
    }

    private function live(array $overrides = []): string
    {
        $id = $this->make($overrides);
        $this->asAdmin()->postJson("/api/admin/notices/{$id}/publish")->assertOk();

        return $id;
    }

    // ---- Authorisation ------------------------------------------------------------------

    public function test_only_administrators_can_use_the_notice_endpoints(): void
    {
        $id = $this->make();

        foreach ([null, $this->makeUser('student'), $this->makeUser('instructor')] as $user) {
            $client = $user ? $this->withBearer($user) : $this->asGuest();
            $expected = $user ? 403 : 401;

            $client->getJson('/api/admin/notices')->assertStatus($expected);
            $client->getJson("/api/admin/notices/{$id}")->assertStatus($expected);
            $client->postJson('/api/admin/notices', $this->body())->assertStatus($expected);
            $client->putJson("/api/admin/notices/{$id}", ['title' => 'Hijacked'])->assertStatus($expected);
            $client->postJson("/api/admin/notices/{$id}/publish")->assertStatus($expected);
            $client->postJson("/api/admin/notices/{$id}/unpublish")->assertStatus($expected);
            $client->postJson("/api/admin/notices/{$id}/archive")->assertStatus($expected);
            $client->deleteJson("/api/admin/notices/{$id}")->assertStatus($expected);
        }

        $notice = DB::table('notices')->where('id', $id)->first();
        $this->assertSame('draft', $notice->status);
        $this->assertSame('Class moved', $notice->title);
    }

    // ---- Creating -----------------------------------------------------------------------

    public function test_a_notice_is_created_as_a_draft_with_the_author_and_an_audit_record(): void
    {
        $this->asAdmin()->postJson('/api/admin/notices', $this->body())->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.phase', 'draft')
            ->assertJsonPath('data.category', 'informational')
            ->assertJsonPath('data.audience', 'all_students')
            ->assertJsonPath('data.created_by.id', $this->admin->id)
            ->assertJsonPath('data.protected', false);

        $log = SecurityAuditLog::query()->where('event', 'notice.created')->firstOrFail();
        $this->assertSame($this->admin->id, $log->actor_id);
    }

    public function test_audiences_need_the_right_target_and_drop_the_wrong_one(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();

        $this->asAdmin()->postJson('/api/admin/notices', $this->body(['audience' => 'student']))->assertStatus(422)->assertJsonValidationErrors('user_id');
        $this->asAdmin()->postJson('/api/admin/notices', $this->body(['audience' => 'student', 'user_id' => 999999]))->assertStatus(422)->assertJsonValidationErrors('user_id');
        $this->asAdmin()->postJson('/api/admin/notices', $this->body(['audience' => 'student', 'user_id' => $this->makeUser('instructor')->id]))->assertStatus(422)->assertJsonValidationErrors('user_id');
        $this->asAdmin()->postJson('/api/admin/notices', $this->body(['audience' => 'course']))->assertStatus(422)->assertJsonValidationErrors('course_id');
        $this->asAdmin()->postJson('/api/admin/notices', $this->body(['audience' => 'course', 'course_id' => (string) Str::uuid()]))->assertStatus(422)->assertJsonValidationErrors('course_id');

        $this->asAdmin()->postJson('/api/admin/notices', $this->body(['audience' => 'student', 'user_id' => $student->id]))->assertCreated()->assertJsonPath('data.student.id', $student->id);
        $this->asAdmin()->postJson('/api/admin/notices', $this->body(['audience' => 'course', 'course_id' => (string) $course->id]))->assertCreated()->assertJsonPath('data.course.id', (string) $course->id);
        // A target that does not belong to the audience is dropped, not stored.
        $this->asAdmin()->postJson('/api/admin/notices', $this->body(['audience' => 'all_students', 'user_id' => $student->id, 'course_id' => (string) $course->id]))
            ->assertCreated()->assertJsonPath('data.student', null)->assertJsonPath('data.course', null);

        $this->assertSame(3, DB::table('notices')->count());
    }

    public function test_validation_and_fields_the_client_cannot_set(): void
    {
        $this->asAdmin()->postJson('/api/admin/notices', [])->assertStatus(422)->assertJsonValidationErrors(['title', 'body', 'audience']);
        $this->asAdmin()->postJson('/api/admin/notices', $this->body(['audience' => 'everyone']))->assertStatus(422);
        $this->asAdmin()->postJson('/api/admin/notices', $this->body(['category' => 'rumour']))->assertStatus(422);
        $this->asAdmin()->postJson('/api/admin/notices', $this->body(['title' => 'x']))->assertStatus(422);
        $this->asAdmin()->postJson('/api/admin/notices', $this->body(['body' => str_repeat('a', 5001)]))->assertStatus(422);

        foreach (['status' => 'published', 'published_at' => now()->toDateTimeString(), 'unpublished_at' => now()->toDateTimeString(), 'created_by' => 1] as $field => $value) {
            $this->asAdmin()->postJson('/api/admin/notices', $this->body([$field => $value]))->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->assertSame(0, DB::table('notices')->count());
    }

    public function test_the_schedule_is_checked(): void
    {
        $this->asAdmin()->postJson('/api/admin/notices', $this->body(['expires_at' => now()->subDay()->toIso8601String()]))->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->asAdmin()->postJson('/api/admin/notices', $this->body([
            'publish_at' => now()->addDays(5)->toIso8601String(), 'expires_at' => now()->addDays(2)->toIso8601String(),
        ]))->assertStatus(422)->assertJsonValidationErrors('expires_at');
        $this->asAdmin()->postJson('/api/admin/notices', $this->body(['publish_at' => 'not a date']))->assertStatus(422);

        $this->asAdmin()->postJson('/api/admin/notices', $this->body([
            'publish_at' => now()->addDay()->toIso8601String(), 'expires_at' => now()->addDays(3)->toIso8601String(),
        ]))->assertCreated();
    }

    // ---- Reading ------------------------------------------------------------------------

    public function test_listing_filters_searches_and_paginates(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $this->make(['title' => 'Draft about fees', 'category' => 'payment']);
        $this->live(['title' => 'Live timetable', 'audience' => 'course', 'course_id' => (string) $course->id, 'category' => 'academic']);
        $scheduled = $this->make(['title' => 'Scheduled one', 'audience' => 'student', 'user_id' => $student->id, 'publish_at' => now()->addDays(2)->toIso8601String()]);
        $this->asAdmin()->postJson("/api/admin/notices/{$scheduled}/publish")->assertOk();
        $archived = $this->make(['title' => 'Old']);
        $this->asAdmin()->postJson("/api/admin/notices/{$archived}/archive")->assertOk();
        $expired = $this->live(['title' => 'Expired one']);
        DB::table('notices')->where('id', $expired)->update(['expires_at' => now()->subHour()]);

        $count = fn (string $query) => $this->asAdmin()->getJson('/api/admin/notices?' . $query)->assertOk()->json('total');

        $this->assertSame(5, $count(''));
        $this->assertSame(1, $count('status=draft'));
        $this->assertSame(3, $count('status=published'));
        $this->assertSame(1, $count('phase=live'));
        $this->assertSame(1, $count('phase=scheduled'));
        $this->assertSame(1, $count('phase=expired'));
        $this->assertSame(1, $count('phase=archived'));
        $this->assertSame(1, $count('audience=course'));
        $this->assertSame(1, $count('category=payment'));
        $this->assertSame(1, $count("student_id={$student->id}"));
        $this->assertSame(1, $count("course_id={$course->id}"));
        $this->assertSame(1, $count('search=timetable'));
        $this->assertSame(5, $count('search=Monday%20class'), 'Search reads the body as well as the title.');
        $this->assertSame(0, $count('search=zzz'));
        $this->assertSame(0, $count('search=%25'));

        $this->asAdmin()->getJson('/api/admin/notices?per_page=2&sort=title&direction=asc')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('last_page', 3);
        foreach (['status=gone', 'phase=never', 'sort=body', 'audience=martians', 'per_page=0'] as $bad) {
            $this->asAdmin()->getJson('/api/admin/notices?' . $bad)->assertStatus(422);
        }
    }

    public function test_show_returns_the_notice_and_404s_for_unknown_ids(): void
    {
        $id = $this->make();

        $this->asAdmin()->getJson("/api/admin/notices/{$id}")->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.body', 'Monday class is moved to Tuesday.');
        $this->asAdmin()->getJson('/api/admin/notices/' . Str::uuid())->assertNotFound();
        $this->asAdmin()->getJson('/api/admin/notices/not-a-uuid')->assertNotFound();
    }

    // ---- Lifecycle ----------------------------------------------------------------------

    public function test_publish_unpublish_and_republish(): void
    {
        $id = $this->make();

        $this->asAdmin()->postJson("/api/admin/notices/{$id}/unpublish")->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');

        $this->asAdmin()->postJson("/api/admin/notices/{$id}/publish", ['reason' => 'Term start'])->assertOk()
            ->assertJsonPath('data.status', 'published')->assertJsonPath('data.phase', 'live')->assertJsonPath('data.protected', true);
        $this->asAdmin()->postJson("/api/admin/notices/{$id}/publish")->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');

        $firstPublished = DB::table('notices')->where('id', $id)->value('published_at');
        $this->asAdmin()->postJson("/api/admin/notices/{$id}/unpublish")->assertOk()->assertJsonPath('data.phase', 'unpublished');
        $this->assertNotNull(DB::table('notices')->where('id', $id)->value('unpublished_at'));

        $this->asAdmin()->postJson("/api/admin/notices/{$id}/publish")->assertOk()->assertJsonPath('data.phase', 'live');
        $this->assertSame($firstPublished, DB::table('notices')->where('id', $id)->value('published_at'), 'The first publication date is kept.');
        $this->assertNull(DB::table('notices')->where('id', $id)->value('unpublished_at'));

        $events = SecurityAuditLog::query()->where('target_id', $id)->orderBy('id')->pluck('event')->all();
        $this->assertSame(['notice.created', 'notice.published', 'notice.unpublished', 'notice.published'], $events);
        $this->assertSame('Term start', SecurityAuditLog::query()->where('event', 'notice.published')->orderBy('id')->first()->reason);
    }

    public function test_a_future_publish_date_is_scheduled_and_an_expired_one_cannot_be_published(): void
    {
        $scheduled = $this->make(['publish_at' => now()->addDays(3)->toIso8601String()]);
        $this->asAdmin()->postJson("/api/admin/notices/{$scheduled}/publish")->assertOk()->assertJsonPath('data.phase', 'scheduled');

        $lapsed = $this->make(['expires_at' => now()->addHour()->toIso8601String()]);
        DB::table('notices')->where('id', $lapsed)->update(['expires_at' => now()->subMinute()]);
        $this->asAdmin()->postJson("/api/admin/notices/{$lapsed}/publish")->assertStatus(422)->assertJsonPath('code', 'ALREADY_EXPIRED');
        $this->assertSame('draft', DB::table('notices')->where('id', $lapsed)->value('status'));
    }

    public function test_a_recipient_who_is_no_longer_a_student_blocks_publication(): void
    {
        $student = $this->makeUser('student');
        $id = $this->make(['audience' => 'student', 'user_id' => $student->id]);
        $student->forceFill(['role' => 'instructor'])->save();

        $this->asAdmin()->postJson("/api/admin/notices/{$id}/publish")->assertStatus(422)->assertJsonPath('code', 'RECIPIENT_NOT_A_STUDENT');
        $this->assertSame('draft', DB::table('notices')->where('id', $id)->value('status'));
    }

    public function test_archiving_works_from_any_state_once_and_freezes_the_notice(): void
    {
        $id = $this->live();

        $this->asAdmin()->postJson("/api/admin/notices/{$id}/archive")->assertOk()->assertJsonPath('data.phase', 'archived');
        $this->asAdmin()->postJson("/api/admin/notices/{$id}/archive")->assertStatus(409);
        $this->asAdmin()->postJson("/api/admin/notices/{$id}/publish")->assertStatus(409);
        $this->asAdmin()->putJson("/api/admin/notices/{$id}", ['expires_at' => now()->addDay()->toIso8601String()])->assertStatus(409)->assertJsonPath('code', 'PUBLICATION_ARCHIVED');
    }

    // ---- Editing ------------------------------------------------------------------------

    public function test_a_draft_can_be_edited_including_its_audience(): void
    {
        $student = $this->makeUser('student');
        $id = $this->make(['audience' => 'student', 'user_id' => $student->id]);

        $this->asAdmin()->putJson("/api/admin/notices/{$id}", ['title' => 'New title', 'audience' => 'all_students'])->assertOk()
            ->assertJsonPath('data.title', 'New title')->assertJsonPath('data.audience', 'all_students')->assertJsonPath('data.student', null);

        $log = SecurityAuditLog::query()->where('event', 'notice.updated')->firstOrFail();
        $this->assertSame('Class moved', $log->context['before']['title']);
        $this->assertSame('New title', $log->context['after']['title']);

        $this->asAdmin()->putJson("/api/admin/notices/{$id}", ['audience' => 'course'])->assertStatus(422)->assertJsonValidationErrors('course_id');
        $this->asAdmin()->putJson("/api/admin/notices/{$id}", ['status' => 'published'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->asAdmin()->putJson("/api/admin/notices/{$id}", ['expires_at' => now()->subDay()->toIso8601String()])->assertStatus(422);
        $this->asAdmin()->putJson('/api/admin/notices/' . Str::uuid(), ['title' => 'Nope'])->assertNotFound();
    }

    public function test_once_published_only_the_expiry_can_change(): void
    {
        $id = $this->live(['category' => 'payment']);

        $this->asAdmin()->putJson("/api/admin/notices/{$id}", ['body' => 'Rewritten history'])->assertStatus(409)
            ->assertJsonPath('code', 'PUBLICATION_PUBLISHED_IMMUTABLE')->assertJsonPath('rejected.0', 'body');
        $this->asAdmin()->putJson("/api/admin/notices/{$id}", ['title' => 'x2', 'expires_at' => now()->addWeek()->toIso8601String()])->assertStatus(409);
        $this->assertSame('Monday class is moved to Tuesday.', DB::table('notices')->where('id', $id)->value('body'));

        $this->asAdmin()->putJson("/api/admin/notices/{$id}", ['expires_at' => now()->addWeek()->toIso8601String()])->assertOk()->assertJsonPath('data.phase', 'live');
        // Even after unpublishing, the wording that people saw stays.
        $this->asAdmin()->postJson("/api/admin/notices/{$id}/unpublish")->assertOk();
        $this->asAdmin()->putJson("/api/admin/notices/{$id}", ['body' => 'Rewritten history'])->assertStatus(409);
    }

    public function test_a_scheduled_notice_can_be_corrected_until_it_goes_live(): void
    {
        $id = $this->make(['publish_at' => now()->addWeek()->toIso8601String()]);
        $this->asAdmin()->postJson("/api/admin/notices/{$id}/publish")->assertOk()->assertJsonPath('data.phase', 'scheduled');

        // Nobody has seen it yet: the typo can be fixed, and the schedule moved.
        $this->asAdmin()->putJson("/api/admin/notices/{$id}", ['title' => 'Class moved (fixed)', 'body' => 'Corrected text.', 'publish_at' => now()->addDays(10)->toIso8601String()])
            ->assertOk()->assertJsonPath('data.title', 'Class moved (fixed)')->assertJsonPath('data.phase', 'scheduled');

        // Once its start time has passed it has been seen and is kept.
        DB::table('notices')->where('id', $id)->update(['publish_at' => now()->subHour()]);
        $this->asAdmin()->putJson("/api/admin/notices/{$id}", ['body' => 'Rewritten history'])->assertStatus(409)->assertJsonPath('code', 'PUBLICATION_PUBLISHED_IMMUTABLE');
        $this->asAdmin()->deleteJson("/api/admin/notices/{$id}")->assertStatus(409)->assertJsonPath('reasons.0', 'previously_published');
    }

    public function test_a_scheduled_notice_can_be_deleted_before_it_goes_live(): void
    {
        $id = $this->make(['publish_at' => now()->addWeek()->toIso8601String()]);
        $this->asAdmin()->postJson("/api/admin/notices/{$id}/publish")->assertOk();

        $this->asAdmin()->deleteJson("/api/admin/notices/{$id}")->assertOk();

        $this->assertSame(0, DB::table('notices')->count());
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'notice.deleted')->where('target_id', $id)->count());
    }

    public function test_a_notice_unpublished_before_it_went_live_is_still_unseen_but_a_live_one_is_not(): void
    {
        $scheduled = $this->make(['publish_at' => now()->addWeek()->toIso8601String()]);
        $this->asAdmin()->postJson("/api/admin/notices/{$scheduled}/publish")->assertOk();
        $this->asAdmin()->postJson("/api/admin/notices/{$scheduled}/unpublish")->assertOk();
        $this->asAdmin()->putJson("/api/admin/notices/{$scheduled}", ['body' => 'Still correctable'])->assertOk();

        $live = $this->live();
        $this->asAdmin()->postJson("/api/admin/notices/{$live}/unpublish")->assertOk();
        $this->asAdmin()->putJson("/api/admin/notices/{$live}", ['body' => 'Rewritten history'])->assertStatus(409);
        $this->asAdmin()->deleteJson("/api/admin/notices/{$live}")->assertStatus(409);

        // A protected category is kept even while it has only been scheduled.
        $payment = $this->make(['category' => 'payment', 'publish_at' => now()->addWeek()->toIso8601String()]);
        $this->asAdmin()->deleteJson("/api/admin/notices/{$payment}")->assertStatus(409)->assertJsonPath('reasons.0', 'protected_category');
    }

    // ---- Deleting and protected records -------------------------------------------------

    public function test_only_an_unpublished_informational_draft_can_be_deleted(): void
    {
        $draft = $this->make();
        $this->asAdmin()->deleteJson("/api/admin/notices/{$draft}")->assertOk();
        $this->assertSame(0, DB::table('notices')->count());
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'notice.deleted')->where('target_id', $draft)->count());

        $published = $this->live();
        $this->asAdmin()->deleteJson("/api/admin/notices/{$published}")->assertStatus(409)
            ->assertJsonPath('code', 'NOTICE_PROTECTED')->assertJsonPath('reasons.0', 'previously_published');

        $payment = $this->make(['category' => 'payment']);
        $this->asAdmin()->deleteJson("/api/admin/notices/{$payment}")->assertStatus(409)->assertJsonPath('reasons.0', 'protected_category');
        $account = $this->make(['category' => 'account']);
        $this->asAdmin()->deleteJson("/api/admin/notices/{$account}")->assertStatus(409);

        // Unpublishing does not make it deletable: it was seen.
        $this->asAdmin()->postJson("/api/admin/notices/{$published}/unpublish")->assertOk();
        $this->asAdmin()->deleteJson("/api/admin/notices/{$published}")->assertStatus(409);
        // Archive is the way to retire a kept notice.
        $this->asAdmin()->postJson("/api/admin/notices/{$published}/archive")->assertOk();

        $this->assertSame(3, DB::table('notices')->count());
        $this->asAdmin()->deleteJson('/api/admin/notices/' . Str::uuid())->assertNotFound();
    }

    public function test_a_notice_blocks_deleting_its_student_or_course_with_a_clear_refusal(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $this->make(['audience' => 'student', 'user_id' => $student->id]);
        $this->make(['audience' => 'course', 'course_id' => (string) $course->id]);

        $this->asAdmin()->deleteJson("/api/users/{$student->id}")->assertStatus(409)
            ->assertJsonPath('code', 'USER_HAS_RECORDS')->assertJsonPath('records.notices', 1);
        $this->asAdmin()->deleteJson("/api/courses/{$course->id}")->assertStatus(409)
            ->assertJsonPath('code', 'COURSE_HAS_RECORDS')->assertJsonPath('records.notices', 1);

        $this->assertTrue(DB::table('users')->where('id', $student->id)->exists());
        $this->assertTrue(DB::table('courses')->where('id', $course->id)->exists());
    }

    public function test_a_plan_blocks_deleting_its_course_with_a_clear_refusal(): void
    {
        $course = $this->priced();
        $this->asAdmin()->postJson('/api/admin/installment-plans', [
            'course_id' => (string) $course->id, 'name' => 'Plan', 'items' => [
                ['amount_minor' => 50000, 'due_on' => now()->addDays(10)->toDateString()],
                ['amount_minor' => 50000, 'due_on' => now()->addDays(40)->toDateString()],
            ],
        ])->assertCreated();

        $this->asAdmin()->deleteJson("/api/courses/{$course->id}")->assertStatus(409)->assertJsonPath('records.installment_plans', 1);
    }

    public function test_notices_are_not_shown_through_any_student_endpoint_yet(): void
    {
        // Delivery to students is not part of this phase. This pins that a published notice does not leak
        // through the existing student dashboard by accident.
        $student = $this->makeUser('student');
        $this->live(['audience' => 'student', 'user_id' => $student->id, 'title' => 'Private to this student']);

        $this->withBearer($student)->getJson('/api/student/dashboard')->assertOk();
        $this->assertStringNotContainsString('Private to this student', $this->withBearer($student)->getJson('/api/student/dashboard')->getContent());
        $this->assertSame(1, Notice::query()->count());
    }
}
