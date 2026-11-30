<?php

return [

    // Redirects plain HTTP to HTTPS. Behind a proxy that ends TLS, set TRUSTED_PROXIES first.
    'force_https' => env('FORCE_HTTPS', env('APP_ENV') === 'production'),

    /*
    | Sign-in sessions (bearer tokens). A session ends after "idle_minutes" without a request,
    | and "lifetime_minutes" after sign-in however busy it is. A value below 1 is ignored and
    | the default applies, so a limit cannot be switched off by mistake.
    */
    'sessions' => [
        'default' => [
            'idle_minutes' => env('TOKEN_IDLE_MINUTES', 10080),          // 7 days
            'lifetime_minutes' => env('TOKEN_LIFETIME_MINUTES', 43200),  // 30 days
        ],
        'admin' => [
            'idle_minutes' => env('ADMIN_TOKEN_IDLE_MINUTES', 120),          // 2 hours
            'lifetime_minutes' => env('ADMIN_TOKEN_LIFETIME_MINUTES', 720),  // 12 hours
        ],
    ],

    // Failed sign-ins allowed in each window before further attempts are refused.
    'login' => [
        'window_minutes' => 15,
        'per_account_and_address' => 5,
        'per_account' => 20,
        'per_address' => 50,
    ],

    // How long an administrator activation link works.
    'admin_invitation_minutes' => env('ADMIN_INVITATION_MINUTES', 1440),

];
