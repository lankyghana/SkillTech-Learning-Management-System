<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Admin\DashboardReports;
use App\Support\Currency;
use App\Support\EnrollmentStatus;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminMetricsController extends Controller
{
    /** Everything the dashboard shows, in one response. `today` is the viewer's calendar date. */
    public function index(Request $request, DashboardReports $dashboard)
    {
        $user = $request->user();
        if (! $user || ! $user->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $request->validate(['today' => ['sometimes', 'date_format:Y-m-d']]);
        $today = $request->filled('today') ? Carbon::parse((string) $request->query('today'))->startOfDay() : Carbon::today();

        $months = (int) $request->query('months', 6);
        $months = max(1, min($months, 24));

        $users = $dashboard->users();
        $courses = $dashboard->courses();
        $totalEnrollments = $dashboard->enrollments();

        // Revenue is the sum of successful payments, one figure per currency: amounts in different
        // currencies are never added together.
        $revenueByCurrency = $this->revenueByCurrency();
        // Kept for older clients, and only when it is honest: the one currency's total (0 when there
        // are no payments). With two or more currencies there is no single figure, so it is null.
        $totalRevenue = match (count($revenueByCurrency)) {
            0 => 0.0,
            1 => $revenueByCurrency[0]['total'],
            default => null,
        };

        $now = Carbon::now();
        $start = $now->copy()->startOfMonth()->subMonths($months - 1);

        // Pre-fill month buckets so UI always renders a stable chart.
        $trend = [];
        for ($i = 0; $i < $months; $i++) {
            $cursor = $start->copy()->addMonths($i);
            $trendKey = $cursor->format('Y-m');
            $trend[$trendKey] = [
                'year' => (int) $cursor->year,
                'month_index' => (int) $cursor->month,
                'month' => $cursor->format('M'),
                'enrollments' => 0,
            ];
        }

        $rawTrend = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->selectRaw($this->monthBucketSelect('enrolled_at'))
            ->where('enrolled_at', '>=', $start->copy()->startOfMonth()->toDateTimeString())
            ->groupByRaw($this->monthBucketGroupBy('enrolled_at'))
            ->orderBy('ym')
            ->get();

        foreach ($rawTrend as $row) {
            $ym = (string) $row->ym;
            if (isset($trend[$ym])) {
                $trend[$ym]['enrollments'] = (int) $row->c;
            }
        }

        $topCourses = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->select('courses.id', 'courses.title', DB::raw('COUNT(enrollments.id) as enrollment_count'))
            ->groupBy('courses.id', 'courses.title')
            ->orderByDesc('enrollment_count')
            ->limit(5)
            ->get()
            ->map(fn ($r) => [
                'id' => (string) $r->id,
                'title' => (string) $r->title,
                'enrollment_count' => (int) $r->enrollment_count,
            ])
            ->values();

        $recentEnrollments = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->join('users', 'users.id', '=', 'enrollments.student_id')
            ->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->select([
                'enrollments.id',
                'enrollments.student_id',
                DB::raw('COALESCE(users.full_name, users.name) as student_name'),
                'users.email as student_email',
                'enrollments.course_id',
                'courses.title as course_title',
                'enrollments.payment_status',
                'enrollments.enrolled_at',
            ])
            ->orderByDesc('enrollments.enrolled_at')
            ->limit(10)
            ->get()
            ->map(fn ($r) => [
                'id' => (string) $r->id,
                'student_id' => (string) $r->student_id,
                'student_name' => (string) ($r->student_name ?? ''),
                'student_email' => (string) ($r->student_email ?? ''),
                'course_id' => (string) $r->course_id,
                'course_title' => (string) ($r->course_title ?? ''),
                'payment_status' => (string) $r->payment_status,
                'enrolled_at' => Carbon::parse($r->enrolled_at)->toISOString(),
            ])
            ->values();

        return response()->json([
            'metrics' => [
                'total_students' => $users['student'],
                'total_courses' => $courses['published'],
                'total_enrollments' => $totalEnrollments,
                'total_revenue' => $totalRevenue,
                'total_revenue_currency' => count($revenueByCurrency) === 1 ? $revenueByCurrency[0]['currency'] : null,
                'revenue_by_currency' => $revenueByCurrency,
            ],
            'trend' => array_values($trend),
            'top_courses' => $topCourses,
            'recent_enrollments' => $recentEnrollments,
            'counts' => [
                'users' => $users,
                'courses' => $courses,
                'cohorts' => $dashboard->cohorts(),
                'enrollments' => $totalEnrollments,
            ],
            'collections' => $dashboard->collections($today),
            'outstanding' => $dashboard->outstanding(),
            'attention' => $dashboard->attention(),
            'recent_activity' => $dashboard->recentActivity(),
        ]);
    }

    /**
     * Successful payments, all time, one entry per currency, largest first.
     *
     * A payment recorded without a currency is counted in its course's, else the platform's.
     * Anything still unknown is reported under `currency: null` rather than guessed.
     *
     * @return list<array{currency: ?string, total_minor: int, total: float, payments: int}>
     */
    private function revenueByCurrency(): array
    {
        $groups = DB::table('payments')
            ->leftJoin('courses', 'courses.id', '=', 'payments.course_id')
            ->where('payments.status', 'successful')
            ->groupBy('payments.currency', 'courses.currency')
            ->selectRaw('payments.currency as payment_currency, courses.currency as course_currency, SUM(payments.amount) as total, COUNT(*) as n')
            ->get();

        $byCurrency = [];
        foreach ($groups as $group) {
            $currency = Currency::normalize((string) $group->payment_currency)
                ?? Currency::normalize((string) $group->course_currency)
                ?? (Currency::forCourse(null) ?: null);
            $key = $currency ?? '';

            $byCurrency[$key] ??= ['currency' => $currency, 'total_minor' => 0, 'payments' => 0];
            $byCurrency[$key]['total_minor'] += (int) round(((float) $group->total) * 100);
            $byCurrency[$key]['payments'] += (int) $group->n;
        }

        $rows = array_values($byCurrency);
        usort($rows, fn (array $a, array $b) => [$b['total_minor'], (string) $a['currency']] <=> [$a['total_minor'], (string) $b['currency']]);

        return array_map(fn (array $row) => [
            'currency' => $row['currency'],
            'total_minor' => $row['total_minor'],
            'total' => (float) ($row['total_minor'] / 100),
            'payments' => $row['payments'],
        ], $rows);
    }

    private function monthBucketGroupBy(string $column): string
    {
        $driver = (string) DB::connection()->getDriverName();

        return match ($driver) {
            'mysql', 'mariadb' => "DATE_FORMAT($column, '%Y-%m')",
            'pgsql' => "TO_CHAR($column, 'YYYY-MM')",
            default => "strftime('%Y-%m', $column)",
        };
    }

    private function monthBucketSelect(string $column): string
    {
        return $this->monthBucketGroupBy($column) . ' as ym, COUNT(*) as c';
    }
}
