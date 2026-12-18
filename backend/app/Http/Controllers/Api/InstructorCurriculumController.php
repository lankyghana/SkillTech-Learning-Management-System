<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\CourseModule;
use App\Support\AuditTrail;
use App\Support\LessonFiles;
use App\Support\RichText;
use App\Support\YouTube;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Modules and lessons of a course (#68), built by the people who teach it: an administrator or
 * an instructor with a current assignment (CoursePolicy::teach).
 *
 * New modules and lessons start as drafts. Students see a lesson only when both it and its
 * module are published. Removing a module or lesson archives it (soft delete): it disappears
 * for everyone, but the row and its id stay, so progress recorded against it is never lost.
 */
class InstructorCurriculumController extends Controller
{
    public function index(Request $request, string $courseId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);

        return response()->json(['data' => $this->outline($course)]);
    }

    public function storeModule(Request $request, string $courseId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
        ]);

        $module = new CourseModule;
        $module->course_id = (string) $course->id;
        $module->title = $validated['title'];
        $module->description = isset($validated['description']) ? LessonFiles::canonicalize($validated['description']) : null;
        $module->order_index = (int) CourseModule::query()->where('course_id', $course->id)->max('order_index') + 1;
        $module->published = false;
        $module->save();

        AuditTrail::log('course.module.added', $request->user(), 'course', (string) $course->id, after: [
            'module_id' => (string) $module->id,
            'title' => $module->title,
        ]);

        return response()->json(['data' => $this->outline($course)], 201);
    }

    public function updateModule(Request $request, string $courseId, string $moduleId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);
        $module = $this->module($course, $moduleId);
        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'description' => 'sometimes|nullable|string|max:5000',
            'published' => 'sometimes|boolean',
        ]);

        $before = $module->only(array_keys($validated));
        if (array_key_exists('description', $validated) && $validated['description'] !== null) {
            $validated['description'] = LessonFiles::canonicalize($validated['description']);
        }
        $module->fill($validated)->save();

        AuditTrail::log('course.module.updated', $request->user(), 'course', (string) $course->id,
            before: ['module_id' => (string) $module->id] + $before,
            after: ['module_id' => (string) $module->id] + $module->only(array_keys($validated)),
        );

        return response()->json(['data' => $this->outline($course)]);
    }

    public function destroyModule(Request $request, string $courseId, string $moduleId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);
        $module = $this->module($course, $moduleId);

        DB::transaction(function () use ($module, $course, $request) {
            $lessons = $module->lessons()->pluck('id')->map(fn ($id) => (string) $id)->all();
            $module->lessons()->delete();
            $module->delete();

            AuditTrail::log('course.module.removed', $request->user(), 'course', (string) $course->id, before: [
                'module_id' => (string) $module->id,
                'title' => $module->title,
                'lesson_ids' => $lessons,
            ]);
        });

        return response()->json(['data' => $this->outline($course)]);
    }

    public function reorderModules(Request $request, string $courseId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);
        $ids = $this->orderedIds($request, CourseModule::query()->where('course_id', $course->id)->pluck('id'), 'module');

        DB::transaction(function () use ($ids, $course, $request) {
            foreach ($ids as $index => $id) {
                CourseModule::query()->whereKey($id)->update(['order_index' => $index + 1]);
            }
            AuditTrail::log('course.module.reordered', $request->user(), 'course', (string) $course->id, after: ['order' => $ids]);
        });

        return response()->json(['data' => $this->outline($course)]);
    }

    public function storeLesson(Request $request, string $courseId, string $moduleId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);
        $module = $this->module($course, $moduleId);
        $validated = $request->validate($this->lessonRules(creating: true));
        $fields = $this->lessonFields($validated);
        $this->assertFilesStayInCourse($request, $course, $fields['content'] ?? null);

        $lesson = new CourseLesson;
        $lesson->module_id = (string) $module->id;
        $lesson->fill($fields);
        $lesson->order_index = (int) CourseLesson::query()->where('module_id', $module->id)->max('order_index') + 1;
        $lesson->published = (bool) ($validated['published'] ?? false);
        $lesson->save();

        AuditTrail::log('course.lesson.added', $request->user(), 'course', (string) $course->id, after: [
            'module_id' => (string) $module->id,
            'lesson_id' => (string) $lesson->id,
            'title' => $lesson->title,
            'published' => $lesson->published,
        ]);

        return response()->json(['data' => $this->outline($course)], 201);
    }

    public function updateLesson(Request $request, string $courseId, string $lessonId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);
        $lesson = $this->lesson($course, $lessonId);
        $validated = $request->validate($this->lessonRules(creating: false));

        $fields = $this->lessonFields($validated);
        $this->assertFilesStayInCourse($request, $course, $fields['content'] ?? null);
        $before = $lesson->only(['title', 'published']);
        $lesson->fill($fields);
        if (array_key_exists('published', $validated)) {
            $lesson->published = (bool) $validated['published'];
        }
        $changed = array_keys($lesson->getDirty());
        $lesson->save();

        // The record says which fields changed; lesson text itself is not copied into the log.
        AuditTrail::log('course.lesson.updated', $request->user(), 'course', (string) $course->id,
            before: ['lesson_id' => (string) $lesson->id] + $before,
            after: ['lesson_id' => (string) $lesson->id, 'changed' => $changed] + $lesson->only(['title', 'published']),
        );

        return response()->json(['data' => $this->outline($course)]);
    }

    public function destroyLesson(Request $request, string $courseId, string $lessonId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);
        $lesson = $this->lesson($course, $lessonId);
        $lesson->delete();

        AuditTrail::log('course.lesson.removed', $request->user(), 'course', (string) $course->id, before: [
            'module_id' => (string) $lesson->module_id,
            'lesson_id' => (string) $lesson->id,
            'title' => $lesson->title,
        ]);

        return response()->json(['data' => $this->outline($course)]);
    }

    public function reorderLessons(Request $request, string $courseId, string $moduleId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);
        $module = $this->module($course, $moduleId);
        $ids = $this->orderedIds($request, $module->lessons()->pluck('id'), 'lesson');

        DB::transaction(function () use ($ids, $module, $course, $request) {
            foreach ($ids as $index => $id) {
                CourseLesson::query()->whereKey($id)->update(['order_index' => $index + 1]);
            }
            AuditTrail::log('course.lesson.reordered', $request->user(), 'course', (string) $course->id, after: [
                'module_id' => (string) $module->id,
                'order' => $ids,
            ]);
        });

        return response()->json(['data' => $this->outline($course)]);
    }

    /** The whole outline, drafts included, as the editor shows it. Archived items are left out. */
    private function outline(Course $course): array
    {
        $modules = CourseModule::query()
            ->where('course_id', $course->id)
            ->with('lessons')
            ->orderBy('order_index')
            ->orderBy('created_at')
            ->get();

        return [
            'course_id' => (string) $course->id,
            'modules' => $modules->map(fn (CourseModule $module) => [
                'id' => (string) $module->id,
                'title' => $module->title,
                'description' => $module->description,
                'published' => (bool) $module->published,
                'position' => (int) $module->order_index,
                'lessons' => $module->lessons->map(fn (CourseLesson $lesson) => [
                    'id' => (string) $lesson->id,
                    'module_id' => (string) $lesson->module_id,
                    'title' => $lesson->title,
                    'description' => $lesson->description,
                    'content' => $lesson->content,
                    'video_url' => $lesson->video_url,
                    'video_title' => $lesson->video_title,
                    'published' => (bool) $lesson->published,
                    // A published lesson inside a draft module is still hidden from students.
                    'visible_to_students' => (bool) $lesson->published && (bool) $module->published,
                    'position' => (int) $lesson->order_index,
                    'updated_at' => $lesson->updated_at?->toIso8601String(),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    private function lessonRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes|required';

        return [
            'title' => "{$required}|string|max:255",
            'description' => 'sometimes|nullable|string|max:5000',
            'content' => 'sometimes|nullable|string|max:200000',
            // One YouTube video per lesson. Any YouTube link form is accepted and stored in one canonical form.
            'video_url' => ['sometimes', 'nullable', 'string', 'max:500', YouTube::rule()],
            'video_title' => 'sometimes|nullable|string|max:255',
            'published' => 'sometimes|boolean',
        ];
    }

    /**
     * Title, description, content and video, ready to store: file links in their canonical form,
     * content reduced to the formats the editor offers (and links), the video as a canonical YouTube address.
     */
    private function lessonFields(array $validated): array
    {
        $fields = array_intersect_key($validated, array_flip(['title', 'description', 'content', 'video_url', 'video_title']));
        foreach (['description', 'content'] as $key) {
            if (isset($fields[$key])) {
                $fields[$key] = LessonFiles::canonicalize($fields[$key]);
            }
        }
        if (isset($fields['content'])) {
            $fields['content'] = RichText::sanitizeLesson($fields['content']);
        }
        if (array_key_exists('video_url', $fields)) {
            $fields['video_url'] = YouTube::normalize($fields['video_url']);
        }
        if (array_key_exists('video_title', $fields)) {
            $title = trim((string) $fields['video_title']);
            $fields['video_title'] = $title === '' ? null : $title;
        }

        return $fields;
    }

    /**
     * Linking a file in a lesson gives the course access to it, so an instructor may not link an
     * older upload that belongs to another course (#78). The same rule as for assignments.
     */
    private function assertFilesStayInCourse(Request $request, Course $course, ?string $content): void
    {
        if ($content === null || $request->user()->isAdmin()) {
            return;
        }

        $courseId = (string) $course->id;

        foreach (LessonFiles::pathsIn($content, $courseId) as $path) {
            if (! str_starts_with($path, LessonFiles::FOLDER . '/')
                && ! LessonFiles::isUsedBy($course, $path)
                && LessonFiles::isUsedByAnotherCourse($path, $courseId)) {
                throw ValidationException::withMessages([
                    'content' => ['The lesson links a file that belongs to another course. Upload it for this course instead.'],
                ]);
            }
        }
    }

    /** @return list<string> the ids in their new order, checked against the current set. */
    private function orderedIds(Request $request, $existing, string $what): array
    {
        $ids = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'required|string|distinct',
        ])['ids'];

        $current = collect($existing)->map(fn ($id) => (string) $id)->sort()->values()->all();
        $given = collect($ids)->map(fn ($id) => (string) $id)->sort()->values()->all();

        if ($current !== $given) {
            throw ValidationException::withMessages(['ids' => ["List every {$what} exactly once."]]);
        }

        return array_map('strval', array_values($ids));
    }

    private function taughtCourse(Request $request, string $courseId): Course
    {
        $course = Course::query()->findOrFail($courseId);

        if ($request->user()->cannot('teach', $course)) {
            throw new AuthorizationException('You are not assigned to teach this course.');
        }

        return $course;
    }

    private function module(Course $course, string $moduleId): CourseModule
    {
        $module = CourseModule::query()->whereKey($moduleId)->where('course_id', $course->id)->first();
        abort_if(! $module, 404, 'Module not found.');

        return $module;
    }

    private function lesson(Course $course, string $lessonId): CourseLesson
    {
        $lesson = CourseLesson::query()
            ->whereKey($lessonId)
            ->whereHas('module', fn ($query) => $query->where('course_id', $course->id))
            ->first();
        abort_if(! $lesson, 404, 'Lesson not found.');

        return $lesson;
    }
}
