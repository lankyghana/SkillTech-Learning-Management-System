<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\Grade;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Support\CourseAccess;
use App\Support\DownloadLinks;
use App\Support\ResourceFiles;
use App\Support\Submissions;
use App\Support\UploadRules;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class SubmissionController extends Controller
{
    /**
     * Submit an assignment (student): text, a file, or both.
     */
    public function store(Request $request, string $assignmentId)
    {
        $user = $request->user();

        // Only students (or admins) can submit assignments.
        if (! $user->isStudent() && ! $user->isAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $assignment = Assignment::findOrFail($assignmentId);

        // A student must currently have access to the assignment's course (admin bypass).
        if ($user->isStudent()) {
            $course = $assignment->course;
            $access = $course
                ? CourseAccess::contentAccess($user, $course)
                : ['allowed' => false, 'reason' => 'NOT_ENROLLED'];

            if (! $access['allowed']) {
                return response()->json([
                    'message' => 'You cannot submit to this assignment because you do not currently have access to its course.',
                    'code' => $access['reason'],
                ], 403);
            }
        }

        $keys = ['assignment_id' => $assignment->id, 'user_id' => $user->id];

        // Graded work is final. Checked here so that nothing is stored, and again under a lock.
        if (Submission::query()->where($keys)->whereHas('grade')->exists()) {
            return $this->alreadyGraded();
        }

        $validated = $request->validate([
            'body' => 'nullable|string|required_without:file',
            'file' => ['nullable', ...UploadRules::for(UploadRules::SUBMISSION)],
            'file_url' => 'prohibited',
        ], UploadRules::messages(UploadRules::SUBMISSION) + [
            'body.required_without' => 'Add some text or attach a file.',
            'file_url.prohibited' => 'Attach the file itself in the "file" field. Links are not accepted.',
        ]);

        $upload = $request->file('file');
        $storedPath = null;

        if ($upload) {
            $storedPath = $upload->storeAs(
                "submissions/{$assignment->id}/{$user->id}",
                Str::uuid()->toString() . '.' . strtolower($upload->getClientOriginalExtension()),
                'local',
            );
            abort_if($storedPath === false, 500, 'The file could not be stored.');
        }

        try {
            $submission = DB::transaction(function () use ($keys, $validated, $upload, $storedPath) {
                $submission = Submission::query()->where($keys)->lockForUpdate()->first()
                    ?? Submission::query()->createOrFirst($keys, ['submitted_at' => now()]);

                // grade() takes the same row lock, so a grade cannot appear after this check.
                if ($submission->grade()->exists()) {
                    throw new HttpResponseException($this->alreadyGraded());
                }

                if ($storedPath !== null && $submission->submissionFiles()->count() >= UploadRules::MAX_FILES_PER_SUBMISSION) {
                    throw ValidationException::withMessages([
                        'file' => ['This submission already has the most files allowed (' . UploadRules::MAX_FILES_PER_SUBMISSION . ').'],
                    ]);
                }

                // Empty text leaves earlier text in place, for example when only adding a file.
                $body = $validated['body'] ?? null;

                if ($body !== null) {
                    $submission->body = $body;
                }
                $submission->submitted_at = now();
                $submission->save();

                // Files are only ever added. Earlier ones stay with the submission.
                if ($storedPath !== null) {
                    $submission->submissionFiles()->create([
                        'storage_path' => $storedPath,
                        'original_name' => mb_substr(basename($upload->getClientOriginalName()), 0, 200),
                        'mime_type' => $upload->getMimeType(),
                        'file_size' => $upload->getSize(),
                    ]);
                }

                return $submission;
            });
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                Storage::disk('local')->delete($storedPath);
            }

            throw $exception;
        }

        return response()->json(Submissions::withFileLinks($submission->load('user'), $user), 201);
    }

    /**
     * Download a submitted file: its author, or whoever may grade the assignment's work.
     */
    public function download(Request $request, string $fileId)
    {
        $viewer = DownloadLinks::viewer($request);

        if (! $viewer) {
            return DownloadLinks::refuseAnonymous($request);
        }

        $file = SubmissionFile::with('submission.assignment')->find($fileId);
        $submission = $file?->submission;

        if (! $submission) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        $isAuthor = (string) $submission->user_id === (string) $viewer->id;
        $isGrader = $submission->assignment && $viewer->can('grade', $submission->assignment);

        if ($viewer->isAccountRestricted() || ! ($isAuthor || $isGrader)) {
            return response()->json(['message' => 'You do not have access to this file.'], 403);
        }

        $disk = ResourceFiles::diskHolding($file->storage_path);

        if ($disk === null) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        return ResourceFiles::response($disk, $file->storage_path, pathinfo($file->original_name, PATHINFO_FILENAME));
    }

    /**
     * Grade a submission (instructor).
     */
    public function grade(Request $request, string $submissionId)
    {
        $submission = Submission::findOrFail($submissionId);

        // Admins, or the instructor of the assignment's course. Anyone else gets 403.
        Gate::authorize('grade', $submission);

        $validated = $request->validate([
            'score' => 'required|numeric|min:0',
            'max_score' => 'nullable|numeric|min:0',
            'feedback' => 'nullable|string',
        ]);

        $grade = DB::transaction(function () use ($request, $submission, $validated) {
            // Waits for any resubmission in progress, and makes later ones see this grade.
            Submission::query()->whereKey($submission->id)->lockForUpdate()->first();

            $grade = Grade::updateOrCreate(
                ['submission_id' => (string) $submission->id],
                [
                    'score' => $validated['score'],
                    'max_score' => $validated['max_score'] ?? 100,
                    'feedback' => $validated['feedback'] ?? null,
                    'graded_by' => $request->user()->id,
                ]
            );

            // Records a review even when the values are unchanged, so it no longer reads as outdated.
            $grade->touch();

            return $grade;
        });

        return response()->json($grade->load(['submission', 'grader']), 200);
    }

    private function alreadyGraded(): JsonResponse
    {
        $message = 'This work has already been graded and can no longer be changed. Contact your instructor if you need a correction.';

        return response()->json([
            'message' => $message,
            'code' => 'SUBMISSION_ALREADY_GRADED',
            'errors' => ['submission' => [$message]],
        ], 422);
    }

    /**
     * Get a specific submission.
     */
    public function show(Request $request, string $id)
    {
        $submission = Submission::with(['assignment', 'user:id,name,email', 'grade'])
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);
        Gate::authorize('view', $submission);

        // Direct submission reads are also student-facing API paths.
        $grade = $submission->grade;
        if ($grade === null || ! $grade->isReleased()) {
            $submission->unsetRelation('grade');
        }

        return response()->json($submission);
    }
}
