<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lets an announcement address the whole platform and adds a publication lifecycle.
 *
 * PROPOSED FOR REVIEW: needs the database owner's approval before it runs on any shared or
 * production database (docs/implementation/PHASE_3_ADMIN_BACKEND_IMPLEMENTATION.md).
 *
 * The table has no model or route today. Any row already in it was written for one course, so
 * it becomes a published course announcement. `course_id` becomes nullable; its foreign key and
 * delete rule are not touched. Rolling back drops the added columns only: it does not restore
 * NOT NULL on `course_id`, which would fail once platform announcements exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->uuid('course_id')->nullable()->change();
        });

        Schema::table('announcements', function (Blueprint $table) {
            $table->string('audience', 32)->default('course');
            $table->string('status', 16)->default('draft');
            $table->dateTime('publish_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->dateTime('unpublished_at')->nullable();

            $table->index(['status', 'publish_at'], 'announcements_status_publish_index');
            $table->index(['audience', 'status'], 'announcements_audience_status_index');
        });

        DB::table('announcements')->update([
            'audience' => 'course',
            'status' => 'published',
            'publish_at' => DB::raw('created_at'),
            'published_at' => DB::raw('created_at'),
        ]);
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropIndex('announcements_status_publish_index');
            $table->dropIndex('announcements_audience_status_index');
        });

        Schema::table('announcements', function (Blueprint $table) {
            $table->dropColumn(['audience', 'status', 'publish_at', 'expires_at', 'published_at', 'unpublished_at']);
        });
    }
};
