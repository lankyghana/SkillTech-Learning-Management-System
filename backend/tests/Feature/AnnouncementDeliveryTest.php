<?php

namespace Tests\Feature;

use App\Models\Cohort;
use App\Models\SecurityAuditLog;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Admin\AdminTestCase;

/** #40: who an announcement reaches, what they see, and what editing and withdrawing change. */
class AnnouncementDeliveryTest extends AdminTestCase
{
    private function student(array $overrides = []): User
    {
        return $this->makeUser('student', array_merge(['status' => 'active', 'has_active_enrollment' => true], $overrides));
    }

    private function cohort(string $code = 'JAN', string $status = 'active'): Cohort
    {
        return Cohort::create(['code' => $code, 'name' => "Cohort {$code}", 'starts_on' => now()->toDateString(), 'status' => $status]);
    }

    private function member(Cohort $cohort, array $enrolment = [], array $user = []): User
    {
        $student = $this->student($user);
        $this->enrolment($student, $this->priced(), array_merge(['cohort_id' => $cohort->id], $enrolment));

        return $student;
    }

    private function draft(array $overrides = []): string
    {
        return $this->asAdmin()->postJson('/api/admin/announcements', array_merge(
            ['title' => 'Holiday', 'content' => 'Closed on Friday.', 'audience' => 'platform'], $overrides,
        ))->assertCreated()->json('data.id');
    }

    private function act(string $id, string $action): void
    {
        $this->asAdmin()->postJson("/api/admin/announcements/{$id}/{$action}")->assertOk();
    }

    private function published(array $overrides = []): string
    {
        $id = $this->draft($overrides);
        $this->act($id, 'publish');

        return $id;
    }

    /** @return list<int> the accounts holding a notification about this announcement */
    private function notified(string $id): array
    {
        return DB::table('notifications')->where('data->subject->id', $id)->pluck('notifiable_id')
            ->map(fn ($value) => (int) $value)->sort()->values()->all();
    }

    private function assertReaches(string $id, User ...$users): void
    {
        $this->assertSame(collect($users)->pluck('id')->sort()->values()->all(), $this->notified($id));
    }

    /** @return list<string> */
    private function dashboard(User $student): array
    {
        return array_column($this->withBearer($student)->getJson('/api/student/announcements')->assertOk()->json('data'), 'title');
    }

    public function test_a_platform_announcement_reaches_every_active_user_and_nobody_else(): void
    {
        $student = $this->student();
        $instructor = $this->makeUser('instructor');
        $this->student(['status' => 'suspended']);
        $this->student(['status' => 'pending', 'has_active_enrollment' => false]);
        $this->makeUser('instructor', ['status' => 'suspended']);

        $id = $this->published();

        $this->assertReaches($id, $this->admin, $student, $instructor);
        $this->assertSame(['Holiday'], $this->dashboard($student));
        $this->withBearer($student)->getJson('/api/notifications')->assertOk()
            ->assertJsonPath('data.0.type', 'announcement.published')
            ->assertJsonPath('data.0.body', 'Closed on Friday.')
            ->assertJsonPath('data.0.link', '/dashboard');
        $this->withBearer($instructor)->getJson('/api/notifications')->assertOk()->assertJsonPath('data.0.link', null);
    }

    public function test_a_cohort_announcement_reaches_only_members_of_that_cohort(): void
    {
        $january = $this->cohort('JAN');
        $march = $this->cohort('MAR');
        $active = $this->member($january);
        $finished = $this->member($january, ['status' => 'completed']);
        $withdrawn = $this->member($january, ['status' => 'withdrawn']);
        $this->member($january, [], ['status' => 'suspended']);
        $elsewhere = $this->member($march);
        $this->makeUser('instructor');

        $id = $this->published(['audience' => 'cohort', 'cohort_id' => $january->id]);

        $this->assertReaches($id, $active, $finished);
        $this->assertSame(['Holiday'], $this->dashboard($active));
        $this->assertSame([], $this->dashboard($elsewhere));
        $this->assertSame([], $this->dashboard($withdrawn));
        $this->withBearer($active)->getJson('/api/student/announcements')
            ->assertJsonPath('data.0.audience', 'cohort')->assertJsonPath('data.0.audience_name', 'Cohort JAN');
    }

    public function test_a_cohort_announcement_needs_a_cohort_that_is_not_archived(): void
    {
        $cohort = $this->cohort();
        $archived = $this->cohort('OLD', 'archived');
        $body = ['title' => 'Holiday', 'content' => 'Closed.', 'audience' => 'cohort'];

        foreach ([[], ['cohort_id' => (string) Str::uuid()], ['cohort_id' => $archived->id]] as $target) {
            $this->asAdmin()->postJson('/api/admin/announcements', $body + $target)->assertStatus(422)->assertJsonValidationErrors('cohort_id');
        }

        $id = $this->asAdmin()->postJson('/api/admin/announcements', $body + ['cohort_id' => $cohort->id])->assertCreated()
            ->assertJsonPath('data.cohort.name', 'Cohort JAN')->json('data.id');

        $this->asAdmin()->putJson("/api/admin/announcements/{$id}", ['audience' => 'platform'])->assertOk()->assertJsonPath('data.cohort', null);
    }

