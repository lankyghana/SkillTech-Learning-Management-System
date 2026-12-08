<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Support\AuditTrail;
use App\Support\DownloadLinks;
use App\Support\LessonFiles;
use App\Support\ResourceFiles;
use App\Support\UploadRules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Learning materials of a course (#67), managed by the people who teach it: an administrator
 * or an instructor with a current assignment (CoursePolicy::teach). Files go through the shared
 * upload rules (#8) and are stored privately under the course's folder; students only ever reach
 * them through the checked download endpoint, and only once a material is published.
 */
class CourseMaterialsController extends Controller
{
    private const COLUMNS = ['id', 'course_id', 'title', 'description', 'type', 'url', 'storage_path', 'published', 'position', 'original_name', 'size_bytes', 'created_at', 'updated_at'];

    public function index(Request $request, string $courseId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);

        $materials = DB::table('resources')
            ->where('course_id', $course->id)
            ->orderBy('position')
            ->orderBy('created_at')
            ->get(self::COLUMNS)
            ->map(fn (object $row) => $this->present($row, $request))
            ->values();

        return response()->json(['data' => $materials]);
    }

    /** Add a file or a link. New materials go to the end of the list. */
    public function store(Request $request, string $courseId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'published' => 'sometimes|boolean',
            'url' => 'nullable|required_without:file|prohibits:file|url:http,https|max:2048',
            'file' => ['nullable', 'required_without:url', ...UploadRules::for(UploadRules::COURSE_MATERIAL)],
        ], UploadRules::messages(UploadRules::COURSE_MATERIAL) + [
            'url.required_without' => 'Choose a file to upload or enter a link.',
            'file.required_without' => 'Choose a file to upload or enter a link.',
            'url.prohibits' => 'Add a file or a link, not both.',
        ]);

        if (isset($validated['url']) && ! $request->user()->isAdmin()) {
            $this->assertLinkStaysInCourse($course, $validated['url']);
        }

        $id = (string) Str::uuid();
        $row = [
            'id' => $id,
            'course_id' => (string) $course->id,
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'published' => (bool) ($validated['published'] ?? false),
            'position' => (int) DB::table('resources')->where('course_id', $course->id)->max('position') + 1,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $file = $request->file('file');
        $row += $file instanceof UploadedFile
            ? ['type' => 'file', 'url' => null] + $this->storeFile($file, (string) $course->id)
            : ['type' => 'link', 'url' => $validated['url'], 'storage_path' => null, 'original_name' => null, 'size_bytes' => null];

        DB::transaction(function () use ($row, $request) {
            DB::table('resources')->insert($row);
            AuditTrail::log('course.material.added', $request->user(), 'course', $row['course_id'], after: $this->snapshot((object) $row));
        });

        return response()->json(['data' => $this->present($this->find($id), $request)], 201);
    }

    /** Title, description and publication. */
    public function update(Request $request, string $courseId, string $materialId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);
        $material = $this->material($course, $materialId);

        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'description' => 'sometimes|nullable|string|max:2000',
            'published' => 'sometimes|boolean',
        ]);

        if ($validated !== []) {
            DB::transaction(function () use ($material, $validated, $request) {
                DB::table('resources')->where('id', $material->id)->update($validated + ['updated_at' => now()]);
                AuditTrail::log('course.material.updated', $request->user(), 'course', $material->course_id,
                    before: $this->snapshot($material), after: $this->snapshot($this->find($material->id)));
            });
        }

        return response()->json(['data' => $this->present($this->find($material->id), $request)]);
    }

    /** Swap the file of a file material, keeping its place, title and publication. */
    public function replaceFile(Request $request, string $courseId, string $materialId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);
        $material = $this->material($course, $materialId);

        $request->validate(
            ['file' => ['required', ...UploadRules::for(UploadRules::COURSE_MATERIAL)]],
            UploadRules::messages(UploadRules::COURSE_MATERIAL),
        );

        if ($material->type === 'link') {
            throw ValidationException::withMessages(['file' => ['This material is a link. Edit the link or add a new file instead.']]);
        }

        $stored = $this->storeFile($request->file('file'), (string) $course->id);

        DB::transaction(function () use ($material, $stored, $request) {
            DB::table('resources')->where('id', $material->id)->update(['url' => null, 'type' => 'file', 'updated_at' => now()] + $stored);
            AuditTrail::log('course.material.replaced', $request->user(), 'course', $material->course_id,
                before: $this->snapshot($material), after: $this->snapshot($this->find($material->id)));
        });

        return response()->json(['data' => $this->present($this->find($material->id), $request)]);
    }

    /**
     * Remove a material from the course. The stored file is kept on the private disk, because
     * lesson text may still link to it; it is no longer reachable through this material.
     */
    public function destroy(Request $request, string $courseId, string $materialId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);
        $material = $this->material($course, $materialId);

        DB::transaction(function () use ($material, $request) {
            DB::table('resources')->where('id', $material->id)->delete();
            AuditTrail::log('course.material.removed', $request->user(), 'course', $material->course_id, before: $this->snapshot($material));
        });

        return response()->json(null, 204);
    }

    /** Put the course's materials in the given order. Every material must be listed once. */
    public function reorder(Request $request, string $courseId): JsonResponse
    {
        $course = $this->taughtCourse($request, $courseId);
        $ids = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'required|string|distinct',
        ])['ids'];

        $existing = DB::table('resources')->where('course_id', $course->id)->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();
        $given = collect($ids)->map(fn ($id) => (string) $id)->sort()->values()->all();

        if ($existing !== $given) {
            throw ValidationException::withMessages(['ids' => ['List every material of this course exactly once.']]);
        }

        DB::transaction(function () use ($ids, $course, $request) {
            foreach (array_values($ids) as $index => $id) {
                DB::table('resources')->where('id', $id)->update(['position' => $index + 1]);
            }
            AuditTrail::log('course.material.reordered', $request->user(), 'course', (string) $course->id, after: ['order' => array_values($ids)]);
        });

        return $this->index($request, $courseId);
    }

    private function taughtCourse(Request $request, string $courseId): Course
    {
        $course = Course::query()->findOrFail($courseId);

        if ($request->user()->cannot('teach', $course)) {
            throw new AuthorizationException('You are not assigned to teach this course.');
        }

        return $course;
    }

    /**
     * A link to one of this application's own files is served by the download endpoint, which
     * only checks the course the material is in. So an instructor may link this course's uploads
     * and older uploads no other course uses, and nothing else that is stored here (#78).
     */
    private function assertLinkStaysInCourse(Course $course, string $url): void
    {
        $path = ResourceFiles::storedPath((object) ['url' => $url]);

        if ($path === null) {
            return;
        }

        $courseId = (string) $course->id;
        $olderUpload = str_starts_with($path, 'uploads/')
            && (LessonFiles::isUsedBy($course, $path) || ! LessonFiles::isUsedByAnotherCourse($path, $courseId));

        if (! str_starts_with($path, LessonFiles::FOLDER . "/{$courseId}/") && ! $olderUpload) {
            throw ValidationException::withMessages([
                'url' => ['This link points to a file that does not belong to this course. Upload the file instead.'],
            ]);
        }
    }

    private function material(Course $course, string $materialId): object
    {
        $material = DB::table('resources')->where('id', $materialId)->where('course_id', $course->id)->first(self::COLUMNS);
        abort_if(! $material, 404, 'Material not found.');

        return $material;
    }

    private function find(string $id): object
    {
        return DB::table('resources')->where('id', $id)->first(self::COLUMNS);
    }

    /** @return array{storage_path: string, original_name: string, size_bytes: int} */
    private function storeFile(UploadedFile $file, string $courseId): array
    {
        // A fresh name per upload: files never collide and cannot be guessed from the original name.
        $name = Str::uuid()->toString() . '.' . strtolower($file->getClientOriginalExtension());
        $path = $file->storeAs(LessonFiles::FOLDER . "/{$courseId}", $name, 'local');
        abort_if($path === false, 500, 'The file could not be stored.');

        return [
            'storage_path' => $path,
            'original_name' => Str::limit(basename($file->getClientOriginalName()), 250, ''),
            'size_bytes' => (int) $file->getSize(),
        ];
    }

    private function present(object $row, Request $request): array
    {
        $stored = ResourceFiles::storedPath($row) !== null;

        return [
            'id' => (string) $row->id,
            'course_id' => (string) $row->course_id,
            'title' => $row->title,
            'description' => $row->description,
            'type' => $row->type,
            'published' => (bool) $row->published,
            'position' => (int) $row->position,
            'file_name' => $row->original_name,
            'file_extension' => $stored ? strtolower(pathinfo((string) ($row->original_name ?: $row->storage_path ?: $row->url), PATHINFO_EXTENSION)) ?: null : null,
            'size_bytes' => $row->size_bytes !== null ? (int) $row->size_bytes : null,
            // Stored files get a short-lived signed link; links are shown as they are.
            'url' => $stored
                ? DownloadLinks::make('resources.download', ['resourceId' => (string) $row->id], $request->user())
                : ($row->url ?: null),
            'updated_at' => $row->updated_at ? \Illuminate\Support\Carbon::parse($row->updated_at)->toIso8601String() : null,
        ];
    }

    /** @return array<string, mixed> */
    private function snapshot(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'title' => $row->title,
            'type' => $row->type,
            'published' => (bool) ($row->published ?? false),
            'file_name' => $row->original_name ?? null,
            'url' => ($row->type ?? null) === 'link' ? $row->url : null,
        ];
    }
}
