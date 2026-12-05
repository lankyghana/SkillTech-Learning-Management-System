<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cohorts: an intake of learners for a period (SRS ADM-040, ADM-041).
 * Design: docs/database/DB_DESIGN.md section 4.1 (#17). Safe: new table only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cohorts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 32)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            // draft | active | archived (Cohort::STATUSES)
            $table->string('status', 32)->default('draft')->index();
            $table->dateTime('archived_at')->nullable();
            $table->timestamps();

            $table->index('starts_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cohorts');
    }
};