    public function test_course_and_role_audiences(): void
    {
        $instructor = $this->makeUser('instructor');
        $course = $this->makeCourse($instructor);
        $enrolled = $this->student();
        $this->enrolment($enrolled, $course);
        $other = $this->student();

        $this->assertReaches($this->published(['audience' => 'course', 'course_id' => (string) $course->id]), $enrolled, $instructor);
        $this->assertReaches($this->published(['audience' => 'students']), $enrolled, $other);
        $this->assertReaches($this->published(['audience' => 'instructors']), $instructor);
        $this->assertCount(2, $this->dashboard($enrolled));
        $this->assertCount(1, $this->dashboard($other));
    }

    public function test_drafts_and_expired_announcements_are_not_on_the_dashboard(): void
    {
        $student = $this->student();
        $this->draft();
        $lapsed = $this->published(['expires_at' => now()->addHour()->toIso8601String()]);

        $this->assertSame(['Holiday'], $this->dashboard($student));
        $this->travel(2)->hours();
        $this->assertSame([], $this->dashboard($student));
        $this->assertNotEmpty($this->notified($lapsed), 'Expiry is not a withdrawal.');
    }

    public function test_a_scheduled_announcement_is_delivered_once_when_it_goes_live(): void
    {
        $student = $this->student();
        $id = $this->published(['audience' => 'students', 'publish_at' => now()->addDay()->toIso8601String()]);

        $this->artisan('announcements:deliver')->assertSuccessful();
        $this->assertSame([], $this->notified($id));
        $this->assertSame([], $this->dashboard($student));

        $this->travel(2)->days();
        $this->artisan('announcements:deliver')->assertSuccessful();
        $this->assertReaches($id, $student);

        // Dismissed stays dismissed.
        DB::table('notifications')->delete();
        $this->artisan('announcements:deliver')->assertSuccessful();
        $this->assertSame([], $this->notified($id));
    }

    public function test_editing_a_published_announcement_updates_what_recipients_see(): void
    {
        $student = $this->student();
        $dismisser = $this->student();
        $id = $this->published(['audience' => 'students']);
        DB::table('notifications')->where('notifiable_id', $dismisser->id)->delete();
        DB::table('notifications')->update(['read_at' => now()]);

        $this->asAdmin()->putJson("/api/admin/announcements/{$id}", ['title' => 'Holiday moved', 'content' => 'Closed on Monday.'])->assertOk();

        $this->assertSame(['Holiday moved'], $this->dashboard($student));
        $this->withBearer($student)->getJson('/api/notifications')->assertOk()
            ->assertJsonPath('data.0.title', 'Holiday moved')
            ->assertJsonPath('data.0.body', 'Closed on Monday.')
            ->assertJsonPath('data.0.subject.id', $id)
            ->assertJsonPath('data.0.link', '/dashboard');
        $this->assertReaches($id, $student);
        $this->assertNotNull(DB::table('notifications')->value('read_at'));

        $entry = SecurityAuditLog::query()->where('event', 'announcement.updated')->sole();
        $this->assertSame('Closed on Friday.', $entry->context['before']['content']);
        $this->assertSame('Closed on Monday.', $entry->context['after']['content']);

        // Who it went to and when it began are history.
        $this->asAdmin()->putJson("/api/admin/announcements/{$id}", ['audience' => 'platform'])
            ->assertStatus(409)->assertJsonPath('code', 'PUBLICATION_PUBLISHED_IMMUTABLE');
    }

    public function test_withdrawing_removes_it_and_publishing_again_delivers_it_afresh(): void
    {
        $student = $this->student();
        $other = $this->published(['title' => 'Stays', 'audience' => 'students']);
        $id = $this->published(['audience' => 'students']);

        $this->act($id, 'unpublish');
        $this->assertSame(['Stays'], $this->dashboard($student));
        $this->assertSame([], $this->notified($id));
        $this->assertReaches($other, $student);

        $this->act($id, 'publish');
        $this->assertReaches($id, $student);

        $this->act($id, 'archive');
        $this->assertSame(['Stays'], $this->dashboard($student));
        $this->assertSame([], $this->notified($id));
    }

    public function test_a_failed_delivery_does_not_undo_the_publication_and_is_retried(): void
    {
        $student = $this->student();
        $id = $this->draft(['audience' => 'students']);

        DatabaseNotification::creating(fn () => throw new RuntimeException('down'));
        $this->act($id, 'publish');
        $this->assertSame('published', DB::table('announcements')->where('id', $id)->value('status'));
        $this->assertSame([], $this->notified($id));

        DatabaseNotification::flushEventListeners();
        $this->artisan('announcements:deliver')->assertSuccessful();
        $this->assertReaches($id, $student);
    }

    public function test_the_dashboard_feed_is_for_students_only(): void
    {
        $this->asGuest()->getJson('/api/student/announcements')->assertUnauthorized();
        $this->asAdmin()->getJson('/api/student/announcements')->assertForbidden();
        $this->withBearer($this->makeUser('instructor'))->getJson('/api/student/announcements')->assertForbidden();
    }
}
