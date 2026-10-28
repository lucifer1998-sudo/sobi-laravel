<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie', 'login', 'logout', 'register', 'forgot-password', 'reset-password', 'user/*', 'email/*'],

    'allowed_methods' => ['*'],

    // Cookies are sent with every request (supports_credentials), so only the
    // site itself may call the API: production, and FRONTEND_URL for local
    // and staging copies.
    'allowed_origins' => array_values(array_unique(array_filter([
        'https://sobirentals.com',
        'https://www.sobirentals.com',
        env('FRONTEND_URL'),
    ]))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
