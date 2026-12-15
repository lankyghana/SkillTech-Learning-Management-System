<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Admin\InstallmentSchedule;
use App\Support\Currency;
use App\Support\EnrollmentStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A student's own installment schedule for one enrolment (#43). The enrolment is looked up by the
 * signed-in student as well as by id, so another student's id is simply not found. Like payments,
 * it stays readable while course content is paused, so the student can see what to pay.
 */
class StudentInstallmentController extends Controller
{
    public function __invoke(Request $request, string $enrollment): JsonResponse
    {
        $row = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->where('enrollments.id', $enrollment)
            ->where('enrollments.student_id', $request->user()->id)
            ->first([
                'enrollments.id', 'enrollments.course_id', 'enrollments.total_price', 'enrollments.amount_paid',
                'enrollments.balance_due', 'courses.title as course_title', 'courses.currency as course_currency',
            ]);
        abort_if($row === null, 404, 'Enrolment not found.');

        $installments = InstallmentSchedule::forEnrollment((string) $row->id, $request->user()->id, (string) $row->course_id);

        return response()->json([
            'data' => [
                'enrollment_id' => (string) $row->id,
                'course' => ['id' => (string) $row->course_id, 'title' => (string) $row->course_title],
                // The schedule's own currency, fixed when it was issued.
                'currency' => $installments[0]['currency'] ?? Currency::forCourse($row->course_currency),
                // What the enrolment owes is authoritative; the schedule only says by when.
                'total_minor' => $this->minor($row->total_price),
                'paid_minor' => $this->minor($row->amount_paid),
                'balance_minor' => $this->minor($row->balance_due),
                'installments' => $installments,
                // What is past its due date and grace period, from the same rule as the rows above.
                'overdue' => [
                    'installments' => count(array_filter($installments, fn (array $i) => $i['overdue'])),
                    'outstanding_minor' => (int) array_sum(array_map(fn (array $i) => $i['overdue'] ? $i['outstanding_minor'] : 0, $installments)),
                ],
            ],
        ]);
    }

    private function minor(mixed $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }
}
