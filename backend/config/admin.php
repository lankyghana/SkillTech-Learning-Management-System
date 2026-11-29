<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Protected administrators
    |--------------------------------------------------------------------------
    |
    | Comma-separated email addresses. An account that is ALREADY an administrator and is listed
    | here cannot be demoted or deactivated through user management. Listing an address never
    | grants administrator rights: those come only from the account's stored role.
    |
    */

    'protected_emails' => env('ADMIN_EMAILS') ?: env('ADMIN_EMAIL'),

    /*
    |--------------------------------------------------------------------------
    | First administrator
    |--------------------------------------------------------------------------
    |
    | Optional defaults for `php artisan app:bootstrap-admin` and AdminUserSeeder. Command
    | options take precedence. Remove the password from the environment once it has been used:
    | it is otherwise copied into the configuration cache.
    |
    */

    'bootstrap' => [
        'email' => env('DEFAULT_ADMIN_EMAIL'),
        'name' => env('DEFAULT_ADMIN_NAME'),
        'password' => env('DEFAULT_ADMIN_PASSWORD'),
    ],

];
