<?php

namespace App\Support;

use App\Models\Course;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Decides whether a user may reach a course's learner content.
 *
 * Two independent conditions can block an enrolled student:
 *  - overdue: a balance is outstanding and the payment deadline has been reached. This is
 *    derived on every request, so paying the balance lifts it without writing anything.
 *  - manual: enrollments.access_locked, an administrative decision. Payments never change it.
 */
class CourseAccess
{
    public static function isOverdue(object $enrollment): bool
    {
        return (float) ($enrollment->balance_due ?? 0) > 0
            && ! empty($enrollment->payment_deadline)
            && now()->greaterThanOrEqualTo($enrollment->payment_deadline);
    }

    public static function isManuallyRestricted(object $enrollment): bool
    {
        return (bool) ($enrollment->access_locked ?? false);
    }

    public static function enrollmentFor(User $user, string $courseId): ?object
    {
        return DB::table('enrollments')
            ->where('student_id', $user->id)
            ->where('course_id', $courseId)
            ->first(['balance_due', 'payment_deadline', 'access_locked', 'total_price']);
    }

    /**
     * Whether the user is connected to the course at all: admin, assigned instructor or enrolled.
     * This does not check payment state; see denial() and contentAccess().
     */
    public static function isParticipant(User $user, string $courseId): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        $course = Course::query()->find($courseId);

        return ($course && $user->can('teach', $course))
            || self::enrollmentFor($user, $courseId) !== null;
    }

    /**
     * The 403 response for a blocked enrollment, or null when it is not blocked.
     */
    public static function denial(Course $course, object $enrollment): ?JsonResponse
    {
        $overdue = self::isOverdue($enrollment);
        $manual = self::isManuallyRestricted($enrollment);

        if (! $overdue && ! $manual) {
            return null;
        }

        if (! $overdue) {
            return response()->json([
                'message' => 'Your access to this course has been restricted. Please contact an administrator.',
                'code' => 'ACCESS_RESTRICTED',
                'course_id' => (string) $course->id,
            ], 403);
        }

        $defaultCurrency = Currency::platform();
        $currency = Currency::normalize((string) ($course->currency ?: $defaultCurrency)) ?: $defaultCurrency;

        return response()->json([
            'message' => 'Outstanding balance required before accessing this content.',
            'code' => 'OUTSTANDING_BALANCE',
            'course_id' => (string) $course->id,
            'currency' => $currency,
            'total_price' => (float) ($enrollment->total_price ?? (float) $course->price),
            'balance_due' => (float) ($enrollment->balance_due ?? 0),
            'payment_deadline' => (string) $enrollment->payment_deadline,
            'manually_restricted' => $manual,
        ], 403);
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

        if ($user->isAccountRestricted()) {
            return 'ACCESS_RESTRICTED';
        }

        // Same rule as the active.enrollment middleware.
        if ((string) ($user->status ?? 'active') !== 'active' || ! $user->has_active_enrollment) {
            return 'ENROLLMENT_INCOMPLETE';
        }

        if ($course->start_date && now()->lt($course->start_date)) {
            return 'COURSE_NOT_STARTED';
        }

        if (self::isOverdue($enrollment)) {
            return 'OUTSTANDING_BALANCE';
        }

        return self::isManuallyRestricted($enrollment) ? 'ACCESS_RESTRICTED' : null;
    }
}
