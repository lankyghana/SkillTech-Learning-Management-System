<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Safe (new table). Every change to a grade's marks, feedback or release writes a row here, so
 * a grade's history is kept (#19, DB_DESIGN.md section 5.3). Rows are never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grade_revisions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('grade_id')->constrained('grades')->restrictOnDelete();
            $table->decimal('score', 6, 2);
            $table->decimal('max_score', 6, 2);
            $table->text('feedback')->nullable();
            $table->dateTime('released_at')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('created_at');

            $table->index(['grade_id', 'created_at'], 'grade_revisions_grade_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grade_revisions');
    }
};
