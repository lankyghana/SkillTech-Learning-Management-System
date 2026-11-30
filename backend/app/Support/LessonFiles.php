<?php

namespace App\Support;

use App\Models\Course;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Files referenced by course material that only entitled users may read: lesson content,
 * assignment instructions and attachments, and session recordings.
 *
 * Stored text holds stable references:
 *   /api/course-files/{courseId}/{name}   a file uploaded for that course (always private)
 *   .../storage/uploads/{path}            an older upload, public until moved
 * When material is delivered to an entitled user, both become signed links for that user.
 * When it is saved, signed links are turned back into the stable references.
 *
 * Module and lesson descriptions are part of the public outline. Older uploads linked there
 * stay public; only private course uploads linked there are protected.
 *
 * Links to other sites are never touched.
 */
class LessonFiles
{
    public const FOLDER = 'course-files';

    private const WITHHELD = '(file unavailable)';

    /** One path segment. It cannot start with a dot, so traversal cannot be expressed. */
    private const SEGMENT = '[A-Za-z0-9_%-]+(?:\.[A-Za-z0-9_%-]+)*';

    /** A scheme and host (plus any sub-directory), a leading slash, or a bare relative path. */
    private const PREFIX = '(?:(?:https?:\/\/[^\s"\'<>()\[\]?#]*?)?\/|(?<![A-Za-z0-9_.\/-]))';

    private const QUERY = '(?:\?[^\s"\'<>()\[\]]*)?';

    private const UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public static function reference(string $courseId, string $name): string
    {
        return '/api/' . self::FOLDER . "/{$courseId}/{$name}";
    }

    /**
     * Replace file references with signed links. The caller must already have established that
     * the viewer may read this course's material.
     */
    public static function link(string $content, Course $course, User $viewer): string
    {
        $courseId = (string) $course->id;
        $content = self::canonicalize($content);

        $content = preg_replace_callback(self::storagePattern(), function (array $match) use ($courseId, $viewer) {
            $path = rawurldecode($match['path']);

            return ResourceFiles::diskHolding($path) === null
                ? $match[0]
                : DownloadLinks::make('course-files.legacy', ['courseId' => $courseId, 'path' => $path], $viewer);
        }, $content);

        return self::signUploads($content, $course, $viewer);
    }

    /**
     * As link(), but only for private course uploads. The same entitlement is required.
     */
    public static function linkUploads(string $content, Course $course, User $viewer): string
    {
        return self::signUploads(self::canonicalize($content), $course, $viewer);
    }

    /** Takes canonical text: canonicalising here would undo links already signed. */
    private static function signUploads(string $content, Course $course, User $viewer): string
    {
        $courseId = (string) $course->id;

        return preg_replace_callback(self::courseFilePattern(), function (array $match) use ($courseId, $viewer) {
            // Never sign a file that belongs to another course.
            if (strcasecmp($match['course'], $courseId) !== 0) {
                return $match[0];
            }

            $name = rawurldecode($match['name']);

            return ResourceFiles::diskHolding(self::FOLDER . "/{$courseId}/{$name}") === null
                ? $match[0]
                : DownloadLinks::make('course-files.show', ['courseId' => $courseId, 'name' => $name], $viewer);
        }, $content);
    }

    /**
     * Remove references to this application's files, for a viewer who may not open them.
     */
    public static function withhold(string $content): string
    {
        $content = preg_replace_callback(
            self::storagePattern(),
            fn (array $match) => ResourceFiles::diskHolding(rawurldecode($match['path'])) === null ? $match[0] : self::WITHHELD,
            self::canonicalize($content),
        );

        return preg_replace_callback(
            self::courseFilePattern(),
            fn (array $match) => self::isOwnUrl($match[0]) ? self::WITHHELD : $match[0],
            $content,
        );
    }

    /**
     * A field holding a single address, such as an attachment or a recording, as one viewer
     * should receive it. Addresses on other sites are returned unchanged.
     */
    public static function address(?string $url, ?Course $course, User $viewer, bool $allowed): ?string
    {
        if ($url === null || $course === null) {
            return $url;
        }

        if ($allowed) {
            return self::link($url, $course, $viewer);
        }

        return self::withhold($url) === self::canonicalize($url) ? $url : null;
    }

    /**
     * Whether the value is the reference of a file already uploaded for this course.
     */
    public static function isUpload(string $value, string $courseId): bool
    {
        return preg_match('/^' . substr(self::courseFilePattern(), 1, -1) . '$/', $value, $match) === 1
            && $value === self::reference($courseId, $match['name'])
            && ResourceFiles::isOnPrivateDisk(self::FOLDER . "/{$courseId}/{$match['name']}");
    }

    /**
     * Turn this application's signed links back into stable references, so that editing
     * material never stores a link that expires or names a particular user.
     */
    public static function canonicalize(string $content): string
    {
        $content = preg_replace_callback(
            '/' . self::PREFIX . 'api\/course-files\/' . self::UUID . '\/legacy\/(?<path>uploads(?:\/' . self::SEGMENT . ')+)' . self::QUERY . '/',
            fn (array $match) => self::isOwnUrl($match[0]) ? '/storage/' . $match['path'] : $match[0],
            $content,
        );

        return preg_replace_callback(
            self::courseFilePattern(),
            fn (array $match) => self::isOwnUrl($match[0]) ? self::reference($match['course'], $match['name']) : $match[0],
            $content,
        );
    }

