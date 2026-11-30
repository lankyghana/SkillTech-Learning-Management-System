<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Stored files behind course resources. They belong on the private disk and are only
 * served through the download endpoint, which checks entitlement on every request.
 */
class ResourceFiles
{
    private const PRIVATE_DISK = 'local';

    private const PUBLIC_DISK = 'public';

    /** Types a browser may display itself. Everything else is downloaded. */
    private const INLINE_TYPES = [
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'mp4' => 'video/mp4',
    ];

    /** Folders that are never served as course material, whatever a row says. */
    private const NOT_COURSE_MATERIAL = ['submissions/', 'submission-history/'];

    /**
     * Columns whose content is shown to visitors or embedded in pages by URL. Lesson content,
     * assignment instructions and attachments, and session recordings are not listed: their
     * links are rewritten on delivery (see LessonFiles).
     */
    private const SHARED_REFERENCES = [
        'courses' => ['thumbnail_path', 'banner_path', 'thumbnail_url', 'banner_url', 'description', 'short_description'],
        'course_modules' => ['description'],
        'course_lessons' => ['description'],
        'course_sessions' => ['description', 'meeting_link'],
        'announcements' => ['content'],
        'messages' => ['content'],
        'certificates' => ['certificate_url'],
        'users' => ['avatar_url'],
    ];

    /**
     * Relative path of the stored file a resource points to, or null when it is an
     * external link or has no file. A url takes precedence over storage_path.
     */
    public static function storedPath(object $resource): ?string
    {
        $url = trim((string) ($resource->url ?? ''));
        if ($url !== '') {
            return self::pathFromUrl($url);
        }

        $path = ltrim(trim((string) ($resource->storage_path ?? '')), '/');

        return $path === '' ? null : $path;
    }

    /**
     * Every stored file a resource row refers to, whether or not it is the one in use.
     *
     * @return list<string>
     */
    public static function referencedPaths(object $resource): array
    {
        return array_values(array_unique(array_filter([
            self::storedPath($resource),
            self::storedPath((object) ['storage_path' => $resource->storage_path ?? null]),
        ])));
    }

    /**
     * Whether a resource of this course may point at the path. Student work and another
     * course's uploads are off limits.
     */
    public static function belongsToCourse(string $path, string $courseId): bool
    {
        // Some filesystems ignore case. Other respellings of a folder are refused by isSafe().
        $path = strtolower($path);

        foreach (self::NOT_COURSE_MATERIAL as $folder) {
            if (str_starts_with($path, $folder)) {
                return false;
            }
        }

        return ! str_starts_with($path, LessonFiles::FOLDER . '/')
            || str_starts_with($path, LessonFiles::FOLDER . '/' . strtolower($courseId) . '/');
    }

    public static function isOnPrivateDisk(string $path): bool
    {
        return self::isSafe($path) && Storage::disk(self::PRIVATE_DISK)->fileExists($path);
    }

    /**
     * Whether a private file with this name exists whose content differs from the public one.
     */
    public static function conflictsWithPrivateCopy(string $path): bool
    {
        return self::isOnPrivateDisk($path)
            && self::isOnPublicDisk($path)
            && Storage::disk(self::PRIVATE_DISK)->checksum($path) !== Storage::disk(self::PUBLIC_DISK)->checksum($path);
    }

    /**
     * The disk holding the file. The public disk is a fallback for files not yet moved.
     */
    public static function diskHolding(string $path): ?string
    {
        if (! self::isSafe($path)) {
            return null;
        }

        foreach ([self::PRIVATE_DISK, self::PUBLIC_DISK] as $disk) {
            if (Storage::disk($disk)->fileExists($path)) {
                return $disk;
            }
        }

        return null;
    }

    public static function response(string $disk, string $path, string $title): BinaryFileResponse
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $extension = ctype_alnum($extension) ? $extension : '';
        $type = self::INLINE_TYPES[$extension] ?? null;
        $name = (Str::slug($title) ?: 'resource') . ($extension === '' ? '' : ".{$extension}");

        // The type comes from the extension, never from sniffing, so no upload can run as a page.
        $response = response()->file(Storage::disk($disk)->path($path), [
            'Content-Type' => $type ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setContentDisposition($type ? 'inline' : 'attachment', $name);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    public static function isOnPublicDisk(string $path): bool
    {
        return self::isSafe($path) && Storage::disk(self::PUBLIC_DISK)->fileExists($path);
    }

    /**
     * Whether something other than a resource uses this file by its public location.
     */
    public static function isPubliclyReferenced(string $path): bool
    {
        foreach (self::SHARED_REFERENCES as $table => $columns) {
            $found = DB::table($table)
                ->where(function ($query) use ($columns, $path) {
                    foreach ($columns as $column) {
                        $query->orWhere($column, 'like', "%{$path}%");
                    }
                })
                ->exists();

            if ($found) {
                return true;
            }
        }

        return false;
    }

    /**
     * Move a file from the public disk to the private one. The public copy is removed only
     * once an identical private copy exists, and a different private file is never overwritten.
     */
    public static function makePrivate(string $path): bool
    {
        $public = Storage::disk(self::PUBLIC_DISK);
        $private = Storage::disk(self::PRIVATE_DISK);

        $copiedNow = false;

        if (! $private->fileExists($path)) {
            $stream = $public->readStream($path);
            if (! $stream) {
                return false;
            }

            $private->writeStream($path, $stream);
            $copiedNow = true;

            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! $private->fileExists($path) || $private->checksum($path) !== $public->checksum($path)) {
            // Downloads prefer the private disk, so an incomplete copy must not stay behind.
            if ($copiedNow) {
                $private->delete($path);
            }

            return false;
        }

        return $public->delete($path);
    }

    private static function pathFromUrl(string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }

        $path = '/' . ltrim(rawurldecode($parts['path'] ?? ''), '/');
        $host = strtolower($parts['host'] ?? '');
        $ownHosts = array_filter([
            strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
            strtolower(request()->getHost()),
        ]);

        // The reference returned when a file is uploaded for a course.
        if (($host === '' || in_array($host, $ownHosts, true))
            && preg_match('#/api/course-files/([0-9a-fA-F-]{36})/([^/]+)$#', $path, $upload)) {
            return LessonFiles::FOLDER . "/{$upload[1]}/{$upload[2]}";
        }

        // A bare relative path naming one of our files.
        if (! isset($parts['scheme']) && $host === '' && self::diskHolding(ltrim($path, '/'))) {
            return ltrim($path, '/');
        }

        $position = strpos($path, '/storage/');
        if ($position === false) {
            return null;
        }

        $relative = ltrim(substr($path, $position + strlen('/storage/')), '/');
        if ($relative === '') {
            return null;
        }

        // Our own storage URLs, including ones saved under an earlier domain.
        $isOurs = $host === '' || in_array($host, $ownHosts, true) || self::diskHolding($relative) !== null;

        return $isOurs ? $relative : null;
    }

    /**
     * Only plainly spelled relative paths. The filesystem treats "./a", "a//b" and (on Windows)
     * "a./b" as other names for the same file, which would get past checks on the folder.
     */
    private static function isSafe(string $path): bool
    {
        if (str_contains($path, '\\') || str_contains($path, "\0")) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            // Also covers "." and "..".
            if ($segment === '' || rtrim($segment, '. ') !== $segment) {
                return false;
            }
        }

        return true;
    }
}
