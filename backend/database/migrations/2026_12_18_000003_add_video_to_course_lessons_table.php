<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A lesson can carry one YouTube video next to its written content. The link is stored in one
 * canonical form (see App\Support\YouTube) and the title is what students see above the player.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('course_lessons', function (Blueprint $table) {
            if (! Schema::hasColumn('course_lessons', 'video_url')) {
                $table->string('video_url', 500)->nullable()->after('content');
            }
            if (! Schema::hasColumn('course_lessons', 'video_title')) {
                $table->string('video_title')->nullable()->after('video_url');
            }
        });
    }

    public function down(): void
    {
        Schema::table('course_lessons', function (Blueprint $table) {
            $table->dropColumn(['video_url', 'video_title']);
        });
    }
};
