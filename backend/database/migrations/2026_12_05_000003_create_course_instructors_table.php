<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Instructor assignments to courses, with an assignment period (SRS ADM-046, INS-003, INS-052).
 * Design: docs/database/DB_DESIGN.md section 4.1 (#17). Safe: new table only.
 * An assignment is current when starts_on <= today and ends_on is null or not yet passed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_instructors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('course_id')->constrained('courses')->restrictOnDelete();
            $table->foreignId('instructor_id')->constrained('users')->restrictOnDelete();
            // lead | assistant (CourseInstructor::ROLES)
            $table->string('role', 32)->default('lead');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->json('capabilities')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // "Is this instructor assigned to this course now?" and the course's staff list.
            $table->index(['course_id', 'ends_on']);
            // Instructor dashboard: "my current courses".
            $table->index(['instructor_id', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_instructors');
    }
};
