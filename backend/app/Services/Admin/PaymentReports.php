<?php

namespace App\Services\Admin;

use App\Models\Enrollment;
use App\Models\Payment;
use App\Models\StudentInstallment;
use App\Support\Admin\Listing;
use App\Support\Admin\PaymentQuery;
use App\Support\Currency;
use App\Support\Payments\PaymentSettlement;
use App\Support\Payments\VerificationMismatch;
use App\Support\Payments\WithdrawnEnrollmentPayment;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only financial reports for administrators. Nothing here writes a row, and amounts in
 * different currencies are never added together: every total is one entry per currency.
 */
final class PaymentReports
{
    /** Most enrolments the overdue-installments report looks at in one request. */
    public const MAX_ENROLMENTS = 2000;

    /** Most rows each reconciliation section returns; the section's `total` is always the full count. */
    public const SECTION_LIMIT = 100;

    /**
     * The platform's payment position at a glance, one entry per currency, never added together:
     * what has been collected (every successful payment, the same figure the payments list totals
     * show), what is still owed on open enrolments, and the installments past due date plus grace.
     * Each figure is the one its own report gives, so any of them can be followed to its records.
     *
     * @return array{as_of: string, currencies: list<array<string, mixed>>, overdue_truncated: bool}
     */
    public function overview(?Carbon $today = null): array
    {
        $today ??= Carbon::today();
        $rows = [];
        $entry = fn (?string $currency): array => [
            'currency' => $currency, 'collected_minor' => 0, 'collected_count' => 0,
            'outstanding_minor' => 0, 'outstanding_enrolments' => 0, 'overdue_installments' => 0, 'overdue_minor' => 0,
        ];

        foreach (PaymentQuery::totals(PaymentQuery::filtered(new Request)) as $total) {
            $currency = $total['currency'] ?: null;
            $rows[(string) $currency] ??= $entry($currency);
            $rows[(string) $currency]['collected_minor'] += (int) $total['successful_minor'];
            $rows[(string) $currency]['collected_count'] += (int) $total['successful_count'];
        }
        foreach ($this->outstanding(null) as $owed) {
            $rows[(string) $owed['currency']] ??= $entry($owed['currency']);
            $rows[(string) $owed['currency']]['outstanding_minor'] += $owed['outstanding_minor'];
            $rows[(string) $owed['currency']]['outstanding_enrolments'] += $owed['enrolments'];
        }
        $overdue = $this->overdueInstallments(new Request, $today);
        foreach ($overdue['totals'] as $late) {
            $rows[(string) $late['currency']] ??= $entry($late['currency']);
            $rows[(string) $late['currency']]['overdue_installments'] += $late['installments'];
            $rows[(string) $late['currency']]['overdue_minor'] += $late['overdue_minor'];
        }
        ksort($rows);

        return ['as_of' => $today->toDateString(), 'currencies' => array_values($rows), 'overdue_truncated' => $overdue['truncated']];
    }

    /**
     * What is still owed, by currency, on enrolments that are not withdrawn.
     *
     * @return list<array{currency: ?string, enrolments: int, outstanding_minor: int, overdue_enrolments: int, overdue_minor: int, credit_enrolments: int, credit_minor: int}>
     */
    public function outstanding(?string $courseId): array
    {
        $now = now();
        $minor = 'ROUND(enrollments.balance_due * 100)';
        $overdue = 'enrollments.payment_deadline IS NOT NULL AND enrollments.payment_deadline <= ?';

        $rows = DB::table('enrollments')
            ->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->where('enrollments.balance_due', '>', 0)
            ->where('enrollments.status', '<>', Enrollment::STATUS_WITHDRAWN)
            ->when($courseId, fn ($query) => $query->where('enrollments.course_id', $courseId))
            ->groupBy('courses.currency')
            ->selectRaw(
                "courses.currency as currency, COUNT(*) as enrolments, SUM({$minor}) as outstanding_minor,
                 SUM(CASE WHEN {$overdue} THEN 1 ELSE 0 END) as overdue_enrolments,
                 SUM(CASE WHEN {$overdue} THEN {$minor} ELSE 0 END) as overdue_minor",
                [$now, $now],
            )
            ->get();

        // Paid above the agreed total (#44), by currency: credit an administrator may refund.
        $credits = DB::table('enrollments')
            ->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->where('enrollments.total_price', '>', 0)
            ->whereColumn('enrollments.amount_paid', '>', 'enrollments.total_price')
            ->when($courseId, fn ($query) => $query->where('enrollments.course_id', $courseId))
            ->groupBy('courses.currency')
            ->selectRaw('courses.currency as currency, COUNT(*) as enrolments, SUM(ROUND((enrollments.amount_paid - enrollments.total_price) * 100)) as credit_minor')
            ->get();

        // A course with no currency of its own uses the platform currency: merge those into one entry.
        $empty = fn (?string $currency) => ['currency' => $currency, 'enrolments' => 0, 'outstanding_minor' => 0, 'overdue_enrolments' => 0, 'overdue_minor' => 0, 'credit_enrolments' => 0, 'credit_minor' => 0];
        $byCurrency = [];
        foreach ($rows as $row) {
            $currency = Currency::forCourse($row->currency) ?: null;
            $key = (string) $currency;
            $byCurrency[$key] ??= $empty($currency);
            $byCurrency[$key]['enrolments'] += (int) $row->enrolments;
            $byCurrency[$key]['outstanding_minor'] += (int) round((float) $row->outstanding_minor);
            $byCurrency[$key]['overdue_enrolments'] += (int) $row->overdue_enrolments;
            $byCurrency[$key]['overdue_minor'] += (int) round((float) $row->overdue_minor);
        }
        foreach ($credits as $row) {
            $currency = Currency::forCourse($row->currency) ?: null;
            $key = (string) $currency;
            $byCurrency[$key] ??= $empty($currency);
            $byCurrency[$key]['credit_enrolments'] += (int) $row->enrolments;
            $byCurrency[$key]['credit_minor'] += (int) round((float) $row->credit_minor);
        }
        ksort($byCurrency);

        return array_values($byCurrency);
    }

