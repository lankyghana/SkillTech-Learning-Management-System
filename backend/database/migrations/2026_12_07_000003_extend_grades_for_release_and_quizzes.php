<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data-changing (MIGRATION_SAFETY.md section 7). Makes grades uniform across assignments and
 * quizzes and adds a release state (#19).
 *
 * - quiz_attempt_id (new, nullable): a grade belongs to a submission OR a quiz attempt.
 *   submission_id becomes nullable for that reason (loosens a constraint; no value changes).
 *   The Grade model refuses a row with neither or both.
 * - released_at / released_by: students see a grade only once released_at is set.
 *   Every existing grade is set released (released_at = updated_at), because students can see
 *   all of them today; nothing they see changes.
 *
 * down() refuses while any quiz grade exists, because submission_id could not be required again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grades', function (Blueprint $table) {
            $table->uuid('submission_id')->nullable()->change();
            $table->foreignUuid('quiz_attempt_id')->nullable()->after('submission_id')
                ->constrained('quiz_attempts')->restrictOnDelete();
            $table->dateTime('released_at')->nullable()->after('graded_by');
            $table->foreignId('released_by')->nullable()->after('released_at')
                ->constrained('users')->nullOnDelete();

            $table->unique('quiz_attempt_id', 'grades_quiz_attempt_unique');
            $table->index('released_at', 'grades_released_at_index');
        });

        // Rows written without Eloquent can have no timestamps, and a grade left with a null
        // released_at would be hidden from its student, so fall back rather than skip.
        DB::table('grades')->whereNull('released_at')->update([
            'released_at' => DB::raw('COALESCE(updated_at, created_at, CURRENT_TIMESTAMP)'),
        ]);
    }

    public function down(): void
    {
        $quizGrades = DB::table('grades')->whereNull('submission_id')->count();
        if ($quizGrades > 0) {
            throw new RuntimeException("{$quizGrades} quiz grade(s) exist. Remove them before rolling back, or grade history is lost.");
        }

        Schema::table('grades', function (Blueprint $table) {
            $table->dropForeign(['quiz_attempt_id']);
            $table->dropForeign(['released_by']);
        });
        Schema::table('grades', function (Blueprint $table) {
            $table->dropUnique('grades_quiz_attempt_unique');
            $table->dropIndex('grades_released_at_index');
            $table->dropColumn(['quiz_attempt_id', 'released_at', 'released_by']);
            $table->uuid('submission_id')->nullable(false)->change();
        });
    }
};
