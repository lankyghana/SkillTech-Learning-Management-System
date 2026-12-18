<?php

namespace App\Support\Admin;

use App\Models\Payment;
use App\Support\Payments\PaymentSettlement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Filtering and totals for the administrator payment lists. Kept in one place so the all-payments
 * list and one student's history can never disagree about what a filter means.
 */
final class PaymentQuery
{
    /** Sort keys the list endpoints accept, mapped to real columns. */
    public const SORT_COLUMNS = [
        'created_at' => 'payments.created_at',
        'amount' => 'payments.amount_minor',
        'status' => 'payments.status',
        'student' => 'users.name',
        'course' => 'courses.title',
        'verified_at' => 'payments.verified_at',
    ];

    /** The amount in minor units, from the legacy decimal when the minor column was never filled. */
    private const MINOR = 'COALESCE(payments.amount_minor, ROUND(payments.amount * 100))';

    /**
     * Payments joined to their student and course, with every filter applied. No select and no
     * order: the caller adds those, and {@see totals()} needs the bare filtered set.
     */
    public static function filtered(Request $request): Builder
    {
        $query = Payment::query()
            ->join('users', 'users.id', '=', 'payments.student_id')
            ->join('courses', 'courses.id', '=', 'payments.course_id');

        if ($request->filled('search')) {
            Listing::likeAny($query, ['payments.reference', 'payments.paystack_reference', 'users.name', 'users.full_name', 'users.email', 'courses.title'], (string) $request->query('search'));
        }
        if ($request->filled('student_id')) {
            $query->where('payments.student_id', (int) $request->query('student_id'));
        }
        if ($request->filled('course_id')) {
            $query->where('payments.course_id', $request->query('course_id'));
        }
        if ($request->filled('status')) {
            $query->where('payments.status', $request->query('status'));
        }
        if ($request->filled('method')) {
            $query->where('payments.payment_method', $request->query('method'));
        }
        if ($request->filled('currency')) {
            $query->where('payments.currency', strtoupper((string) $request->query('currency')));
        }
        if ($request->filled('payment_type')) {
            $query->where('payments.payment_type', $request->query('payment_type'));
        }
        if ($request->filled('verified') && PaymentSettlement::recordsVerifiedAt()) {
            $request->query('verified') === 'yes'
                ? $query->whereNotNull('payments.verified_at')
                : $query->whereNull('payments.verified_at');
        }
        if ($request->filled('from')) {
            $query->where('payments.created_at', '>=', Carbon::parse((string) $request->query('from'))->startOfDay());
        }
        if ($request->filled('to')) {
            $query->where('payments.created_at', '<=', Carbon::parse((string) $request->query('to'))->endOfDay());
        }

        return $query;
    }

    /** Payments with what the resource needs: select, eager loads and a stable order. */
    public static function page(Builder $filtered, Request $request): Builder
    {
        $column = self::SORT_COLUMNS[$request->query('sort', 'created_at')];

        return $filtered
            ->select('payments.*')
            ->with(['student:id,name,full_name,email', 'course:id,title', 'latestReview'])
            ->withRefunded() // the refunded total comes with the page, not one query per row
            ->orderBy($column, $request->query('direction', 'desc'))
            ->orderBy('payments.id');
    }

    /**
     * Counts and amounts of the whole filtered set (not only the current page), one entry per
     * currency. Amounts of different currencies are never added together.
     *
     * @return list<array{currency: ?string, successful_count: int, successful_minor: int, pending_count: int, pending_minor: int, failed_count: int, failed_minor: int}>
     */
    public static function totals(Builder $filtered): array
    {
        $rows = (clone $filtered)
            ->reorder()
            ->selectRaw('payments.currency as currency, payments.status as status, COUNT(*) as total, SUM(' . self::MINOR . ') as minor')
            ->groupBy('payments.currency', 'payments.status')
            ->get();

        $byCurrency = [];
        foreach ($rows as $row) {
            $key = (string) $row->currency;
            $byCurrency[$key] ??= ['currency' => $row->currency, 'successful_count' => 0, 'successful_minor' => 0, 'pending_count' => 0, 'pending_minor' => 0, 'failed_count' => 0, 'failed_minor' => 0];

            // Only the three known states have a bucket; anything else cannot exist (the column is an enum).
            if (in_array($row->status, Payment::STATUSES, true)) {
                $byCurrency[$key][$row->status . '_count'] = (int) $row->total;
                $byCurrency[$key][$row->status . '_minor'] = (int) round((float) $row->minor);
            }
        }

        ksort($byCurrency);

        return array_values($byCurrency);
    }

    /** The SQL expression for a payment's amount in minor units, for reports that aggregate it. */
    public static function minorSql(): string
    {
        return self::MINOR;
    }
}
