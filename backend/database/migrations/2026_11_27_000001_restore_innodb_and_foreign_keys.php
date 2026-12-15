<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Repairs a database whose tables were created with MyISAM, which silently ignores foreign keys.
 * Later migrations cannot link to such tables, and transactions and row locks do nothing on them.
 *
 * Does nothing on SQLite, or where the tables are already InnoDB and the keys exist.
 */
return new class extends Migration
{
    /** The keys the earlier migrations declare: table, column, referenced table, on delete. */
    private const KEYS = [
        ['announcements', 'author_id', 'users', 'cascade'],
        ['announcements', 'course_id', 'courses', 'cascade'],
        ['assignments', 'course_id', 'courses', 'set null'],
        ['assignments', 'created_by', 'users', 'cascade'],
        ['certificates', 'course_id', 'courses', 'cascade'],
        ['certificates', 'student_id', 'users', 'cascade'],
        ['course_lessons', 'module_id', 'course_modules', 'cascade'],
        ['course_modules', 'course_id', 'courses', 'cascade'],
        ['course_sessions', 'course_id', 'courses', 'cascade'],
        ['course_sessions', 'module_id', 'course_modules', 'set null'],
        ['courses', 'instructor_id', 'users', 'restrict'],
        ['enrollment_intents', 'user_id', 'users', 'cascade'],
        ['enrollments', 'course_id', 'courses', 'cascade'],
        ['enrollments', 'payment_id', 'payments', 'set null'],
        ['enrollments', 'student_id', 'users', 'cascade'],
        ['grades', 'graded_by', 'users', 'cascade'],
        ['grades', 'submission_id', 'submissions', 'cascade'],
        ['messages', 'course_id', 'courses', 'cascade'],
        ['messages', 'recipient_id', 'users', 'cascade'],
        ['messages', 'sender_id', 'users', 'cascade'],
        ['payments', 'course_id', 'courses', 'cascade'],
        ['payments', 'student_id', 'users', 'cascade'],
        ['resources', 'course_id', 'courses', 'cascade'],
        ['submission_files', 'submission_id', 'submissions', 'cascade'],
        ['submissions', 'assignment_id', 'assignments', 'cascade'],
        ['submissions', 'user_id', 'users', 'cascade'],
    ];

    public function up(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $missing = array_values(array_filter(self::KEYS, fn (array $key) => $this->isMissing($key[0], $key[1])));

        // Checked before any change: MySQL and MariaDB cannot roll back a schema change.
        $problems = array_values(array_filter(array_map(fn (array $key) => $this->orphans(...$key), $missing)));

        if ($problems !== []) {
            throw new RuntimeException('Nothing was changed. Resolve these first: '.implode('; ', $problems).'.');
        }

        $tables = DB::select(
            "SELECT TABLE_NAME AS name FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND ENGINE = 'MyISAM'"
        );

        foreach ($tables as $table) {
            DB::statement('ALTER TABLE `'.str_replace('`', '``', $table->name).'` ENGINE=InnoDB');
        }

        foreach ($missing as [$table, $column, $parent, $onDelete]) {
            Schema::table($table, function (Blueprint $blueprint) use ($column, $parent, $onDelete) {
                $blueprint->foreign($column)->references('id')->on($parent)->onDelete($onDelete);
            });
        }
    }

    /** The keys and the engine are what the schema always intended, so there is nothing to undo. */
    public function down(): void {}

    private function isMissing(string $table, string $column): bool
    {
        return Schema::hasColumn($table, $column) && DB::select(
            'SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$table, $column]
        ) === [];
    }

    private function orphans(string $table, string $column, string $parent): ?string
    {
        $count = DB::table("{$table} as child")
            ->leftJoin("{$parent} as parent", 'parent.id', '=', "child.{$column}")
            ->whereNotNull("child.{$column}")
            ->whereNull('parent.id')
            ->count();

        return $count > 0 ? "{$count} row(s) in {$table} have a {$column} that matches no record in {$parent}" : null;
    }
};
