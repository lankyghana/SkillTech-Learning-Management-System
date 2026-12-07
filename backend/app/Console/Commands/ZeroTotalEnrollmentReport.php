<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lists the enrolments whose stored total price is 0, with what an administrator needs to decide
 * about each: its statuses, its payments and whether a schedule was issued to it. Read-only: it
 * runs SELECT statements and nothing else, and prints ids, never names or email addresses.
 *
 * A total of 0 is not always wrong (an enrolment in a course that was free), so nothing is
 * classified as owing or paid. See docs/implementation/PHASE_3_COURSE_PRICING_POLICY_DECISION.md.
 *
 * Usage: php artisan enrollments:zero-total-report [--json]
 * Works on a database that has not run the Phase 3 migrations: what is missing is reported as such.
 */
class ZeroTotalEnrollmentReport extends Command
{
    protected $signature = 'enrollments:zero-total-report {--json : Print the whole report as JSON}';

    protected $description = 'Report enrolments with a stored total price of 0 (read-only)';

    public function handle(): int
    {
        $report = $this->report();

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->line("Enrolments with a stored total of 0: {$report['total']}");
        $this->line("  in a course that has a price now: {$report['on_priced_courses']}");
        $this->line("  with a confirmed payment: {$report['with_confirmed_payment']}");
        $this->line('  with an issued schedule: ' . ($report['with_schedule'] ?? 'unknown (no schedule table)'));
        $this->line('  by payment status: ' . json_encode((object) $report['by_payment_status']));
        $this->line('  by enrolment status: ' . ($report['by_status'] === null ? 'unknown (no status column)' : json_encode((object) $report['by_status'])));

        if ($report['enrollments'] !== []) {
            $this->table(
                ['Enrolment', 'Course price now', 'Payment status', 'Status', 'Paid', 'Balance', 'Payments', 'Schedule rows'],
                array_map(fn (array $row) => [
                    $row['enrollment_id'],
                    $row['course_price'],
                    $row['payment_status'],
                    $row['status'] ?? '?',
                    $row['amount_paid'],
                    $row['balance_due'],
                    implode('; ', array_map(fn (array $p) => "{$p['count']} {$p['status']} {$p['currency']} {$p['amount_minor']}", $row['payments'])) ?: 'none',
                    $row['schedule_rows'] ?? '?',
                ], $report['enrollments']),
            );
        }

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function report(): array
    {
        $hasStatus = Schema::hasColumn('enrollments', 'status');
        $hasSchedules = Schema::hasTable('student_installments');

        $rows = DB::table('enrollments')
            ->leftJoin('courses', 'courses.id', '=', 'enrollments.course_id')
            ->where(fn ($query) => $query->where('enrollments.total_price', 0)->orWhereNull('enrollments.total_price'))
            ->orderBy('enrollments.id')
            ->get(array_merge([
                'enrollments.id', 'enrollments.student_id', 'enrollments.course_id', 'enrollments.payment_status',
                'enrollments.amount_paid', 'enrollments.balance_due', 'courses.price as course_price',
            ], $hasStatus ? ['enrollments.status'] : []));

        $enrollments = $rows->map(function (object $row) use ($hasStatus, $hasSchedules) {
            // By student and course, which is how what was paid is counted. One line per status and
            // currency: amounts in different currencies are never added together.
            $payments = DB::table('payments')
                ->where('student_id', $row->student_id)
                ->where('course_id', $row->course_id)
                ->get(['status', 'currency', 'amount'])
                ->groupBy(fn (object $p) => $p->status . '|' . strtoupper((string) $p->currency))
                ->sortKeys()
                ->map(fn (Collection $group) => [
                    'status' => $group->first()->status,
                    'currency' => strtoupper((string) $group->first()->currency) ?: null,
                    'count' => $group->count(),
                    'amount_minor' => (int) $group->sum(fn (object $p) => (int) round(((float) $p->amount) * 100)),
                ])
                ->values()
                ->all();

            return [
                'enrollment_id' => (string) $row->id,
                'student_id' => $row->student_id,
                'course_id' => (string) $row->course_id,
                'course_price' => (float) $row->course_price,
                'payment_status' => (string) $row->payment_status,
                'status' => $hasStatus ? (string) $row->status : null,
                'amount_paid' => (float) $row->amount_paid,
                'balance_due' => (float) $row->balance_due,
                'payments' => $payments,
                'schedule_rows' => $hasSchedules
                    ? DB::table('student_installments')->where('enrollment_id', $row->id)->count()
                    : null,
            ];
        });

        return [
            'total' => $enrollments->count(),
            'on_priced_courses' => $enrollments->where('course_price', '>', 0)->count(),
            'with_confirmed_payment' => $enrollments->filter(fn (array $e) => in_array('successful', array_column($e['payments'], 'status'), true))->count(),
            'with_schedule' => $hasSchedules ? $enrollments->where('schedule_rows', '>', 0)->count() : null,
            'by_payment_status' => $enrollments->countBy('payment_status')->all(),
            'by_status' => $hasStatus ? $enrollments->countBy('status')->all() : null,
            'enrollments' => $enrollments->values()->all(),
        ];
    }
}
