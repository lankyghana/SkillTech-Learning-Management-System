<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\Course;
use App\Models\Submission;
use App\Services\AssignmentLifecycle;
use App\Services\AssignmentTransitionRefused;
use App\Services\Grading;
use App\Support\AssignmentFiles;
use App\Support\CourseMembers;
use App\Support\InstructorScope;
use App\Support\Submissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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

        // Archived assignments leave the active list; ask for them with status=archived (#69).
        $status = $request->query('status');
        if (is_string($status) && in_array($status, Assignment::STATUSES, true)) {
            $query->where('status', $status);
        } else {
            $query->where('status', '<>', Assignment::STATUS_ARCHIVED);
        }

        $query->withCount([
            'submissions',
            'submissions as graded_count' => fn ($submissions) => $submissions->whereHas('grade'),
        ]);

        $assignments = $query->latest()->get();
        AssignmentFiles::present($assignments, $user);

        return response()->json($assignments);
    }

    /**
     * Store a newly created assignment.
     */
    public function store(Request $request, AssignmentLifecycle $lifecycle)
    {
        Gate::authorize('create', Assignment::class);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            ...$this->fieldRules(),
            'publish' => 'sometimes|boolean',
        ]);
        $this->assertWindow($validated['opens_at'] ?? null, $validated['due_at'] ?? null);

        if (! $this->mayUseCourse($request, $validated['course_id'] ?? null)) {
            throw new AuthorizationException;
        }

        $publish = (bool) ($validated['publish'] ?? false);
        unset($validated['publish']);

        if ($publish && ($validated['course_id'] ?? null) === null) {
            throw ValidationException::withMessages(['course_id' => ['Choose a course before publishing: students only see assignments of their courses.']]);
        }

        // Always created as a draft: publishing is a separate, deliberate step (#69).
        $assignment = Assignment::create([
            'id' => Str::uuid(),
            'created_by' => $request->user()->id,
            ...AssignmentFiles::prepare($validated, null, $request->user()),
            'status' => Assignment::STATUS_DRAFT,
        ]);

        if ($publish) {
            $assignment = $lifecycle->move((string) $assignment->id, Assignment::STATUS_PUBLISHED, $request->user());
        }

        return $this->respond($assignment->load(['creator', 'course']), $request, 201);
    }

    /**
     * Display the specified assignment.
     */
    public function show(Request $request, string $id)
    {
        // The counts tell an editing screen which fields the server will refuse to change.
        $assignment = Assignment::with(['creator:id,name,email', 'course:id,title'])
            ->withCount([
                'submissions',
                'submissions as graded_count' => fn ($submissions) => $submissions->whereHas('grade'),
            ])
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
            ...$this->fieldRules(),
        ]);
        $this->assertWindow(
            array_key_exists('opens_at', $validated) ? $validated['opens_at'] : $assignment->opens_at,
            array_key_exists('due_at', $validated) ? $validated['due_at'] : $assignment->due_at,
        );

        // An assignment can only be moved into a course the user teaches.
        if (! $this->mayUseCourse($request, $validated['course_id'] ?? null)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($request, $assignment, $validated) {
            // Holds the row so no submission can arrive between the check and the change.
            $locked = Assignment::query()->lockForUpdate()->findOrFail($assignment->id);

            if ($locked->status === Assignment::STATUS_ARCHIVED) {
                return response()->json([
                    'message' => 'An archived assignment cannot be edited.',
                    'code' => 'ASSIGNMENT_ARCHIVED',
                ], 409);
            }

            // Marks already awarded were checked against the old maximum.
            if (isset($validated['max_marks'])
                && (float) $validated['max_marks'] !== (float) $locked->max_marks
                && $this->hasGrades($locked)) {
                return response()->json([
                    'message' => 'The maximum marks cannot change once any work has been graded.',
                    'code' => 'ASSIGNMENT_HAS_GRADES',
                ], 409);
            }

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

    public function publish(Request $request, string $id, AssignmentLifecycle $lifecycle)
    {
        return $this->transition($request, $id, Assignment::STATUS_PUBLISHED, $lifecycle);
    }

    public function close(Request $request, string $id, AssignmentLifecycle $lifecycle)
    {
        return $this->transition($request, $id, Assignment::STATUS_CLOSED, $lifecycle);
    }

    public function archive(Request $request, string $id, AssignmentLifecycle $lifecycle)
    {
        return $this->transition($request, $id, Assignment::STATUS_ARCHIVED, $lifecycle);
    }

    private function transition(Request $request, string $id, string $to, AssignmentLifecycle $lifecycle): JsonResponse
    {
        $assignment = Assignment::findOrFail($id);

        // The same people who may edit it may move it: administrators, or the course's current instructor.
        if ($request->user()->cannot('update', $assignment)) {
            throw new AuthorizationException;
        }

        try {
            $moved = $lifecycle->move($id, $to, $request->user());
        } catch (AssignmentTransitionRefused $refused) {
            return response()->json(['message' => $refused->getMessage(), 'code' => $refused->reason], 409);
        }

        return $this->respond($moved->load(['creator:id,name,email', 'course:id,title'])->loadCount([
            'submissions',
            'submissions as graded_count' => fn ($submissions) => $submissions->whereHas('grade'),
        ]), $request);
    }

    /** Rules for the fields an instructor sets on an assignment. */
    private function fieldRules(): array
    {
        return [
            'instructions' => 'nullable|string',
            'max_marks' => 'sometimes|numeric|gt:0|max:9999.99',
            'submission_type' => ['sometimes', Rule::in(Assignment::SUBMISSION_TYPES)],
            'opens_at' => 'nullable|date',
            'due_at' => 'nullable|date',
            'allow_late' => 'sometimes|boolean',
            'course_id' => 'nullable|uuid|exists:courses,id',
            'attachment_url' => 'nullable|string|max:2000',
        ];
    }

    /** A deadline cannot come before the opening time. */
    private function assertWindow(mixed $opensAt, mixed $dueAt): void
    {
        if ($opensAt !== null && $dueAt !== null
            && Carbon::parse($dueAt)->lt(Carbon::parse($opensAt))) {
            throw ValidationException::withMessages(['due_at' => ['The deadline cannot be before the opening time.']]);
        }
    }

    private function hasGrades(Assignment $assignment): bool
    {
        return DB::table('grades')->whereIn('submission_id', $assignment->submissions()->select('id'))->exists();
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
            ->each(function (Submission $submission) use ($request, $assignment) {
                Submissions::withFileLinks($submission, $request->user());

                // True when the work was resubmitted after it was graded.
                $grade = $submission->grade;
                $submission->setAttribute(
                    'grade_outdated',
                    $grade !== null && $submission->submitted_at?->gt($grade->updated_at) === true,
                );

                // What an instructor needs to triage the list (#70).
                $submission->setAttribute('is_late', $assignment->isLate($submission->submitted_at));
                $submission->setAttribute('is_graded', $grade !== null);
                $submission->setAttribute('grade_released', $grade?->isReleased() === true);
            });

        return response()->json($submissions);
    }

    /** Release every graded, unreleased submission of the assignment at once (#71). */
    public function releaseGrades(Request $request, string $id, Grading $grading)
    {
        $assignment = Assignment::findOrFail($id);

        if ($request->user()->cannot('grade', $assignment)) {
            throw new AuthorizationException;
        }

        return response()->json(['released' => $grading->releaseAll($assignment, $request->user())]);
    }

    /**
     * The students of the course who have handed nothing in (#70). Names and emails only: nothing
     * about their payments or standing is part of this list.
     */
    public function missing(Request $request, string $id)
    {
        $assignment = Assignment::findOrFail($id);

        if ($request->user()->cannot('grade', $assignment)) {
            throw new AuthorizationException;
        }

        $students = $assignment->course_id === null
            ? collect()
            : CourseMembers::students((string) $assignment->course_id)
                ->whereNotIn('id', $assignment->submissions()->select('user_id'))
                ->orderBy('name')
                ->get(['id', 'name', 'email']);

        return response()->json([
            'past_deadline' => $assignment->isPastDeadline(),
            'students' => $students->values(),
        ]);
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
