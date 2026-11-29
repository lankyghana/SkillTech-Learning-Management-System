<?php

/*
 | Payment gateway defaults from the server environment. A value saved on the administrator's
 | payment gateway screen (settings table) takes precedence over the matching value here.
 */

return [

    'gateway' => env('PAYMENT_GATEWAY') ?: 'paystack',

    'paystack' => [
        'public_key' => env('PAYSTACK_PUBLIC_KEY'),
        'secret_key' => env('PAYSTACK_SECRET_KEY'),
    ],

    'bulkclix' => [
        'base_url' => env('BULKCLIX_BASE_URL') ?: 'https://api.bulkclix.com',
        'api_key' => env('BULKCLIX_API_KEY'),
    ],

];
