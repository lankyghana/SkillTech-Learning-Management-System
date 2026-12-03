<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Installment plans, their scheduled amounts, and the schedules issued to enrolments.
 *
 * PROPOSED FOR REVIEW: needs the database owner's approval before it runs on any shared or
 * production database (docs/implementation/PHASE_3_ADMIN_BACKEND_IMPLEMENTATION.md).
 *
 * New tables only. Nothing here changes an enrolment balance or a payment. A schedule row is a
 * copy of a plan item taken when the schedule was issued, so editing a plan never moves a
 * student's dates or amounts. Foreign keys to history restrict deletion.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installment_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('course_id')->constrained('courses')->restrictOnDelete();
            $table->string('name', 120);
            $table->char('currency', 3);
            $table->unsignedBigInteger('total_minor');
            $table->unsignedTinyInteger('installment_count');
            $table->unsignedSmallInteger('grace_days')->default(0);
            $table->string('status', 16)->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['course_id', 'status']);
        });

        Schema::create('installment_plan_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('plan_id')->constrained('installment_plans')->cascadeOnDelete();
            $table->unsignedTinyInteger('sequence');
            $table->unsignedBigInteger('amount_minor');
            $table->date('due_on');
            $table->string('description', 191)->nullable();
            $table->timestamps();

            $table->unique(['plan_id', 'sequence']);
        });

        Schema::create('student_installments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('enrollment_id')->constrained('enrollments')->restrictOnDelete();
            $table->foreignUuid('plan_id')->constrained('installment_plans')->restrictOnDelete();
            $table->unsignedInteger('plan_version');
            $table->unsignedTinyInteger('sequence');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->date('due_on');
            $table->date('grace_ends_on');
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            // Set when a later schedule replaces this one. The row is kept as history.
            $table->dateTime('superseded_at')->nullable();
            $table->timestamps();

            $table->index(['enrollment_id', 'sequence']);
            $table->index(['superseded_at', 'grace_ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_installments');
        Schema::dropIfExists('installment_plan_items');
        Schema::dropIfExists('installment_plans');
    }
};
