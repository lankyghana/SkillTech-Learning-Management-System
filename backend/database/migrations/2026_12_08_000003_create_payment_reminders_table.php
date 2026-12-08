<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each student has already been told about a payment (#49), so that nothing is said twice.
 * The notification itself cannot serve as that record: the student may dismiss it.
 *
 * New table only. Both links are cleared, never blocking, when the record they point to is
 * deleted; a reminder without an enrolment is retired by the next run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_reminders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('enrollment_id')->nullable()->constrained('enrollments')->nullOnDelete();
            // What it is about: one scheduled installment, or the enrolment's payment deadline.
            $table->string('subject_key', 120);
            // Which message about it: before_7, before_1, overdue, overdue_7 ...
            $table->string('stage', 24);
            $table->foreignUuid('notice_id')->nullable()->constrained('notices')->nullOnDelete();
            // Set when the notice is taken down: paid, overtaken by a later message, or no longer true.
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['subject_key', 'stage']);
            $table->index(['resolved_at', 'enrollment_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reminders');
    }
};
