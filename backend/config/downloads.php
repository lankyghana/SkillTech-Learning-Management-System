<?php

/*
 * Requests per minute for the file download routes. These routes are not counted by the general
 * API limit: one page can show many images, and links opened by the browser carry no token.
 *
 * The values are estimates. There is no traffic data for the platform yet.
 */
return [
    'per_minute' => [
        // One identified user, by signed link or bearer token.
        'user' => 240,
        // Requests that identify nobody. They can only ever be refused.
        'anonymous' => 30,
        // Everything from one address, which a classroom may share.
        'address' => 1200,
    ],
];
