<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use ZipArchive;

/**
 * Confirms that a file's content has the structure its type requires. This stops renamed and
 * mislabelled files. It does not detect malware.
 */
class FileContent implements ValidationRule
{
    private const OLE_SIGNATURE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /**
     * @param  bool  $matchName  True when the uploaded extension is kept, so the content must
     *                           match it. False when the stored name is derived from the content.
     */
    public function __construct(private readonly bool $matchName = true) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Missing or failed uploads are reported by the other rules.
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            return;
        }

        $extension = strtolower((string) ($this->matchName ? $value->getClientOriginalExtension() : $value->guessExtension()));

        if (! self::matches($value->getRealPath(), $extension)) {
            $fail($this->matchName
                ? "The file's content does not match its name. Check that it is a genuine .{$extension} file."
                : 'The file is not a valid image.');
        }
    }

    private static function matches(string $path, string $extension): bool
    {
        $start = (string) file_get_contents($path, false, null, 0, 1024);

        return match ($extension) {
            'pdf' => str_contains($start, '%PDF-'),
            'png' => self::imageType($path) === IMAGETYPE_PNG,
            'jpg', 'jpeg' => self::imageType($path) === IMAGETYPE_JPEG,
            'webp' => self::imageType($path) === IMAGETYPE_WEBP,
            'gif' => self::imageType($path) === IMAGETYPE_GIF,
            'doc', 'xls', 'ppt' => str_starts_with($start, self::OLE_SIGNATURE),
            'zip' => self::isZip($start),
            'docx' => self::isOfficeDocument($path, $start, 'word/'),
            'xlsx' => self::isOfficeDocument($path, $start, 'xl/'),
            'pptx' => self::isOfficeDocument($path, $start, 'ppt/'),
            'mp4' => substr($start, 4, 4) === 'ftyp',
            'txt' => ! str_contains((string) file_get_contents($path), "\0"),
            // A type with no check here is refused, so that adding one is a deliberate step.
            default => false,
        };
    }

    private static function imageType(string $path): ?int
    {
        $details = @getimagesize($path);

        return $details === false ? null : $details[2];
    }

    private static function isZip(string $start): bool
    {
        return str_starts_with($start, "PK\x03\x04") || str_starts_with($start, "PK\x05\x06");
    }

    private static function isOfficeDocument(string $path, string $start, string $folder): bool
    {
        if (! self::isZip($start)) {
            return false;
        }

        // Without the zip extension only the container can be checked.
        if (! class_exists(ZipArchive::class)) {
            return true;
        }

        $archive = new ZipArchive;

        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }

        $found = false;

        if ($archive->locateName('[Content_Types].xml') !== false) {
            for ($index = 0; $index < $archive->numFiles && ! $found; $index++) {
                $found = str_starts_with((string) $archive->getNameIndex($index), $folder);
            }
        }

        $archive->close();

        return $found;
    }
}
