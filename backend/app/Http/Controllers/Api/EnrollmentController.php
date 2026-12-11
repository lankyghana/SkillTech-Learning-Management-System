<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StudentInstallment;
use App\Support\EnrollmentStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A student's own enrolments. Administrator enrolment management is in
 * App\Http\Controllers\Api\Admin\EnrollmentManagementController.
 */
class EnrollmentController extends Controller
{
    /**
     * Check whether the authenticated user is enrolled in a course. A withdrawn enrolment is not
     * current, so it does not count.
     */
    public function status(Request $request, string $courseId)
    {
        $isEnrolled = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->where('enrollments.student_id', $request->user()->id)
            ->where('enrollments.course_id', $courseId)
            ->exists();

        return response()->json(['isEnrolled' => $isEnrolled]);
    }

    public function studentIndex(Request $request)
    {
        $enrollments = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->where('enrollments.student_id', $request->user()->id)
            ->orderByDesc('enrollments.enrolled_at')
            ->get([
                'enrollments.id',
                'enrollments.course_id',
                'courses.title as course_title',
                'enrollments.enrolled_at',
                'enrollments.payment_status',
                'enrollments.amount_paid',
            ]);

        // Installments past their due date and grace period, from the stored state (#46).
        $overdue = DB::table('student_installments')
            ->whereIn('enrollment_id', $enrollments->pluck('id'))
            ->whereNull('superseded_at')
            ->where('status', StudentInstallment::STATUS_OVERDUE)
            ->groupBy('enrollment_id')
            ->selectRaw('enrollment_id, COUNT(*) as installments')
            ->pluck('installments', 'enrollment_id');

        $enrollments->each(fn ($row) => $row->overdue_installments = (int) ($overdue[$row->id] ?? 0));

        return response()->json($enrollments);
    }
}
