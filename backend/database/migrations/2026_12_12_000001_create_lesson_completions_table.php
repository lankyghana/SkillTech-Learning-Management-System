<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which lessons a student has completed (#55). One row per student per lesson, so completing a
 * lesson twice records it once. Course progress is never stored: it is worked out from these rows
 * and the lessons the course has now (App\Services\CourseProgress), so adding, hiding or archiving
 * a lesson changes every student's figure correctly without touching this table.
 *
 * A lesson is archived, not erased (#68), so its completions are kept. They stop counting while it
 * is archived or unpublished and count again if it comes back. The student and the course cascade:
 * they are only ever deleted when nothing else refers to them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lesson_completions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('course_id')->constrained('courses')->cascadeOnDelete();
            $table->foreignUuid('lesson_id')->constrained('course_lessons')->cascadeOnDelete();
            $table->dateTime('completed_at');
            $table->timestamps();

            $table->unique(['student_id', 'lesson_id']);
            $table->index(['student_id', 'course_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_completions');
    }
};
