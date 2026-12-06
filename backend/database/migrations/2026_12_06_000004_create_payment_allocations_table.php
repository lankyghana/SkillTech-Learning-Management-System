<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Safe (new table). Links payment transactions to the installments they pay (#18).
 * One payment can pay several installments, and several part payments can pay one.
 *
 * Amount paid on an installment = SUM(payment_allocations.amount_minor) for it.
 * Rows are never edited: a reversal is a new row with a negative amount pointing at the
 * row it reverses (reverses_id), so the history stays complete.
 *
 * source: 'payment' (written when a payment is confirmed, #44), 'admin' (offline or manual,
 * allocated_by set) or 'backfill' (2026_12_06_000005).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('payment_id')->constrained('payments')->restrictOnDelete();
            $table->foreignUuid('student_installment_id')->constrained('student_installments')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('source', 16)->default('payment');
            $table->foreignUuid('reverses_id')->nullable()->constrained('payment_allocations')->restrictOnDelete();
            $table->foreignId('allocated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('created_at');

            $table->index(['student_installment_id', 'created_at'], 'payment_allocations_installment_index');
            $table->index(['payment_id', 'created_at'], 'payment_allocations_payment_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_allocations');
    }
};
