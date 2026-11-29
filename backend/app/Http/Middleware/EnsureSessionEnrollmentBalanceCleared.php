<?php

namespace App\Http\Middleware;

use App\Models\Course;
use App\Models\CourseSession;
use App\Support\CourseAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSessionEnrollmentBalanceCleared
{
    /**
     * Balance enforcement for session-scoped endpoints (resolve course via session->course).
     */
    public function handle(Request $request, Closure $next, string $sessionParam = 'sessionId'): Response
    {
        $user = $request->user();

        $sessionId = (string) $request->route($sessionParam);
        if ($sessionId === '') {
            return $next($request);
        }

        $session = CourseSession::query()->with('course')->find($sessionId);
        if (! $session || ! $session->course) {
            return $next($request);
        }

        /** @var Course $course */
        $course = $session->course;

        $isAdmin = $user && method_exists($user, 'isAdmin') && $user->isAdmin();
        if ($isAdmin) {
            return $next($request);
        }

        if ($user && (string) $course->instructor_id === (string) $user->id) {
            return $next($request);
        }

        if (! $user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $enrollment = CourseAccess::enrollmentFor($user, (string) $course->id);

        if (! $enrollment) {
            return $next($request);
        }

        return CourseAccess::denial($course, $enrollment) ?? $next($request);
    }
}
