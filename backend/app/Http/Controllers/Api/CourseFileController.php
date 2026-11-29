<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Support\CourseAccess;
use App\Support\DownloadLinks;
use App\Support\LessonFiles;
use App\Support\ResourceFiles;
use Illuminate\Http\Request;

/**
 * Serves files referenced by lesson content to users entitled to that course.
 */
class CourseFileController extends Controller
{
    public function show(Request $request, string $courseId, string $name)
    {
        return $this->serve($request, $courseId, LessonFiles::FOLDER . "/{$courseId}/{$name}");
    }

    public function legacy(Request $request, string $courseId, string $path)
    {
        return $this->serve($request, $courseId, $path);
    }

    private function serve(Request $request, string $courseId, string $path)
    {
        $viewer = DownloadLinks::viewer($request);

        if (! $viewer) {
            return DownloadLinks::refuseAnonymous($request);
        }

        $course = Course::query()->find($courseId);

        if (! $course) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        $access = CourseAccess::contentAccess($viewer, $course);

        if (! $access['allowed']) {
            return response()->json([
                'message' => 'You do not have access to this file.',
                'code' => $access['reason'],
                'course_id' => (string) $course->id,
            ], 403);
        }

        $disk = ResourceFiles::diskHolding($path);

        // Staff may preview anything uploaded for their course. Everyone else, and any older
        // upload, only what this course's lessons actually use.
        $isOwnUpload = str_starts_with($path, LessonFiles::FOLDER . "/{$courseId}/");

        if ($disk === null || ! (($isOwnUpload && $viewer->can('teach', $course)) || LessonFiles::isUsedBy($course, $path))) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        return ResourceFiles::response($disk, $path, pathinfo($path, PATHINFO_FILENAME));
    }
}
