<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Publication and safe removal for modules and lessons (#68).
 *
 * `published` defaults to true so every existing module and lesson stays visible exactly as
 * before; new ones created by instructors start as drafts in the controller. `deleted_at`
 * archives a removed module or lesson instead of erasing it, so the row and its id remain for
 * any progress recorded against it (#55).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['course_modules', 'course_lessons'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->boolean('published')->default(true);
                $table->softDeletes();
            });
        }
    }

    public function down(): void
    {
        foreach (['course_modules', 'course_lessons'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropSoftDeletes();
                $table->dropColumn('published');
            });
        }
    }
};
