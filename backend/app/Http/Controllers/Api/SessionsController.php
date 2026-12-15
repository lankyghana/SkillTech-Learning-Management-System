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

class SessionsController extends Controller
{
    public function show(Request $request, string $sessionId)
    {
        $user = $request->user();

        $row = DB::table('course_sessions')->where('id', $sessionId)->first([
            'id',
            'course_id',
            'title',
            'description',
            'meeting_link',
            'scheduled_at',
            'duration_minutes',
            'status',
            'recording_url',
        ]);

        if (! $row) {
            return response()->json(['message' => 'Session not found.'], 404);
        }

        if (! CourseAccess::isParticipant($user, (string) $row->course_id)) {
            throw new AuthorizationException;
        }

        $course = Course::query()->find($row->course_id);
        // A recording we host is course material; one on another site is passed through.
        $entitled = $course !== null && CourseAccess::contentAccess($user, $course)['allowed'];

        return response()->json([
            'id' => (string) $row->id,
            'title' => $row->title,
            'description' => $row->description,
            'meeting_link' => $row->meeting_link,
            'scheduled_at' => CourseSession::iso($row->scheduled_at),
            'duration_minutes' => (int) $row->duration_minutes,
            'status' => $row->status,
            'recording_url' => LessonFiles::address($row->recording_url, $course, $user, $entitled),
        ]);
    }
}
