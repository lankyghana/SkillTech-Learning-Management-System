<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\EnrollmentAccessService;
use App\Support\Currency;
use App\Support\EnrollmentStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Which of the student's courses are paused, and why (#63). It reads the same rules that block
 * course content (EnrollmentAccessService): an overdue balance, released by paying, or an
 * administrator's hold, released only by an administrator. Payments, notices and the profile are
 * never paused, so the student can always see this and pay. Nothing here is cached: the portal
 * asks again and the paused state disappears as soon as the restriction is released.
 */
class StudentRestrictionsController extends Controller
{
    public const CAUSE_OVERDUE = 'overdue_balance';

    public const CAUSE_HOLD = 'admin_hold';

    public function __invoke(Request $request): JsonResponse
    {
        $rows = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->where('enrollments.student_id', $request->user()->id)
            ->orderBy('courses.title')
            ->get([
                'enrollments.course_id', 'enrollments.total_price', 'enrollments.amount_paid', 'enrollments.balance_due',
                'enrollments.payment_deadline', 'enrollments.access_locked', 'courses.title as course_title',
                'courses.currency as course_currency', 'courses.price as course_price',
            ]);

        $restrictions = $rows
            ->filter(fn ($row) => EnrollmentAccessService::isOverdue($row) || EnrollmentAccessService::isManuallyRestricted($row))
            ->map(fn ($row) => $this->present($row))
            ->values();

        return response()->json([
            'data' => [
                'restricted' => $restrictions->isNotEmpty(),
                'restrictions' => $restrictions,
            ],
        ]);
    }

    private function present(object $row): array
    {
        $overdue = EnrollmentAccessService::isOverdue($row);
        $hold = EnrollmentAccessService::isManuallyRestricted($row);
        $platform = Currency::platform();
        $deadline = $row->payment_deadline ? Carbon::parse($row->payment_deadline) : null;

        return [
            'course_id' => (string) $row->course_id,
            'course_title' => (string) $row->course_title,
            // An administrator's hold is named first: paying alone does not lift it.
            'cause' => $hold ? self::CAUSE_HOLD : self::CAUSE_OVERDUE,
            'overdue' => $overdue,
            'admin_hold' => $hold,
            // Only an overdue balance is released by paying.
            'can_pay_to_release' => $overdue && ! $hold,
            'currency' => Currency::normalize((string) ($row->course_currency ?: $platform)) ?: $platform,
            'total_price' => (float) ($row->total_price ?? $row->course_price ?? 0),
            'amount_paid' => (float) ($row->amount_paid ?? 0),
            'balance_due' => (float) ($row->balance_due ?? 0),
            'payment_deadline' => $deadline?->toIso8601String(),
            'paused_since' => $overdue ? $deadline?->toIso8601String() : null,
            'days_overdue' => $overdue && $deadline ? (int) $deadline->copy()->startOfDay()->diffInDays(now()->startOfDay()) : 0,
        ];
    }
}
