<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Data-changing (MIGRATION_SAFETY.md section 7): gives every existing course one current
 * "lead" assignment for the instructor in courses.instructor_id, starting on the day the
 * course was created. Only inserts rows; nothing existing is changed.
 * Idempotent: skips courses that already have an assignment for that instructor.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('courses')
            ->whereNotNull('instructor_id')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('course_instructors')
                    ->whereColumn('course_instructors.course_id', 'courses.id')
                    ->whereColumn('course_instructors.instructor_id', 'courses.instructor_id');
            })
            ->orderBy('id')
            ->select(['id', 'instructor_id', 'created_at'])
            ->chunk(500, function ($courses) use ($now) {
                DB::table('course_instructors')->insert($courses->map(fn ($course) => [
                    'id' => (string) Str::uuid(),
                    'course_id' => $course->id,
                    'instructor_id' => $course->instructor_id,
                    'role' => 'lead',
                    'starts_on' => substr((string) ($course->created_at ?? $now), 0, 10),
                    'ends_on' => null,
                    'capabilities' => null,
                    'assigned_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });

        $missing = DB::table('courses')
            ->whereNotNull('instructor_id')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('course_instructors')
                    ->whereColumn('course_instructors.course_id', 'courses.id');
            })
            ->count();

        if ($missing > 0) {
            throw new RuntimeException("{$missing} course(s) still have no instructor assignment after the backfill.");
        }
    }

    /** Removes only the rows this backfill created (lead rows with no assigning user). */
    public function down(): void
    {
        DB::table('course_instructors')
            ->where('role', 'lead')
            ->whereNull('assigned_by')
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('courses')
                    ->whereColumn('courses.id', 'course_instructors.course_id')
                    ->whereColumn('courses.instructor_id', 'course_instructors.instructor_id');
            })
            ->delete();
    }
};
