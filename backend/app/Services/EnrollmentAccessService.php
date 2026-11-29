<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Enrollment;
use App\Support\Currency;
use App\Support\EnrollmentAccess\InstallmentEligibilityContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

final class EnrollmentAccessService
{
    public function __construct(private readonly InstallmentEligibilityContract $installmentEligibility)
    {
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

        if (! Gate::forUser($user)->allows('access', $enrollment)) {
            return EnrollmentAccessDecision::deny(403, [
                'code' => 'FORBIDDEN',
                'message' => 'Forbidden.',
            ]);
        }

        $balancePayload = $this->balancePayload($enrollment, $course);
        if ($balancePayload !== null) {
            return EnrollmentAccessDecision::deny(403, $balancePayload);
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

        return (string) $course->instructor_id === (string) $user->getAuthIdentifier();
    }

    private function balancePayload(Enrollment $enrollment, Course $course): ?array
    {
        $balanceDue = (float) ($enrollment->balance_due ?? 0);
        $deadline = $enrollment->payment_deadline;
        $manualLocked = (bool) ($enrollment->access_locked ?? false);
        $deadlineReached = $deadline && now()->greaterThanOrEqualTo($deadline);

        if (! $manualLocked && ! ($balanceDue > 0 && $deadlineReached)) {
            return null;
        }

        $defaultCurrency = Currency::platform();
        $currency = Currency::normalize((string) ($course->currency ?: $defaultCurrency)) ?: $defaultCurrency;

        return [
            'message' => 'Outstanding balance required before accessing this content.',
            'code' => 'OUTSTANDING_BALANCE',
            'course_id' => (string) $course->id,
            'currency' => $currency,
            'total_price' => (float) ($enrollment->total_price ?? (float) $course->price),
            'balance_due' => $balanceDue,
            'payment_deadline' => $deadline ? (string) $deadline : null,
        ];
    }
}
