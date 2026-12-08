<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\Course;
use App\Models\Submission;
use App\Support\AssignmentFiles;
use App\Support\InstructorScope;
use App\Support\Submissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class AssignmentController extends Controller
{
    /**
     * Display a listing of assignments.
     */
    public function index(Request $request)
    {
        Gate::authorize('viewAny', Assignment::class);

        $query = Assignment::with(['creator:id,name,email', 'course:id,title']);

        // Instructors see the assignments of the courses they currently teach (#66), plus their own
        // ones that have no course.
        $user = $request->user();
        if (! $user->isAdmin()) {
            $query->where(function ($visible) use ($user) {
                $visible->whereIn('course_id', InstructorScope::courseIds($user))
                    ->orWhere(function ($own) use ($user) {
                        $own->whereNull('course_id')->where('created_by', $user->id);
                    });
            });
        }

        // Filter by mine_only for instructors
        if ($request->has('mine_only') && $request->mine_only) {
            $query->where('created_by', $request->user()->id);
        }

        // Filter by course
        if ($request->has('course_id')) {
            $query->where('course_id', $request->course_id);
        }

        $assignments = $query->latest()->get();
        AssignmentFiles::present($assignments, $user);

        return response()->json($assignments);
    }

    /**
     * Store a newly created assignment.
     */
    public function store(Request $request)
    {
        Gate::authorize('create', Assignment::class);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'instructions' => 'nullable|string',
            'due_at' => 'nullable|date',
            'course_id' => 'nullable|uuid|exists:courses,id',
            'attachment_url' => 'nullable|string|max:2000',
        ]);

        if (! $this->mayUseCourse($request, $validated['course_id'] ?? null)) {
            throw new AuthorizationException;
        }

        $assignment = Assignment::create([
            'id' => Str::uuid(),
            'created_by' => $request->user()->id,
            ...AssignmentFiles::prepare($validated, null, $request->user()),
        ]);

        return $this->respond($assignment->load(['creator', 'course']), $request, 201);
    }

    /**
     * Display the specified assignment.
     */
    public function show(Request $request, string $id)
    {
        $assignment = Assignment::with(['creator:id,name,email', 'course:id,title'])
            ->findOrFail($id);

        if ($request->user()->cannot('view', $assignment)) {
            throw new AuthorizationException;
        }

        return $this->respond($assignment, $request);
    }

    /**
     * Update the specified assignment.
     */
    public function update(Request $request, string $id)
    {
        $assignment = Assignment::findOrFail($id);

        // Admins, or the instructor of the assignment's course.
        if ($request->user()->cannot('update', $assignment)) {
            throw new AuthorizationException;
        }

        $validated = $request->validate([
            'title' => 'sometimes|string|max:255',
            'instructions' => 'nullable|string',
            'due_at' => 'nullable|date',
            'course_id' => 'nullable|uuid|exists:courses,id',
            'attachment_url' => 'nullable|string|max:2000',
        ]);

        // An assignment can only be moved into a course the user teaches.
        if (! $this->mayUseCourse($request, $validated['course_id'] ?? null)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($request, $assignment, $validated) {
            // Holds the row so no submission can arrive between the check and the change.
            $locked = Assignment::query()->lockForUpdate()->findOrFail($assignment->id);

            if (! $request->user()->isAdmin() && $this->changesCourse($locked, $validated)) {
                // Outside a course there is no assignment period to end the access (#78).
                if ($validated['course_id'] === null) {
                    throw new AuthorizationException;
                }

                // Submitted work stays with the course it was submitted to.
                if ($locked->submissions()->exists()) {
                    return response()->json([
                        'message' => 'This assignment cannot be moved to another course because students have submitted work for it.',
                        'code' => 'ASSIGNMENT_HAS_SUBMISSIONS',
                    ], 409);
                }
            }

            $locked->update(AssignmentFiles::prepare($validated, $locked, $request->user()));

            return $this->respond($locked->fresh(['creator', 'course']), $request);
        });
    }

    /**
     * Remove the specified assignment.
     */
    public function destroy(Request $request, string $id)
    {
        $assignment = Assignment::findOrFail($id);

        // Admins, or the instructor of the assignment's course.
        if ($request->user()->cannot('delete', $assignment)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($assignment) {
            // Holds the row so no submission can arrive between the check and the delete.
            $locked = Assignment::query()->lockForUpdate()->findOrFail($assignment->id);

            // Deleting an assignment cascades to submissions, and from them to grades and files.
            $submissionIds = $locked->submissions()->select('id');
            $records = [
                'submissions' => $locked->submissions()->count(),
                'grades' => DB::table('grades')->whereIn('submission_id', $submissionIds)->count(),
                'files' => DB::table('submission_files')->whereIn('submission_id', $submissionIds)->count(),
            ];

            if ($records['submissions'] > 0) {
                return response()->json([
                    'message' => 'This assignment cannot be deleted because students have submitted work for it. The submissions, grades and feedback have been kept.',
                    'code' => 'ASSIGNMENT_HAS_SUBMISSIONS',
                    'records' => $records,
                ], 409);
            }

            $locked->delete();

            return response()->json(['message' => 'Assignment deleted successfully']);
        });
    }

    /**
     * Get all submissions for a specific assignment.
     */
    public function submissions(Request $request, string $id)
    {
        $assignment = Assignment::findOrFail($id);

        // Admins, or the instructor of the assignment's course.
        if ($request->user()->cannot('grade', $assignment)) {
            throw new AuthorizationException;
        }

        $submissions = $assignment->submissions()
            ->with(['user:id,name,email', 'grade'])
            ->latest('submitted_at')
            ->get()
            ->each(function (Submission $submission) use ($request) {
                Submissions::withFileLinks($submission, $request->user());

                // True when the work was resubmitted after it was graded.
                $grade = $submission->grade;
                $submission->setAttribute(
                    'grade_outdated',
                    $grade !== null && $submission->submitted_at?->gt($grade->updated_at) === true,
                );
            });

        return response()->json($submissions);
    }

    private function respond(Assignment $assignment, Request $request, int $status = 200): JsonResponse
    {
        AssignmentFiles::present([$assignment], $request->user());

        return response()->json($assignment, $status);
    }

    /** @param  array<string, mixed>  $validated */
    private function changesCourse(Assignment $assignment, array $validated): bool
    {
        return array_key_exists('course_id', $validated)
            && (string) $validated['course_id'] !== (string) $assignment->course_id;
    }

    private function mayUseCourse(Request $request, ?string $courseId): bool
    {
        return $courseId === null
            || $request->user()->can('teach', Course::findOrFail($courseId));
    }
}
