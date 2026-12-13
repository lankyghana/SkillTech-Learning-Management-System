<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Grade;
use App\Support\EnrollmentStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StudentResultsController extends Controller
{
    /** All released results for the authenticated student, grouped by enrolled course. */
    public function __invoke(Request $request)
    {
        $user = $request->user();
        $courseIds = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->where('student_id', $user->id)->pluck('course_id');

        $assignmentGrades = Grade::released()
            ->whereHas('submission', fn ($query) => $query->where('user_id', $user->id)
                ->whereHas('assignment', fn ($assignment) => $assignment->whereIn('course_id', $courseIds)))
            ->with(['submission.assignment.course:id,title'])
            ->withCount(['revisions as released_versions' => fn ($revisions) => $revisions->whereNotNull('released_at')])
            ->get();

        $quizGrades = Grade::released()
            ->whereHas('quizAttempt', fn ($query) => $query->where('student_id', $user->id)
                ->whereHas('quiz', fn ($quiz) => $quiz->whereIn('course_id', $courseIds)))
            ->with(['quizAttempt.quiz.course:id,title', 'quizAttempt.answers.question.options'])
            ->get()
            ->filter(fn (Grade $grade) => $grade->quizAttempt?->quiz?->resultsReleased());

        $results = [];
        foreach ($assignmentGrades as $grade) {
            $assignment = $grade->submission->assignment;
            $course = $assignment->course;
            $results[$course->id] ??= ['course_id' => $course->id, 'course_title' => $course->title, 'results' => []];
            $results[$course->id]['results'][] = [
                'id' => $grade->id, 'type' => 'assignment', 'title' => $assignment->title,
                'score' => $grade->score, 'max_score' => $grade->max_score,
                'feedback' => $grade->feedback, 'released_at' => $grade->released_at,
                'amended' => $grade->released_versions > 1,
            ];
        }

        foreach ($quizGrades as $grade) {
            $attempt = $grade->quizAttempt;
            $quiz = $attempt->quiz;
            $course = $quiz->course;
            $results[$course->id] ??= ['course_id' => $course->id, 'course_title' => $course->title, 'results' => []];
            $results[$course->id]['results'][] = [
                'id' => $grade->id, 'type' => 'quiz', 'title' => $quiz->title,
                'score' => $grade->score, 'max_score' => $grade->max_score,
                'feedback' => $grade->feedback, 'released_at' => $grade->released_at,
                'questions' => $attempt->answers->map(fn ($answer) => [
                    'question_id' => $answer->question_id,
                    'prompt' => $answer->question->prompt,
                    'score' => $answer->marks_awarded,
                    'max_score' => $answer->question->marks,
                    'is_correct' => $answer->is_correct,
                    'feedback' => $answer->feedback,
                ])->values(),
            ];
        }

        return response()->json(collect($results)->values());
    }
}
