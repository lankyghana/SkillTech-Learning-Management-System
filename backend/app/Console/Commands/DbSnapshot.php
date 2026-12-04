<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Records row counts and money/score totals for every table, so that a migration run
 * (or a backup restore) can be checked for lost or changed records. Read-only.
 *
 * Usage: php artisan db:snapshot before-migrate
 * Output: storage/app/db-snapshots/<label>.json
 *
 * Part of the migration-safety procedure, docs/database/MIGRATION_SAFETY.md (#20).
 */
class DbSnapshot extends Command
{
    protected $signature = 'db:snapshot {label : Name for this snapshot, e.g. before-migrate}';

    protected $description = 'Record row counts and key totals of the current database (read-only)';

    /** Columns summed when they exist: money, balances and scores. */
    public const SUM_COLUMNS = [
        'courses' => ['price', 'price_minor'],
        'enrollments' => ['amount_paid', 'total_price', 'balance_due', 'total_minor', 'paid_minor', 'balance_minor'],
        'payments' => ['amount', 'amount_minor'],
        'grades' => ['score', 'max_score'],
        'student_installments' => ['amount_minor', 'paid_minor'],
        'ledger_entries' => ['amount_minor'],
        'payment_allocations' => ['amount_minor'],
    ];

    /** Columns whose value distribution is recorded when they exist. */
    public const GROUP_COLUMNS = [
        'users' => ['role', 'status'],
        'courses' => ['status'],
        'enrollments' => ['payment_status', 'status'],
        'payments' => ['status'],
    ];

    /** Framework tables whose contents change by themselves; recorded but never compared. */
    public const VOLATILE_TABLES = [
        'migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs',
        'personal_access_tokens', 'password_reset_tokens',
    ];

    public function handle(): int
    {
        $label = (string) $this->argument('label');

        if (! preg_match('/^[A-Za-z0-9._-]+$/', $label)) {
            $this->error('Use only letters, digits, dot, dash and underscore in the label.');

            return self::FAILURE;
        }

        $tables = [];

        foreach ($this->tableNames() as $table) {
            $entry = ['rows' => DB::table($table)->count()];

            foreach (self::SUM_COLUMNS[$table] ?? [] as $column) {
                if (Schema::hasColumn($table, $column)) {
                    // Rounded to 2 places and stored as a string, so totals compare exactly.
                    $entry['sum'][$column] = number_format((float) DB::table($table)->sum($column), 2, '.', '');
                }
            }

            foreach (self::GROUP_COLUMNS[$table] ?? [] as $column) {
                if (Schema::hasColumn($table, $column)) {
                    $entry['by'][$column] = DB::table($table)
                        ->select($column, DB::raw('count(*) as n'))
                        ->groupBy($column)
                        ->orderBy($column)
                        ->pluck('n', $column)
                        ->map(fn ($n) => (int) $n)
                        ->all();
                }
            }

            $tables[$table] = $entry;
        }

        $snapshot = [
            'label' => $label,
            'taken_at' => now()->toIso8601String(),
            'connection' => DB::getDefaultConnection(),
            'driver' => DB::connection()->getDriverName(),
            'database' => DB::connection()->getDatabaseName(),
            'migrations_ran' => Schema::hasTable('migrations') ? DB::table('migrations')->count() : 0,
            'tables' => $tables,
        ];

        $path = storage_path("app/db-snapshots/{$label}.json");
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $this->table(['Table', 'Rows'], collect($tables)
            ->reject(fn ($entry, $table) => in_array($table, self::VOLATILE_TABLES, true))
            ->map(fn ($entry, $table) => [$table, $entry['rows']])
            ->values()
            ->all());

        $this->info("Snapshot '{$label}' saved to {$path}");

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function tableNames(): array
    {
        // From Laravel 12, getTables() lists every schema the user can see, so keep only
        // the current database (MySQL/MariaDB) or the main database (SQLite).
        $current = [DB::connection()->getDatabaseName(), 'main', null];

        $names = [];
        foreach (Schema::getTables() as $table) {
            if (! in_array($table['schema'] ?? null, $current, true) || $table['name'] === 'sqlite_sequence') {
                continue;
            }
            $names[] = $table['name'];
        }

        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }
}
