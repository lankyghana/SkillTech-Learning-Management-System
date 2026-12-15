<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CourseSession;
use App\Services\CourseProgress;
use App\Support\EnrollmentStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StudentDashboardController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();

        $enrollments = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->where('student_id', $user->id)
            ->get(['id', 'course_id']);

        // The same figure the course list and the course page show (#55).
        $progress = CourseProgress::forStudent($user->id, $enrollments->pluck('course_id')->all());

        $enrollments = $enrollments
            ->map(function ($row) use ($progress) {
                return [
                    'id' => (string) $row->id,
                    'course_id' => (string) $row->course_id,
                    'completed_at' => null,
                ] + $progress[(string) $row->course_id];
            })
            ->values();

        $courseIds = $enrollments->pluck('course_id')->unique()->values()->all();

        $sessions = empty($courseIds)
            ? collect()
            : CourseSession::upcoming(DB::table('course_sessions')
                ->join('courses', 'courses.id', '=', 'course_sessions.course_id')
                ->whereIn('course_sessions.course_id', $courseIds))
                ->orderBy('course_sessions.scheduled_at')
                ->limit(10)
                ->get([
                    'course_sessions.id',
                    'course_sessions.title',
                    'course_sessions.scheduled_at',
                    'course_sessions.course_id',
                    'courses.title as course_title',
                ])
                ->map(function ($row) {
                    return [
                        'id' => (string) $row->id,
                        'title' => $row->title,
                        'scheduled_at' => CourseSession::iso($row->scheduled_at),
                        'course_id' => (string) $row->course_id,
                        'course_title' => (string) ($row->course_title ?? ''),
                    ];
                })
                ->values();

        $resources = empty($courseIds)
            ? collect()
            : DB::table('resources')
                ->whereIn('course_id', $courseIds)
                ->where('published', true)
                ->orderByDesc('created_at')
                ->limit(10)
                ->get(['id', 'title', 'type', 'created_at'])
                ->map(function ($row) {
                    return [
                        'id' => (string) $row->id,
                        'title' => $row->title,
                        'file_type' => $row->type,
                        'created_at' => $row->created_at,
                    ];
                })
                ->values();

        return response()->json([
            'enrollments' => $enrollments,
            'sessions' => $sessions,
            'resources' => $resources,
        ]);
    }
}
