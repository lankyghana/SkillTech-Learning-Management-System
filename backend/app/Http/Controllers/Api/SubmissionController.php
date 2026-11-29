<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\Grade;
use App\Models\Submission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SubmissionController extends Controller
{
    /**
     * Submit an assignment (student).
     */
    public function store(Request $request, string $assignmentId)
    {
        $courseIds = DB::table('enrollments')
            ->where('student_id', $request->user()->id)
            ->pluck('course_id');
        $assignment = Assignment::query()
            ->whereIn('course_id', $courseIds)
            ->findOrFail($assignmentId);

        $validated = $request->validate([
            'body' => 'nullable|string',
        ]);

        // Check if submission already exists (allow resubmission by updating)
        $submission = Submission::updateOrCreate(
            [
                'assignment_id' => $assignmentId,
                'user_id' => $request->user()->id,
            ],
            [
                'id' => Str::uuid(),
                'body' => $validated['body'] ?? null,
                'submitted_at' => now(),
            ]
        );

        return response()->json($submission->load('user'), 201);
    }

    /**
     * Grade a submission (instructor).
     */
    public function grade(Request $request, string $submissionId)
    {
        $query = Submission::query()->with('assignment.course');
        if (! $request->user()->isAdmin()) {
            $query->whereHas('assignment', function ($assignment) use ($request) {
                $assignment->where(function ($owned) use ($request) {
                    $owned->whereNull('course_id')->where('created_by', $request->user()->id);
                })->orWhereHas('course', fn ($course) => $course->where('instructor_id', $request->user()->id));
            });
        }
        $submission = $query->findOrFail($submissionId);
        \Illuminate\Support\Facades\Gate::authorize('grade', $submission);

        $validated = $request->validate([
            'score' => 'required|numeric|min:0',
            'max_score' => 'nullable|numeric|min:0',
            'feedback' => 'nullable|string',
        ]);

        // Create or update grade
        $grade = Grade::updateOrCreate(
            ['submission_id' => $submissionId],
            [
                'id' => Str::uuid(),
                'score' => $validated['score'],
                'max_score' => $validated['max_score'] ?? 100,
                'feedback' => $validated['feedback'] ?? null,
                'graded_by' => $request->user()->id,
            ]
        );

        return response()->json($grade->load(['submission', 'grader']), 200);
    }

    /**
     * Get a specific submission.
     */
    public function show(Request $request, string $id)
    {
        $submission = Submission::with(['assignment.course', 'user:id,name,email', 'grade'])
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);
        \Illuminate\Support\Facades\Gate::authorize('view', $submission);

        return response()->json($submission);
    }
}
