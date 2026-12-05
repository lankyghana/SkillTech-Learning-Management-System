<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An enrolment can name the cohort it belongs to (SRS ADM-044; #17 "an enrolment identifies the
 * student, the course and the cohort"). Design: docs/database/DB_DESIGN.md section 4.2.
 *
 * Safe: one nullable column. Existing enrolments keep cohort_id empty, because nothing in the
 * data says which intake they belonged to; administrators assign it (#36).
 * enrollments.status already exists (2026_12_01_100001) and is not touched here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollments', function (Blueprint $table) {
            $table->foreignUuid('cohort_id')->nullable()->after('course_id')
                ->constrained('cohorts')->restrictOnDelete();

            // Cohort enrolment lists and counts: WHERE cohort_id = ? AND status = ?
            $table->index(['cohort_id', 'status'], 'enrollments_cohort_status_index');
        });
    }

    public function down(): void
    {
        // The foreign key goes first: MySQL may use the composite index to back it.
        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropForeign(['cohort_id']);
        });

        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropIndex('enrollments_cohort_status_index');
            $table->dropColumn('cohort_id');
        });
    }
};
