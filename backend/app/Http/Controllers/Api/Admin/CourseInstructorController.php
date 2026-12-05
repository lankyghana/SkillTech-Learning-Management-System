<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\EndCourseInstructorRequest;
use App\Http\Requests\Admin\StoreCourseInstructorRequest;
use App\Http\Requests\Admin\UpdateCourseInstructorRequest;
use App\Http\Resources\Admin\CourseInstructorResource;
use App\Models\Course;
use App\Models\User;
use App\Services\Admin\InstructorAssignments;
use Illuminate\Http\JsonResponse;

/** Administrators assign instructors to courses for a period, change and end assignments (#37). */
class CourseInstructorController extends Controller
{
    private const WITH = ['instructor:id,name,full_name,email,avatar_url', 'assignedBy:id,name'];

    public function __construct(private readonly InstructorAssignments $assignments) {}

    /** Every assignment of the course, past, present and future, newest period first. */
    public function index(string $courseId): JsonResponse
    {
        $course = Course::query()->findOrFail($courseId);
        $assignments = $course->instructorAssignments()->with(self::WITH)
            ->orderByDesc('starts_on')->orderByDesc('created_at')->get();

        return response()->json(['data' => CourseInstructorResource::collection($assignments)]);
    }

    public function store(StoreCourseInstructorRequest $request, string $courseId): JsonResponse
    {
        $assignment = $this->assignments->assign($request->user(), $courseId, $request->validated());

        return (new CourseInstructorResource($assignment->load(self::WITH)))->response()->setStatusCode(201);
    }

    public function update(UpdateCourseInstructorRequest $request, string $id): JsonResponse
    {
        $assignment = $this->assignments->update($request->user(), $id, $request->validated());

        return (new CourseInstructorResource($assignment->load(self::WITH)))->response();
    }

    public function end(EndCourseInstructorRequest $request, string $id): JsonResponse
    {
        $assignment = $this->assignments->end($request->user(), $id, $request->validated('reason'));

        return (new CourseInstructorResource($assignment->load(self::WITH)))->response();
    }

    /** Instructor accounts that can be assigned (not restricted), by name, for the picker. */
    public function instructors(): JsonResponse
    {
        $instructors = User::query()
            ->where('role', 'instructor')
            // The same rule as User::isAccountRestricted(): no status, pending or active.
            ->where(fn ($query) => $query->whereNull('status')->orWhereIn('status', ['', 'pending', 'active']))
            ->orderBy('name')
            ->get(['id', 'name', 'full_name', 'email', 'avatar_url'])
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->full_name ?: $user->name,
                'email' => $user->email,
                'avatar_url' => $user->avatar_url,
            ]);

        return response()->json(['data' => $instructors]);
    }
}
