<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Discount codes, the courses a code is limited to, and every use of a code.
 *
 * PROPOSED FOR REVIEW: needs the database owner's approval before it runs on any shared or
 * production database. New tables only: no existing row or column is read or changed.
 *
 * A redemption is a record of what a discount did: the code text, the original total, the
 * discount and the final total are copied into it, so editing or deactivating a code never
 * changes history. Every foreign key restricts deletion; codes are deactivated, never deleted.
 *
 * Safe to run again after a partial run: MySQL cannot roll back table creation, so a run that fails
 * part way leaves the tables it already made. Each table is created only if it is missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('discount_codes')) {
            Schema::create('discount_codes', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('code', 40)->unique();
                $table->string('description', 191)->nullable();
                $table->string('type', 10);
                // A percentage in basis points (1 to 10000), or a fixed amount in minor units of its currency.
                $table->unsignedSmallInteger('percent_bp')->nullable();
                $table->unsignedBigInteger('amount_minor')->nullable();
                $table->char('currency', 3)->nullable();
                $table->boolean('all_courses')->default(true);
                $table->dateTime('starts_at')->nullable();
                $table->dateTime('expires_at')->nullable();
                $table->unsignedInteger('max_uses')->nullable();
                $table->boolean('active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('discount_code_course')) {
            Schema::create('discount_code_course', function (Blueprint $table) {
                $table->foreignUuid('discount_code_id')->constrained('discount_codes')->restrictOnDelete();
                $table->foreignUuid('course_id')->constrained('courses')->restrictOnDelete();
                $table->primary(['discount_code_id', 'course_id']);
            });
        }

        if (! Schema::hasTable('discount_redemptions')) {
            Schema::create('discount_redemptions', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('discount_code_id')->constrained('discount_codes')->restrictOnDelete();
                $table->string('code', 40);
                $table->foreignId('student_id')->constrained('users')->restrictOnDelete();
                $table->foreignUuid('course_id')->constrained('courses')->restrictOnDelete();
                $table->foreignUuid('payment_id')->nullable()->constrained('payments')->restrictOnDelete();
                $table->foreignUuid('enrollment_id')->nullable()->constrained('enrollments')->restrictOnDelete();
                // reserved (a payment is under way), redeemed (the enrolment exists) or released.
                $table->string('status', 10);
                $table->unsignedBigInteger('original_total_minor');
                $table->unsignedBigInteger('discount_minor');
                $table->unsignedBigInteger('final_total_minor');
                $table->char('currency', 3);
                $table->dateTime('reserved_until')->nullable();
                $table->dateTime('redeemed_at')->nullable();
                $table->dateTime('released_at')->nullable();
                $table->timestamps();

                $table->index(['discount_code_id', 'status']);
                $table->index(['discount_code_id', 'student_id']);
                $table->index('payment_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_redemptions');
        Schema::dropIfExists('discount_code_course');
        Schema::dropIfExists('discount_codes');
    }
};
