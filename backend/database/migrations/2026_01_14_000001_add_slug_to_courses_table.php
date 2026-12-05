<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            if (! Schema::hasColumn('courses', 'slug')) {
                $table->string('slug')->unique()->nullable()->after('title');
            }
        });
    }

    public function down(): void
    {
        // Drop this migration's indexes before their columns: SQLite refuses to drop an
        // indexed column. The check keeps older databases without the index working. (#16)
        $indexes = array_column(Schema::getIndexes('courses'), 'name');

        Schema::table('courses', function (Blueprint $table) use ($indexes) {
            if (in_array('courses_slug_unique', $indexes, true)) {
                $table->dropUnique('courses_slug_unique');
            }
            if (Schema::hasColumn('courses', 'slug')) {
                $table->dropColumn('slug');
            }
        });
    }
};
