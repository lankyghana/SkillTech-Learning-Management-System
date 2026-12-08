<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Support\DownloadLinks;
use App\Support\LessonFiles;
use App\Support\UploadRules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UploadController extends Controller
{
    /**
     * Handle a single file upload.
     *
     * With a course_id the file is course material: it is stored privately from the start and
     * only served to users entitled to that course. Without one, only images are accepted and
     * they are public.
     */
    public function store(Request $request)
    {
        $courseId = $request->validate(['course_id' => 'nullable|uuid|exists:courses,id'])['course_id'] ?? null;
        $category = $courseId ? UploadRules::COURSE_MATERIAL : UploadRules::PUBLIC_IMAGE;
        $file = $request->file('file');

        // A document sent without a course gets an explanation, not just "type not accepted".
        if (! $courseId && $file instanceof UploadedFile) {
            $extension = $file->getClientOriginalExtension();

            if (UploadRules::allows(UploadRules::COURSE_MATERIAL, $extension) && ! UploadRules::allows($category, $extension)) {
                throw ValidationException::withMessages([
                    'course_id' => ['Documents, archives and videos are course material. Send the course_id so the file can be stored privately.'],
                ]);
            }
        }

        // Both the content and the extension kept on disk are checked: the web server picks the
        // content type from the extension.
        $request->validate(['file' => ['required', ...UploadRules::for($category)]], UploadRules::messages($category));

        // Create a unique filename
        $filename = Str::uuid()->toString() . '.' . strtolower($file->getClientOriginalExtension());

        if ($courseId) {
            return $this->storeCourseFile($request, $file, $filename, Course::findOrFail($courseId));
        }

        // Store in the public disk under uploads/
        $path = $file->storeAs('uploads', $filename, 'public');
        abort_if($path === false, 500, 'The file could not be stored.');

        // Build public URL. Assumes `php artisan storage:link` has been run.
        return response()->json([
            'url' => asset('storage/' . $path),
            'path' => $path,
            'visibility' => 'public',
        ]);
    }

    private function storeCourseFile(Request $request, UploadedFile $file, string $filename, Course $course)
    {
        if ($request->user()->cannot('teach', $course)) {
            throw new AuthorizationException;
        }

        $courseId = (string) $course->id;
        $path = $file->storeAs(LessonFiles::FOLDER . "/{$courseId}", $filename, 'local');
        abort_if($path === false, 500, 'The file could not be stored.');

        return response()->json([
            // Signed and temporary, for immediate preview.
            'url' => DownloadLinks::make('course-files.show', ['courseId' => $courseId, 'name' => $filename], $request->user()),
            // Stable: use this in lesson content or as a resource url.
            'reference' => LessonFiles::reference($courseId, $filename),
            'path' => $path,
            'visibility' => 'private',
        ]);
    }
}
