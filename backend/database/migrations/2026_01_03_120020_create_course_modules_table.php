<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Despite its name, this migration only adds an index. The table is created by
     * 2025_11_21_040218_create_course_modules_table, which always runs first. Its unused
     * "create the table" branch was removed under #16 so that no two migrations create
     * the same table. See docs/database/MIGRATIONS.md.
     */
    public function up(): void
    {
        Schema::table('course_modules', function (Blueprint $table) {
            $table->index(['course_id', 'order_index'], 'course_modules_course_order_index');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('course_modules')) {
            Schema::table('course_modules', function (Blueprint $table) {
                $table->dropIndex('course_modules_course_order_index');
            });
        }
    }
};
