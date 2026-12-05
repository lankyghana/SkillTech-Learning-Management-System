<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            if (! Schema::hasColumn('payments', 'amount_minor')) {
                $table->unsignedBigInteger('amount_minor')->nullable()->index();
            }
        });

        // Backfill amount_minor from legacy decimal amount if present.
        if (Schema::hasColumn('payments', 'amount') && Schema::hasColumn('payments', 'amount_minor')) {
            DB::table('payments')
                ->whereNull('amount_minor')
                ->update([
                    'amount_minor' => DB::raw('ROUND(amount * 100)'),
                ]);
        }
    }

    public function down(): void
    {
        // Drop this migration's indexes before their columns: SQLite refuses to drop an
        // indexed column. The check keeps older databases without the index working. (#16)
        $indexes = array_column(Schema::getIndexes('payments'), 'name');

        Schema::table('payments', function (Blueprint $table) use ($indexes) {
            if (in_array('payments_amount_minor_index', $indexes, true)) {
                $table->dropIndex('payments_amount_minor_index');
            }
            if (Schema::hasColumn('payments', 'amount_minor')) {
                $table->dropColumn('amount_minor');
            }
        });
    }
};
