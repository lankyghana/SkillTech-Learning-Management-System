<?php

namespace App\Support\Payments;

/** Where the payer is sent back to after checkout (#99). */
final class FrontendUrl
{
    /**
     * The front end's address: the request's own origin when it is one the API allows, else the
     * configured FRONTEND_URL, and null when neither is a usable web address.
     */
    public static function resolve(?string $origin): ?string
    {
        $allowedOrigins = config('cors.allowed_origins', []);

        if (is_string($allowedOrigins)) {
            $allowedOrigins = array_filter(array_map('trim', explode(',', $allowedOrigins)));
        }

        if (is_string($origin) && $origin !== '' && in_array($origin, $allowedOrigins, true)) {
            return rtrim($origin, '/');
        }

        $frontendUrl = rtrim(trim((string) config('app.frontend_url')), '/');

        // Only a full web address can bring the payer back after checkout.
        $scheme = strtolower((string) parse_url($frontendUrl, PHP_URL_SCHEME));
        $isWebAddress = in_array($scheme, ['http', 'https'], true) && parse_url($frontendUrl, PHP_URL_HOST);

        return $isWebAddress ? $frontendUrl : null;
    }
}
