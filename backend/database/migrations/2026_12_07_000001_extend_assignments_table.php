<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data-changing, fills new columns only (MIGRATION_SAFETY.md section 7). Gives assignments
 * maximum marks, an opening time, submission rules and a publication state (#19).
 *
 * New assignments start as 'draft'. Every existing assignment is set to 'published'
 * (published_at = created_at) with submission_type 'text_and_file', because students can see
 * and submit to all of them today; nothing they see changes. No existing column is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assignments', function (Blueprint $table) {
            $table->decimal('max_marks', 6, 2)->default(100)->after('instructions');
            $table->string('status', 16)->default('draft')->after('max_marks');
            $table->dateTime('opens_at')->nullable()->after('status');
            $table->string('submission_type', 16)->default('text_and_file')->after('due_at');
            $table->boolean('allow_late')->default(true)->after('submission_type');
            $table->boolean('allow_resubmission')->default(false)->after('allow_late');
            $table->json('allowed_file_types')->nullable()->after('allow_resubmission');
            $table->unsignedInteger('max_file_kb')->nullable()->after('allowed_file_types');
            $table->dateTime('published_at')->nullable();
            $table->dateTime('closed_at')->nullable();

            $table->index(['course_id', 'status', 'due_at'], 'assignments_course_status_due_index');
        });

        DB::table('assignments')->update([
            'status' => 'published',
            'published_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('assignments', function (Blueprint $table) {
            $table->dropIndex('assignments_course_status_due_index');
            $table->dropColumn([
                'max_marks', 'status', 'opens_at', 'submission_type', 'allow_late', 'allow_resubmission',
                'allowed_file_types', 'max_file_kb', 'published_at', 'closed_at',
            ]);
        });
    }
};
