<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseSession;
use App\Support\CourseAccess;
use App\Support\LessonFiles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CourseSessionsController extends Controller
{
    public function index(Request $request, string $courseId)
    {
        $user = $request->user();
        $course = Course::query()->find($courseId);

        if (! CourseAccess::isParticipant($user, $courseId)) {
            throw new AuthorizationException;
        }

        $course = Course::query()->find($courseId);
        // A recording we host is course material; one on another site is passed through.
        $entitled = $course !== null && CourseAccess::contentAccess($user, $course)['allowed'];

        $sessions = DB::table('course_sessions')
            ->where('course_id', $courseId)
            ->orderBy('scheduled_at')
            ->get([
                'id',
                'title',
                'description',
                'meeting_link',
                'scheduled_at',
                'duration_minutes',
                'status',
                'recording_url',
            ])
            ->map(function ($row) use ($course, $user, $entitled) {
                return [
                    'id' => (string) $row->id,
                    'title' => $row->title,
                    'description' => $row->description,
                    'meeting_link' => $row->meeting_link,
                    'scheduled_at' => CourseSession::iso($row->scheduled_at),
                    'duration_minutes' => (int) $row->duration_minutes,
                    'status' => $row->status,
                    'recording_url' => LessonFiles::address($row->recording_url, $course, $user, $entitled),
                ];
            })
            ->values();

        return response()->json($sessions);
    }
}
