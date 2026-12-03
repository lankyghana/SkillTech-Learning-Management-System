<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gives an enrolment a lifecycle status, separate from its payment status.
 *
 * PROPOSED FOR REVIEW: needs the database owner's approval before it runs on any shared or
 * production database (docs/implementation/PHASE_3_ADMIN_BACKEND_IMPLEMENTATION.md).
 *
 * Additive. No amount, deadline or lock is changed. Existing rows are labelled from what was
 * paid: paid in full or in part -> active, nothing paid -> pending.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollments', function (Blueprint $table) {
            if (! Schema::hasColumn('enrollments', 'status')) {
                $table->string('status', 32)->default('pending');
            }
            if (! Schema::hasColumn('enrollments', 'activated_at')) {
                $table->dateTime('activated_at')->nullable();
            }
            if (! Schema::hasColumn('enrollments', 'withdrawn_at')) {
                $table->dateTime('withdrawn_at')->nullable();
            }
            if (! Schema::hasColumn('enrollments', 'completed_at')) {
                $table->dateTime('completed_at')->nullable();
            }
        });

        Schema::table('enrollments', function (Blueprint $table) {
            $table->index(['student_id', 'status'], 'enrollments_student_status_index');
            $table->index('status', 'enrollments_status_index');
        });

        // An enrolment exists in this system once a payment was confirmed (fulfilment recalculates
        // amount_paid from successful payments), so "something was paid" means it is in force.
        DB::table('enrollments')
            ->where(fn ($query) => $query->where('payment_status', 'paid')->orWhere('amount_paid', '>', 0))
            ->update(['status' => 'active', 'activated_at' => DB::raw('enrolled_at')]);
    }

    public function down(): void
    {
        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropIndex('enrollments_student_status_index');
            $table->dropIndex('enrollments_status_index');
        });

        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropColumn(['status', 'activated_at', 'withdrawn_at', 'completed_at']);
        });
    }
};
