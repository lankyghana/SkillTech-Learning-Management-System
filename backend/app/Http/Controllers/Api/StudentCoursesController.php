<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\User;
use App\Services\CourseProgress;
use App\Support\CourseAccess;
use App\Support\EnrollmentStatus;
use App\Support\LessonFiles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StudentCoursesController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $rows = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->where('enrollments.student_id', $user->id)
            ->orderByDesc('enrollments.enrolled_at')
            ->get([
                'enrollments.id as enrollment_id',
                'courses.id as course_id',
                'courses.title',
                'courses.short_description',
            ]);

        // One definition of progress for the list, the dashboard and the course page (#55).
        $progress = CourseProgress::forStudent($user->id, $rows->pluck('course_id')->all());

        return response()->json(
            $rows
                ->map(function ($row) use ($progress) {
                    return [
                        'id' => (string) $row->course_id,
                        'title' => (string) $row->title,
                        'short_description' => $row->short_description,
                        'enrollment_id' => (string) $row->enrollment_id,
                    ] + $progress[(string) $row->course_id];
                })
                ->values()
        );
    }

    public function dashboard(Request $request, string $courseId)
    {
        $user = $request->user();

        $enrollment = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->where('student_id', $user->id)
            ->where('course_id', $courseId)
            ->first();

        if (! $enrollment) {
            return response()->json([
                'message' => 'Course not found or you are not enrolled.',
            ], 404);
        }

        $course = DB::table('courses')
            ->where('id', $courseId)
            ->first(['id', 'title', 'description', 'duration_value', 'duration_unit']);

        if (! $course) {
            return response()->json([
                'message' => 'Course not found.',
            ], 404);
        }

        // As in the curriculum: a private upload linked in a description is signed only for a
        // student who currently has access to the course's material.
        $material = Course::query()->find($courseId);
        $entitled = CourseAccess::contentAccess($user, $material)['allowed'];

        // Students see published modules only; archived ones are gone for them (#68).
        $modules = DB::table('course_modules')
            ->where('course_id', $courseId)
            ->where('published', true)
            ->whereNull('deleted_at')
            ->orderBy('order_index')
            ->get(['id', 'title', 'description', 'order_index'])
            ->map(function ($row) use ($material, $user, $entitled) {
                return [
                    'id' => (string) $row->id,
                    'title' => (string) $row->title,
                    'description' => $entitled && $row->description !== null
                        ? LessonFiles::linkUploads($row->description, $material, $user)
                        : $row->description,
                    'order_index' => (int) $row->order_index,
                ];
            })
            ->values();

        // Lesson titles only, for the outline: a lesson appears when it and its module are
        // published. Opening a lesson goes through the lesson endpoints and their own checks.
        $lessons = CourseLesson::query()
            ->whereIn('module_id', $modules->pluck('id'))
            ->where('published', true)
            ->orderBy('order_index')
            ->get(['id', 'module_id', 'title', 'order_index'])
            ->groupBy(fn (CourseLesson $lesson) => (string) $lesson->module_id);

        $completed = array_flip(CourseProgress::completedLessonIds($user->id, $courseId));

        $modules = $modules->map(fn (array $module) => $module + [
            'lessons' => ($lessons[$module['id']] ?? collect())
                ->map(fn (CourseLesson $lesson) => [
                    'id' => (string) $lesson->id,
                    'title' => (string) $lesson->title,
                    'order_index' => (int) $lesson->order_index,
                    'completed' => isset($completed[(string) $lesson->id]),
                ])
                ->values(),
        ]);

        // Only instructors whose assignment is current today: one that has ended, or has not
        // started yet, is not listed. Lead instructors first. Contact details stay private.
        $instructors = $material->currentInstructors()
            ->get(['users.id', 'users.name', 'users.full_name', 'users.avatar_url'])
            ->map(fn (User $instructor) => [
                'id' => (string) $instructor->id,
                'name' => (string) ($instructor->full_name ?: $instructor->name),
                'avatar_url' => $instructor->avatar_url,
                'role' => (string) $instructor->pivot->role,
            ])
            ->sortBy(fn (array $instructor) => [$instructor['role'] === 'lead' ? 0 : 1, $instructor['name']])
            ->values();

        return response()->json([
            'course' => [
                'id' => (string) $course->id,
                'title' => (string) $course->title,
                'description' => $course->description,
                'duration_value' => $course->duration_value === null ? null : (int) $course->duration_value,
                'duration_unit' => $course->duration_unit,
            ],
            'instructors' => $instructors,
            'modules' => $modules,
            'enrollment' => CourseProgress::forStudent($user->id, [(string) $courseId])[(string) $courseId],
        ]);
    }
}
