<?php

namespace App\Support;

/**
 * Emailed links that give control of an account (password reset, administrator activation).
 * They are only sent when they can be delivered privately; otherwise the feature is refused.
 */
class AccountLinks
{
    /** Transports that do not deliver: "log" would also write the link into the application log. */
    private const NOT_DELIVERING = ['log', 'array'];

    public static function available(): bool
    {
        return self::frontendBase() !== null
            && trim((string) config('mail.from.address')) !== ''
            && self::delivers((string) config('mail.default'));
    }

    /**
     * A link into the frontend. The values go after "#", which browsers do not send to the
     * server, so they stay out of access logs. Built from configuration, never from the request.
     *
     * @param  array<string, string>  $values
     */
    public static function to(string $page, #[\SensitiveParameter] array $values): string
    {
        return self::frontendBase() . '/' . $page . '#' . http_build_query($values);
    }

    private static function frontendBase(): ?string
    {
        $url = rtrim(trim((string) config('app.frontend_url')), '/');
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $allowed = app()->environment('local', 'testing') ? ['http', 'https'] : ['https'];

        return in_array($scheme, $allowed, true) && parse_url($url, PHP_URL_HOST) ? $url : null;
    }

    /** @param list<string> $seen guards against a mailer that lists itself */
    private static function delivers(string $mailer, array $seen = []): bool
    {
        $settings = config("mail.mailers.{$mailer}");
        $transport = $settings['transport'] ?? null;

        if (! $transport || in_array($transport, self::NOT_DELIVERING, true) || in_array($mailer, $seen, true)) {
            return false;
        }

        // Any member of a failover or round-robin mailer may be used, so every one must deliver.
        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            $members = $settings['mailers'] ?? [];

            return $members !== [] && collect($members)->every(
                fn (string $member) => self::delivers($member, [...$seen, $mailer])
            );
        }

        return $transport !== 'smtp' || ! empty($settings['host']) || ! empty($settings['url']);
    }
}
