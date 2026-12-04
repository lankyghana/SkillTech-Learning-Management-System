<?php

/*
 * Approved by Member 7 under #20 and moved from database/migrations-proposed with a new
 * timestamp (docs/database/MIGRATIONS.md, A6). Recorded in the destructive-change register,
 * docs/database/MIGRATION_SAFETY.md. Requires the qd-required label.
 *
 * Stops the database from silently deleting academic, financial and communication history
 * when a parent row is deleted outside the application's own checks. No rows are changed.
 *
 * Deleting a course: refused while it has announcements; messages are kept and lose only
 * their link to the course.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** [table, column, parent table, delete rule today, proposed delete rule] */
    private const RELATIONSHIPS = [
        ['enrollments', 'student_id', 'users', 'cascade', 'restrict'],
        ['enrollments', 'course_id', 'courses', 'cascade', 'restrict'],
        ['enrollments', 'payment_id', 'payments', 'set null', 'restrict'],
        ['payments', 'student_id', 'users', 'cascade', 'restrict'],
        ['payments', 'course_id', 'courses', 'cascade', 'restrict'],
        ['certificates', 'student_id', 'users', 'cascade', 'restrict'],
        ['certificates', 'course_id', 'courses', 'cascade', 'restrict'],
        ['assignments', 'created_by', 'users', 'cascade', 'restrict'],
        ['submissions', 'user_id', 'users', 'cascade', 'restrict'],
        ['submissions', 'assignment_id', 'assignments', 'cascade', 'restrict'],
        ['submission_files', 'submission_id', 'submissions', 'cascade', 'restrict'],
        ['grades', 'submission_id', 'submissions', 'cascade', 'restrict'],
        ['grades', 'graded_by', 'users', 'cascade', 'restrict'],
        ['announcements', 'author_id', 'users', 'cascade', 'restrict'],
        ['announcements', 'course_id', 'courses', 'cascade', 'restrict'],
        ['messages', 'course_id', 'courses', 'cascade', 'set null'],
        ['messages', 'sender_id', 'users', 'cascade', 'restrict'],
        ['messages', 'recipient_id', 'users', 'cascade', 'restrict'],
    ];

    public function up(): void
    {
        $this->changeDeleteRules(rollingBack: false);
    }

    /** Restores the previous rules, and with them the risk of cascading deletes. */
    public function down(): void
    {
        $this->changeDeleteRules(rollingBack: true);
    }

    private function changeDeleteRules(bool $rollingBack): void
    {
        // Everything is checked before anything is altered.
        $changes = $this->plan($rollingBack);

        if ($changes === []) {
            return;
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->rebuildSqliteTables($changes);

            return;
        }

        foreach ($changes as $table => $keys) {
            foreach ($keys as $key) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropForeign($key['name']));
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                    ->foreign($key['column'], $key['name'])
                    ->references('id')
                    ->on($key['parent'])
                    ->onDelete($key['to']));
            }
        }
    }

    /**
     * The keys still to be changed, grouped by table. Stops on orphaned rows or on a schema
     * that is not what this migration was written for.
     */
    private function plan(bool $rollingBack): array
    {
        $changes = [];
        $problems = [];

        foreach (self::RELATIONSHIPS as [$table, $column, $parent, $today, $proposed]) {
            [$from, $to] = $rollingBack ? [$proposed, $today] : [$today, $proposed];

            $key = collect(Schema::getForeignKeys($table))
                ->first(fn (array $key) => $key['columns'] === [$column]);

            if (! $key) {
                $problems[] = "{$table}.{$column} has no foreign key";

                continue;
            }

            $current = strtolower((string) $key['on_delete']);

            if ($current === $to) {
                continue;
            }

            if ($current !== $from) {
                $problems[] = "{$table}.{$column} deletes with '{$current}', expected '{$from}'";

                continue;
            }

            $orphans = DB::table($table)
                ->whereNotNull($column)
                ->whereNotIn($column, DB::table($parent)->select('id'))
                ->count();

            if ($orphans > 0) {
                $problems[] = "{$table}.{$column} has {$orphans} row(s) pointing at a missing {$parent} row";

                continue;
            }

            $changes[$table][] = ['column' => $column, 'parent' => $parent, 'name' => $key['name'], 'from' => $from, 'to' => $to];
        }

        if ($problems !== []) {
            throw new RuntimeException('Nothing was changed. Resolve these first: ' . implode('; ', $problems) . '.');
        }

        return $changes;
    }

    /**
     * SQLite cannot alter a foreign key, so each table is rebuilt from its own definition with
     * only the delete rule edited. This keeps check constraints and indexes, which the schema
     * builder's rebuild would not fully preserve.
     */
    private function rebuildSqliteTables(array $changes): void
    {
        // Foreign keys can only be switched off outside a transaction. Left on, dropping the
        // old table would delete its child rows.
        if (DB::transactionLevel() > 0) {
            throw new RuntimeException('Run this migration outside a transaction: SQLite would otherwise delete related rows.');
        }

        $enforced = (int) DB::scalar('PRAGMA foreign_keys');
        DB::statement('PRAGMA foreign_keys = 0');

        try {
            DB::transaction(function () use ($changes) {
                foreach ($changes as $table => $keys) {
                    $this->rebuildSqliteTable($table, $keys);
                }

                if (DB::select('PRAGMA foreign_key_check') !== []) {
                    throw new RuntimeException('Foreign key check failed. Nothing was changed.');
                }
            });
        } finally {
            DB::statement('PRAGMA foreign_keys = ' . $enforced);
        }
    }

    private function rebuildSqliteTable(string $table, array $keys): void
    {
        $definition = DB::scalar("select sql from sqlite_master where type = 'table' and name = ?", [$table]);
        $indexes = DB::select("select sql from sqlite_master where type = 'index' and tbl_name = ? and sql is not null", [$table]);

        foreach ($keys as $key) {
            $pattern = '/(foreign key\s*\("' . $key['column'] . '"\)\s*references\s*"?' . $key['parent']
                . '"?\s*\("id"\)\s*on delete\s+)' . $key['from'] . '/i';
            $definition = preg_replace($pattern, '${1}' . $key['to'], $definition, -1, $count);

            if ($count !== 1) {
                throw new RuntimeException("Could not locate the {$table}.{$key['column']} key. Nothing was changed.");
            }
        }

        $temporary = "__rebuild_{$table}";
        $definition = preg_replace('/^create table\s+"?' . $table . '"?/i', "create table \"{$temporary}\"", $definition, 1, $count);

        if ($count !== 1) {
            throw new RuntimeException("Unexpected definition for {$table}. Nothing was changed.");
        }

        DB::statement($definition);
        DB::statement("insert into \"{$temporary}\" select * from \"{$table}\"");
        DB::statement("drop table \"{$table}\"");
        DB::statement("alter table \"{$temporary}\" rename to \"{$table}\"");

        foreach ($indexes as $index) {
            DB::statement($index->sql);
        }
    }
};
