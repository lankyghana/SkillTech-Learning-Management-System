<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Learning materials (#67): instructors order them and decide when students see them.
 * Existing resources stay visible (published) in the order they were added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resources', function (Blueprint $table) {
            $table->boolean('published')->default(true)->after('storage_path');
            $table->unsignedInteger('position')->default(0)->after('published');
            $table->string('original_name')->nullable()->after('position');
            $table->unsignedBigInteger('size_bytes')->nullable()->after('original_name');
            $table->index(['course_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::table('resources', function (Blueprint $table) {
            $table->dropIndex(['course_id', 'position']);
            $table->dropColumn(['published', 'position', 'original_name', 'size_bytes']);
        });
    }
};
