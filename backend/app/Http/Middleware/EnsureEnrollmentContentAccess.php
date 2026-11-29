<?php

namespace App\Http\Middleware;

use App\Models\Course;
use App\Models\CourseSession;
use App\Services\EnrollmentAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureEnrollmentContentAccess
{
    public function __construct(private readonly EnrollmentAccessService $access)
    {
    }

    public function handle(Request $request, Closure $next, string $scope = 'course', string $param = 'courseId'): Response
    {
        $course = $scope === 'session'
            ? $this->courseFromSession($request->route($param))
            : Course::query()->find($request->route($param));

        if (! $course) {
            return $next($request);
        }

        $decision = $this->access->decisionFor($request->user(), $course);
        if ($decision->allowed) {
            return $next($request);
        }

        return response()->json($decision->payload, $decision->status);
    }

    private function courseFromSession(mixed $sessionId): ?Course
    {
        if (! $sessionId) {
            return null;
        }

        $session = CourseSession::query()->with('course')->find($sessionId);

        return $session?->course;
    }
}
