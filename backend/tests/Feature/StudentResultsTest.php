<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Grade;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizAttemptAnswer;
use App\Models\QuizQuestion;
use App\Models\Submission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesPlatformData;
use Tests\TestCase;

class StudentResultsTest extends TestCase
{
    use CreatesPlatformData;
    use RefreshDatabase;

    public function test_student_api_never_returns_unreleased_assignment_grades_and_shows_them_after_release(): void
    {
        $instructor = $this->makeUser('instructor');
        $student = $this->makeUser();
        $other = $this->makeUser();
        $course = $this->makeCourse($instructor);
        $this->makeEnrollment($student, $course);
        $this->makeEnrollment($other, $course);

        $assignment = Assignment::create(['course_id' => $course->id, 'created_by' => $instructor->id, 'title' => 'Essay', 'instructions' => 'Write it', 'status' => 'published']);
        $submission = Submission::create(['assignment_id' => $assignment->id, 'user_id' => $student->id, 'body' => 'Answer']);
        $grade = Grade::create(['submission_id' => $submission->id, 'score' => 82, 'max_score' => 100, 'feedback' => 'Good reasoning', 'graded_by' => $instructor->id]);
        $otherAssignment = Assignment::create(['course_id' => $course->id, 'created_by' => $instructor->id, 'title' => 'Other essay', 'instructions' => 'Write it', 'status' => 'published']);
        $otherSubmission = Submission::create(['assignment_id' => $otherAssignment->id, 'user_id' => $other->id, 'body' => 'Other answer']);
        Grade::create(['submission_id' => $otherSubmission->id, 'score' => 99, 'max_score' => 100, 'feedback' => 'Private', 'graded_by' => $instructor->id, 'released_at' => now()]);

        Sanctum::actingAs($student);
        $this->getJson('/api/student/results')->assertOk()->assertExactJson([]);
        $this->getJson('/api/student/assignments/' . $assignment->id)->assertOk()->assertJsonMissingPath('my_submission.grade.score');
        $this->getJson('/api/student/submissions/' . $submission->id)->assertOk()->assertJsonMissingPath('grade.score');

        $grade->release($instructor);
        $this->getJson('/api/student/results')->assertOk()
            ->assertJsonPath('0.results.0.title', 'Essay')
            ->assertJsonPath('0.results.0.score', '82.00')
            ->assertJsonPath('0.results.0.feedback', 'Good reasoning')
            ->assertJsonMissing(['feedback' => 'Private']);
        $this->getJson('/api/student/submissions/' . $submission->id)->assertOk()->assertJsonPath('grade.feedback', 'Good reasoning');
    }

    public function test_a_student_can_open_an_assignment_before_submitting_anything(): void
    {
        $instructor = $this->makeUser('instructor');
        $student = $this->makeUser();
        $course = $this->makeCourse($instructor);
        $this->makeEnrollment($student, $course);
        $assignment = Assignment::create(['course_id' => $course->id, 'created_by' => $instructor->id, 'title' => 'Essay', 'instructions' => 'Write it', 'status' => 'published']);

        Sanctum::actingAs($student);
        $this->getJson('/api/student/assignments/' . $assignment->id)
            ->assertOk()
            ->assertJsonPath('title', 'Essay')
            ->assertJsonPath('my_submission', null);
    }

    public function test_quiz_results_require_both_grade_and_quiz_release_and_include_question_outcomes(): void
    {
        $instructor = $this->makeUser('instructor');
        $student = $this->makeUser();
        $course = $this->makeCourse($instructor);
        $enrollmentId = $this->makeEnrollment($student, $course);
        $quiz = Quiz::create(['course_id' => $course->id, 'created_by' => $instructor->id, 'title' => 'Basics', 'status' => 'published', 'results_release' => 'manual']);
        $question = QuizQuestion::create(['quiz_id' => $quiz->id, 'type' => 'multiple_choice', 'marking' => 'auto', 'prompt' => 'Which answer?', 'marks' => 2]);
        $attempt = QuizAttempt::create(['quiz_id' => $quiz->id, 'student_id' => $student->id, 'enrollment_id' => $enrollmentId, 'attempt_no' => 1, 'started_at' => now(), 'status' => 'graded']);
        QuizAttemptAnswer::create(['attempt_id' => $attempt->id, 'question_id' => $question->id, 'is_correct' => true, 'marks_awarded' => 2, 'feedback' => 'Correct', 'saved_at' => now()]);
        $grade = Grade::create(['quiz_attempt_id' => $attempt->id, 'score' => 2, 'max_score' => 2, 'feedback' => 'Well done', 'graded_by' => $instructor->id, 'released_at' => now()]);

        Sanctum::actingAs($student);
        $this->getJson('/api/student/results')->assertOk()->assertExactJson([]);
        $quiz->forceFill(['results_released_at' => now()])->save();
        $this->getJson('/api/student/results')->assertOk()
            ->assertJsonPath('0.results.0.title', 'Basics')
            ->assertJsonPath('0.results.0.questions.0.prompt', 'Which answer?')
            ->assertJsonPath('0.results.0.questions.0.is_correct', true)
            ->assertJsonPath('0.results.0.questions.0.feedback', 'Correct');

        $grade->forceFill(['released_at' => null])->save();
        $this->getJson('/api/student/results')->assertOk()->assertExactJson([]);
    }
}
