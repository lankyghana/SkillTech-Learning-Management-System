<?php

namespace Tests\Feature\Admin;

use App\Models\Course;
use App\Models\CourseSession;
use App\Models\SecurityAuditLog;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Scheduling live sessions: the administrator's list, create and update routes, the courses a
 * session can be scheduled for, and that the students of the course then see the session.
 */
class SessionManagementTest extends AdminTestCase
{
    private const LINK = 'https://meet.example.com/room-1';

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        // Started, so that paid students may open its content.
        $this->course = $this->priced(['title' => 'Data Analysis', 'start_date' => now()->subWeek()]);
    }

    private function enrolled(?Course $course = null, array $enrolment = []): User
    {
        $student = $this->makeUser('student');
        // Paid in full: unpaid students are kept out of course content, sessions included.
        $this->enrolment($student, $course ?? $this->course, $enrolment + ['payment_status' => 'paid', 'amount_paid' => 1000, 'balance_due' => 0]);

        return $student;
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'course_id' => (string) $this->course->id,
            'title' => 'Live Q&A',
            'meeting_link' => self::LINK,
            'scheduled_at' => now()->addDays(2)->toIso8601String(),
            'duration_minutes' => 90,
        ];
    }

    private function schedule(array $overrides = []): string
    {
        return $this->asAdmin()->postJson('/api/admin/sessions', $this->payload($overrides))->assertCreated()->json('data.id') ?? '';
    }

    /** A session written straight to the table, for states the API does not create. */
    private function plant(array $overrides = []): CourseSession
    {
        return CourseSession::query()->create($overrides + [
            'course_id' => (string) $this->course->id,
            'title' => 'Seeded',
            'meeting_link' => self::LINK,
            'scheduled_at' => now()->addDay(),
            'duration_minutes' => 60,
            'status' => CourseSession::SCHEDULED,
        ]);
    }

    private function notificationsFor(User $user): int
    {
        return DatabaseNotification::query()->where('notifiable_id', $user->id)->where('type', 'session.scheduled')->count();
    }

    // ---- Who may use it -----------------------------------------------------------------

    public static function routes(): array
    {
        return [
            'list' => ['GET', '/api/admin/sessions'],
            'courses' => ['GET', '/api/admin/session-courses'],
            'create' => ['POST', '/api/admin/sessions'],
            'update' => ['PUT', '/api/admin/sessions/00000000-0000-4000-8000-000000000000'],
        ];
    }

    #[DataProvider('routes')]
    public function test_only_administrators_may_use_the_session_routes(string $method, string $url): void
    {
        $this->asGuest()->json($method, $url)->assertUnauthorized();

        foreach (['student', 'instructor'] as $role) {
            $this->withBearer($this->makeUser($role))->json($method, $url, $this->payload())->assertForbidden();
        }
    }

    // ---- Courses available --------------------------------------------------------------

    public function test_only_published_courses_are_offered_and_in_title_order(): void
    {
        $this->priced(['title' => 'Accounting']);
        $this->priced(['title' => 'Draft Course', 'status' => 'draft', 'published' => false]);
        $this->priced(['title' => 'Old Course', 'status' => 'archived', 'published' => false]);

        $titles = collect($this->asAdmin()->getJson('/api/admin/session-courses')->assertOk()->json('data'))->pluck('title')->all();

        $this->assertSame(['Accounting', 'Data Analysis'], $titles);
    }

    // ---- Creating -----------------------------------------------------------------------

    public function test_an_administrator_schedules_a_session(): void
    {
        $when = now()->addDays(3)->startOfHour();

        $this->asAdmin()->postJson('/api/admin/sessions', $this->payload([
            'title' => '  Week 1 live  ', 'scheduled_at' => $when->toIso8601String(), 'description' => 'Bring questions.',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.title', 'Week 1 live')
            ->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.duration_minutes', 90)
            ->assertJsonPath('data.meeting_link', self::LINK)
            ->assertJsonPath('data.course.title', 'Data Analysis');

        $session = CourseSession::query()->firstOrFail();
        $this->assertTrue($session->scheduled_at->equalTo($when));
        $this->assertSame('Bring questions.', $session->description);
    }

    public function test_the_duration_defaults_to_an_hour(): void
    {
        $data = $this->payload();
        unset($data['duration_minutes']);

        $this->asAdmin()->postJson('/api/admin/sessions', $data)->assertCreated()->assertJsonPath('data.duration_minutes', 60);
    }

    public function test_the_time_is_stored_in_utc_whatever_offset_was_sent(): void
    {
        $this->asAdmin()->postJson('/api/admin/sessions', $this->payload(['scheduled_at' => '2031-03-04T10:00:00+02:00']))->assertCreated();

        $this->assertSame('2031-03-04 08:00:00', CourseSession::query()->firstOrFail()->getRawOriginal('scheduled_at'));
    }

    public static function badSessions(): array
    {
        return [
            'no course' => [['course_id' => null], 'course_id'],
            'no title' => [['title' => ''], 'title'],
            'one-letter title' => [['title' => 'A'], 'title'],
            'no link' => [['meeting_link' => ''], 'meeting_link'],
            'plain http link' => [['meeting_link' => 'http://meet.example.com/x'], 'meeting_link'],
            'javascript link' => [['meeting_link' => 'javascript:alert(1)'], 'meeting_link'],
            'not a link' => [['meeting_link' => 'join my room'], 'meeting_link'],
            'time in the past' => [['scheduled_at' => '2020-01-01T10:00:00Z'], 'scheduled_at'],
            'not a time' => [['scheduled_at' => 'tomorrow-ish'], 'scheduled_at'],
            'too short' => [['duration_minutes' => 5], 'duration_minutes'],
            'a whole day' => [['duration_minutes' => 1440], 'duration_minutes'],
            'a status of its own' => [['status' => 'completed'], 'status'],
        ];
    }

    #[DataProvider('badSessions')]
    public function test_a_bad_session_is_refused(array $change, string $field): void
    {
        $this->asAdmin()->postJson('/api/admin/sessions', $this->payload($change))
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('course_sessions', 0);
    }

    public function test_a_draft_or_unknown_course_is_refused(): void
    {
        $draft = $this->priced(['title' => 'Draft', 'status' => 'draft', 'published' => false]);

        $this->asAdmin()->postJson('/api/admin/sessions', $this->payload(['course_id' => (string) $draft->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('course_id');
        $this->asAdmin()->postJson('/api/admin/sessions', $this->payload(['course_id' => '11111111-1111-4111-8111-111111111111']))
            ->assertUnprocessable()->assertJsonValidationErrors('course_id');

        $this->assertDatabaseCount('course_sessions', 0);
    }

    public function test_scheduling_is_recorded_in_the_audit_log(): void
    {
        $id = $this->schedule();

        $entry = SecurityAuditLog::query()->where('event', 'session.created')->firstOrFail();
        $this->assertSame([$this->admin->id, $id], [$entry->actor_id, $entry->target_id]);
        $this->assertSame('Live Q&A', $entry->context['after']['title']);
    }

    // ---- Telling students ---------------------------------------------------------------

    public function test_students_of_the_course_are_told_and_nobody_else(): void
    {
        $enrolled = $this->enrolled();
        $withdrawn = $this->enrolled(null, ['status' => 'withdrawn']);
        $elsewhere = $this->enrolled($this->priced(['title' => 'Other Course']));
        $outsider = $this->makeUser('student');
        $instructor = $this->makeUser('instructor');

        $id = $this->schedule();

        $this->assertSame(1, $this->notificationsFor($enrolled));
        foreach ([$withdrawn, $elsewhere, $outsider, $instructor, $this->admin] as $other) {
            $this->assertSame(0, $this->notificationsFor($other));
        }

        // It opens the session, and says which course and when.
        $data = DatabaseNotification::query()->where('notifiable_id', $enrolled->id)->firstOrFail()->data;
        $this->assertSame('New live session: Live Q&A', $data['title']);
        $this->assertSame("/dashboard/courses/{$this->course->id}/session/{$id}", $data['link']);
        $this->assertStringContainsString('Data Analysis', (string) $data['body']);
        $this->assertStringNotContainsString(self::LINK, (string) json_encode($data), 'The link is for students inside the session page, not the inbox.');
    }

    // ---- Listing ------------------------------------------------------------------------

    public function test_upcoming_is_the_default_and_leaves_out_what_is_over(): void
    {
        $next = $this->plant(['title' => 'Next', 'scheduled_at' => now()->addDay()]);
        $later = $this->plant(['title' => 'Later', 'scheduled_at' => now()->addDays(5)]);
        $live = $this->plant(['title' => 'On now', 'status' => 'live', 'scheduled_at' => now()->subMinutes(20)]);
        $this->plant(['title' => 'Missed', 'scheduled_at' => now()->subDay()]);
        $this->plant(['title' => 'Done', 'status' => 'completed', 'scheduled_at' => now()->addHour()]);
        $this->plant(['title' => 'Off', 'status' => 'cancelled', 'scheduled_at' => now()->addHours(2)]);

        $listed = collect($this->asAdmin()->getJson('/api/admin/sessions')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$live->id, $next->id, $later->id], $listed);
    }

    public function test_past_is_everything_upcoming_is_not_and_newest_first(): void
    {
        $this->plant(['title' => 'Next']);
        $missed = $this->plant(['title' => 'Missed', 'scheduled_at' => now()->subDays(3)]);
        $done = $this->plant(['title' => 'Done', 'status' => 'completed', 'scheduled_at' => now()->subDay()]);
        $off = $this->plant(['title' => 'Off', 'status' => 'cancelled', 'scheduled_at' => now()->addDay()]);

        $listed = collect($this->asAdmin()->getJson('/api/admin/sessions?when=past')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$missed->id, $done->id, $off->id], $listed);
        $this->assertSame($missed->id, end($listed));
        $this->assertSame(4, count($this->asAdmin()->getJson('/api/admin/sessions?when=all')->json('data')));
    }

    public function test_the_list_can_be_narrowed_and_paged(): void
    {
        $other = $this->priced(['title' => 'Other']);
        $this->plant(['title' => 'A']);
        $this->plant(['title' => 'B']);
        $this->plant(['title' => 'C', 'course_id' => (string) $other->id]);

        $this->asAdmin()->getJson("/api/admin/sessions?course_id={$other->id}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'C');
        $this->asAdmin()->getJson('/api/admin/sessions?per_page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('total', 3)->assertJsonPath('last_page', 2);
        $this->asAdmin()->getJson('/api/admin/sessions?when=sometime')->assertUnprocessable()->assertJsonValidationErrors('when');
    }

    // ---- Updating -----------------------------------------------------------------------

    public function test_a_session_can_be_rescheduled_and_students_are_told(): void
    {
        $student = $this->enrolled();
        $id = $this->schedule();
        $moved = now()->addDays(9)->startOfMinute();

        $this->asAdmin()->putJson("/api/admin/sessions/{$id}", ['scheduled_at' => $moved->toIso8601String(), 'meeting_link' => 'https://meet.example.com/room-2'])
            ->assertOk()
            ->assertJsonPath('data.meeting_link', 'https://meet.example.com/room-2');

        $this->assertTrue(CourseSession::query()->findOrFail($id)->scheduled_at->equalTo($moved));
        $this->assertSame(2, $this->notificationsFor($student));
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $student->id, 'type' => 'session.scheduled']);

        $entry = SecurityAuditLog::query()->where('event', 'session.updated')->firstOrFail();
        $this->assertSame(self::LINK, $entry->context['before']['meeting_link']);
        $this->assertSame('https://meet.example.com/room-2', $entry->context['after']['meeting_link']);
    }

    public function test_cancelling_keeps_the_session_and_tells_students(): void
    {
        $student = $this->enrolled();
        $id = $this->schedule();

        $this->asAdmin()->putJson("/api/admin/sessions/{$id}", ['status' => 'cancelled'])->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('course_sessions', ['id' => $id, 'status' => 'cancelled']);
        $titles = DatabaseNotification::query()->where('notifiable_id', $student->id)->pluck('data')->pluck('title')->all();
        $this->assertContains('Session cancelled: Live Q&A', $titles);
    }

    public function test_changing_only_the_wording_does_not_notify_anyone(): void
    {
        $student = $this->enrolled();
        $id = $this->schedule();

        $this->asAdmin()->putJson("/api/admin/sessions/{$id}", ['title' => 'Live Q&A (renamed)', 'description' => 'New notes'])->assertOk()->assertJsonPath('data.title', 'Live Q&A (renamed)');

        $this->assertSame(1, $this->notificationsFor($student));
        $this->assertSame(1, SecurityAuditLog::query()->where('event', 'session.updated')->count());
    }

    public function test_marking_a_session_completed_notifies_nobody(): void
    {
        $student = $this->enrolled();
        $id = $this->schedule();

        $this->asAdmin()->putJson("/api/admin/sessions/{$id}", ['status' => 'completed'])->assertOk();

        $this->assertSame(1, $this->notificationsFor($student));
    }

    public function test_editing_an_already_cancelled_session_does_not_notify_again(): void
    {
        $student = $this->enrolled();
        $id = $this->schedule();
        $this->asAdmin()->putJson("/api/admin/sessions/{$id}", ['status' => 'cancelled'])->assertOk();
        $count = $this->notificationsFor($student);

        $this->asAdmin()->putJson("/api/admin/sessions/{$id}", ['scheduled_at' => now()->addDays(20)->toIso8601String()])->assertOk();

        $this->assertSame($count, $this->notificationsFor($student));
    }

    public function test_a_session_cannot_be_moved_to_a_time_that_has_passed(): void
    {
        $id = $this->schedule();
        $before = CourseSession::query()->findOrFail($id)->scheduled_at;

        $this->asAdmin()->putJson("/api/admin/sessions/{$id}", ['scheduled_at' => now()->subHour()->toIso8601String()])
            ->assertUnprocessable()->assertJsonValidationErrors('scheduled_at');

        $this->assertTrue(CourseSession::query()->findOrFail($id)->scheduled_at->equalTo($before));
    }

    public function test_an_update_that_changes_nothing_is_not_recorded(): void
    {
        $id = $this->schedule();
        $session = CourseSession::query()->findOrFail($id);

        $this->asAdmin()->putJson("/api/admin/sessions/{$id}", [
            'title' => $session->title, 'scheduled_at' => $session->scheduled_at->toIso8601String(),
        ])->assertOk();

        $this->assertSame(0, SecurityAuditLog::query()->where('event', 'session.updated')->count());
    }

    public function test_the_course_of_a_session_cannot_be_changed(): void
    {
        $id = $this->schedule();
        $other = $this->priced(['title' => 'Other']);

        $this->asAdmin()->putJson("/api/admin/sessions/{$id}", ['course_id' => (string) $other->id])
            ->assertUnprocessable()->assertJsonValidationErrors('course_id');

        $this->assertDatabaseHas('course_sessions', ['id' => $id, 'course_id' => (string) $this->course->id]);
    }

    public function test_an_update_is_validated_like_a_create(): void
    {
        $id = $this->schedule();

        foreach ([['meeting_link' => 'http://insecure.example.com'], ['duration_minutes' => 2], ['status' => 'postponed'], ['title' => '']] as $bad) {
            $this->asAdmin()->putJson("/api/admin/sessions/{$id}", $bad)->assertUnprocessable();
        }
    }

    public function test_an_unknown_session_is_not_found(): void
    {
        $this->asAdmin()->putJson('/api/admin/sessions/11111111-1111-4111-8111-111111111111', ['title' => 'Nope'])->assertNotFound();
        $this->asAdmin()->putJson('/api/admin/sessions/not-an-id', ['title' => 'Nope'])->assertNotFound();
    }

    public function test_there_is_no_route_that_deletes_a_session(): void
    {
        $id = $this->schedule();

        $this->asAdmin()->deleteJson("/api/admin/sessions/{$id}")->assertStatus(405);
        $this->assertDatabaseHas('course_sessions', ['id' => $id]);
    }

    // ---- What students see --------------------------------------------------------------

    public function test_a_scheduled_session_reaches_the_students_of_that_course(): void
    {
        $student = $this->enrolled();
        $when = now()->addDays(2)->startOfMinute();
        $id = $this->schedule(['scheduled_at' => $when->toIso8601String()]);

        // The dashboard's "next up" card, which links to the session page.
        $dashboard = $this->withBearer($student)->getJson('/api/student/dashboard')->assertOk()->json('sessions');
        $this->assertSame([$id], array_column($dashboard, 'id'));
        $this->assertSame((string) $this->course->id, $dashboard[0]['course_id']);
        // With an offset, so that a browser in any zone shows the right hour.
        $this->assertMatchesRegularExpression('/(Z|[+-]\d\d:\d\d)$/', $dashboard[0]['scheduled_at']);
        $this->assertTrue(Carbon::parse($dashboard[0]['scheduled_at'])->equalTo($when));

        // The course's session list, and the session itself, with the link to join.
        $this->withBearer($student)->getJson("/api/courses/{$this->course->id}/sessions")
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $id)->assertJsonPath('0.meeting_link', self::LINK)
            ->assertJsonPath('0.duration_minutes', 90)->assertJsonPath('0.status', 'scheduled');
        $shown = $this->withBearer($student)->getJson("/api/sessions/{$id}")->assertOk()->assertJsonPath('title', 'Live Q&A')->assertJsonPath('meeting_link', self::LINK)->json();
        $this->assertTrue(Carbon::parse($shown['scheduled_at'])->equalTo($when));
    }

    public function test_students_of_other_courses_do_not_see_it(): void
    {
        $id = $this->schedule();
        $outsider = $this->enrolled($this->priced(['title' => 'Other Course']));
        $withdrawn = $this->enrolled(null, ['status' => 'withdrawn']);

        foreach ([$outsider, $withdrawn] as $student) {
            $this->assertSame([], $this->withBearer($student)->getJson('/api/student/dashboard')->json('sessions'));
            $this->withBearer($student)->getJson("/api/courses/{$this->course->id}/sessions")->assertForbidden();
            $this->withBearer($student)->getJson("/api/sessions/{$id}")->assertForbidden();
        }
    }

    public function test_a_cancelled_session_leaves_the_dashboard_but_the_page_says_why(): void
    {
        $student = $this->enrolled();
        $id = $this->schedule();
        $this->asAdmin()->putJson("/api/admin/sessions/{$id}", ['status' => 'cancelled'])->assertOk();

        $this->assertSame([], $this->withBearer($student)->getJson('/api/student/dashboard')->json('sessions'));
        $this->withBearer($student)->getJson("/api/courses/{$this->course->id}/sessions")->assertOk()->assertJsonPath('0.status', 'cancelled');
        $this->withBearer($student)->getJson("/api/sessions/{$id}")->assertOk()->assertJsonPath('status', 'cancelled');
    }

    public function test_a_rescheduled_session_shows_its_new_time(): void
    {
        $student = $this->enrolled();
        $id = $this->schedule();
        $moved = now()->addDays(12)->startOfMinute();
        $this->asAdmin()->putJson("/api/admin/sessions/{$id}", ['scheduled_at' => $moved->toIso8601String()])->assertOk();

        $shown = $this->withBearer($student)->getJson("/api/sessions/{$id}")->assertOk()->json();
        $this->assertTrue(Carbon::parse($shown['scheduled_at'])->equalTo($moved));
    }

    public function test_the_dashboard_lists_the_soonest_first_and_skips_a_session_already_over(): void
    {
        $student = $this->enrolled();
        $this->plant(['title' => 'Over', 'scheduled_at' => now()->subDay()]);
        $later = $this->plant(['title' => 'Later', 'scheduled_at' => now()->addDays(4)]);
        $soon = $this->plant(['title' => 'Soon', 'scheduled_at' => now()->addDay()]);

        $ids = array_column($this->withBearer($student)->getJson('/api/student/dashboard')->json('sessions'), 'id');

        $this->assertSame([$soon->id, $later->id], $ids);
    }
}
