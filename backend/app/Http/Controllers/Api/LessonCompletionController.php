<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CourseProgress;
use App\Support\EnrollmentStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A student marks a lesson of their own course complete, or not (#55). Always about the signed-in
 * student: there is no student in the path, so another student's record cannot be named. The
 * course routes' enrolment and access checks run first (a paused or unstarted course is refused
 * as its content is). Both calls are repeatable: the same request twice leaves the same state.
 */
class LessonCompletionController extends Controller
{
    public function complete(Request $request, string $courseId, string $lessonId): JsonResponse
    {
        $this->ensureAvailable();
        $student = $request->user();
        $this->authorize($student->id, $courseId, $lessonId);

        $at = CourseProgress::complete($student->id, $courseId, $lessonId);

        return $this->state($student->id, $courseId, $lessonId, Carbon::parse($at)->toIso8601String());
    }

    public function uncomplete(Request $request, string $courseId, string $lessonId): JsonResponse
    {
        $this->ensureAvailable();
        $student = $request->user();
        $this->authorize($student->id, $courseId, $lessonId);

        CourseProgress::uncomplete($student->id, $lessonId);

        return $this->state($student->id, $courseId, $lessonId, null);
    }

    private function ensureAvailable(): void
    {
        abort_unless(CourseProgress::available(), 503, 'Progress tracking is not available yet.');
    }

    /** The student must be enrolled (not withdrawn), and the lesson must be one they can see in this course. */
    private function authorize(int $studentId, string $courseId, string $lessonId): void
    {
        $enrolled = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->where('student_id', $studentId)->where('course_id', $courseId)->exists();

        abort_unless($enrolled && CourseProgress::isVisibleLesson($courseId, $lessonId), 404, 'Lesson not found.');
    }

    private function state(int $studentId, string $courseId, string $lessonId, ?string $completedAt): JsonResponse
    {
        return response()->json(['data' => [
            'lesson_id' => $lessonId,
            'completed' => $completedAt !== null,
            'completed_at' => $completedAt,
            'progress' => CourseProgress::forStudent($studentId, [$courseId])[$courseId],
        ]]);
    }
}
