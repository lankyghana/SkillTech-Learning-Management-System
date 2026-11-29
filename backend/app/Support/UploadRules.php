<?php

namespace App\Support;

use App\Rules\FileContent;

/**
 * Type and size limits for each kind of upload. There is no malware scanning.
 */
class UploadRules
{
    public const COURSE_MATERIAL = 'course_material';

    public const SUBMISSION = 'submission';

    public const PUBLIC_IMAGE = 'public_image';

    public const THUMBNAIL = 'thumbnail';

    public const AVATAR = 'avatar';

    /** Files are only ever added to a submission, so their number is capped. */
    public const MAX_FILES_PER_SUBMISSION = 10;

    /** category => [allowed extensions, largest size in kilobytes] */
    private const LIMITS = [
        self::COURSE_MATERIAL => [['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'zip', 'png', 'jpg', 'jpeg', 'webp', 'mp4'], 10240],
        self::SUBMISSION => [['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'zip', 'txt', 'png', 'jpg', 'jpeg', 'webp'], 10240],
        self::PUBLIC_IMAGE => [['png', 'jpg', 'jpeg', 'webp'], 5120],
        self::THUMBNAIL => [['png', 'jpg', 'jpeg', 'webp', 'gif'], 5120],
        self::AVATAR => [['png', 'jpg', 'jpeg', 'webp'], 5120],
    ];

    /** Stored under an extension taken from the content, so the uploaded name does not matter. */
    private const NAMED_FROM_CONTENT = [self::THUMBNAIL, self::AVATAR];

    /** @return list<mixed> */
    public static function for(string $category): array
    {
        [$extensions, $maxKilobytes] = self::LIMITS[$category];
        $list = implode(',', $extensions);
        $keepsName = ! in_array($category, self::NAMED_FROM_CONTENT, true);

        return array_values(array_filter([
            'file',
            "max:{$maxKilobytes}",
            "mimes:{$list}",
            $keepsName ? "extensions:{$list}" : null,
            new FileContent($keepsName),
        ]));
    }

    public static function allows(string $category, string $extension): bool
    {
        return in_array(strtolower($extension), self::LIMITS[$category][0], true);
    }

    /** @return array<string, string> */
    public static function messages(string $category, string $field = 'file'): array
    {
        [$extensions, $maxKilobytes] = self::LIMITS[$category];
        $megabytes = intdiv($maxKilobytes, 1024);
        $types = 'This type of file is not accepted. Allowed types: ' . implode(', ', $extensions) . '.';

        return [
            "{$field}.max" => "The file may be at most {$megabytes} MB.",
            "{$field}.mimes" => $types,
            "{$field}.extensions" => $types,
            "{$field}.uploaded" => "The upload failed. The file may be too large. The limit is {$megabytes} MB.",
        ];
    }
}
