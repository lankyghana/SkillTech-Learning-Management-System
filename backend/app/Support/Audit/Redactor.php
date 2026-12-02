<?php

namespace App\Support\Audit;

/**
 * Removes credential-like values from data before it is stored in, or read back from, the audit
 * log. Applied at every depth: before and after snapshots are nested.
 */
final class Redactor
{
    public const MARKER = '[redacted]';

    private const FORBIDDEN_KEY = '/pass|token|secret|signature|authorization|api_?key|credential|private|cookie/i';

    /** Values that look like credentials whatever they are called. */
    private const FORBIDDEN_VALUE = '/\b(?:sk|pk|rk)_(?:test|live)_[A-Za-z0-9_-]+|\bBearer\s+\S+|\b\d+\|[A-Za-z0-9]{30,}/';

    /** Free text that hands over a secret by name: "password: hunter2", "api key = abc". */
    private const FORBIDDEN_PHRASE = '/\b(?:pass(?:word|phrase|wd)?|pwd|secret|token|api[ _-]?key|credential|private[ _-]?key)\b\s*(?:is|was)?\s*[:=]\s*\S+/i';

    private const MAX_STRING = 500;

    private const MAX_DEPTH = 6;

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function clean(array $data, int $depth = 0): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::FORBIDDEN_KEY, $key)) {
                $clean[$key] = self::MARKER;

                continue;
            }

            $clean[$key] = self::value($value, $depth);
        }

        return $clean;
    }

    /**
     * Free text written by a person (a reason, a note). Only the credential-like part is
     * replaced, so the rest of the explanation survives.
     */
    public static function text(string $text, int $limit = self::MAX_STRING): string
    {
        $text = preg_replace([self::FORBIDDEN_VALUE, self::FORBIDDEN_PHRASE], self::MARKER, $text) ?? self::MARKER;

        return mb_substr($text, 0, $limit);
    }

    private static function value(mixed $value, int $depth): mixed
    {
        if (is_array($value)) {
            return $depth >= self::MAX_DEPTH ? self::MARKER : self::clean($value, $depth + 1);
        }

        if (is_object($value)) {
            return method_exists($value, 'toArray') ? self::value($value->toArray(), $depth) : self::MARKER;
        }

        if (is_string($value)) {
            if (preg_match(self::FORBIDDEN_VALUE, $value)) {
                return self::MARKER;
            }

            return mb_strlen($value) > self::MAX_STRING ? mb_substr($value, 0, self::MAX_STRING) . '…' : $value;
        }

        return $value;
    }
}
