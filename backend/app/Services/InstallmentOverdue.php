<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\StudentInstallment;
use App\Services\Admin\InstallmentSchedule;
use App\Support\EnrollmentStatus;
use App\Support\Payments\StudentPaymentLock;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The scheduled overdue determination (#46). It works out the state of every current installment
 * with the one rule in InstallmentSchedule (unpaid, and today is after the due date plus the grace
 * days that were fixed when the schedule was issued) and keeps it in student_installments.status.
 *
 * The grace days come from the plan (or the platform default setting) when a schedule is issued,
 * and are stored as grace_ends_on. Nothing here is a constant.
 *
 * Safe to repeat: a row is written only when its state changes, so a second run on the same day
 * writes nothing. It creates no notice, notification or restriction. Those are raised by their own
 * jobs (#49 reminders, #47 restrictions), which read the same rule, so a repeat here cannot
 * duplicate them.
 */
final class InstallmentOverdue
{
    /**
     * Bring every installment up to date. One enrolment that fails is reported and does not stop
     * the others.
     *
     * @param  bool  $dryRun  count what would change and write nothing
     * @return array{enrolments: int, changed: int, became_overdue: int, cleared: int, overdue: int, failed: int}
     */
    public function run(?CarbonInterface $today = null, bool $dryRun = false): array
    {
        $today ??= Carbon::today();
        $totals = ['enrolments' => 0, 'changed' => 0, 'became_overdue' => 0, 'cleared' => 0, 'overdue' => 0, 'failed' => 0];

        $ids = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->whereIn('id', DB::table('student_installments')->whereNull('superseded_at')->select('enrollment_id'))
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $enrollmentId) {
            try {
                $result = $this->sync((string) $enrollmentId, $today, $dryRun);
            } catch (Throwable $e) {
                report($e);
                $totals['failed']++;

                continue;
            }

            $totals['enrolments']++;
            foreach (['changed', 'became_overdue', 'cleared', 'overdue'] as $key) {
                $totals[$key] += $result[$key];
            }
        }

        return $totals;
    }

    /**
     * Bring one enrolment's installments up to date. Also called after a payment is confirmed, so
     * that a student who has just paid is not left marked overdue until the next run.
     *
     * @return array{changed: int, became_overdue: int, cleared: int, overdue: int}
     */
    public function sync(string $enrollmentId, ?CarbonInterface $today = null, bool $dryRun = false): array
    {
        $today ??= Carbon::today();
        $none = ['changed' => 0, 'became_overdue' => 0, 'cleared' => 0, 'overdue' => 0];

        // A payment confirmation may be uploaded before the migration that adds the column.
        if (! Schema::hasColumn('student_installments', 'status')) {
            return $none;
        }

        $studentId = DB::table('enrollments')->where('id', $enrollmentId)->value('student_id');
        if ($studentId === null) {
            return $none;
        }

        DB::beginTransaction();

        try {
            // First, so that a payment cannot be confirmed between reading what is paid and writing.
            StudentPaymentLock::acquire($studentId);

            $enrolment = DB::table('enrollments')->where('id', $enrollmentId)->first(['id', 'student_id', 'course_id', 'status']);
            if ($enrolment === null || EnrollmentStatus::isWithdrawn($enrolment)) {
                DB::rollBack();

                return $none;
            }

            // A waived installment is an administrator's decision, never changed here.
            $rows = StudentInstallment::query()
                ->where('enrollment_id', $enrollmentId)
                ->whereNull('superseded_at')
                ->where('status', '<>', StudentInstallment::STATUS_WAIVED)
                ->orderBy('sequence')
                ->get();

            $result = $none;

            if ($rows->isNotEmpty()) {
                $paid = InstallmentSchedule::paidMinor($studentId, (string) $enrolment->course_id, (string) $rows->first()->currency);
                $states = collect(InstallmentSchedule::allocate($rows, $paid, $today))->pluck('status', 'id');

                foreach ($rows as $row) {
                    $new = $states[(string) $row->id];
                    $old = (string) $row->status;

                    if ($new === InstallmentSchedule::OVERDUE) {
                        $result['overdue']++;
                    }
                    if ($new === $old) {
                        continue;
                    }

                    $result['changed']++;
                    $result['became_overdue'] += $new === InstallmentSchedule::OVERDUE ? 1 : 0;
                    $result['cleared'] += $old === InstallmentSchedule::OVERDUE ? 1 : 0;

                    if (! $dryRun) {
                        // Only if nobody changed it since it was read.
                        DB::table('student_installments')->where('id', $row->id)->where('status', $old)
                            ->update(['status' => $new, 'updated_at' => now()]);
                    }
                }
            }

            DB::commit();

            return $result;
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }
    }

    /** How many installments are overdue by the stored state, on enrolments that are not withdrawn. */
    public static function overdueCount(?string $courseId = null): int
    {
        return (int) StudentInstallment::query()
            ->join('enrollments', 'enrollments.id', '=', 'student_installments.enrollment_id')
            ->whereNull('student_installments.superseded_at')
            ->where('student_installments.status', StudentInstallment::STATUS_OVERDUE)
            ->where('enrollments.status', '<>', Enrollment::STATUS_WITHDRAWN)
            ->when($courseId, fn ($query) => $query->where('enrollments.course_id', $courseId))
            ->count();
    }
}
