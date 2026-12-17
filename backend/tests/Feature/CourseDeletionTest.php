<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class CourseDeletionTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    public function test_course_with_financial_and_academic_records_cannot_be_deleted(): void
    {
        $instructor = $this->makeUser('instructor');
        $course = $this->makeCourse($instructor);
        $student = $this->makeUser();
        $this->makeEnrollment($student, $course);
        $this->makePayment($student, $course, ['status' => 'successful']);
        DB::table('certificates')->insert([
            'id' => (string) Str::uuid(),
            'student_id' => $student->id,
            'course_id' => (string) $course->id,
            'issued_at' => now(),
        ]);
        $this->makeSubmission($this->makeAssignment($course, $instructor), $student);

        $this->withBearer($this->makeUser('admin'))->deleteJson("/api/courses/{$course->id}")
            ->assertStatus(409)
            ->assertJsonPath('code', 'COURSE_HAS_RECORDS')
            ->assertJsonPath('records.enrollments', 1)
            ->assertJsonPath('records.payments', 1)
            ->assertJsonPath('records.certificates', 1)
            ->assertJsonPath('records.submissions', 1);

        $this->assertDatabaseHas('courses', ['id' => $course->id]);
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('certificates', 1);
        $this->assertDatabaseCount('submissions', 1);
    }

    public function test_each_kind_of_record_blocks_deletion_on_its_own(): void
    {
        $admin = $this->makeUser('admin');

        // A failed payment is still financial history.
        $withPayment = $this->makeCourse();
        $this->makePayment($this->makeUser(), $withPayment, ['status' => 'failed']);

        $instructor = $this->makeUser('instructor');
        $withSubmission = $this->makeCourse($instructor);
        $this->makeSubmission($this->makeAssignment($withSubmission, $instructor), $this->makeUser());

        foreach ([$withPayment, $withSubmission] as $course) {
            $this->withBearer($admin)->deleteJson("/api/courses/{$course->id}")->assertStatus(409);
            $this->assertDatabaseHas('courses', ['id' => $course->id]);
        }
    }

    public function test_announcements_and_messages_block_deletion_and_are_kept(): void
    {
        $admin = $this->makeUser('admin');
        $student = $this->makeUser();

        $announced = $this->makeCourse();
        DB::table('announcements')->insert([
            'id' => (string) Str::uuid(), 'course_id' => (string) $announced->id,
            'author_id' => $admin->id, 'title' => 'Notice', 'content' => 'Body',
        ]);

        $discussed = $this->makeCourse();
        DB::table('messages')->insert([
            'id' => (string) Str::uuid(), 'course_id' => (string) $discussed->id,
            'sender_id' => $admin->id, 'recipient_id' => $student->id, 'subject' => 'Hi', 'content' => 'Body',
        ]);

        foreach (['announcements' => $announced, 'messages' => $discussed] as $type => $course) {
            $this->withBearer($admin)->deleteJson("/api/courses/{$course->id}")
                ->assertStatus(409)
                ->assertJsonPath("records.{$type}", 1);
            $this->assertDatabaseHas('courses', ['id' => $course->id]);
            $this->assertDatabaseCount($type, 1);
        }
    }

    public function test_admin_can_delete_a_course_that_has_no_records(): void
    {
        $instructor = $this->makeUser('instructor');
        $course = $this->makeCourse($instructor);
        $this->makeAssignment($course, $instructor);

        $this->withBearer($this->makeUser('admin'))->deleteJson("/api/courses/{$course->id}")->assertOk();

        $this->assertDatabaseMissing('courses', ['id' => $course->id]);
        // Its unsubmitted assignment goes with it rather than being left with no course (#11).
        $this->assertSame(0, DB::table('assignments')->count());
    }

    public function test_admin_can_delete_a_course_whose_quiz_nobody_has_attempted(): void
    {
        $instructor = $this->makeUser('instructor');
        $course = $this->makeCourse($instructor);
        $quizId = $this->insertQuiz($course, $instructor);
        DB::table('quiz_questions')->insert([
            'id' => (string) Str::uuid(), 'quiz_id' => $quizId, 'type' => 'single_choice', 'marking' => 'auto', 'prompt' => 'Q1',
        ]);

        $this->withBearer($this->makeUser('admin'))->deleteJson("/api/courses/{$course->id}")->assertOk();

        $this->assertDatabaseMissing('courses', ['id' => $course->id]);
        $this->assertSame(0, DB::table('quizzes')->count());
        $this->assertSame(0, DB::table('quiz_questions')->count());
    }

    public function test_a_course_with_quiz_attempts_cannot_be_deleted(): void
    {
        $instructor = $this->makeUser('instructor');
        $course = $this->makeCourse($instructor);
        $quizId = $this->insertQuiz($course, $instructor);
        DB::table('quiz_attempts')->insert([
            'id' => (string) Str::uuid(), 'quiz_id' => $quizId, 'student_id' => $this->makeUser()->id,
            'attempt_no' => 1, 'started_at' => now(),
        ]);

        $this->withBearer($this->makeUser('admin'))->deleteJson("/api/courses/{$course->id}")
            ->assertStatus(409)
            ->assertJsonPath('code', 'COURSE_HAS_RECORDS')
            ->assertJsonPath('records.quiz_attempts', 1);

        $this->assertDatabaseHas('courses', ['id' => $course->id]);
        $this->assertSame(1, DB::table('quizzes')->count());
    }

    private function insertQuiz(Course $course, User $instructor): string
    {
        $id = (string) Str::uuid();
        DB::table('quizzes')->insert([
            'id' => $id, 'course_id' => (string) $course->id, 'created_by' => $instructor->id, 'title' => 'Quiz',
        ]);

        return $id;
    }

    public function test_instructors_cannot_delete_courses(): void
    {
        $owner = $this->makeUser('instructor');
        $published = $this->makeCourse($owner);
        $draft = $this->makeCourse($owner, ['status' => 'draft', 'published' => false]);

        foreach ([$published, $draft] as $course) {
            $this->withBearer($owner)->deleteJson("/api/courses/{$course->id}")->assertForbidden();
            $this->withBearer($this->makeUser('instructor'))->deleteJson("/api/courses/{$course->id}")->assertForbidden();
            $this->assertDatabaseHas('courses', ['id' => $course->id]);
        }

        $this->withBearer($this->makeUser())->deleteJson("/api/courses/{$published->id}")->assertForbidden();
    }

    public function test_admin_can_archive_a_course_and_records_are_kept(): void
    {
        $course = $this->makeCourse();
        $this->makeEnrollment($this->makeUser(), $course);

        $this->withBearer($this->makeUser('admin'))
            ->putJson("/api/courses/{$course->id}", ['status' => 'archived'])
            ->assertOk()
            ->assertJsonPath('status', 'archived')
            ->assertJsonPath('published', false);

        $this->assertDatabaseCount('enrollments', 1);
    }
}
