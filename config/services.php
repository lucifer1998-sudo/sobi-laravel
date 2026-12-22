<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // reCAPTCHA v3 on the public forms. With no secret key the check is skipped,
    // which is how local setups and the tests run.
    'recaptcha' => [
        'site_key' => env('RECAPTCHA_SITE_KEY'),
        'secret_key' => env('RECAPTCHA_SECRET_KEY'),
        // Google scores each request from 0.0 (a bot) to 1.0 (a person).
        'min_score' => (float) env('RECAPTCHA_MIN_SCORE', 0.5),
    ],

    'hospitable' => [
        'api_url' => env('HOSPITABLE_API_URL'),
        'api_key' => env('HOSPITABLE_API_KEY'),
        // For a host account this is the primary user's email, base64 encoded.
        'webhook_secret' => env('HOSPITABLE_WEBHOOK_SECRET'),
        // Nothing is ever written to Hospitable unless writes are switched on
        // AND the property is on this comma-separated allowlist. Both stay
        // off/empty until the user approves a test property.
        'writes_enabled' => (bool) env('HOSPITABLE_WRITES_ENABLED', false),
        'write_property_ids' => array_filter(array_map('trim', explode(',', (string) env('HOSPITABLE_WRITE_PROPERTY_IDS', '')))),
    ],

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    ],

    'dropbox_sign' => [
        'api_key' => env('DS_API_KEY'),
    ],

    'frontend' => [
        'url' => env('FRONTEND_URL'),
        'revalidate_secret' => env('REVALIDATE_SECRET'),
    ],

];
