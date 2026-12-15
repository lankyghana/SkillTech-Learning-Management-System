<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Support\AssignmentFiles;
use App\Support\EnrollmentStatus;
use App\Support\Submissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StudentAssignmentController extends Controller
{
    /**
     * List assignments for the authenticated student (enrolled courses only).
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $courseIds = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->where('student_id', $user->id)
            ->pluck('course_id')
            ->filter()
            ->values();

        if ($courseIds->isEmpty()) {
            return response()->json([]);
        }

        $assignments = Assignment::query()
            ->with(['creator:id,name,email', 'course:id,title'])
            ->whereIn('course_id', $courseIds->all())
            // Drafts and archived assignments are not listed (#69).
            ->listedForStudents()
            ->latest()
            ->get()
            ->each(fn (Assignment $assignment) => $assignment->setAttribute('accepts_submissions', $assignment->acceptsSubmissions()));

        AssignmentFiles::present($assignments, $user);

        return response()->json($assignments);
    }

    /**
     * Show an assignment (only if it belongs to an enrolled course).
     */
    public function show(Request $request, string $id)
    {
        $user = $request->user();

        $courseIds = EnrollmentStatus::exceptWithdrawn(DB::table('enrollments'))
            ->where('student_id', $user->id)
            ->pluck('course_id');

        $assignment = Assignment::with(['creator:id,name,email', 'course:id,title'])
            ->whereIn('course_id', $courseIds)
            // A draft is not reachable by its address either (#69).
            ->openableByStudent($user->id)
            ->findOrFail($id);
        $assignment->setAttribute('accepts_submissions', $assignment->acceptsSubmissions());

        AssignmentFiles::present([$assignment], $user);

        // Only ever the signed-in user's own work.
        $submission = $assignment->submissions()->where('user_id', $user->id)->with('grade')->first();
        // Grade state is checked by the API before serialising; unreleased marks are never sent.
        // Work is final once it is graded, so that much is still told (the form is locked).
        $grade = $submission?->grade;
        $submission?->setAttribute('is_graded', $grade !== null);
        if ($grade === null || ! $grade->isReleased()) {
            $submission?->unsetRelation('grade');
        } else {
            // More than one released version means the grade was amended after release (#71).
            $grade->setAttribute('amended', $grade->revisions()->whereNotNull('released_at')->count() > 1);
        }
        $assignment->setAttribute(
            'my_submission',
            $submission ? Submissions::withFileLinks($submission, $user)->toArray() : null,
        );

        return response()->json($assignment);
    }
}
