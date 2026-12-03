<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Records when the payment provider's confirmation was applied.
 *
 * PROPOSED FOR REVIEW: needs the database owner's approval before it runs on any shared or
 * production database (docs/implementation/PHASE_3_ADMIN_BACKEND_IMPLEMENTATION.md).
 *
 * Only server-side settlement writes it. Rows already successful are given their last update
 * time, the best evidence available; that value is approximate and the API says so.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            if (! Schema::hasColumn('payments', 'verified_at')) {
                $table->dateTime('verified_at')->nullable()->index('payments_verified_at_index');
            }
            $table->index('created_at', 'payments_created_at_index');
        });

        DB::table('payments')
            ->where('status', 'successful')
            ->whereNull('verified_at')
            ->update(['verified_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_created_at_index');
            $table->dropIndex('payments_verified_at_index');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('verified_at');
        });
    }
};
