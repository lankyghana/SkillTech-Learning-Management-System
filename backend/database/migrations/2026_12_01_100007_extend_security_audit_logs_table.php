<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets an audit entry describe any resource, not only a user, and carry a reason.
 *
 * PROPOSED FOR REVIEW: needs the database owner's approval before it runs on any shared or
 * production database (docs/implementation/PHASE_3_ADMIN_BACKEND_IMPLEMENTATION.md).
 *
 * Nullable columns only; existing entries are unchanged. The table keeps its rule of having no
 * foreign keys, so history outlives the records it describes. Before and after values live in
 * `context` under those keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('security_audit_logs', function (Blueprint $table) {
            $table->string('target_type', 64)->nullable();
            $table->string('target_id', 64)->nullable();
            $table->text('reason')->nullable();

            $table->index(['target_type', 'target_id'], 'security_audit_logs_target_index');
        });
    }

    public function down(): void
    {
        Schema::table('security_audit_logs', function (Blueprint $table) {
            $table->dropIndex('security_audit_logs_target_index');
        });

        Schema::table('security_audit_logs', function (Blueprint $table) {
            $table->dropColumn(['target_type', 'target_id', 'reason']);
        });
    }
};
