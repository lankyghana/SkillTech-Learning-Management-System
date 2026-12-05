<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_modules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('course_id');
            $table->string('title');
            $table->text('description')->nullable();
            $table->integer('order_index')->default(0);
            $table->timestamps();

            // The foreign key to courses is added by 2025_11_21_040218_create_courses_table.
            // Both files share a timestamp and Laravel runs them by name, so this one runs
            // first, before `courses` exists. MySQL/MariaDB reject a key to a missing table.
            // Changed under #16; the resulting schema is the same. See docs/database/MIGRATIONS.md.
            $table->index('course_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_modules');
    }
};
