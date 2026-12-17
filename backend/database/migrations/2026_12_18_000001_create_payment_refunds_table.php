<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Safe (new table). Refunds of confirmed payments (#44).
 *
 * A refund is made in the payment provider's dashboard; this table records it so that balances,
 * installment allocations and reports reflect it. The payment row itself is never changed: its
 * amount and status stay what the provider confirmed, and what is still held is the amount less
 * the refunds recorded against it. Append-only, like payment_allocations: a mistaken refund is
 * corrected by an administrator in the provider and a note on the payment, never by editing a row.
 *
 * History is kept: payment_id and refunded_by restrict on delete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('payment_id')->constrained('payments')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('reason', 500);
            // The provider's refund id, when the administrator has it. One refund is recorded once.
            $table->string('provider_reference', 100)->nullable()->unique();
            $table->foreignId('refunded_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('refunded_at');
            $table->dateTime('created_at');

            $table->index(['payment_id', 'refunded_at'], 'payment_refunds_payment_index');
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE `payment_refunds` ADD CONSTRAINT `payment_refunds_amount_check` CHECK (amount_minor > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refunds');
    }
};
