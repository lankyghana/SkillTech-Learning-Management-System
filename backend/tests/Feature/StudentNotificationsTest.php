<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use App\Support\Notifications\NotificationType;
use App\Support\Notifications\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * What students are told (#60, STU-10): a new assignment or quiz in their course, a released
 * grade and announcements addressed to them. Each event reaches the right students and no one
 * else, the unread count is right and clears on read, nobody reads another student's
 * notifications, and a restricted student still gets payment notifications.
 */
class StudentNotificationsTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $instructor;

    private Course $course;

    private User $enrolled;

    private User $withdrawn;

    private User $elsewhere;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instructor = $this->makeUser('instructor');
        $this->course = $this->makeCourse($this->instructor);

        $this->enrolled = $this->makeUser();
        $this->makeEnrollment($this->enrolled, $this->course, ['status' => 'active']);

        $this->withdrawn = $this->makeUser();
        $this->makeEnrollment($this->withdrawn, $this->course, ['status' => 'withdrawn']);

        $this->elsewhere = $this->makeUser();
        $this->makeEnrollment($this->elsewhere, $this->makeCourse(), ['status' => 'active']);
    }

    /** @return list<string> the notification types a user can read */
    private function types(User $user): array
    {
        return array_column($this->withBearer($user)->getJson('/api/notifications')->assertOk()->json('data'), 'type');
    }

    private function unread(User $user): int
    {
        return $this->withBearer($user)->getJson('/api/notifications/unread-count')->assertOk()->json('data.unread');
    }

    private function publishableQuiz(): string
    {
        $quiz = $this->withBearer($this->instructor)
            ->postJson("/api/courses/{$this->course->id}/quizzes", ['title' => 'Week one quiz'])
            ->assertCreated()->json('data.id');
        $this->withBearer($this->instructor)->postJson("/api/quizzes/{$quiz}/questions", [
            'type' => 'multiple_choice', 'prompt' => 'Which tag makes a link?', 'marks' => 2,
            'options' => [['label' => '<a>', 'is_correct' => true], ['label' => '<p>']],
        ])->assertCreated();

        return $quiz;
    }

    public function test_publishing_a_quiz_tells_the_students_of_that_course_and_no_one_else(): void
    {
        $quiz = $this->publishableQuiz();
        $this->withBearer($this->instructor)->postJson("/api/quizzes/{$quiz}/publish")->assertOk();

        $this->withBearer($this->enrolled)->getJson('/api/notifications')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'quiz.published')
            ->assertJsonPath('data.0.title', 'New quiz: Week one quiz')
            ->assertJsonPath('data.0.link', "/dashboard/quizzes/{$quiz}")
            ->assertJsonPath('data.0.subject', ['type' => 'quiz', 'id' => $quiz]);

        $this->assertSame([], $this->types($this->withdrawn));
        $this->assertSame([], $this->types($this->elsewhere));
        $this->assertSame([], $this->types($this->instructor));
    }

    public function test_publishing_a_quiz_again_after_a_return_to_draft_does_not_repeat_it(): void
    {
        $quiz = $this->publishableQuiz();
        $this->withBearer($this->instructor)->postJson("/api/quizzes/{$quiz}/publish")->assertOk();
        $this->withBearer($this->instructor)->postJson("/api/quizzes/{$quiz}/unpublish")->assertOk();
        $this->withBearer($this->instructor)->postJson("/api/quizzes/{$quiz}/publish")->assertOk();

        $this->assertSame(['quiz.published'], $this->types($this->enrolled));
    }

    public function test_a_quiz_that_cannot_be_published_tells_no_one(): void
    {
        $quiz = $this->withBearer($this->instructor)
            ->postJson("/api/courses/{$this->course->id}/quizzes", ['title' => 'Empty quiz'])->assertCreated()->json('data.id');

        $this->withBearer($this->instructor)->postJson("/api/quizzes/{$quiz}/publish")->assertStatus(422);

        $this->assertSame([], $this->types($this->enrolled));
    }

    public function test_publishing_an_assignment_tells_the_students_of_that_course_and_no_one_else(): void
    {
        $assignment = $this->makeAssignment($this->course, $this->instructor, ['status' => 'draft', 'published_at' => null]);

        $this->withBearer($this->instructor)->postJson("/api/assignments/{$assignment->id}/publish")->assertOk();

        $this->assertSame(['assignment.published'], $this->types($this->enrolled));
        $this->assertSame([], $this->types($this->withdrawn));
        $this->assertSame([], $this->types($this->elsewhere));
    }

    public function test_the_unread_count_is_accurate_and_clears_on_read(): void
    {
        Notifier::send($this->enrolled, NotificationType::GradeReleased, 'Your grade is ready', 'Essay', link: '/dashboard/results');
        Notifier::send($this->enrolled, NotificationType::AnnouncementPublished, 'Term dates', link: '/dashboard');
        Notifier::send($this->enrolled, NotificationType::QuizPublished, 'New quiz: Week two', link: '/dashboard/quizzes');
        $this->assertSame(3, $this->unread($this->enrolled));

        $first = $this->withBearer($this->enrolled)->getJson('/api/notifications')->json('data.0.id');
        $this->withBearer($this->enrolled)->postJson("/api/notifications/{$first}/read")->assertOk();
        $this->assertSame(2, $this->unread($this->enrolled));

        $this->withBearer($this->enrolled)->postJson('/api/notifications/read-all')->assertOk();
        $this->assertSame(0, $this->unread($this->enrolled));
    }

    public function test_a_student_cannot_read_or_change_another_students_notifications(): void
    {
        Notifier::send($this->enrolled, NotificationType::GradeReleased, 'Your grade is ready', link: '/dashboard/results');
        $id = $this->withBearer($this->enrolled)->getJson('/api/notifications')->json('data.0.id');

        $this->assertSame([], $this->types($this->elsewhere));
        $this->assertSame(0, $this->unread($this->elsewhere));
        $this->withBearer($this->elsewhere)->postJson("/api/notifications/{$id}/read")->assertNotFound();
        $this->withBearer($this->elsewhere)->deleteJson("/api/notifications/{$id}")->assertNotFound();

        $this->assertSame(1, $this->unread($this->enrolled));
    }

    public function test_a_restricted_student_still_receives_and_reads_payment_notifications(): void
    {
        // Restricted for payment: the course is paused (manually and overdue), the account itself is
        // not suspended. A suspended account is locked out of everything, by design (#33).
        DB::table('enrollments')->where('student_id', $this->enrolled->id)
            ->update(['access_locked' => true, 'balance_due' => 300, 'payment_deadline' => now()->subWeek()]);
        $this->withBearer($this->enrolled)->getJson("/api/courses/{$this->course->id}/resources")->assertForbidden();

        Notifier::send($this->enrolled, NotificationType::PaymentOverdue, 'Installment 2 is overdue', 'GHS 300 is past its grace period.', link: '/dashboard/payments');
        Notifier::send($this->enrolled, NotificationType::PaymentDueSoon, 'Installment 3 is due soon', link: '/dashboard/payments');

        $this->assertEqualsCanonicalizing(['payment.overdue', 'payment.due_soon'], $this->types($this->enrolled));
        $this->assertSame(2, $this->unread($this->enrolled));
    }
}
