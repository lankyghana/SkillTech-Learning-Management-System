<?php

namespace App\Http\Resources\Admin;

use App\Models\Enrollment;
use App\Services\EnrollmentAccessService;
use App\Support\Currency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Enrollment */
class EnrollmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Enrollment $enrollment */
        $enrollment = $this->resource;
        $student = $enrollment->relationLoaded('student') ? $enrollment->student : null;
        $course = $enrollment->relationLoaded('course') ? $enrollment->course : null;
        $cohort = $enrollment->relationLoaded('cohort') ? $enrollment->cohort : null;
        $status = (string) ($enrollment->getAttribute('status') ?? Enrollment::STATUS_PENDING);
        $withdrawn = $status === Enrollment::STATUS_WITHDRAWN;

        return [
            'id' => (string) $enrollment->id,
            'student' => $student ? [
                'id' => $student->id,
                'name' => $student->full_name ?: $student->name,
                'email' => $student->email,
                'status' => $student->status,
            ] : null,
            'course' => $course ? [
                'id' => (string) $course->id,
                'title' => $course->title,
                'status' => $course->status,
            ] : null,
            'cohort' => $cohort ? [
                'id' => (string) $cohort->id,
                'code' => $cohort->code,
                'name' => $cohort->name,
                'status' => $cohort->status,
            ] : null,
            'status' => $status,
            'payment_status' => $enrollment->payment_status,
            'enrolled_at' => $enrollment->enrolled_at?->toIso8601String(),
            'activated_at' => $enrollment->activated_at?->toIso8601String(),
            'withdrawn_at' => $enrollment->withdrawn_at?->toIso8601String(),
            'completed_at' => $enrollment->completed_at?->toIso8601String(),
            // An enrolment stores no currency of its own: it is the course's.
            'currency' => Currency::forCourse($course?->currency),
            'total_price' => (float) $enrollment->total_price,
            'total_minor' => $this->minor($enrollment->total_price),
            'amount_paid' => (float) $enrollment->amount_paid,
            'paid_minor' => $this->minor($enrollment->amount_paid),
            'balance_due' => (float) $enrollment->balance_due,
            'balance_minor' => $this->minor($enrollment->balance_due),
            'payment_deadline' => $enrollment->payment_deadline?->toIso8601String(),
            // How many installments are overdue; null where the enrolment was not loaded with the count.
            'overdue_installments' => $enrollment->getAttribute('overdue_installments_count') === null
                ? null
                : ($withdrawn ? 0 : (int) $enrollment->getAttribute('overdue_installments_count')),
            'access' => [
                'withdrawn' => $withdrawn,
                'overdue' => ! $withdrawn && EnrollmentAccessService::isOverdue($enrollment),
                'manually_restricted' => EnrollmentAccessService::isManuallyRestricted($enrollment),
            ],
        ];
    }

    private function minor(mixed $decimal): int
    {
        return (int) round(((float) $decimal) * 100);
    }
}
