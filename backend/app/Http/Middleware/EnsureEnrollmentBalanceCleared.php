<?php

namespace App\Http\Middleware;

use App\Models\Course;
use App\Support\CourseAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureEnrollmentBalanceCleared
{
    /**
     * Block student access to course-scoped content when the enrollment is overdue or
     * manually restricted (see CourseAccess).
     *
     * Admins and the course instructor are always allowed.
     */
    public function handle(Request $request, Closure $next, string $courseParam = 'courseId'): Response
    {
        $user = $request->user();

        $courseId = (string) $request->route($courseParam);
        if ($courseId === '') {
            return $next($request);
        }

        $course = Course::query()->find($courseId);
        if (! $course) {
            return $next($request);
        }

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
