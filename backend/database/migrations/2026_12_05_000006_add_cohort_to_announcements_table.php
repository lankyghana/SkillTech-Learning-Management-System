<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets an announcement be addressed to one cohort (SRS ADM-050 "cohort-specific announcements";
 * #17 scope). Design: docs/database/DB_DESIGN.md section 8.
 *
 * Safe: one nullable column. audience, course_id and the publication columns already exist
 * (2026_12_01_100006) and are not touched. Existing announcements keep cohort_id empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->foreignUuid('cohort_id')->nullable()->after('course_id')
                ->constrained('cohorts')->restrictOnDelete();

            // Cohort feed: WHERE cohort_id = ? AND status = ?
            $table->index(['cohort_id', 'status'], 'announcements_cohort_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropForeign(['cohort_id']);
        });

        Schema::table('announcements', function (Blueprint $table) {
            $table->dropIndex('announcements_cohort_status_index');
            $table->dropColumn('cohort_id');
        });
    }
};
