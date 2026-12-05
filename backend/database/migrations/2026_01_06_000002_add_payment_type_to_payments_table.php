<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            if (! Schema::hasColumn('payments', 'payment_type')) {
                $table->string('payment_type', 32)->nullable()->index()->after('payment_url');
            }
        });
    }

    public function down(): void
    {
        // Drop this migration's indexes before their columns: SQLite refuses to drop an
        // indexed column. The check keeps older databases without the index working. (#16)
        $indexes = array_column(Schema::getIndexes('payments'), 'name');

        Schema::table('payments', function (Blueprint $table) use ($indexes) {
            if (in_array('payments_payment_type_index', $indexes, true)) {
                $table->dropIndex('payments_payment_type_index');
            }
            if (Schema::hasColumn('payments', 'payment_type')) {
                $table->dropColumn('payment_type');
            }
        });
    }
};
