<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Support\CourseAccess;
use App\Support\DownloadLinks;
use App\Support\ResourceFiles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CourseResourcesController extends Controller
{
    public function index(Request $request, string $courseId)
    {
        $user = $request->user();
        $course = Course::query()->find($courseId);

        // Administrators, the course's instructor, or an enrolled student.
        $allowed = $course && (
            $user->can('teach', $course)
            || ($user->isStudent() && CourseAccess::enrollmentFor($user, $courseId) !== null)
        );

        if (! $allowed) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        // Students see published materials only, in the order the instructor set (#67).
        $resources = DB::table('resources')
            ->where('course_id', $courseId)
            ->when(! $user->can('teach', $course), fn ($query) => $query->where('published', true))
            ->orderBy('position')
            ->orderBy('created_at')
            ->get(['id', 'title', 'description', 'type', 'url', 'storage_path', 'original_name', 'size_bytes'])
            ->map(function ($row) use ($user) {
                $fileUrl = null;

                if (ResourceFiles::storedPath($row) !== null) {
                    // Stored files are never linked directly.
                    $fileUrl = DownloadLinks::make('resources.download', ['resourceId' => (string) $row->id], $user);
                } elseif (! empty($row->url)) {
                    $fileUrl = $row->url;
                }

                return [
                    'id' => (string) $row->id,
                    'title' => $row->title,
                    'description' => $row->description,
                    'file_type' => $row->type,
                    'file_url' => $fileUrl,
                    // Name and size of an uploaded file, so a student knows what they will get.
                    'file_name' => $row->original_name,
                    'size_bytes' => $row->size_bytes === null ? null : (int) $row->size_bytes,
                ];
            })
            ->values();

        return response()->json($resources);
    }

    /**
     * Stream a stored resource file. Accepts a bearer token or the signed link issued by the
     * listing. Either way, entitlement is checked now, so a restriction applied after the link
     * was issued still takes effect.
     */
    public function download(Request $request, string $resourceId)
    {
        $user = DownloadLinks::viewer($request);

        if (! $user) {
            return DownloadLinks::refuseAnonymous($request);
        }

        $resource = DB::table('resources')->where('id', $resourceId)->first(['course_id', 'title', 'url', 'storage_path', 'published']);
        $course = $resource ? Course::query()->find($resource->course_id) : null;

        // An unpublished material does not exist for anyone who does not teach the course (#67).
        if (! $course || (! $resource->published && $user->cannot('teach', $course))) {
            return response()->json(['message' => 'Resource not found.'], 404);
        }

        $access = CourseAccess::contentAccess($user, $course);

        if (! $access['allowed']) {
            return response()->json([
                'message' => 'You do not have access to this resource.',
                'code' => $access['reason'],
                'course_id' => (string) $course->id,
            ], 403);
        }

        $path = ResourceFiles::storedPath($resource);
        $disk = $path !== null && ResourceFiles::belongsToCourse($path, (string) $course->id)
            ? ResourceFiles::diskHolding($path)
            : null;

        if ($disk === null) {
            return response()->json(['message' => 'File not found.'], 404);
        }

        return ResourceFiles::response($disk, $path, (string) $resource->title);
    }
}
