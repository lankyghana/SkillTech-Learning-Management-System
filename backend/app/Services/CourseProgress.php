<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The one definition of course progress (#55), used by the student's dashboard, course list and
 * course page.
 *
 *   progress = completed lessons / lessons in the course, as a whole percentage rounded DOWN
 *
 * - "Lessons in the course" are the ones a student can see now: published, not archived, in a
 *   module that is published and not archived. A lesson added later counts from then on, so a
 *   student who had finished everything is no longer at 100%.
 * - "Completed" is a recorded completion by this student of one of those lessons. A completion of
 *   a lesson that has since been hidden is kept but not counted.
 * - Rounded down, so 100% means every lesson is done, never 199 of 200.
 * - A course with no lessons has 0%.
 *
 * Nothing here is stored: it is worked out from the records each time, so it cannot go out of step
 * with them. Progress is per student: every method takes the student and reads only their rows.
 */
final class CourseProgress
{
    public const TABLE = 'lesson_completions';

    /** The code may be uploaded before the migration that adds the table has run. */
    public static function available(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    public static function percentage(int $completed, int $total): int
    {
        return $total <= 0 ? 0 : intdiv(max(0, min($completed, $total)) * 100, $total);
    }

    /** The lessons a student sees in a course now. */
    private static function visibleLessons(array $courseIds)
    {
        return DB::table('course_lessons')
            ->join('course_modules', 'course_modules.id', '=', 'course_lessons.module_id')
            ->whereIn('course_modules.course_id', $courseIds)
            ->where('course_modules.published', true)
            ->whereNull('course_modules.deleted_at')
            ->where('course_lessons.published', true)
            ->whereNull('course_lessons.deleted_at');
    }

    /**
     * Progress of one student in each of the courses.
     *
     * @param  list<string>  $courseIds
     * @return array<string, array{progress_percentage: int, completed_lessons: int, total_lessons: int}> by course id
     */
    public static function forStudent(int $studentId, array $courseIds): array
    {
        $courseIds = array_values(array_unique(array_map('strval', $courseIds)));
        $result = [];
        foreach ($courseIds as $id) {
            $result[$id] = ['progress_percentage' => 0, 'completed_lessons' => 0, 'total_lessons' => 0];
        }
        if ($courseIds === []) {
            return $result;
        }

        $totals = self::visibleLessons($courseIds)
            ->groupBy('course_modules.course_id')
            ->selectRaw('course_modules.course_id as course_id, COUNT(*) as lessons')
            ->pluck('lessons', 'course_id');

        $done = self::available()
            ? self::visibleLessons($courseIds)
                ->join(self::TABLE, fn ($join) => $join->on(self::TABLE . '.lesson_id', '=', 'course_lessons.id')->where(self::TABLE . '.student_id', $studentId))
                ->groupBy('course_modules.course_id')
                ->selectRaw('course_modules.course_id as course_id, COUNT(*) as lessons')
                ->pluck('lessons', 'course_id')
            : collect();

        foreach ($courseIds as $id) {
            $total = (int) ($totals[$id] ?? 0);
            $completed = (int) ($done[$id] ?? 0);
            $result[$id] = [
                'progress_percentage' => self::percentage($completed, $total),
                'completed_lessons' => $completed,
                'total_lessons' => $total,
            ];
        }

        return $result;
    }

    /**
     * Progress of many students in one course, in two queries (a class roster, #74).
     *
     * @param  list<int|string>  $studentIds
     * @return array<int, array{progress_percentage: int, completed_lessons: int, total_lessons: int}> by student id
     */
    public static function forStudents(string $courseId, array $studentIds): array
    {
        $total = (int) self::visibleLessons([$courseId])->count();
        $done = $studentIds !== [] && self::available() && $total > 0
            ? self::visibleLessons([$courseId])
                ->join(self::TABLE, self::TABLE . '.lesson_id', '=', 'course_lessons.id')
                ->whereIn(self::TABLE . '.student_id', $studentIds)
                ->groupBy(self::TABLE . '.student_id')
                ->selectRaw(self::TABLE . '.student_id as student_id, COUNT(*) as lessons')
                ->pluck('lessons', 'student_id')
            : collect();

        $result = [];
        foreach ($studentIds as $id) {
            $completed = (int) ($done[$id] ?? 0);
            $result[(int) $id] = [
                'progress_percentage' => self::percentage($completed, $total),
                'completed_lessons' => $completed,
                'total_lessons' => $total,
            ];
        }

        return $result;
    }

    /** @return list<string> the ids of the lessons this student has completed in the course */
    public static function completedLessonIds(int $studentId, string $courseId): array
    {
        if (! self::available()) {
            return [];
        }

        return DB::table(self::TABLE)->where('student_id', $studentId)->where('course_id', $courseId)
            ->pluck('lesson_id')->map(fn ($id) => (string) $id)->all();
    }

    /** Whether the lesson is one the student can see in this course now. */
    public static function isVisibleLesson(string $courseId, string $lessonId): bool
    {
        return self::visibleLessons([$courseId])->where('course_lessons.id', $lessonId)->exists();
    }

    /** Records the completion. Completing it again changes nothing, and keeps the first time. */
    public static function complete(int $studentId, string $courseId, string $lessonId): string
    {
        DB::table(self::TABLE)->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'student_id' => $studentId,
            'course_id' => $courseId,
            'lesson_id' => $lessonId,
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (string) DB::table(self::TABLE)->where('student_id', $studentId)->where('lesson_id', $lessonId)->value('completed_at');
    }

    public static function uncomplete(int $studentId, string $lessonId): void
    {
        DB::table(self::TABLE)->where('student_id', $studentId)->where('lesson_id', $lessonId)->delete();
    }
}
