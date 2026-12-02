<?php

namespace App\Support;

use App\Models\Course;
use App\Models\User;
use App\Services\EnrollmentAccessService;
use Illuminate\Support\Facades\DB;

/**
 * Who is connected to a course, and whether paid lesson content may be sent to them.
 * Course start and payment restrictions are decided by EnrollmentAccessService.
 */
class CourseAccess
{
    public static function enrollmentFor(User $user, string $courseId): ?object
    {
        return DB::table('enrollments')
            ->where('student_id', $user->id)
            ->where('course_id', $courseId)
            ->first();
    }

    /**
     * Whether the user is connected to the course at all: admin, assigned instructor or enrolled.
     * This does not check payment state; see contentAccess().
     */
    public static function isParticipant(User $user, string $courseId): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        $course = Course::query()->find($courseId);

        if ($course && $user->can('teach', $course)) {
            return true;
        }

        // A withdrawn enrolment is history, not a connection to the course.
        $enrollment = self::enrollmentFor($user, $courseId);

        return $enrollment !== null && ! EnrollmentStatus::isWithdrawn($enrollment);
    }

    /**
     * Whether paid lesson content may be sent to this user (who may be anonymous).
     *
     * @return array{allowed: bool, reason: string|null}
     */
    public static function contentAccess(?User $user, Course $course): array
    {
        $reason = self::contentBlockReason($user, $course);

        return ['allowed' => $reason === null, 'reason' => $reason];
    }

    private static function contentBlockReason(?User $user, Course $course): ?string
    {
        if (! $user) {
            return 'UNAUTHENTICATED';
        }

        if ($user->can('teach', $course)) {
            return $user->isAccountRestricted() ? 'ACCESS_RESTRICTED' : null;
        }

        $enrollment = $user->isStudent() ? self::enrollmentFor($user, (string) $course->id) : null;
        if (! $enrollment) {
            return 'NOT_ENROLLED';
        }

        if (EnrollmentStatus::isWithdrawn($enrollment)) {
            return 'ENROLLMENT_WITHDRAWN';
        }

        if ($user->isAccountRestricted()) {
            return 'ACCESS_RESTRICTED';
        }

        // Same rule as the active.enrollment middleware.
        if ((string) ($user->status ?? 'active') !== 'active' || ! $user->has_active_enrollment) {
            return 'ENROLLMENT_INCOMPLETE';
        }

        $decision = app(EnrollmentAccessService::class)->decisionFor($user, $course);

        return $decision->allowed ? null : $decision->payload['code'];
    }
}
