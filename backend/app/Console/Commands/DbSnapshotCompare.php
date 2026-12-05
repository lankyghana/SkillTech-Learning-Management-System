<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Compares two snapshots taken with db:snapshot. Fails (exit code 1) when any record held
 * in the baseline is missing or changed in the candidate:
 *   - a table with rows in the baseline is gone or has a different row count;
 *   - a total (money, balance, score) differs or is gone;
 *   - a status breakdown differs.
 * New tables and new columns in the candidate are reported, not failed.
 *
 * Usage: php artisan db:snapshot-compare before-migrate after-migrate
 *
 * Part of the migration-safety procedure, docs/database/MIGRATION_SAFETY.md (#20).
 */
class DbSnapshotCompare extends Command
{
    protected $signature = 'db:snapshot-compare
        {baseline : Label of the earlier snapshot}
        {candidate : Label of the later snapshot}';

    protected $description = 'Check that no records were lost or changed between two snapshots';

    public function handle(): int
    {
        $baseline = $this->load((string) $this->argument('baseline'));
        $candidate = $this->load((string) $this->argument('candidate'));

        if ($baseline === null || $candidate === null) {
            return self::FAILURE;
        }

        $rows = [];
        $failures = 0;

        foreach ($baseline['tables'] as $table => $before) {
            if (in_array($table, DbSnapshot::VOLATILE_TABLES, true)) {
                continue;
            }

            $after = $candidate['tables'][$table] ?? null;

            if ($after === null) {
                $ok = $before['rows'] === 0;
                $failures += $ok ? 0 : 1;
                $rows[] = [$table, 'rows', $before['rows'], 'table gone', $ok ? 'ok (was empty)' : 'FAIL'];

                continue;
            }

            $ok = $before['rows'] === $after['rows'];
            $failures += $ok ? 0 : 1;
            $rows[] = [$table, 'rows', $before['rows'], $after['rows'], $ok ? 'ok' : 'FAIL'];

            foreach ($before['sum'] ?? [] as $column => $value) {
                $now = $after['sum'][$column] ?? null;
                $ok = $now === $value;
                $failures += $ok ? 0 : 1;
                $rows[] = [$table, "sum({$column})", $value, $now ?? 'column gone', $ok ? 'ok' : 'FAIL'];
            }

            foreach ($before['by'] ?? [] as $column => $groups) {
                $now = $after['by'][$column] ?? null;
                $ok = $now == $groups;
                $failures += $ok ? 0 : 1;
                $rows[] = [$table, "by {$column}", $this->groups($groups), $now === null ? 'column gone' : $this->groups($now), $ok ? 'ok' : 'FAIL'];
            }
        }

        foreach ($candidate['tables'] as $table => $after) {
            if (! isset($baseline['tables'][$table]) && ! in_array($table, DbSnapshot::VOLATILE_TABLES, true)) {
                $rows[] = [$table, 'rows', 'new table', $after['rows'], 'info'];
            }
        }

        $this->line("Baseline:  {$baseline['label']} ({$baseline['taken_at']}, {$baseline['migrations_ran']} migrations)");
        $this->line("Candidate: {$candidate['label']} ({$candidate['taken_at']}, {$candidate['migrations_ran']} migrations)");
        $this->table(['Table', 'Check', $baseline['label'], $candidate['label'], 'Result'], $rows);

        if ($failures > 0) {
            $this->error("{$failures} check(s) failed: records were lost or changed.");

            return self::FAILURE;
        }

        $this->info('All checks passed: no records lost or changed.');

        return self::SUCCESS;
    }

    private function load(string $label): ?array
    {
        $path = storage_path("app/db-snapshots/{$label}.json");

        if (! preg_match('/^[A-Za-z0-9._-]+$/', $label) || ! File::exists($path)) {
            $this->error("No snapshot named '{$label}'. Take one with: php artisan db:snapshot {$label}");

            return null;
        }

        return json_decode(File::get($path), true);
    }

    private function groups(array $groups): string
    {
        return collect($groups)->map(fn ($n, $value) => ($value === '' ? '(blank)' : $value) . '=' . $n)->implode(', ');
    }
}
