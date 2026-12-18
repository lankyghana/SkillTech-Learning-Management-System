<?php

namespace App\Console\Commands;

use App\Services\Payments\PaymentAllocator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Brings the stored installment allocations of every enrolment with a schedule in step with its
 * payments and refunds (#44). Only appends rows, never edits or deletes one, and a second run
 * writes nothing. For use once after deploying #44, and whenever an allocation sync was reported
 * as failed.
 */
class SyncPaymentAllocations extends Command
{
    protected $signature = 'payments:sync-allocations {--enrollment= : Only this enrolment}';

    protected $description = 'Record which installment each payment paid, for enrolments with a schedule (append-only, safe to repeat)';

    public function handle(PaymentAllocator $allocator): int
    {
        $ids = $this->option('enrollment')
            ? [(string) $this->option('enrollment')]
            : DB::table('student_installments')->distinct()->orderBy('enrollment_id')->pluck('enrollment_id')->all();

        $written = 0;
        foreach ($ids as $id) {
            $written += $allocator->sync((string) $id);
        }

        $this->info(count($ids) . " enrolment(s) checked, {$written} allocation row(s) written.");

        return self::SUCCESS;
    }
}
