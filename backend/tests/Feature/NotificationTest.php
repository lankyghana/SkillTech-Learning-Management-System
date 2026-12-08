<?php

namespace Tests\Feature;

use App\Mail\PlatformNotificationMail;
use App\Models\User;
use App\Support\Notifications\NotificationType;
use App\Support\Notifications\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * The shared notification service (#7): one record, one set of endpoints for every role, and
 * nobody reaches anybody else's.
 */
class NotificationTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private function notify(User $user, string $title = 'Hello', NotificationType $type = NotificationType::AdminMessage): ?DatabaseNotification
    {
        return Notifier::create($user, $type, $title);
    }

    private function unread(User $user): int
    {
        return $this->withBearer($user)->getJson('/api/notifications/unread-count')->assertOk()->json('data.unread');
    }

    public function test_a_notification_created_server_side_is_listed_by_its_recipient_in_every_role(): void
    {
        foreach (['student', 'instructor', 'admin'] as $role) {
            $user = $this->makeUser($role);
            $course = $this->makeCourse();

            Notifier::send($user, NotificationType::AnnouncementPublished, 'Term dates', 'Classes start Monday.', $course, '/dashboard');

            $this->withBearer($user)->getJson('/api/notifications')->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.type', 'announcement.published')
                ->assertJsonPath('data.0.title', 'Term dates')
                ->assertJsonPath('data.0.body', 'Classes start Monday.')
                ->assertJsonPath('data.0.link', '/dashboard')
                ->assertJsonPath('data.0.subject', ['type' => 'course', 'id' => (string) $course->id])
                ->assertJsonPath('data.0.read_at', null)
                ->assertJsonPath('meta.next_cursor', null);
            $this->assertSame(1, $this->unread($user));
        }
    }

    public function test_a_recipient_cannot_see_or_change_another_accounts_notifications(): void
    {
        $owner = $this->makeUser();
        $theirs = $this->notify($owner);

        foreach (['student', 'instructor', 'admin'] as $role) {
            $other = $this->makeUser($role);

            $this->withBearer($other)->getJson('/api/notifications')->assertOk()->assertJsonCount(0, 'data');
            $this->assertSame(0, $this->unread($other));
            $this->withBearer($other)->postJson("/api/notifications/{$theirs->id}/read")->assertNotFound();
            $this->withBearer($other)->deleteJson("/api/notifications/{$theirs->id}")->assertNotFound();
            $this->withBearer($other)->postJson('/api/notifications/read-all')->assertOk()->assertJsonPath('data.updated', 0);
        }

        $this->assertNull($theirs->fresh()->read_at);
    }

    public function test_signed_out_requests_are_refused(): void
    {
        $this->getJson('/api/notifications')->assertUnauthorized();
        $this->getJson('/api/notifications/unread-count')->assertUnauthorized();
        $this->postJson('/api/notifications/read-all')->assertUnauthorized();
    }

    public function test_reading_one_reading_all_and_dismissing(): void
    {
        $user = $this->makeUser();
        $first = $this->notify($user, 'First');
        $second = $this->notify($user, 'Second');
        $this->assertSame(2, $this->unread($user));

        $this->travelTo('2026-12-08 09:00:00');
        $this->withBearer($user)->postJson("/api/notifications/{$first->id}/read")->assertOk()
            ->assertJsonPath('data.id', $first->id);
        $this->assertSame(1, $this->unread($user));

        // Reading it again keeps the first time.
        $this->travelTo('2026-12-08 11:00:00');
        $this->withBearer($user)->postJson("/api/notifications/{$first->id}/read")->assertOk();
        $this->assertSame('09:00', $first->fresh()->read_at->format('H:i'));

        $this->withBearer($user)->getJson('/api/notifications?unread=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second->id);

        $this->withBearer($user)->postJson('/api/notifications/read-all')->assertOk()->assertJsonPath('data.updated', 1);
        $this->assertSame(0, $this->unread($user));

        $this->withBearer($user)->deleteJson("/api/notifications/{$first->id}")->assertNoContent();
        $this->withBearer($user)->getJson('/api/notifications')->assertOk()->assertJsonCount(1, 'data');
        $this->assertDatabaseMissing('notifications', ['id' => $first->id]);
    }

    public function test_the_list_is_paged_newest_first_and_dismissing_does_not_skip_an_item(): void
    {
        $user = $this->makeUser();
        foreach (['One', 'Two', 'Three'] as $minute => $title) {
            $this->travelTo("2026-12-08 09:0{$minute}:00");
            $this->notify($user, $title);
        }

        $page = $this->withBearer($user)->getJson('/api/notifications?per_page=2')->assertOk();
        $this->assertSame(['Three', 'Two'], array_column($page->json('data'), 'title'));

        $this->withBearer($user)->deleteJson('/api/notifications/' . $page->json('data.0.id'))->assertNoContent();

        $this->withBearer($user)->getJson('/api/notifications?per_page=2&cursor=' . $page->json('meta.next_cursor'))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'One');

        $this->withBearer($user)->getJson('/api/notifications?cursor=' . base64_encode('{"x":1}'))
            ->assertUnprocessable();
    }

    public function test_a_type_never_reaches_a_role_outside_its_audience(): void
    {
        $student = $this->makeUser();
        $instructor = $this->makeUser('instructor');

        Notifier::send([$student, $instructor, $student], NotificationType::PaymentOverdue, 'Payment overdue');

        $this->assertSame(1, $this->unread($student));
        $this->assertSame(0, $this->unread($instructor));
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_an_account_that_changed_role_no_longer_reads_the_old_roles_notifications(): void
    {
        $admin = $this->makeUser('admin');
        $notification = $this->notify($admin, 'A payment needs review', NotificationType::PaymentReviewRequired);
        $this->assertSame(1, $this->unread($admin));

        $admin->forceFill(['role' => 'instructor'])->save();

        $this->assertSame(0, $this->unread($admin));
        $this->withBearer($admin)->getJson('/api/notifications')->assertOk()->assertJsonCount(0, 'data');
        $this->withBearer($admin)->postJson("/api/notifications/{$notification->id}/read")->assertNotFound();
    }

    public function test_nothing_is_stored_for_work_that_rolls_back(): void
    {
        $user = $this->makeUser();

        try {
            DB::transaction(function () use ($user) {
                Notifier::send($user, NotificationType::AdminMessage, 'Never happened');

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_a_failure_to_notify_does_not_undo_the_work_that_raised_it(): void
    {
        $user = $this->makeUser();
        DB::statement('DROP TABLE notifications');

        DB::transaction(function () use ($user) {
            $user->forceFill(['bio' => 'saved'])->save();
            Notifier::send($user, NotificationType::AdminMessage, 'Hello');
        });

        $this->assertSame('saved', $user->fresh()->bio);
    }

    public function test_a_link_must_stay_inside_the_application(): void
    {
        $user = $this->makeUser();

        foreach (['https://evil.example', '//evil.example', '/\\evil.example', 'javascript:alert(1)'] as $link) {
            try {
                Notifier::send($user, NotificationType::AdminMessage, 'Hello', link: $link);
                $this->fail("{$link} was accepted.");
            } catch (InvalidArgumentException) {
            }
        }

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_an_administrator_can_write_a_notification_to_one_account_and_it_is_audited(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser();

        $id = $this->withBearer($admin)->postJson('/api/admin/notifications', [
            'user_id' => $student->id, 'title' => 'Bring your laptop', 'link' => '/dashboard',
        ])->assertCreated()->assertJsonPath('data.type', 'admin.message')->json('data.id');

        $this->assertSame(1, $this->unread($student));
        $this->assertSame(0, $this->unread($admin));
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'notification.sent', 'actor_id' => $admin->id, 'target_id' => $id]);

        $this->withBearer($admin)->postJson('/api/admin/notifications', [
            'user_id' => $student->id, 'title' => 'Bad', 'link' => 'https://evil.example',
        ])->assertUnprocessable()->assertJsonValidationErrors('link');
    }

    public function test_only_administrators_can_create_notifications_over_the_api(): void
    {
        $student = $this->makeUser();

        foreach (['student', 'instructor'] as $role) {
            $this->withBearer($this->makeUser($role))
                ->postJson('/api/admin/notifications', ['user_id' => $student->id, 'title' => 'No'])
                ->assertForbidden();
        }

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_email_is_sent_only_when_it_is_switched_on(): void
    {
        Mail::fake();
        config(['app.frontend_url' => 'https://app.example.test/']);
        $user = $this->makeUser();

        $this->notify($user);
        Mail::assertNothingOutgoing();

        config(['notifications.mail.enabled' => true]);
        Notifier::send($user, NotificationType::GradeReleased, 'Your grade is ready', link: '/dashboard/assignments');

        Mail::assertQueued(PlatformNotificationMail::class, fn (PlatformNotificationMail $mail) => $mail->hasTo($user->email)
            && $mail->heading === 'Your grade is ready'
            && $mail->url === 'https://app.example.test/dashboard/assignments');
        $this->assertStringContainsString('Your grade is ready', (new PlatformNotificationMail('Your grade is ready', null, null))->render());

        $user->forceFill(['status' => 'suspended'])->save();
        Mail::fake();
        $this->notify($user);
        Mail::assertNothingOutgoing();
    }

    public function test_deleting_an_account_removes_its_notifications(): void
    {
        $admin = $this->makeUser('admin');
        $instructor = $this->makeUser('instructor');
        $this->notify($instructor);

        $this->withBearer($admin)->deleteJson("/api/users/{$instructor->id}")->assertOk();

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_every_notification_type_is_documented(): void
    {
        $docs = (string) file_get_contents(base_path('../docs/NOTIFICATIONS.md'));

        foreach (NotificationType::cases() as $type) {
            $this->assertStringContainsString("`{$type->value}`", $docs, "{$type->value} is not documented.");
        }
    }
}
