<?php

return [
    'force_https' => env('FORCE_HTTPS', env('APP_ENV') === 'production'),
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))), static fn ($proxy) => $proxy !== '')),
];
