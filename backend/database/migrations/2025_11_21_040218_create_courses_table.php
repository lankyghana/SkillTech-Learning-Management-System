<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title');
            $table->text('description');
            $table->text('short_description')->nullable();
            $table->foreignId('instructor_id')->constrained('users')->onDelete('restrict');
            $table->decimal('price', 10, 2)->default(0);
            $table->string('currency', 3)->nullable();
            $table->integer('duration_weeks')->default(0);
            $table->string('thumbnail_url')->nullable();
            $table->string('banner_url')->nullable();
            $table->enum('status', ['draft', 'published', 'archived'])->default('draft');
            $table->integer('enrollment_count')->default(0);
            $table->integer('max_students')->nullable();
            $table->dateTime('start_date');
            $table->dateTime('end_date')->nullable();
            $table->timestamps();

            $table->index('instructor_id');
            $table->index('status');
            $table->index('start_date');
        });

        // course_modules is created just before this table (same timestamp, earlier name),
        // so its key to courses is added here. Added under #16; see docs/database/MIGRATIONS.md.
        if (Schema::hasTable('course_modules')) {
            Schema::table('course_modules', function (Blueprint $table) {
                $table->foreign('course_id')->references('id')->on('courses')->onDelete('cascade');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('course_modules')) {
            Schema::table('course_modules', function (Blueprint $table) {
                $table->dropForeign(['course_id']);
            });
        }

        Schema::dropIfExists('courses');
    }
};
