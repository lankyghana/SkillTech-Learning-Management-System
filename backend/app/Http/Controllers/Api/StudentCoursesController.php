<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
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

        return response()->json(
            $rows
                ->map(function ($row) {
                    return [
                        'id' => (string) $row->course_id,
                        'title' => (string) $row->title,
                        'short_description' => $row->short_description,
                        'enrollment_id' => (string) $row->enrollment_id,
                        'progress_percentage' => 0,
                    ];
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
            ->first(['id', 'title', 'description']);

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

        return response()->json([
            'course' => [
                'id' => (string) $course->id,
                'title' => (string) $course->title,
                'description' => $course->description,
            ],
            'modules' => $modules,
            'enrollment' => [
                'progress_percentage' => 0,
            ],
        ]);
    }
}
