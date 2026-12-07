<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Safe (new table). One row per restriction placed on a student, kept after it is lifted, so
 * there is a history of who was restricted, why, by whom, and when it ended (#18).
 *
 * scope: 'account' (the whole account) or 'enrollment' (one course; enrollment_id set).
 * reason: Restriction::REASONS. A row is active while released_at is empty.
 * The flags users.status and enrollments.access_locked stay as they are; the code that sets
 * them also writes a row here (#33, #46).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restrictions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('scope', 16);
            $table->foreignUuid('enrollment_id')->nullable()->constrained('enrollments')->restrictOnDelete();
            $table->foreignUuid('student_installment_id')->nullable()->constrained('student_installments')->restrictOnDelete();
            $table->string('reason', 32);
            $table->text('note')->nullable();
            // What lifts it automatically: Restriction::RELEASE_CONDITIONS. 'admin_only' = only by hand.
            $table->string('release_condition', 32)->default('admin_only');
            $table->dateTime('restricted_at');
            $table->foreignId('restricted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('released_at')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            // How it ended: 'condition_met' (system) or 'admin_override' (released_by set).
            $table->string('release_type', 32)->nullable();
            $table->text('release_note')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'released_at'], 'restrictions_user_released_index');
            $table->index(['enrollment_id', 'released_at'], 'restrictions_enrollment_released_index');
            $table->index(['reason', 'restricted_at'], 'restrictions_reason_restricted_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restrictions');
    }
};