    /**
     * Installments that are unpaid and past due date plus grace, from the schedules currently in
     * force. Sorted by due date, oldest first.
     *
     * @return array{rows: list<array<string, mixed>>, totals: list<array<string, mixed>>, truncated: bool}
     */
    public function overdueInstallments(Request $request, ?Carbon $today = null): array
    {
        $today ??= Carbon::today();

        $candidates = StudentInstallment::query()
            ->join('enrollments', 'enrollments.id', '=', 'student_installments.enrollment_id')
            ->join('users', 'users.id', '=', 'enrollments.student_id')
            ->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->whereNull('student_installments.superseded_at')
            ->where('student_installments.grace_ends_on', '<', $today->toDateString())
            ->where('enrollments.status', '<>', Enrollment::STATUS_WITHDRAWN);

        if ($request->filled('course_id')) {
            $candidates->where('enrollments.course_id', $request->query('course_id'));
        }
        if ($request->filled('student_id')) {
            $candidates->where('enrollments.student_id', (int) $request->query('student_id'));
        }
        if ($request->filled('search')) {
            Listing::likeAny($candidates, ['users.name', 'users.full_name', 'users.email', 'courses.title'], (string) $request->query('search'));
        }

        $ids = $candidates->distinct()->orderBy('student_installments.enrollment_id')
            ->limit(self::MAX_ENROLMENTS + 1)->pluck('student_installments.enrollment_id')->all();
        $truncated = count($ids) > self::MAX_ENROLMENTS;
        $ids = array_slice($ids, 0, self::MAX_ENROLMENTS);

        if ($ids === []) {
            return ['rows' => [], 'totals' => [], 'truncated' => false];
        }

        $enrolments = DB::table('enrollments')->whereIn('id', $ids)->get(['id', 'student_id', 'course_id'])->keyBy('id');
        $schedules = StudentInstallment::query()->whereIn('enrollment_id', $ids)->whereNull('superseded_at')->get()->groupBy('enrollment_id');
        $payments = Payment::query()
            ->withRefunded()
            ->whereIn('student_id', $enrolments->pluck('student_id')->unique()->all())
            ->where('status', Payment::SUCCESSFUL)
            ->get(['id', 'student_id', 'course_id', 'amount', 'amount_minor', 'currency'])
            ->groupBy(fn (Payment $payment) => $payment->student_id . '|' . $payment->course_id);
        $students = DB::table('users')->whereIn('id', $enrolments->pluck('student_id')->unique()->all())->get(['id', 'name', 'full_name', 'email'])->keyBy('id');
        $courses = DB::table('courses')->whereIn('id', $enrolments->pluck('course_id')->unique()->all())->get(['id', 'title'])->keyBy('id');

        $rows = [];
        foreach ($ids as $enrollmentId) {
            $enrolment = $enrolments[$enrollmentId] ?? null;
            $schedule = $schedules[$enrollmentId] ?? null;
            if (! $enrolment || ! $schedule) {
                continue;
            }

            $currency = (string) $schedule->first()->currency;
            $paid = InstallmentSchedule::sumMinor($payments[$enrolment->student_id . '|' . $enrolment->course_id] ?? [], $currency);
            $student = $students[$enrolment->student_id] ?? null;
            $course = $courses[$enrolment->course_id] ?? null;

            foreach (InstallmentSchedule::allocate($schedule, $paid, $today) as $installment) {
                if ($installment['status'] !== InstallmentSchedule::OVERDUE) {
                    continue;
                }
                $rows[] = $installment + [
                    'enrollment_id' => (string) $enrollmentId,
                    'student' => $student ? ['id' => $student->id, 'name' => $student->full_name ?: $student->name, 'email' => $student->email] : null,
                    'course' => $course ? ['id' => (string) $course->id, 'title' => $course->title] : null,
                    'days_overdue' => (int) Carbon::parse($installment['grace_ends_on'])->diffInDays($today),
                ];
            }
        }

        usort($rows, fn (array $a, array $b) => [$a['due_on'], $a['enrollment_id'], $a['sequence']] <=> [$b['due_on'], $b['enrollment_id'], $b['sequence']]);

        $totals = [];
        foreach ($rows as $row) {
            $totals[$row['currency']] ??= ['currency' => $row['currency'], 'installments' => 0, 'overdue_minor' => 0];
            $totals[$row['currency']]['installments']++;
            $totals[$row['currency']]['overdue_minor'] += $row['outstanding_minor'];
        }
        ksort($totals);

        return ['rows' => $rows, 'totals' => array_values($totals), 'truncated' => $truncated];
    }

