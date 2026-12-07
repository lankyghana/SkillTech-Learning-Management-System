<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data-changing, fills a new column only (MIGRATION_SAFETY.md section 7). Links each payment
 * to the enrolment it pays for (#18), so payments no longer have to be matched by student and
 * course.
 *
 * Backfill, in order, only where enrollment_id is still empty:
 *   1. from enrollments.payment_id (the enrolment says which payment confirmed it);
 *   2. from the (student_id, course_id) pair. It is unique on enrollments, so the match is exact.
 * A payment with no enrolment for its student and course keeps enrollment_id empty.
 * No amount, status or reference is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignUuid('enrollment_id')->nullable()->after('course_id')
                ->constrained('enrollments')->restrictOnDelete();
            $table->index(['enrollment_id', 'status'], 'payments_enrollment_status_index');
        });

        DB::table('payments')->whereNull('enrollment_id')->update([
            'enrollment_id' => DB::raw('(SELECT e.id FROM enrollments e WHERE e.payment_id = payments.id LIMIT 1)'),
        ]);

        DB::table('payments')->whereNull('enrollment_id')->update([
            'enrollment_id' => DB::raw('(SELECT e.id FROM enrollments e WHERE e.student_id = payments.student_id AND e.course_id = payments.course_id LIMIT 1)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['enrollment_id']);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_enrollment_status_index');
            $table->dropColumn('enrollment_id');
        });
    }
};
