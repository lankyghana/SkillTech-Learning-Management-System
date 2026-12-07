<?php

namespace Tests\Feature\Admin;

use App\Models\SecurityAuditLog;
use App\Support\AuditTrail;
use Illuminate\Support\Facades\DB;

class AuditLogReaderTest extends AdminTestCase
{
    protected function tearDown(): void
    {
        // The schema check is cached for the process; do not leak a test's schema into the next test.
        AuditTrail::forgetSchemaCache();

        parent::tearDown();
    }

    private function entry(string $event): SecurityAuditLog
    {
        return SecurityAuditLog::query()->where('event', $event)->orderByDesc('id')->firstOrFail();
    }

    // ---- Authorisation and immutability -------------------------------------------------

    public function test_only_administrators_can_read_the_audit_trail(): void
    {
        AuditTrail::log('notice.created', $this->admin, 'notice', 'n1');
        $id = SecurityAuditLog::query()->value('id');

        foreach ([null, $this->makeUser('student'), $this->makeUser('instructor')] as $user) {
            $client = $user ? $this->withBearer($user) : $this->asGuest();
            $expected = $user ? 403 : 401;

            $client->getJson('/api/admin/audit-logs')->assertStatus($expected);
            $client->getJson("/api/admin/audit-logs/{$id}")->assertStatus($expected);
            $client->getJson('/api/admin/audit-logs/events')->assertStatus($expected);
        }
    }

    public function test_no_endpoint_can_write_change_or_remove_an_entry(): void
    {
        AuditTrail::log('notice.created', $this->admin, 'notice', 'n1');
        $id = SecurityAuditLog::query()->value('id');
        $before = DB::table('security_audit_logs')->get()->toArray();

        foreach (['/api/admin/audit-logs', "/api/admin/audit-logs/{$id}"] as $url) {
            foreach (['postJson', 'putJson', 'patchJson', 'deleteJson'] as $method) {
                $status = $this->asAdmin()->{$method}($url, ['event' => 'forged'])->status();
                $this->assertContains($status, [404, 405], "{$method} {$url} answered {$status}");
            }
        }

        $this->assertEquals($before, DB::table('security_audit_logs')->get()->toArray());
    }

