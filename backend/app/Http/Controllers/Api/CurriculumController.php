<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\CourseModule;
use App\Support\AuditTrail;
use App\Support\CourseAccess;
use App\Support\LessonFiles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CurriculumController extends Controller
{
    public function show(Request $request, string $id)
    {
        $course = Course::query()
            ->with(['modules.lessons'])
            ->where('slug', $id)
            ->orWhere('id', $id)
            ->firstOrFail();

        // Public route: ask the Sanctum guard explicitly so signed-in users are recognised.
        $user = $request->user('sanctum');
        if (! $course->published && ! ($user && CourseAccess::isParticipant($user, (string) $course->id))) {
            abort(404);
        }

        // The outline is public; lesson content is paid material.
        $contentAccess = CourseAccess::contentAccess($user, $course);

        return response()->json([
            'course_id' => (string) $course->id,
            'duration_value' => $course->duration_value,
            'duration_unit' => $course->duration_unit,
            'content_access' => $contentAccess,
            'modules' => $course->modules->map(function (CourseModule $m) use ($contentAccess, $course, $user) {
                // Descriptions are public. A private course upload linked in one still needs a
                // signed link, which only entitled users are given.
                $describe = fn (?string $text) => $contentAccess['allowed'] && $text !== null
                    ? LessonFiles::linkUploads($text, $course, $user)
                    : $text;

                return [
                    'id' => (string) $m->id,
                    'title' => $m->title,
                    'description' => $describe($m->description),
                    'order_index' => $m->order_index,
                    'lessons' => $m->lessons->map(function (CourseLesson $l) use ($contentAccess, $course, $user, $describe) {
                        // Files in the text are served through links signed for this user.
                        $content = $contentAccess['allowed'] && $l->content !== null
                            ? LessonFiles::link($l->content, $course, $user)
                            : null;

                        return [
                            'id' => (string) $l->id,
                            'title' => $l->title,
                            'description' => $describe($l->description),
                            'content' => $content,
                            'order_index' => $l->order_index,
                            'topics' => $l->topics ?? [],
                            'learning_outcomes' => $l->learning_outcomes ?? [],
                        ];
                    })->values()->all(),
                ];
            })->values()->all(),
        ]);
    }

    public function upsert(Request $request, string $id)
    {
        if (! $request->user() || ! $request->user()->isAdmin()) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $course = Course::query()->findOrFail($id);

        $validated = $request->validate([
            'duration_value' => 'nullable|integer|min:1',
            'duration_unit' => 'nullable|string|in:weeks,months',
            'modules' => 'required|array',
            'modules.*.title' => 'required|string|max:255',
            'modules.*.description' => 'nullable|string',
            'modules.*.order_index' => 'nullable|integer|min:0',
            'modules.*.lessons' => 'nullable|array',
            'modules.*.lessons.*.title' => 'required|string|max:255',
            'modules.*.lessons.*.description' => 'nullable|string',
            'modules.*.lessons.*.content' => 'nullable|string',
            'modules.*.lessons.*.order_index' => 'nullable|integer|min:0',
            'modules.*.lessons.*.topics' => 'nullable|array',
            'modules.*.lessons.*.topics.*' => 'string',
            'modules.*.lessons.*.learning_outcomes' => 'nullable|array',
            'modules.*.lessons.*.learning_outcomes.*' => 'string',
        ]);

        DB::transaction(function () use ($course, $validated, $request) {
            // Update duration.
            $durationValue = $validated['duration_value'] ?? null;
            $durationUnit = $validated['duration_unit'] ?? null;
            $course->duration_value = $durationValue;
            $course->duration_unit = $durationUnit;
            if ($durationValue && $durationUnit) {
                $course->duration_weeks = $durationUnit === 'months'
                    ? ((int) $durationValue) * 4
                    : (int) $durationValue;
            }
            $course->save();

            // Replace curriculum in a single transaction.
            $course->modules()->delete();

            $modules = $validated['modules'] ?? [];
            foreach (array_values($modules) as $moduleIndex => $m) {
                $module = new CourseModule;
                $module->id = (string) Str::uuid();
                $module->course_id = (string) $course->id;
                $module->title = $m['title'];
                $module->description = isset($m['description']) ? LessonFiles::canonicalize($m['description']) : null;
                $module->order_index = array_key_exists('order_index', $m) ? (int) $m['order_index'] : $moduleIndex;
                $module->save();

                $lessons = $m['lessons'] ?? [];
                foreach (array_values($lessons) as $lessonIndex => $l) {
                    $lesson = new CourseLesson;
                    $lesson->id = (string) Str::uuid();
                    $lesson->module_id = (string) $module->id;
                    $lesson->title = $l['title'];
                    $lesson->description = isset($l['description']) ? LessonFiles::canonicalize($l['description']) : null;
                    $lesson->content = isset($l['content']) ? LessonFiles::canonicalize($l['content']) : null;
                    $lesson->order_index = array_key_exists('order_index', $l) ? (int) $l['order_index'] : $lessonIndex;
                    $lesson->topics = $l['topics'] ?? [];
                    $lesson->learning_outcomes = $l['learning_outcomes'] ?? [];
                    $lesson->save();
                }
            }

            // Replaced as a whole, so the record says how much was written, not what.
            AuditTrail::log('course.curriculum_replaced', $request->user(), 'course', $course->id, after: [
                'modules' => count($modules),
                'lessons' => array_sum(array_map(fn (array $module) => count($module['lessons'] ?? []), $modules)),
            ]);
        });

        return $this->show($request, $id);
    }
}
