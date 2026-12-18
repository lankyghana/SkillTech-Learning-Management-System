<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Safe (new column, no data changed). An administrator marks a course free. Until then every
 * course is not free, including the ones priced 0: a price of 0 is also what a course has when
 * nobody has set one yet (the column defaults to 0), so it cannot be taken to mean "free". A free
 * course is enrolled in without a payment (POST /api/enrollment/free).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('courses', 'is_free')) {
            return;
        }

        Schema::table('courses', function (Blueprint $table) {
            $table->boolean('is_free')->default(false);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('courses', 'is_free')) {
            return;
        }

        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn('is_free');
        });
    }
};
