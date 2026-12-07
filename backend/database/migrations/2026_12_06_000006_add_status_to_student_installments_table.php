<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data-changing, fills a new column only (MIGRATION_SAFETY.md section 7). Gives each scheduled
 * installment a recorded status (#18): StudentInstallment::STATUSES.
 *
 * Backfill, from facts already stored:
 *   superseded_at set → superseded; allocations cover the amount → paid;
 *   grace_ends_on before today → overdue; due_on today or earlier → due; otherwise upcoming.
 * Afterwards, the payment service (#44) sets 'paid' and the nightly job (#46/#47) moves rows to
 * 'due' and 'overdue'. Nothing else is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_installments', function (Blueprint $table) {
            $table->string('status', 16)->default('upcoming')->after('grace_ends_on');
            $table->index(['status', 'grace_ends_on'], 'student_installments_status_grace_index');
            $table->index(['status', 'due_on'], 'student_installments_status_due_index');
        });

        $today = now()->toDateString();
        $paid = '(SELECT COALESCE(SUM(pa.amount_minor), 0) FROM payment_allocations pa WHERE pa.student_installment_id = student_installments.id)';

        DB::table('student_installments')->whereNotNull('superseded_at')->update(['status' => 'superseded']);
        DB::table('student_installments')->whereNull('superseded_at')
            ->whereRaw("{$paid} >= amount_minor")->update(['status' => 'paid']);
        DB::table('student_installments')->whereNull('superseded_at')->where('status', 'upcoming')
            ->where('grace_ends_on', '<', $today)->update(['status' => 'overdue']);
        DB::table('student_installments')->whereNull('superseded_at')->where('status', 'upcoming')
            ->where('due_on', '<=', $today)->update(['status' => 'due']);
    }

    public function down(): void
    {
        Schema::table('student_installments', function (Blueprint $table) {
            $table->dropIndex('student_installments_status_grace_index');
            $table->dropIndex('student_installments_status_due_index');
            $table->dropColumn('status');
        });
    }
};
