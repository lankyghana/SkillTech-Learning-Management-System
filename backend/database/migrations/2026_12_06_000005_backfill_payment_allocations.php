<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Data-changing, insert only (MIGRATION_SAFETY.md section 7). For enrolments that already have
 * an installment schedule, records which installments their successful payments paid, so the
 * amount paid per installment is stored rather than recalculated.
 *
 * Rule: the enrolment's
 * successful payments, oldest first, fill its current (not superseded) installments in
 * sequence order. Money left over after the last installment stays unallocated (credit).
 * No payment, installment or amount is changed. Idempotent: skips enrolments that already have
 * allocations. Rows are marked source = 'backfill'.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $enrollmentIds = DB::table('student_installments')
            ->whereNull('superseded_at')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))->from('payment_allocations')
                    ->join('student_installments as si', 'si.id', '=', 'payment_allocations.student_installment_id')
                    ->whereColumn('si.enrollment_id', 'student_installments.enrollment_id');
            })
            ->distinct()
            ->pluck('enrollment_id');

        foreach ($enrollmentIds as $enrollmentId) {
            $installments = DB::table('student_installments')
                ->where('enrollment_id', $enrollmentId)
                ->whereNull('superseded_at')
                ->orderBy('sequence')
                ->get(['id', 'amount_minor', 'currency']);

            $payments = DB::table('payments')
                ->where('enrollment_id', $enrollmentId)
                ->where('status', 'successful')
                ->orderByRaw('COALESCE(verified_at, created_at)')
                ->orderBy('id')
                ->get(['id', 'amount', 'amount_minor']);

            $rows = [];
            $i = 0;
            $owed = $installments->count() ? (int) $installments[0]->amount_minor : 0;

            foreach ($payments as $payment) {
                $left = (int) ($payment->amount_minor ?? round(((float) $payment->amount) * 100));

                while ($left > 0 && $i < $installments->count()) {
                    $take = min($left, $owed);
                    if ($take > 0) {
                        $rows[] = [
                            'id' => (string) Str::uuid(),
                            'payment_id' => $payment->id,
                            'student_installment_id' => $installments[$i]->id,
                            'amount_minor' => $take,
                            'currency' => $installments[$i]->currency,
                            'source' => 'backfill',
                            'reverses_id' => null,
                            'allocated_by' => null,
                            'created_at' => $now,
                        ];
                    }
                    $left -= $take;
                    $owed -= $take;
                    if ($owed === 0 && ++$i < $installments->count()) {
                        $owed = (int) $installments[$i]->amount_minor;
                    }
                }
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('payment_allocations')->insert($chunk);
            }
        }
    }

    /** Removes only the rows this backfill created. */
    public function down(): void
    {
        DB::table('payment_allocations')->where('source', 'backfill')->delete();
    }
};