    public function test_the_application_itself_refuses_to_change_or_delete_entries(): void
    {
        AuditTrail::log('notice.created', $this->admin, 'notice', 'n1');
        $entry = SecurityAuditLog::query()->firstOrFail();

        foreach ([
            fn () => $entry->update(['event' => 'edited']),
            fn () => $entry->delete(),
            fn () => SecurityAuditLog::query()->update(['event' => 'edited']),
            fn () => SecurityAuditLog::query()->delete(),
            fn () => SecurityAuditLog::query()->where('id', '>', 0)->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('An audit record was changed.');
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('notice.created', SecurityAuditLog::query()->value('event'));
    }

    // ---- Reading ------------------------------------------------------------------------

    public function test_listing_filters_search_sorts_and_paginates(): void
    {
        $student = $this->makeUser('student', ['email' => 'ama@example.com']);
        AuditTrail::log('notice.created', $this->admin, 'notice', 'n1', reason: 'Term start');
        AuditTrail::log('notice.published', $this->admin, 'notice', 'n1');
        AuditTrail::log('installment_plan.created', $this->admin, 'installment_plan', 'p1');
        AuditTrail::log('user.updated', $this->admin, 'user', $student->id, subject: $student);
        AuditTrail::log('console.task', null, 'system', null, source: 'console');
        SecurityAuditLog::query()->where('event', 'notice.created')->toBase()->update(['created_at' => now()->subDays(10)]);

        $count = fn (string $query) => $this->asAdmin()->getJson('/api/admin/audit-logs?' . $query)->assertOk()->json('total');

        $this->assertSame(5, $count(''));
        $this->assertSame(1, $count('event=notice.published'));
        $this->assertSame(2, $count('category=notice'));
        $this->assertSame(1, $count('category=installment_plan'), 'An underscore in a category is literal.');
        $this->assertSame(0, $count('category=installment'), 'A category is the whole part before the dot.');
        $this->assertSame(4, $count("actor_id={$this->admin->id}"));
        $this->assertSame(1, $count("subject_id={$student->id}"));
        $this->assertSame(2, $count('target_type=notice'));
        $this->assertSame(2, $count('target_id=n1'));
        $this->assertSame(1, $count('source=console'));
        $this->assertSame(1, $count('q=Term%20start'));
        $this->assertSame(1, $count('q=ama@example'));
        $this->assertSame(0, $count('q=%25'));
        $this->assertSame(1, $count('to=' . now()->subDays(5)->toDateString()));
        $this->assertSame(4, $count('from=' . now()->subDays(5)->toDateString()));

        $page = $this->asAdmin()->getJson('/api/admin/audit-logs?per_page=2&sort=event&direction=asc')->assertOk();
        $page->assertJsonPath('last_page', 3)->assertJsonCount(2, 'data');
        $this->assertSame(['console.task', 'installment_plan.created'], array_column($page->json('data'), 'event'));

        foreach (['source=web', 'sort=context', 'direction=up', 'per_page=101', 'category=Bad-Category', 'to=2020-01-01&from=2021-01-01'] as $bad) {
            $this->asAdmin()->getJson('/api/admin/audit-logs?' . $bad)->assertStatus(422);
        }
    }

    public function test_an_entry_shows_actor_target_reason_and_request_context(): void
    {
        AuditTrail::log('notice.created', $this->admin, 'notice', 'n1', before: ['status' => 'draft'], after: ['status' => 'published'], reason: 'Term start');

        $id = SecurityAuditLog::query()->value('id');
        $data = $this->asAdmin()->getJson("/api/admin/audit-logs/{$id}")->assertOk()->json('data');

        $this->assertSame('notice', $data['category']);
        $this->assertSame(['id' => $this->admin->id, 'email' => $this->admin->email], $data['actor']);
        $this->assertSame(['type' => 'notice', 'id' => 'n1'], $data['target']);
        $this->assertSame('Term start', $data['reason']);
        $this->assertSame('published', $data['context']['after']['status']);
        $this->assertSame('draft', $data['context']['before']['status']);
        $this->assertSame('api', $data['source']);
        $this->assertNotNull($data['created_at']);

        $this->asAdmin()->getJson('/api/admin/audit-logs/999999')->assertNotFound();
        $this->asAdmin()->getJson('/api/admin/audit-logs/not-a-number')->assertNotFound();
    }

    public function test_the_event_list_names_each_event_once(): void
    {
        AuditTrail::log('notice.created', $this->admin, 'notice', 'a');
        AuditTrail::log('notice.created', $this->admin, 'notice', 'b');
        AuditTrail::log('course.created', $this->admin, 'course', 'c');

        $this->asAdmin()->getJson('/api/admin/audit-logs/events')->assertOk()->assertExactJson(['data' => ['course.created', 'notice.created']]);
    }

    // ---- No secrets ---------------------------------------------------------------------

    public function test_credentials_are_redacted_when_written_and_never_returned(): void
    {
        AuditTrail::log('settings.updated', $this->admin, 'settings', 'x', after: [
            'platform_name' => 'SkillTech',
            'api_token' => 'tok-should-not-appear',
            'nested' => ['paystack_secret_key' => 'sk-should-not-appear', 'ok' => 'visible'],
        ], context: ['authorization' => 'Bearer should-not-appear', 'password' => 'hunter2-should-not-appear']);

        $stored = json_encode(SecurityAuditLog::query()->firstOrFail()->context);
        $body = $this->asAdmin()->getJson('/api/admin/audit-logs')->assertOk()->getContent();

        foreach (['should-not-appear', 'hunter2'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
            $this->assertStringNotContainsString($secret, $body);
        }
        $this->assertStringContainsString('SkillTech', $body);
        $this->assertStringContainsString('visible', $body);
    }

    // ---- What is recorded: users --------------------------------------------------------

    public function test_user_changes_are_recorded_with_before_and_after_and_no_password(): void
    {
        $created = $this->asAdmin()->postJson('/api/users', ['name' => 'Ama Mensah', 'email' => 'ama.new@example.com', 'password' => 'Original-Pass-1', 'role' => 'student'])->assertCreated()->json('id');

        $log = $this->entry('user.created');
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertSame((string) $created, $log->target_id);
        $this->assertSame('student', $log->context['after']['role']);

        $this->asAdmin()->putJson("/api/users/{$created}", ['name' => 'Ama M. Mensah', 'password' => 'Replacement-Pass-2'])->assertOk();
        $updated = $this->entry('user.updated');
        $this->assertSame('Ama Mensah', $updated->context['before']['name']);
        $this->assertSame('Ama M. Mensah', $updated->context['after']['name']);
        $this->assertTrue($updated->context['sign_in_changed']);
        $this->assertStringNotContainsString('Replacement-Pass-2', json_encode($updated->context));
        $this->assertStringNotContainsString('Original-Pass-1', json_encode($updated->context));
        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'like', 'admin.%')->count(), 'A student is not an administrator event.');

        $this->asAdmin()->putJson("/api/users/{$created}/role", ['role' => 'instructor'])->assertOk();
        $role = $this->entry('user.role_changed');
        $this->assertSame(['role' => 'student'], $role->context['before']);
        $this->assertSame(['role' => 'instructor'], $role->context['after']);

        $this->asAdmin()->postJson("/api/users/{$created}/deactivate", ['reason' => 'Test reason'])->assertOk();
        $this->assertSame('suspended', $this->entry('user.deactivated')->context['after']['status']);
        $this->asAdmin()->postJson("/api/users/{$created}/reactivate", ['reason' => 'Test reason'])->assertOk();
        $this->assertSame('suspended', $this->entry('user.reactivated')->context['before']['status']);

        $this->asAdmin()->deleteJson("/api/users/{$created}")->assertOk();
        $deleted = $this->entry('user.deleted');
        $this->assertSame('ama.new@example.com', $deleted->subject_email, 'The history keeps who it was about after the account is gone.');
        $this->assertSame('ama.new@example.com', $deleted->context['before']['email']);
    }

    public function test_an_update_that_changes_nothing_records_nothing(): void
    {
        $student = $this->makeUser('student', ['name' => 'Same Name']);

        $this->asAdmin()->putJson("/api/users/{$student->id}", ['name' => 'Same Name'])->assertOk();

        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'user.updated')->count());
    }

    public function test_a_refused_user_change_leaves_no_user_event(): void
    {
        $student = $this->makeUser('student');
        $this->asAdmin()->postJson('/api/users', ['name' => 'x', 'email' => $student->email, 'password' => 'Original-Pass-1', 'role' => 'student'])->assertStatus(422);
        $this->asAdmin()->deleteJson("/api/users/{$this->admin->id}")->assertStatus(400);

        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'like', 'user.%')->count());
    }

    // ---- What is recorded: courses ------------------------------------------------------

    public function test_course_changes_are_recorded(): void
    {
        $created = $this->asAdmin()->postJson('/api/courses', [
            'title' => 'Audited Course', 'description' => 'A long description that is not copied into the log.',
            'price_minor' => 150000, 'currency' => 'GHS', 'start_date' => now()->addMonth()->toDateString(),
        ])->assertCreated()->json('id');

        $log = $this->entry('course.created');
        $this->assertSame($created, $log->target_id);
        $this->assertSame('Audited Course', $log->context['after']['title']);
        $this->assertSame(150000, $log->context['after']['price_minor']);
        $this->assertStringNotContainsString('A long description', json_encode($log->context));

        $this->asAdmin()->putJson("/api/courses/{$created}", ['price_minor' => 200000, 'description' => 'Rewritten description text.'])->assertOk();
        $updated = $this->entry('course.updated');
        $this->assertSame(150000, $updated->context['before']['price_minor']);
        $this->assertSame(200000, $updated->context['after']['price_minor']);
        $this->assertContains('description', $updated->context['fields']);
        $this->assertStringNotContainsString('Rewritten description', json_encode($updated->context));

        // Saving the same values again is not a change.
        $this->asAdmin()->putJson("/api/courses/{$created}", ['price_minor' => 200000])->assertOk();
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'course.updated')->count());

        $this->asAdmin()->postJson("/api/admin/courses/{$created}/curriculum", ['modules' => [
            ['title' => 'Module 1', 'lessons' => [['title' => 'Lesson 1'], ['title' => 'Lesson 2']]],
            ['title' => 'Module 2'],
        ]])->assertOk();
        $curriculum = $this->entry('course.curriculum_replaced');
        $this->assertSame(['modules' => 2, 'lessons' => 2], $curriculum->context['after']);

        $this->asAdmin()->deleteJson("/api/courses/{$created}")->assertOk();
        $this->assertSame('Audited Course', $this->entry('course.deleted')->context['before']['title']);
    }

    public function test_a_course_changed_by_an_instructor_is_attributed_to_the_instructor(): void
    {
        $instructor = $this->makeUser('instructor');
        $course = $this->priced(['instructor_id' => $instructor->id]);

        $this->withBearer($instructor)->putJson("/api/courses/{$course->id}", ['title' => 'Instructor retitled'])->assertOk();

        $this->assertSame($instructor->id, $this->entry('course.updated')->actor_id);
    }

    // ---- Code deployed before migration 100007 ----------------------------------------------

    /** Puts the audit table back as it was before migration 100007, as on a server whose code was uploaded first. */
    private function withoutTargetColumns(): void
    {
        (require database_path('migrations/2026_12_01_100007_extend_security_audit_logs_table.php'))->down();
        AuditTrail::forgetSchemaCache();

        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('security_audit_logs', 'target_type'));
    }

    public function test_administrator_actions_still_succeed_and_are_recorded_before_the_audit_migration(): void
    {
        $this->withoutTargetColumns();
        $student = $this->makeUser('student');
        $course = $this->priced(['instructor_id' => $this->admin->id]);

        // Existing flows that now write audit entries inside their transaction.
        $this->asAdmin()->postJson("/api/users/{$student->id}/deactivate", ['reason' => 'Test reason'])->assertOk();
        $this->asAdmin()->putJson("/api/courses/{$course->id}", ['title' => 'Retitled before the migration'])->assertOk();

        $events = SecurityAuditLog::query()->orderBy('id')->pluck('event')->all();
        $this->assertContains('user.deactivated', $events);
        $this->assertContains('course.updated', $events);

        $entry = $this->entry('course.updated');
        $this->assertSame('course', $entry->context['target']['type']);
        $this->assertSame((string) $course->id, $entry->context['target']['id']);
        $this->assertSame('Retitled before the migration', $entry->context['after']['title']);
    }

    public function test_the_audit_reader_works_before_the_audit_migration_and_reads_the_kept_facts(): void
    {
        $this->withoutTargetColumns();
        AuditTrail::log('notice.created', $this->admin, 'notice', 'n1', reason: 'Term start');
        $id = SecurityAuditLog::query()->value('id');

        $data = $this->asAdmin()->getJson("/api/admin/audit-logs/{$id}")->assertOk()->json('data');
        $this->assertSame(['type' => 'notice', 'id' => 'n1'], $data['target']);
        $this->assertSame('Term start', $data['reason']);
        $this->assertArrayNotHasKey('target', $data['context'] ?? []);
        $this->assertArrayNotHasKey('reason', $data['context'] ?? []);

        $this->asAdmin()->getJson('/api/admin/audit-logs?category=notice&q=notice')->assertOk()->assertJsonPath('total', 1);

        // A filter that cannot be answered is refused, not ignored (ignoring it would return every row).
        $this->asAdmin()->getJson('/api/admin/audit-logs?target_type=notice')->assertStatus(409)->assertJsonPath('code', 'AUDIT_TARGET_UNAVAILABLE');
        $this->asAdmin()->getJson('/api/admin/audit-logs?target_id=n1')->assertStatus(409)->assertJsonPath('code', 'AUDIT_TARGET_UNAVAILABLE');
    }

    public function test_entries_written_with_the_columns_are_unchanged_by_the_fallback(): void
    {
        AuditTrail::log('notice.created', $this->admin, 'notice', 'n1', reason: 'Term start');

        $entry = SecurityAuditLog::query()->firstOrFail();
        $this->assertSame('notice', $entry->target_type);
        $this->assertSame('n1', $entry->target_id);
        $this->assertSame('Term start', $entry->reason);
        $this->assertArrayNotHasKey('target', $entry->context);
        $this->assertArrayNotHasKey('reason', $entry->context);
    }

    // ---- Redaction of free text -------------------------------------------------------------

    public function test_a_reason_is_redacted_but_keeps_the_rest_of_the_explanation(): void
    {
        AuditTrail::log('payment.reverified', $this->admin, 'payment', 'p1', reason: 'Checked with key sk_live_abc123XYZ and password: hunter2 on the dashboard');
        AuditTrail::log('payment.reverified', $this->admin, 'payment', 'p2', reason: 'Bearer abcdef123456 was pasted, token = 99aa, api key: zzz, the password was reset by the admin');
        AuditTrail::log('payment.reverified', $this->admin, 'payment', 'p3', reason: 'Student confirmed the transfer by phone');

        $reasons = SecurityAuditLog::query()->orderBy('id')->pluck('reason')->all();

        $this->assertSame('Checked with key [redacted] and [redacted] on the dashboard', $reasons[0]);
        $this->assertStringNotContainsString('hunter2', $reasons[0]);
        $this->assertStringNotContainsString('abcdef123456', $reasons[1]);
        $this->assertStringNotContainsString('99aa', $reasons[1]);
        $this->assertStringNotContainsString('zzz', $reasons[1]);
        $this->assertStringContainsString('the password was reset by the admin', $reasons[1], 'A mention of a password is not a secret.');
        $this->assertSame('Student confirmed the transfer by phone', $reasons[2]);

        $shown = $this->asAdmin()->getJson('/api/admin/audit-logs?per_page=100')->assertOk()->json('data');
        $this->assertStringNotContainsString('sk_live', json_encode($shown));
    }

    public function test_a_reason_given_through_the_api_is_redacted_before_it_is_stored(): void
    {
        $student = $this->makeUser('student');
        $course = $this->priced();
        $this->enrolment($student, $course);
        $payment = $this->makePayment($student, $course, ['status' => 'pending']);
        $this->fakeVerify('abandoned', 100000);

        $this->asAdmin()->postJson("/api/admin/payments/{$payment->id}/reverify", ['reason' => 'Used sk_test_secret99 to look it up'])->assertOk();

        $this->assertSame('Used [redacted] to look it up', $this->entry('payment.reverify_requested')->reason);
        $this->assertSame('Used [redacted] to look it up', $this->entry('payment.reverified')->reason);
    }

    public function test_the_modules_of_this_phase_all_appear_in_one_history(): void
    {
        $course = $this->priced();
        $this->asAdmin()->postJson('/api/admin/notices', ['title' => 'Hello', 'body' => 'World', 'audience' => 'all_students'])->assertCreated();
        $this->asAdmin()->postJson('/api/admin/announcements', ['title' => 'Hello', 'content' => 'World', 'audience' => 'platform'])->assertCreated();
        $this->asAdmin()->postJson('/api/enrollments', ['student_id' => $this->makeUser('student')->id, 'course_id' => (string) $course->id, 'reason' => 'Walk-in'])->assertCreated();

        $categories = collect($this->asAdmin()->getJson('/api/admin/audit-logs?per_page=100')->json('data'))->pluck('category')->unique()->sort()->values()->all();

        $this->assertSame(['announcement', 'enrollment', 'notice'], $categories);
    }
}
