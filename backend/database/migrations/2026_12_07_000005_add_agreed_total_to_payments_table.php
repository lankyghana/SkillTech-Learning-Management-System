<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Safe (new nullable column, MIGRATION_SAFETY.md R1). No existing row is read or changed.
 *
 * Records, on each payment, the total price it was started against, in minor units of the
 * payment's own currency: the enrolment's agreed total if there is one, otherwise the course
 * price. A confirmation that creates an enrolment uses it, so a price edit made between starting
 * a payment and confirming it does not change what the student agreed to
 * (docs/implementation/PHASE_3_COURSE_PRICING_POLICY_DECISION.md).
 *
 * Deliberately not backfilled: what an earlier payment was started against was never stored, and
 * the course price today is not evidence of it (R5, "it never guesses").
 *
 * PROPOSED FOR REVIEW: needs the database owner's approval and a rehearsal before it runs on any
 * shared or production database. The application runs without it, but until it has run an
 * enrolment-fee payment cannot keep its price through a price edit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            if (! Schema::hasColumn('payments', 'agreed_total_minor')) {
                $table->unsignedBigInteger('agreed_total_minor')->nullable();
            }
        });
    }

    /** Discards the recorded totals of payments made since up(). They cannot be rebuilt. */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('agreed_total_minor');
        });
    }
};
