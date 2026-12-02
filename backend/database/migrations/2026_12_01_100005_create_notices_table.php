<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Administrative notices addressed to one student, to the students of one course, or to all students.
 *
 * PROPOSED FOR REVIEW: needs the database owner's approval before it runs on any shared or
 * production database (docs/implementation/PHASE_3_ADMIN_BACKEND_IMPLEMENTATION.md).
 *
 * New table only. Notices are not deleted in normal use: they are unpublished or archived.
 * The links to a student and to a course restrict deletion of the people and courses they refer to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title', 191);
            $table->text('body');
            $table->string('category', 32)->default('informational');
            $table->string('audience', 32);
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('course_id')->nullable()->constrained('courses')->restrictOnDelete();
            $table->string('status', 16)->default('draft');
            $table->dateTime('publish_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->dateTime('unpublished_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'publish_at']);
            $table->index(['audience', 'status']);
            $table->index(['user_id', 'status']);
            $table->index('course_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notices');
    }
};
