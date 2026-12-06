<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\CourseSession;
use App\Models\Enrollment;
use App\Models\Submission;
use App\Support\InstructorCourses;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The instructor dashboard (#65): workload at a glance, limited to the courses the instructor
 * teaches today (InstructorScope, through InstructorCourses). Items that need the instructor's
 * action (the grading queue) are kept apart from information (sessions and deadlines).
 */
class InstructorDashboardController extends Controller
{
    private const LIST_LIMIT = 5;

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $courses = InstructorCourses::for($user);
        $courseIds = $courses->pluck('id')->all();
        $titles = $courses->pluck('title', 'id');

        $now = now();
        $weekStart = $now->copy()->startOfWeek(Carbon::SUNDAY);
        $weekEnd = $weekStart->copy()->addWeek();

        $submissions = fn (): Builder => Submission::query()
            ->whereHas('assignment', fn (Builder $query) => $query->whereIn('course_id', $courseIds));
        $waiting = fn (): Builder => $submissions()->whereDoesntHave('grade');

        return response()->json([
            'courses' => $courses,
            'stats' => [
                'courses' => $courses->count(),
                'students' => DB::table('enrollments')
                    ->whereIn('course_id', $courseIds)
                    ->where('status', Enrollment::STATUS_ACTIVE)
                    ->distinct()
                    ->count('student_id'),
                'waiting_to_grade' => $waiting()->count(),
                'submitted_today' => $submissions()->where('submitted_at', '>=', $now->copy()->startOfDay())->count(),
                'due_this_week' => Assignment::query()
                    ->whereIn('course_id', $courseIds)
                    ->whereBetween('due_at', [$now, $now->copy()->addDays(7)])
                    ->count(),
            ],
            'submissions_this_week' => $this->week($submissions(), $weekStart),
            'marking' => [
                'marked' => $submissions()->whereBetween('submitted_at', [$weekStart, $weekEnd])->whereHas('grade')->count(),
                'waiting' => $waiting()->whereBetween('submitted_at', [$weekStart, $weekEnd])->count(),
            ],
            'next_session' => $this->nextSession($courseIds, $titles, $now),
            'deadlines' => Assignment::query()
                ->whereIn('course_id', $courseIds)
                ->where('due_at', '>=', $now)
                ->withCount('submissions')
                ->orderBy('due_at')
                ->limit(self::LIST_LIMIT)
                ->get()
                ->map(fn (Assignment $assignment) => [
                    'id' => (string) $assignment->id,
                    'title' => $assignment->title,
                    'course_id' => (string) $assignment->course_id,
                    'course_title' => $titles->get((string) $assignment->course_id),
                    'due_at' => $assignment->due_at?->toIso8601String(),
                    'submissions_count' => (int) $assignment->submissions_count,
                ])
                ->values(),
            'grading_queue' => $waiting()
                ->with(['assignment:id,title,course_id,due_at', 'user:id,name,full_name,avatar_url'])
                ->orderBy('submitted_at')
                ->limit(self::LIST_LIMIT)
                ->get()
                ->map(fn (Submission $submission) => $this->queued($submission, $titles))
                ->values(),
        ]);
    }

    /** Submissions per day of the current week, Sunday first (as in the design's chart). */
    private function week(Builder $submissions, Carbon $weekStart): array
    {
        $byDay = $submissions
            ->whereBetween('submitted_at', [$weekStart, $weekStart->copy()->addWeek()])
            ->pluck('submitted_at')
            ->countBy(fn ($at) => Carbon::parse($at)->toDateString());

        return collect(range(0, 6))
            ->map(function (int $offset) use ($weekStart, $byDay) {
                $day = $weekStart->copy()->addDays($offset)->toDateString();

                return ['date' => $day, 'count' => (int) $byDay->get($day, 0)];
            })
            ->all();
    }

    /** The live or next scheduled session in one of the instructor's courses. */
    private function nextSession(array $courseIds, $titles, Carbon $now): ?array
    {
        $session = CourseSession::query()
            ->whereIn('course_id', $courseIds)
            ->whereIn('status', ['scheduled', 'live'])
            ->where('scheduled_at', '>=', $now->copy()->subHours(6))
            ->orderBy('scheduled_at')
            ->get()
            // Still running counts: it started but its duration has not passed.
            ->first(fn (CourseSession $session) => Carbon::parse($session->scheduled_at)->addMinutes((int) $session->duration_minutes)->gte($now));

        if (! $session) {
            return null;
        }

        return [
            'id' => (string) $session->id,
            'title' => $session->title,
            'course_id' => (string) $session->course_id,
            'course_title' => $titles->get((string) $session->course_id),
            'scheduled_at' => Carbon::parse($session->scheduled_at)->toIso8601String(),
            'duration_minutes' => (int) $session->duration_minutes,
            'status' => $session->status,
            'meeting_link' => $session->meeting_link,
        ];
    }

    private function queued(Submission $submission, $titles): array
    {
        $assignment = $submission->assignment;
        $student = $submission->user;
        $submittedAt = $submission->submitted_at ?? $submission->created_at;
        $lateBy = $assignment?->due_at && $submittedAt && $submittedAt->gt($assignment->due_at)
            ? (int) $assignment->due_at->diffInMinutes($submittedAt)
            : 0;

        return [
            'submission_id' => (string) $submission->id,
            'assignment_id' => (string) $submission->assignment_id,
            'assignment_title' => $assignment?->title,
            'course_title' => $titles->get((string) $assignment?->course_id),
            'student' => $student ? [
                'id' => $student->id,
                'name' => $student->full_name ?: $student->name,
                'avatar_url' => $student->avatar_url,
            ] : null,
            'submitted_at' => $submittedAt?->toIso8601String(),
            'late_by_minutes' => $lateBy,
        ];
    }
}
