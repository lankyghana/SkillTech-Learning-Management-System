<?php

namespace App\Support;

use App\Models\Assignment;
use App\Models\Course;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Files in an assignment's instructions and attachment follow the same access rules as the
 * rest of the course's material.
 */
class AssignmentFiles
{
    /**
     * Prepare assignments for a response: signed links for a viewer entitled to the course,
     * no file references for anyone else. Never save the models afterwards.
     *
     * @param  iterable<Assignment>  $assignments  Already limited to ones the viewer may see.
     */
    public static function present(iterable $assignments, User $viewer): void
    {
        $assignments = collect($assignments);
        $courses = Course::query()->whereIn('id', $assignments->pluck('course_id')->filter()->unique())->get()->keyBy('id');
        $access = $courses->map(fn (Course $course) => CourseAccess::contentAccess($viewer, $course));

        foreach ($assignments as $assignment) {
            $course = $courses->get($assignment->course_id);

            // Without a course there is nothing to be entitled to, and nothing to rewrite.
            if (! $course) {
                continue;
            }

            $allowed = $access->get($assignment->course_id)['allowed'];

            if ($assignment->instructions !== null) {
                $assignment->instructions = $allowed
                    ? LessonFiles::link($assignment->instructions, $course, $viewer)
                    : LessonFiles::withhold($assignment->instructions);
            }

            $assignment->attachment_url = LessonFiles::address($assignment->attachment_url, $course, $viewer, $allowed);
            $assignment->setAttribute('file_access', $access->get($assignment->course_id));
        }
    }

    /**
     * Check and normalise file references before an assignment is saved.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function prepare(array $validated, ?Assignment $existing, User $editor): array
    {
        foreach (['instructions', 'attachment_url'] as $field) {
            if (isset($validated[$field])) {
                $validated[$field] = LessonFiles::canonicalize($validated[$field]);
            }
        }

        $value = fn (string $field) => array_key_exists($field, $validated) ? $validated[$field] : $existing?->{$field};
        $courseId = $value('course_id') === null ? null : (string) $value('course_id');
        $moved = $existing !== null && $courseId !== ($existing->course_id === null ? null : (string) $existing->course_id);

        $attachment = $value('attachment_url');

        // An unchanged older value, whatever it is, may be sent back.
        if ($attachment !== null && ($moved || $attachment !== $existing?->attachment_url)) {
            $isUpload = $courseId !== null && LessonFiles::isUpload($attachment, $courseId);

            if (! $isUpload) {
                throw ValidationException::withMessages([
                    'attachment_url' => ["Upload the file for this assignment's course first, then send the reference that the upload returns."],
                ]);
            }
        }

        // Linking a file in an assignment gives the course access to it, so an instructor may
        // not link a file that belongs to another course.
        if ($courseId !== null && ! $editor->isAdmin() && ($moved || array_key_exists('instructions', $validated))) {
            $course = Course::findOrFail($courseId);

            foreach (LessonFiles::pathsIn((string) $value('instructions'), $courseId) as $path) {
                if (! str_starts_with($path, LessonFiles::FOLDER . '/')
                    && ! LessonFiles::isUsedBy($course, $path)
                    && LessonFiles::isUsedByAnotherCourse($path, $courseId)) {
                    throw ValidationException::withMessages([
                        'instructions' => ['The instructions link a file that belongs to another course. Upload it for this course instead.'],
                    ]);
                }
            }
        }

        return $validated;
    }
}
