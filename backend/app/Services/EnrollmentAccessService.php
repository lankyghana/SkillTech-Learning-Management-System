<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Enrollment;
use App\Support\Currency;
use App\Support\EnrollmentAccess\InstallmentEligibilityContract;
use App\Support\InstructorScope;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * Decides whether payment, an administrator or the course start date keeps a student out of a course.
 *
 * Two independent conditions can block an enrolled student:
 *  - overdue: a balance is outstanding and the payment deadline has been reached. This is
 *    derived on every request, so paying the balance lifts it without writing anything.
 *  - manual: enrollments.access_locked, an administrative decision. Payments never change it.
 */
final class EnrollmentAccessService
{
    public function __construct(private readonly InstallmentEligibilityContract $installmentEligibility) {}

    /** Works on an Enrollment model or a database row. */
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

    public function decisionFor(?Authenticatable $user, Course $course): EnrollmentAccessDecision
    {
        if ($user && $this->isPrivileged($user, $course)) {
            return EnrollmentAccessDecision::allow();
        }

        if (! $user) {
            return EnrollmentAccessDecision::deny(401, ['message' => 'Unauthorized']);
        }

        if ($course->start_date && now()->lt($course->start_date)) {
            return EnrollmentAccessDecision::deny(403, [
                'message' => 'Course has not started yet.',
                'code' => 'COURSE_NOT_STARTED',
                'course_id' => (string) $course->id,
                'start_date' => $course->start_date->toISOString(),
            ]);
        }

        $enrollment = Enrollment::query()
            ->where('student_id', $user->getAuthIdentifier())
            ->where('course_id', (string) $course->id)
            ->first();

        if (! $enrollment) {
            return EnrollmentAccessDecision::allow();
        }

        // A withdrawn enrolment is kept as history but gives no access. Payments made after the
        // withdrawal never change this.
        if ($enrollment->isWithdrawn()) {
            return EnrollmentAccessDecision::deny(403, [
                'message' => 'Your enrolment in this course has ended. Please contact an administrator.',
                'code' => 'ENROLLMENT_WITHDRAWN',
                'course_id' => (string) $course->id,
            ]);
        }

        if (! Gate::forUser($user)->allows('access', $enrollment)) {
            return EnrollmentAccessDecision::deny(403, [
                'code' => 'FORBIDDEN',
                'message' => 'Forbidden.',
            ]);
        }

        $restriction = $this->restrictionPayload($enrollment, $course);
        if ($restriction !== null) {
            return EnrollmentAccessDecision::deny(403, $restriction);
        }

        $installmentPayload = $this->installmentEligibility->blockingPayload($enrollment, $course);
        if ($installmentPayload !== null) {
            return EnrollmentAccessDecision::deny(403, array_merge([
                'message' => 'Installment eligibility required before accessing this content.',
                'code' => 'INSTALLMENT_RESTRICTED',
            ], $installmentPayload));
        }

        return EnrollmentAccessDecision::allow();
    }

    private function isPrivileged(Authenticatable $user, Course $course): bool
    {
        if (method_exists($user, 'isAdmin') && $user->isAdmin()) {
            return true;
        }

        // Course staff: an instructor currently assigned to the course (#37).
        return InstructorScope::teaches($user, $course);
    }

    private function restrictionPayload(Enrollment $enrollment, Course $course): ?array
    {
        $overdue = self::isOverdue($enrollment);
        $manual = self::isManuallyRestricted($enrollment);

        if (! $overdue && ! $manual) {
            return null;
        }

        // Nothing is due yet, so the student is not sent to pay: paying would not lift this.
        if (! $overdue) {
            return [
                'message' => 'Your access to this course has been restricted. Please contact an administrator.',
                'code' => 'ACCESS_RESTRICTED',
                'course_id' => (string) $course->id,
            ];
        }

        $defaultCurrency = Currency::platform();
        $currency = Currency::normalize((string) ($course->currency ?: $defaultCurrency)) ?: $defaultCurrency;

        return [
            'message' => 'Outstanding balance required before accessing this content.',
            'code' => 'OUTSTANDING_BALANCE',
            'course_id' => (string) $course->id,
            'currency' => $currency,
            'total_price' => (float) ($enrollment->total_price ?? (float) $course->price),
            'balance_due' => (float) ($enrollment->balance_due ?? 0),
            'payment_deadline' => (string) $enrollment->payment_deadline,
            'manually_restricted' => $manual,
        ];
    }
}
