<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Constraint-adding (MIGRATION_SAFETY.md section 7). Closes the database-level gaps left by #11
 * (data validation and integrity), on top of the application rules that already enforce them:
 *
 * - assignments.course_id: SET NULL -> RESTRICT. Deleting a course used to leave its assignments,
 *   with their submissions and grades, attached to no course. A course with assignments can now
 *   only be deleted once they are gone, as CourseDeletion already requires.
 * - grades.submission_id: unique. Grading uses updateOrCreate on submission_id, which two
 *   concurrent requests could turn into two grades for one submission.
 * - CHECK rules (MySQL 8.0.16+ / MariaDB 10.2+ only; SQLite cannot add a CHECK to an existing
 *   table, and the application rules cover it there): see CHECKS below.
 *
 * Before anything changes, every existing row is checked against the new rules. If any row
 * breaks one, the migration stops, names the rule and the number of rows, and changes nothing:
 * fix the data, then run it again. No row is updated or deleted.
 *
 * down() puts back SET NULL, drops the unique index and the CHECK rules. No data changes.
 */
return new class extends Migration
{
    /** name => [table, condition every row must meet] */
    private const CHECKS = [
        'quizzes_max_attempts_check' => ['quizzes', 'max_attempts >= 1'],
        'quizzes_duration_check' => ['quizzes', 'duration_minutes IS NULL OR duration_minutes >= 1'],
        'quizzes_window_check' => ['quizzes', 'opens_at IS NULL OR closes_at IS NULL OR closes_at > opens_at'],
        'quiz_attempts_attempt_no_check' => ['quiz_attempts', 'attempt_no >= 1'],
        'grades_score_check' => ['grades', 'score >= 0 AND max_score > 0 AND score <= max_score'],
        'grades_owner_check' => ['grades', '(submission_id IS NULL) <> (quiz_attempt_id IS NULL)'],
        'installment_plans_amounts_check' => ['installment_plans', 'total_minor > 0 AND installment_count >= 1'],
        'installment_plan_items_amount_check' => ['installment_plan_items', 'amount_minor > 0'],
        'student_installments_amount_check' => ['student_installments', 'amount_minor > 0'],
        'payment_allocations_amount_check' => ['payment_allocations', 'amount_minor <> 0'],
        'payments_amount_check' => ['payments', 'amount >= 0'],
    ];

    private const GRADES_UNIQUE = 'grades_submission_unique';

    public function up(): void
    {
        $this->stopOnBadRows();

        $this->setAssignmentCourseRule('restrict');

        Schema::table('grades', fn (Blueprint $table) => $table->unique('submission_id', self::GRADES_UNIQUE));

        if ($this->supportsChecks()) {
            foreach (self::CHECKS as $name => [$table, $condition]) {
                DB::statement("ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` CHECK ({$condition})");
            }
        }
    }

    public function down(): void
    {
        if ($this->supportsChecks()) {
            foreach (self::CHECKS as $name => [$table]) {
                DB::statement("ALTER TABLE `{$table}` DROP CONSTRAINT `{$name}`");
            }
        }

        Schema::table('grades', fn (Blueprint $table) => $table->dropUnique(self::GRADES_UNIQUE));

        $this->setAssignmentCourseRule('set null');
    }

    /**
     * Refuses to start while any existing row would break a new rule.
     */
    private function stopOnBadRows(): void
    {
        $problems = [];

        $duplicates = DB::table('grades')->whereNotNull('submission_id')
            ->select('submission_id')->groupBy('submission_id')->havingRaw('COUNT(*) > 1')->get()->count();
        if ($duplicates > 0) {
            $problems[] = "{$duplicates} submission(s) have more than one grade";
        }

        foreach (self::CHECKS as $name => [$table, $condition]) {
            $bad = DB::table($table)->whereRaw("NOT ({$condition})")->count();
            if ($bad > 0) {
                $problems[] = "{$bad} row(s) in {$table} break {$name} ({$condition})";
            }
        }

        if ($problems !== []) {
            throw new RuntimeException('Nothing was changed. Fix these rows first: ' . implode('; ', $problems) . '.');
        }
    }

    private function setAssignmentCourseRule(string $rule): void
    {
        Schema::table('assignments', fn (Blueprint $table) => $table->dropForeign(['course_id']));
        Schema::table('assignments', fn (Blueprint $table) => $table
            ->foreign('course_id', 'assignments_course_id_foreign')
            ->references('id')->on('courses')->onDelete($rule));
    }

    private function supportsChecks(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
};
