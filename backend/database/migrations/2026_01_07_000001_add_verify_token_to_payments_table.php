<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            if (! Schema::hasColumn('payments', 'verify_token_hash')) {
                $table->string('verify_token_hash', 64)->nullable()->index()->after('payment_url');
            }

            if (! Schema::hasColumn('payments', 'verify_token_used_at')) {
                $table->timestamp('verify_token_used_at')->nullable()->index()->after('verify_token_hash');
            }
        });
    }

    public function down(): void
    {
        // Drop this migration's indexes before their columns: SQLite refuses to drop an
        // indexed column. The check keeps older databases without the index working. (#16)
        $indexes = array_column(Schema::getIndexes('payments'), 'name');

        Schema::table('payments', function (Blueprint $table) use ($indexes) {
            if (in_array('payments_verify_token_hash_index', $indexes, true)) {
                $table->dropIndex('payments_verify_token_hash_index');
            }
            if (in_array('payments_verify_token_used_at_index', $indexes, true)) {
                $table->dropIndex('payments_verify_token_used_at_index');
            }
            if (Schema::hasColumn('payments', 'verify_token_used_at')) {
                $table->dropColumn('verify_token_used_at');
            }

            if (Schema::hasColumn('payments', 'verify_token_hash')) {
                $table->dropColumn('verify_token_hash');
            }
        });
    }
};