    /**
     * Places where the records disagree with each other. Report only: nothing is corrected.
     *
     * @return array<string, mixed>
     */
    public function reconciliation(int $staleHours): array
    {
        $sums = DB::table('payments')
            ->where('status', Payment::SUCCESSFUL)
            ->groupBy('student_id', 'course_id')
            ->selectRaw('student_id, course_id, SUM(amount) as paid_sum, COUNT(DISTINCT currency) as currencies');

        $mismatch = DB::table('enrollments')
            ->leftJoinSub($sums, 'p', fn ($join) => $join->on('p.student_id', '=', 'enrollments.student_id')->on('p.course_id', '=', 'enrollments.course_id'))
            ->whereRaw('ABS(enrollments.amount_paid - COALESCE(p.paid_sum, 0)) > 0.005');

        $mismatchRows = (clone $mismatch)
            ->orderBy('enrollments.id')->limit(self::SECTION_LIMIT)
            ->get(['enrollments.id', 'enrollments.student_id', 'enrollments.course_id', 'enrollments.amount_paid', DB::raw('COALESCE(p.paid_sum, 0) as payments_total'), DB::raw('COALESCE(p.currencies, 0) as currencies')])
            ->map(fn ($row) => [
                'enrollment_id' => (string) $row->id,
                'student_id' => (int) $row->student_id,
                'course_id' => (string) $row->course_id,
                'recorded_paid_minor' => (int) round(((float) $row->amount_paid) * 100),
                'payments_total_minor' => (int) round(((float) $row->payments_total) * 100),
                'mixed_currencies' => (int) $row->currencies > 1,
            ])->all();

        $withoutEnrolment = Payment::query()->where('status', Payment::SUCCESSFUL)
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('enrollments')
                ->whereColumn('enrollments.student_id', 'payments.student_id')->whereColumn('enrollments.course_id', 'payments.course_id'));

        $stale = Payment::query()->where('status', Payment::PENDING)->where('created_at', '<', now()->subHours($staleHours));

        $report = [
            'stale_hours' => $staleHours,
            'enrolment_amount_mismatches' => ['total' => (clone $mismatch)->count(), 'items' => $mismatchRows],
            'successful_without_enrolment' => ['total' => (clone $withoutEnrolment)->count(), 'payments' => $withoutEnrolment->orderBy('created_at')->limit(self::SECTION_LIMIT)->get()],
            'stale_pending' => ['total' => (clone $stale)->count(), 'payments' => $stale->orderBy('created_at')->limit(self::SECTION_LIMIT)->get()],
            'verified_at_available' => PaymentSettlement::recordsVerifiedAt(),
        ];

        // Provider amount or currency differed from what was expected (recorded by settlement itself).
        $mismatches = VerificationMismatch::entries()->groupBy('payment_id');
        $mismatched = Payment::query()->whereKey($mismatches->keys()->all());
        $report['verification_mismatches'] = [
            'total' => (clone $mismatched)->count(),
            'payments' => $mismatched->orderByDesc('created_at')->limit(self::SECTION_LIMIT)->get(),
            'details' => $mismatches->map->values()->all(),
        ];

        // Payments that settled after their enrolment was withdrawn (flagged by settlement itself).
        if (Schema::hasTable('payment_reviews')) {
            $late = WithdrawnEnrollmentPayment::flagged();
            $report['received_on_withdrawn_enrolment'] = ['total' => (clone $late)->count(), 'payments' => $late->orderBy('payments.created_at')->limit(self::SECTION_LIMIT)->get()];
        }

        if ($report['verified_at_available']) {
            $unverified = Payment::query()->where('status', Payment::SUCCESSFUL)->whereNull('verified_at');
            $report['successful_unverified'] = ['total' => (clone $unverified)->count(), 'payments' => $unverified->orderBy('created_at')->limit(self::SECTION_LIMIT)->get()];
        }

        return $report;
    }
}
