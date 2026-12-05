<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseInstructor;
use App\Models\Enrollment;
use App\Support\InstructorScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The instructor's own courses (#66): exactly the courses they hold a current assignment for,
 * resolved by InstructorScope. Drafts are included, since the instructor prepares them. Ending
 * or re-dating an assignment changes this list straight away.
 */
class InstructorCoursesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $courses = $this->courses()
            ->whereIn('id', InstructorScope::courseIds($user))
            ->orderBy('title')
            ->get();

        $assignments = CourseInstructor::query()
            ->where('instructor_id', $user->getKey())
            ->whereIn('course_id', $courses->modelKeys())
            ->current()
            ->get()
            ->keyBy('course_id');

        return response()->json([
            'data' => $courses->map(fn (Course $course) => $this->present($course, $assignments->get($course->getKey())))->values(),
        ]);
    }

    /** One course, refused with 403 unless the instructor teaches it today. */
    public function show(Request $request, string $id): JsonResponse
    {
        $course = $this->courses()->findOrFail($id);
        $user = $request->user();

        if (! InstructorScope::teaches($user, $course)) {
            throw new AuthorizationException('You are not assigned to teach this course.');
        }

        $assignment = CourseInstructor::query()
            ->where('instructor_id', $user->getKey())
            ->where('course_id', $course->getKey())
            ->current()
            ->first();

        return response()->json(['data' => $this->present($course, $assignment, detailed: true)]);
    }

    private function courses(): Builder
    {
        return Course::query()->withCount([
            'modules',
            'enrollments as students_count' => fn (Builder $query) => $query->where('status', Enrollment::STATUS_ACTIVE),
        ]);
    }

    private function present(Course $course, ?CourseInstructor $assignment, bool $detailed = false): array
    {
        return [
            'id' => (string) $course->getKey(),
            'title' => $course->title,
            'slug' => $course->slug,
            'short_description' => $course->short_description,
            'thumbnail_url' => $course->thumbnail_url,
            'status' => $course->status ?? ($course->published ? 'published' : 'draft'),
            'start_date' => $course->start_date?->toIso8601String(),
            'end_date' => $course->end_date?->toIso8601String(),
            'modules_count' => (int) $course->modules_count,
            'students_count' => (int) $course->students_count,
            'assignment' => $assignment ? [
                'role' => $assignment->role,
                'starts_on' => $assignment->starts_on?->toDateString(),
                'ends_on' => $assignment->ends_on?->toDateString(),
            ] : null,
            ...($detailed ? [
                'description' => $course->description,
                'price' => $course->price,
                'currency' => $course->currency,
                'max_students' => $course->max_students,
            ] : []),
        ];
    }
}
