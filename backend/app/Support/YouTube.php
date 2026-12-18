<?php

namespace App\Support;

/**
 * Lesson videos are YouTube links. Whatever form the instructor pastes (watch page, short link,
 * embed, shorts, with or without extra parameters) is reduced to the 11-character video id and
 * stored as one canonical address, so the page never has to trust the text it was given.
 */
final class YouTube
{
    private const ID = '[A-Za-z0-9_-]{11}';

    /** A validation rule: empty, or a YouTube link in any of the usual forms. */
    public static function rule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && trim($value) !== '' && self::normalize($value) === null) {
                $fail('Paste a YouTube link, for example https://www.youtube.com/watch?v=… or https://youtu.be/….');
            }
        };
    }

    /** The canonical watch address for a pasted YouTube link, or null when it is not one. */
    public static function normalize(?string $value): ?string
    {
        $id = self::id($value);

        return $id === null ? null : "https://www.youtube.com/watch?v={$id}";
    }

    public static function id(?string $value): ?string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        // A link pasted without its scheme ("youtu.be/abc...") is still a link.
        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $text)) {
            $text = 'https://' . $text;
        }

        $parts = parse_url($text);
        if ($parts === false || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        $host = preg_replace('/^(www|m|music)\./', '', $host) ?? $host;
        $path = $parts['path'] ?? '';

        if ($host === 'youtu.be') {
            return preg_match('#^/(' . self::ID . ')/?$#', $path, $m) ? $m[1] : null;
        }

        if (in_array($host, ['youtube.com', 'youtube-nocookie.com'], true)) {
            if ($path === '/watch' || $path === '/watch/') {
                parse_str($parts['query'] ?? '', $query);
                $v = $query['v'] ?? null;

                return is_string($v) && preg_match('/^' . self::ID . '$/', $v) ? $v : null;
            }

            return preg_match('#^/(?:embed|shorts|live|v)/(' . self::ID . ')/?$#', $path, $m) ? $m[1] : null;
        }

        return null;
    }
}
