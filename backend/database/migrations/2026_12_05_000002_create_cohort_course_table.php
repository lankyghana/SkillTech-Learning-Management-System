<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which courses run in which cohort (SRS ADM-043). One course can run in many cohorts.
 * Design: docs/database/DB_DESIGN.md section 4.1 (#17). Safe: new table only.
 * Pivot rows are configuration, so both keys cascade.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cohort_course', function (Blueprint $table) {
            $table->foreignUuid('cohort_id')->constrained('cohorts')->cascadeOnDelete();
            $table->foreignUuid('course_id')->constrained('courses')->cascadeOnDelete();
            $table->dateTime('created_at')->nullable();

            $table->primary(['cohort_id', 'course_id']);
            // "Which cohorts run this course?" The primary key already serves the reverse lookup.
            $table->index('course_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cohort_course');
    }
};