    /**
     * Stored paths referenced by a piece of lesson content belonging to the given course.
     *
     * @return list<string>
     */
    public static function pathsIn(string $content, string $courseId): array
    {
        $content = self::canonicalize($content);
        $paths = [];

        preg_match_all(self::storagePattern(), $content, $legacy);
        foreach ($legacy['path'] as $path) {
            $paths[] = rawurldecode($path);
        }

        preg_match_all(self::courseFilePattern(), $content, $own, PREG_SET_ORDER);
        foreach ($own as $match) {
            if (strcasecmp($match['course'], $courseId) === 0) {
                $paths[] = self::FOLDER . "/{$courseId}/" . rawurldecode($match['name']);
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Whether this course's material refers to the file, which is what entitles the course's
     * participants to it.
     */
    public static function isUsedBy(Course $course, string $path): bool
    {
        $courseId = (string) $course->id;
        $used = self::material()
            ->where('course_id', $courseId)
            ->contains(fn (array $item) => in_array($path, self::pathsIn($item['text'], $courseId), true));

        // Public descriptions entitle participants only to private course uploads.
        return $used || (str_starts_with($path, self::FOLDER . "/{$courseId}/")
            && self::descriptions($courseId)->contains(fn (string $text) => in_array($path, self::pathsIn($text, $courseId), true)));
    }

    /**
     * Whether a different course's material or resources refer to this file.
     */
    public static function isUsedByAnotherCourse(string $path, string $courseId): bool
    {
        $inMaterial = self::material()
            ->filter(fn (array $item) => $item['course_id'] !== null && $item['course_id'] !== $courseId)
            ->contains(fn (array $item) => in_array($path, self::pathsIn($item['text'], $item['course_id']), true));

        return $inMaterial || DB::table('resources')
            ->where('course_id', '!=', $courseId)
            ->get(['url', 'storage_path'])
            ->contains(fn (object $resource) => in_array($path, ResourceFiles::referencedPaths($resource), true));
    }

    /**
     * Every older upload referenced by any course's material.
     *
     * @return list<string>
     */
    public static function olderUploadsInUse(): array
    {
        return self::material()
            ->filter(fn (array $item) => $item['course_id'] !== null)
            ->flatMap(fn (array $item) => self::pathsIn($item['text'], $item['course_id']))
            ->reject(fn (string $path) => str_starts_with($path, self::FOLDER . '/'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Whether some material mentions this public file in a form that is not rewritten on
     * delivery, or belongs to no course. Moving the file would break it.
     */
    public static function hasUnhandledReference(string $path): bool
    {
        return self::material()
            ->filter(fn (array $item) => str_contains($item['text'], $path))
            ->contains(function (array $item) use ($path) {
                if ($item['course_id'] === null) {
                    return true;
                }

                $content = self::canonicalize($item['text']);
                preg_match_all(self::storagePattern(), $content, $matches);
                $handled = count(array_filter($matches['path'], fn (string $found) => rawurldecode($found) === $path));

                return substr_count($content, $path) > $handled;
            });
    }

    /**
     * Everything whose file references are protected. An assignment may have no course.
     *
     * @return Collection<int, array{course_id: string|null, text: string}>
     */
    private static function material(): Collection
    {
        $lessons = DB::table('course_lessons')
            ->join('course_modules', 'course_modules.id', '=', 'course_lessons.module_id')
            ->whereNotNull('course_lessons.content')
            ->get(['course_modules.course_id', 'course_lessons.content as text']);

        $instructions = DB::table('assignments')->whereNotNull('instructions')->get(['course_id', 'instructions as text']);
        $attachments = DB::table('assignments')->whereNotNull('attachment_url')->get(['course_id', 'attachment_url as text']);
        $recordings = DB::table('course_sessions')->whereNotNull('recording_url')->get(['course_id', 'recording_url as text']);

        return collect([$lessons, $instructions, $attachments, $recordings])
            ->flatMap(fn (Collection $rows) => $rows)
            ->map(fn (object $row) => [
                'course_id' => $row->course_id === null ? null : (string) $row->course_id,
                'text' => (string) $row->text,
            ])
            ->values();
    }

    /** @return Collection<int, string> */
    private static function descriptions(string $courseId): Collection
    {
        $modules = DB::table('course_modules')->where('course_id', $courseId)->pluck('description');

        $lessons = DB::table('course_lessons')
            ->join('course_modules', 'course_modules.id', '=', 'course_lessons.module_id')
            ->where('course_modules.course_id', $courseId)
            ->pluck('course_lessons.description');

        return $modules->concat($lessons)->filter()->values();
    }

    private static function storagePattern(): string
    {
        return '/' . self::PREFIX . 'storage\/(?<path>uploads(?:\/' . self::SEGMENT . ')+)' . self::QUERY . '/';
    }

    private static function courseFilePattern(): string
    {
        return '/' . self::PREFIX . 'api\/course-files\/(?<course>' . self::UUID . ')\/(?!legacy\/)(?<name>' . self::SEGMENT . ')' . self::QUERY . '/';
    }

    private static function isOwnUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === '' || in_array($host, [
            strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
            strtolower(request()->getHost()),
        ], true);
    }
}
