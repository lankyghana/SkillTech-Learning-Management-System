<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IssueInstallmentScheduleRequest;
use App\Models\Enrollment;
use App\Services\Admin\InstallmentPlans;
use App\Services\Admin\InstallmentSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The installment schedule of one enrolment. */
class EnrollmentInstallmentController extends Controller
{
    public function __construct(private readonly InstallmentPlans $plans) {}

    public function show(Request $request, string $enrollment): JsonResponse
    {
        $row = Enrollment::query()->findOrFail($enrollment);

        return response()->json([
            'data' => InstallmentSchedule::forEnrollment((string) $row->id, $row->student_id, (string) $row->course_id),
        ]);
    }

    public function store(IssueInstallmentScheduleRequest $request, string $enrollment): JsonResponse
    {
        $issued = $this->plans->issue(
            $request->user(),
            $enrollment,
            (string) $request->validated('plan_id'),
            (string) $request->validated('reason'),
        );

        // 200 when the enrolment already had this version of the plan, so nothing was written.
        return response()->json(['data' => $issued['schedule']], $issued['created'] ? 201 : 200);
    }
}
