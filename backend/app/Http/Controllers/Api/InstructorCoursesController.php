<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CourseInstructor;
use App\Support\InstructorCourses;
use App\Support\InstructorScope;
use Illuminate\Auth\Access\AuthorizationException;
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
        return response()->json(['data' => InstructorCourses::for($request->user())]);
    }

    /** One course, refused with 403 unless the instructor teaches it today. */
    public function show(Request $request, string $id): JsonResponse
    {
        $course = InstructorCourses::query()->findOrFail($id);
        $user = $request->user();

        if (! InstructorScope::teaches($user, $course)) {
            throw new AuthorizationException('You are not assigned to teach this course.');
        }

        $assignment = CourseInstructor::query()
            ->where('instructor_id', $user->getKey())
            ->where('course_id', $course->getKey())
            ->current()
            ->first();

        return response()->json(['data' => InstructorCourses::present($course, $assignment, detailed: true)]);
    }
}
