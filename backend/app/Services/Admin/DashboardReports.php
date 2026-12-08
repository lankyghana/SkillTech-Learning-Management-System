<?php

namespace App\Services\Admin;

use App\Http\Resources\Admin\AuditLogResource;
use App\Models\Cohort;
use App\Models\Payment;
use App\Models\SecurityAuditLog;
use App\Support\Admin\PaymentQuery;
use App\Support\EnrollmentStatus;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Everything the administrator dashboard shows, so that the page needs one request (#28).
 * Read-only. Counts are grouped queries, not one query per card, and money is never added
 * across currencies.
 */
final class DashboardReports
{
    private const WEEKS = 7;

    private const ACTIVITY_ENTRIES = 4;

    /** The same age the payments screens use before a pending payment counts as stuck. */
    private const STALE_HOURS = 24;

    public function __construct(private readonly PaymentReports $reports) {}

    /** @return array{total: int, student: int, instructor: int, admin: int} */
    public function users(): array
    {
        $byRole = DB::table('users')->groupBy('role')->selectRaw('role, COUNT(*) as n')->pluck('n', 'role');

        return [
            'total' => (int) $byRole->sum(),
            'student' => (int) ($byRole['student'] ?? 0),
            'instructor' => (int) ($byRole['instructor'] ?? 0),
            'admin' => (int) ($byRole['admin'] ?? 0),
        ];
    }

    /**
     * A course counts as published when either its flag or its status says so, the same rule that
     * decides whether a student can be enrolled in it. Each course is counted once.
     *
     * @return array{total: int, published: int, draft: int, archived: int}
     */
    public function courses(): array
    {
        $counts = ['total' => 0, 'published' => 0, 'draft' => 0, 'archived' => 0];
        $groups = DB::table('courses')->groupBy('status', 'published')->selectRaw('status, published, COUNT(*) as n')->get();

        foreach ($groups as $group) {
            $state = match (true) {
                (bool) $group->published || $group->status === 'published' => 'published',
                $group->status === 'archived' => 'archived',
                default => 'draft',
            };
            $counts[$state] += (int) $group->n;
            $counts['total'] += (int) $group->n;
        }

        return $counts;
    }

    /** @return array{total: int, draft: int, active: int, archived: int}|null */
    public function cohorts(): ?array
    {
        return $this->section(function () {
            $byStatus = DB::table('cohorts')->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status');
            $counts = ['total' => (int) $byStatus->sum()];
            foreach (Cohort::STATUSES as $status) {
                $counts[$status] = (int) ($byStatus[$status] ?? 0);
            }

            return $counts;
        });
    }

    /** Every enrolment except failed ones and those an administrator withdrew. */
    public function enrollments(): int
    {
        return (int) EnrollmentStatus::exceptWithdrawn(
            DB::table('enrollments')->where('payment_status', '!=', 'failed')
        )->count();
    }

    /**
     * Successful payments for this month, last month up to the same day, and each of the last seven
     * weeks (Monday to Sunday). Payments are counted by the day they were started, as on the
     * payments list. `$today` is the viewer's calendar date.
     *
     * @return array{this_month: array, last_month: array, weeks: list<array>}|null
     */
    public function collections(CarbonInterface $today): ?array
    {
        return $this->section(function () use ($today) {
            $month = $today->copy()->startOfMonth();
            $previous = $month->copy()->subMonthNoOverflow();
            $monday = $today->copy()->startOfWeek(CarbonInterface::MONDAY);

            $periods = [
                'this_month' => [$month, $month->copy()->endOfMonth()],
                'last_month' => [$previous, $previous->copy()->day(min($today->day, $previous->daysInMonth))],
            ];
            for ($back = self::WEEKS - 1; $back >= 0; $back--) {
                $start = $monday->copy()->subWeeks($back);
                $periods[] = [$start, $start->copy()->addDays(6)];
            }

            // One query over the whole span, then each period takes its own days from the result.
            $days = PaymentQuery::filtered(new Request([
                'status' => Payment::SUCCESSFUL,
                'from' => min(array_column($periods, 0))->toDateString(),
                'to' => max(array_column($periods, 1))->toDateString(),
            ]))
                ->toBase()
                ->selectRaw('DATE(payments.created_at) as day, payments.currency as currency, SUM(' . PaymentQuery::minorSql() . ') as minor')
                ->groupByRaw('DATE(payments.created_at), payments.currency')
                ->get();

            $total = function (array $period) use ($days): array {
                [$from, $to] = [$period[0]->toDateString(), $period[1]->toDateString()];
                $totals = $days->filter(fn ($row) => $row->day >= $from && $row->day <= $to)
                    ->groupBy('currency')
                    ->sortKeys()
                    ->map(fn ($rows) => [
                        'currency' => $rows->first()->currency,
                        'successful_minor' => (int) round((float) $rows->sum('minor')),
                    ])
                    ->values()
                    ->all();

                return ['from' => $from, 'to' => $to, 'totals' => $totals];
            };

            return [
                'this_month' => $total($periods['this_month']),
                'last_month' => $total($periods['last_month']),
                'weeks' => array_map($total, array_values(array_slice($periods, 2))),
            ];
        });
    }

    /** What is owed and overdue, one entry per currency. */
    public function outstanding(): ?array
    {
        return $this->section(fn () => $this->reports->outstanding(null));
    }

    /**
     * How many records need an administrator, from the same reports the payments screens use. Each
     * check is null on its own when it cannot be answered, so it is never mistaken for "all clear".
     *
     * @return array{overdue_installments: array{total: int, truncated: bool}|null, reconciliation: array{total: int}|null}
     */
    public function attention(): array
    {
        return [
            'overdue_installments' => $this->section(function () {
                $overdue = $this->reports->overdueInstallments(new Request);

                return ['total' => count($overdue['rows']), 'truncated' => $overdue['truncated']];
            }),
            'reconciliation' => $this->section(fn () => [
                'total' => (int) collect($this->reports->reconciliation(self::STALE_HOURS))
                    ->sum(fn ($part) => is_array($part) ? ($part['total'] ?? 0) : 0),
            ]),
        ];
    }

    /** The newest audit entries, shaped as the audit trail endpoint returns them. */
    public function recentActivity(): ?array
    {
        return $this->section(fn () => AuditLogResource::collection(
            SecurityAuditLog::query()->orderByDesc('created_at')->orderByDesc('id')->limit(self::ACTIVITY_ENTRIES)->get()
        )->resolve());
    }

    /** One part failing (a table not migrated yet, say) must not take the whole dashboard down. */
    private function section(Closure $build): mixed
    {
        try {
            return $build();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
