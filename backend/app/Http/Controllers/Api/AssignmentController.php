<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AssignmentController extends Controller
{
    /**
     * Display a listing of assignments.
     */
    public function index(Request $request)
    {
        \Illuminate\Support\Facades\Gate::authorize('viewAny', Assignment::class);

        $query = Assignment::with(['creator:id,name,email', 'course:id,title,instructor_id']);

        $this->scopeToInstructor($query, $request->user());

        // Filter by course
        if ($request->has('course_id')) {
            $query->where('course_id', $request->course_id);
        }

        $assignments = $query->latest()->get();

        return response()->json($assignments);
    }

    /**
     * Store a newly created assignment.
     */
    public function store(Request $request)
    {
        \Illuminate\Support\Facades\Gate::authorize('create', Assignment::class);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'instructions' => 'nullable|string',
            'due_at' => 'nullable|date',
            'course_id' => 'nullable|uuid|exists:courses,id',
        ]);

        if (! empty($validated['course_id']) && ! $request->user()->isAdmin()) {
            $ownsCourse = \App\Models\Course::query()
                ->whereKey($validated['course_id'])
                ->where('instructor_id', $request->user()->id)
                ->exists();
            if (! $ownsCourse) {
                throw new \Illuminate\Auth\Access\AuthorizationException();
            }
        }

        $assignment = Assignment::create([
            'id' => Str::uuid(),
            'created_by' => $request->user()->id,
            ...$validated,
        ]);

        return response()->json($assignment->load(['creator', 'course']), 201);
    }

    /**
     * Display the specified assignment.
     */
    public function show(Request $request, string $id)
    {
        $query = Assignment::with(['creator:id,name,email', 'course:id,title,instructor_id']);
        $this->scopeToInstructor($query, $request->user());
        $assignment = $query->findOrFail($id);

        \Illuminate\Support\Facades\Gate::authorize('view', $assignment);

        return response()->json($assignment);
    }

    /**
     * Update the specified assignment.
     */
    public function update(Request $request, string $id)
    {
        $query = Assignment::query();
        $this->scopeToInstructor($query, $request->user());
        $assignment = $query->findOrFail($id);

        \Illuminate\Support\Facades\Gate::authorize('update', $assignment);

        $validated = $request->validate([
            'title' => 'sometimes|string|max:255',
            'instructions' => 'nullable|string',
            'due_at' => 'nullable|date',
            'course_id' => 'nullable|uuid|exists:courses,id',
        ]);

        if (array_key_exists('course_id', $validated) && $validated['course_id'] !== null && ! $request->user()->isAdmin()) {
            $ownsCourse = \App\Models\Course::query()
                ->whereKey($validated['course_id'])
                ->where('instructor_id', $request->user()->id)
                ->exists();
            if (! $ownsCourse) {
                throw new \Illuminate\Auth\Access\AuthorizationException();
            }
        }

        $assignment->update($validated);

        return response()->json($assignment->fresh(['creator', 'course']));
    }

    /**
     * Remove the specified assignment.
     */
    public function destroy(Request $request, string $id)
    {
        $query = Assignment::query();
        $this->scopeToInstructor($query, $request->user());
        $assignment = $query->findOrFail($id);

        \Illuminate\Support\Facades\Gate::authorize('delete', $assignment);

        $assignment->delete();

        return response()->json(['message' => 'Assignment deleted successfully']);
    }

    /**
     * Get all submissions for a specific assignment.
     */
    public function submissions(Request $request, string $id)
    {
        $query = Assignment::query();
        $this->scopeToInstructor($query, $request->user());
        $assignment = $query->findOrFail($id);
        \Illuminate\Support\Facades\Gate::authorize('view', $assignment);

        $submissions = $assignment->submissions()
            ->with(['user:id,name,email', 'grade'])
            ->latest('submitted_at')
            ->get();

        return response()->json($submissions);
    }

    private function scopeToInstructor(Builder $query, User $user): void
    {
        if ($user->isAdmin()) {
            return;
        }

        $query->where(function ($builder) use ($user) {
            $builder->where(function ($unassigned) use ($user) {
                $unassigned->whereNull('course_id')->where('created_by', $user->id);
            })->orWhereHas('course', fn ($course) => $course->where('instructor_id', $user->id));
        });
    }
}
