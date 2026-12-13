<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseInstructor;
use App\Models\Quiz;
use App\Models\QuizQuestion;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

/**
 * What instructors are told about their courses (#76): the right people, only for courses they
 * teach, one notification per thing rather than one per student, and an accurate unread count.
 */
class InstructorNotificationTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    private User $instructor;

    private User $assistant;

    private User $outsider;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->configurePaystack();
        Setting::setValue('platform_currency', 'GHS');

        $this->instructor = $this->makeUser('instructor');
        $this->assistant = $this->makeUser('instructor');
        $this->outsider = $this->makeUser('instructor');
        $this->course = $this->makeCourse($this->instructor, ['price' => 1000, 'price_minor' => 100000]);
        CourseInstructor::query()->create(['course_id' => $this->course->id, 'instructor_id' => $this->assistant->id, 'starts_on' => now()->subDay()->toDateString()]);
    }

    private function student(): User
    {
        $student = $this->makeUser();
        $this->makeEnrollment($student, $this->course, ['status' => 'active']);

        return $student;
    }

    private function submitWork(User $student, string $assignment): void
    {
        $this->withBearer($student)->postJson("/api/student/assignments/{$assignment}/submissions", ['body' => 'My work'])->assertCreated();
    }

    private function inbox(User $user, string $type): Collection
    {
        return DB::table('notifications')->where('notifiable_id', $user->id)->where('type', $type)->get()
            ->map(fn ($row) => (object) ['id' => $row->id, 'read_at' => $row->read_at, 'data' => json_decode($row->data, true)]);
    }

    public function test_a_submission_notifies_the_courses_instructors_and_no_one_else(): void
    {
        $assignment = $this->makeAssignment($this->course, $this->instructor);
        $student = $this->student();
        $bystander = $this->student();

        $this->submitWork($student, (string) $assignment->id);

        foreach ([$this->instructor, $this->assistant] as $teacher) {
            $this->assertCount(1, $this->inbox($teacher, 'submission.received'));
        }
        $this->assertCount(0, $this->inbox($this->outsider, 'submission.received'));
        $this->assertSame(0, DB::table('notifications')->where('notifiable_id', $bystander->id)->count());
        $this->assertSame(0, DB::table('notifications')->where('notifiable_id', $student->id)->count());

        $note = $this->inbox($this->instructor, 'submission.received')->first();
        $this->assertSame('/instructor/assignments/' . $assignment->id, $note->data['link']);
        $this->assertSame((string) $this->course->id, $note->data['course_id']);
    }

    public function test_a_class_handing_in_together_is_one_notification_per_assignment(): void
    {
        $assignment = $this->makeAssignment($this->course, $this->instructor);
        $other = $this->makeAssignment($this->course, $this->instructor);
        $students = collect(range(1, 12))->map(fn () => $this->student());

        $students->each(fn (User $student) => $this->submitWork($student, (string) $assignment->id));
        $this->submitWork($students->first(), (string) $other->id);

        $this->assertCount(2, $this->inbox($this->instructor, 'submission.received'), 'one for each assignment, not one per student');
        $note = $this->inbox($this->instructor, 'submission.received')->firstWhere('data.subject.id', (string) $assignment->id);
        $this->assertSame(12, $note->data['count']);
        $this->assertStringContainsString('12 new submissions', $note->data['title']);
        $this->assertSame(2, $this->withBearer($this->instructor)->getJson('/api/notifications/unread-count')->json('data.unread'));
    }

    public function test_the_unread_count_is_accurate_and_clears_on_read_and_the_next_event_starts_afresh(): void
    {
        $assignment = $this->makeAssignment($this->course, $this->instructor);
        $this->submitWork($this->student(), (string) $assignment->id);
        $this->submitWork($this->student(), (string) $assignment->id);

        $count = fn () => $this->withBearer($this->instructor)->getJson('/api/notifications/unread-count')->json('data.unread');
        $this->assertSame(1, $count());
        // The assistant's own inbox is separate.
        $this->assertSame(1, $this->withBearer($this->assistant)->getJson('/api/notifications/unread-count')->json('data.unread'));

        $id = $this->withBearer($this->instructor)->getJson('/api/notifications')->json('data.0.id');
        $this->withBearer($this->instructor)->postJson("/api/notifications/{$id}/read")->assertOk();
        $this->assertSame(0, $count());
        $this->assertSame(1, $this->withBearer($this->assistant)->getJson('/api/notifications/unread-count')->json('data.unread'));

        $this->submitWork($this->student(), (string) $assignment->id);
        $this->assertSame(1, $count(), 'something new since the last look');
        $this->assertCount(2, $this->inbox($this->instructor, 'submission.received'));
    }

    public function test_an_instructor_receives_nothing_about_a_course_they_do_not_teach(): void
    {
        $theirs = $this->makeCourse($this->outsider);
        $this->makeAssignment($theirs, $this->outsider);
        $this->submitWork($this->student(), (string) $this->makeAssignment($this->course, $this->instructor)->id);

        $this->assertSame(0, $this->withBearer($this->outsider)->getJson('/api/notifications/unread-count')->json('data.unread'));
        $this->assertSame([], $this->withBearer($this->outsider)->getJson('/api/notifications')->json('data'));
    }

    public function test_activity_of_a_course_is_hidden_once_the_instructors_assignment_ends(): void
    {
        $this->submitWork($this->student(), (string) $this->makeAssignment($this->course, $this->instructor)->id);
        $this->assertSame(1, $this->withBearer($this->assistant)->getJson('/api/notifications/unread-count')->json('data.unread'));

        CourseInstructor::query()->where('instructor_id', $this->assistant->id)->update(['ends_on' => now()->subDay()->toDateString()]);

        $this->assertSame(0, $this->withBearer($this->assistant)->getJson('/api/notifications/unread-count')->json('data.unread'));
        $this->assertSame([], $this->withBearer($this->assistant)->getJson('/api/notifications')->json('data'));
        // Messages that are not about a course are still theirs.
        $message = $this->assistant->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'admin.message', 'data' => ['title' => 'Timetable', 'body' => null, 'link' => null, 'subject' => null]]);
        $this->assertSame([$message->id], collect($this->withBearer($this->assistant)->getJson('/api/notifications')->json('data'))->pluck('id')->all());
    }

    public function test_a_quiz_attempt_needing_marking_notifies_the_instructors_once_per_quiz(): void
    {
        $quiz = Quiz::query()->create(['course_id' => $this->course->id, 'created_by' => $this->instructor->id, 'title' => 'Essays', 'status' => 'published', 'max_attempts' => 2]);
        $essay = QuizQuestion::query()->create(['quiz_id' => $quiz->id, 'type' => 'essay', 'prompt' => 'Discuss', 'marks' => 5]);
        $quiz->recalculateTotalMarks();

        foreach (range(1, 3) as $ignored) {
            $student = $this->student();
            $attempt = $this->withBearer($student)->postJson("/api/student/quizzes/{$quiz->id}/attempts")->assertCreated()->json('data.id');
            $this->withBearer($student)->postJson("/api/student/quiz-attempts/{$attempt}/submit", ['answers' => [['question_id' => (string) $essay->id, 'answer_text' => 'Words']]])->assertOk();
        }

        $notes = $this->inbox($this->instructor, 'quiz.awaiting_review');
        $this->assertCount(1, $notes);
        $this->assertSame(3, $notes->first()->data['count']);
        $this->assertCount(1, $this->inbox($this->assistant, 'quiz.awaiting_review'));
        $this->assertCount(0, $this->inbox($this->outsider, 'quiz.awaiting_review'));
        $this->assertSame('/instructor/quizzes/' . $quiz->id, $notes->first()->data['link']);
    }

    public function test_a_new_enrolment_notifies_the_courses_instructors_through_both_ways_in(): void
    {
        $admin = $this->makeUser('admin');
        $first = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $this->withBearer($admin)->postJson('/api/enrollments', ['student_id' => $first->id, 'course_id' => $this->course->id, 'reason' => 'Paid by transfer'])->assertCreated();

        $this->fakeVerify(amountMinor: 100000);
        $second = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $payment = $this->makePayment($second, $this->course);
        $this->sendPaystackWebhook($payment->reference)->assertOk();
        $this->assertDatabaseHas('enrollments', ['student_id' => $second->id, 'course_id' => $this->course->id]);

        $notes = $this->inbox($this->instructor, 'enrollment.created');
        $this->assertCount(1, $notes, 'aggregated while unread');
        $this->assertSame(2, $notes->first()->data['count']);
        $this->assertCount(1, $this->inbox($this->assistant, 'enrollment.created'));
        $this->assertCount(0, $this->inbox($this->outsider, 'enrollment.created'));
    }

    public function test_instructor_notifications_carry_no_payment_information(): void
    {
        $this->fakeVerify(amountMinor: 100000);
        $student = $this->makeUser('student', ['status' => 'pending', 'has_active_enrollment' => false]);
        $this->sendPaystackWebhook($this->makePayment($student, $this->course)->reference)->assertOk();
        $this->submitWork($this->student(), (string) $this->makeAssignment($this->course, $this->instructor)->id);

        $body = $this->withBearer($this->instructor)->getJson('/api/notifications')->assertOk()->getContent();

        $this->assertStringNotContainsString('1000', $body);
        $this->assertDoesNotMatchRegularExpression('/payment|balance|amount|paid|installment|restrict/i', $body);
    }
}
