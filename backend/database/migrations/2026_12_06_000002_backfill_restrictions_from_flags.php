<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Data-changing, insert only (MIGRATION_SAFETY.md section 7). Records the restrictions that
 * already exist as flags, so the new history starts complete:
 *   - each enrolment with access_locked = 1 gets an active 'enrollment' row;
 *   - each user whose status is not '', 'pending' or 'active' (User::isAccountRestricted())
 *     gets an active 'account' row, with the old status in the note.
 * The flags themselves are not changed. Reason 'legacy_flag' marks these rows.
 * Idempotent: skips anything that already has an active row.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('enrollments')
            ->where('access_locked', true)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))->from('restrictions')
                    ->whereColumn('restrictions.enrollment_id', 'enrollments.id')
                    ->whereNull('restrictions.released_at');
            })
            ->orderBy('id')
            ->select(['id', 'student_id', 'updated_at'])
            ->chunk(500, function ($rows) use ($now) {
                DB::table('restrictions')->insert($rows->map(fn ($row) => [
                    'id' => (string) Str::uuid(),
                    'user_id' => $row->student_id,
                    'scope' => 'enrollment',
                    'enrollment_id' => $row->id,
                    'reason' => 'legacy_flag',
                    'release_condition' => 'admin_only',
                    'note' => 'Recorded from enrollments.access_locked when restriction records were introduced (#18).',
                    'restricted_at' => $row->updated_at ?? $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });

        DB::table('users')
            ->whereNotNull('status')
            ->whereNotIn('status', ['', 'pending', 'active'])
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))->from('restrictions')
                    ->whereColumn('restrictions.user_id', 'users.id')
                    ->where('restrictions.scope', 'account')
                    ->whereNull('restrictions.released_at');
            })
            ->orderBy('id')
            ->select(['id', 'status', 'updated_at'])
            ->chunk(500, function ($rows) use ($now) {
                DB::table('restrictions')->insert($rows->map(fn ($row) => [
                    'id' => (string) Str::uuid(),
                    'user_id' => $row->id,
                    'scope' => 'account',
                    'enrollment_id' => null,
                    'reason' => 'legacy_flag',
                    'release_condition' => 'admin_only',
                    'note' => "Recorded from users.status = '{$row->status}' when restriction records were introduced (#18).",
                    'restricted_at' => $row->updated_at ?? $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });

        $locked = DB::table('enrollments')->where('access_locked', true)->count();
        $recorded = DB::table('restrictions')->where('scope', 'enrollment')->whereNull('released_at')
            ->distinct()->count('enrollment_id');

        if ($recorded < $locked) {
            throw new RuntimeException("{$locked} locked enrolment(s) but only {$recorded} active restriction record(s).");
        }
    }

    /** Removes only the rows this backfill created. */
    public function down(): void
    {
        DB::table('restrictions')->where('reason', 'legacy_flag')->whereNull('restricted_by')->delete();
    }
};
