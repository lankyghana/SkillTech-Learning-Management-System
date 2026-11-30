<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('event', 64)->index();
            // No foreign keys: history must outlive the accounts it describes.
            $table->unsignedBigInteger('actor_id')->nullable()->index();
            $table->string('actor_email', 191)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable()->index();
            $table->string('subject_email', 191)->nullable();
            $table->string('source', 16);
            $table->string('ip_address', 45)->nullable();
            $table->json('context')->nullable();
            $table->dateTime('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_audit_logs');
    }
};
