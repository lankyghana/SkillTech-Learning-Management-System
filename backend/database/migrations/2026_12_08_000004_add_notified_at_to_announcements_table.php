<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Records when an announcement's notifications were sent, so each is sent once (#40).
 *
 * Safe: one nullable column. Announcements already visible when this runs are marked as sent, so
 * releasing it does not notify everyone about old ones. Scheduled and draft ones stay unmarked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dateTime('notified_at')->nullable();
        });

        DB::table('announcements')
            ->where('status', 'published')
            ->where(fn ($query) => $query->whereNull('publish_at')->orWhere('publish_at', '<=', now()))
            ->update(['notified_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropColumn('notified_at');
        });
    }
};
