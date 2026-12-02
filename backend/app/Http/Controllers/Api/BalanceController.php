<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Services\EnrollmentAccessService;
use App\Support\Currency;
use App\Support\EnrollmentStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BalanceController extends Controller
{
    public function summary(Request $request, string $courseId)
    {
        $user = $request->user();
        if (! $user) {
            throw new \Illuminate\Auth\AuthenticationException;
        }

        $enrollment = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->where('student_id', $user->id)
            ->where('course_id', $courseId)
            ->first(['total_price', 'amount_paid', 'balance_due', 'payment_deadline', 'access_locked']);

        if (! $enrollment) {
            return response()->json([
                'code' => 'NOT_FOUND',
                'message' => 'Resource not found.',
            ], 404);
        }

        $course = Course::query()->find($courseId);
        if (! $course) {
            return response()->json([
                'code' => 'NOT_FOUND',
                'message' => 'Resource not found.',
            ], 404);
        }

        $defaultCurrency = Currency::platform();
        $currency = Currency::normalize((string) ($course->currency ?: $defaultCurrency)) ?: $defaultCurrency;

        return response()->json([
            'course' => [
                'id' => (string) $course->id,
                'title' => (string) $course->title,
            ],
            'currency' => $currency,
            'total_price' => (float) ($enrollment->total_price ?? (float) $course->price),
            'amount_paid' => (float) ($enrollment->amount_paid ?? 0),
            'balance_due' => (float) ($enrollment->balance_due ?? 0),
            'payment_deadline' => $enrollment->payment_deadline ? (string) $enrollment->payment_deadline : null,
            // access_locked is the effective state (overdue or manual), matching EnrollmentAccessService.
            'access_locked' => EnrollmentAccessService::isOverdue($enrollment)
                || EnrollmentAccessService::isManuallyRestricted($enrollment),
            'manually_restricted' => EnrollmentAccessService::isManuallyRestricted($enrollment),
        ]);
    }
}
