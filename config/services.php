<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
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

    // ResellerBrain partner API: AddaBuy sells ResellerBrain products at its own price.
    'resellerbrain' => [
        'api_url' => env('RESELLERBRAIN_API_URL', 'https://apidropship.resellerbrain.com/public/api'),
        'api_key' => env('RESELLERBRAIN_API_KEY'),
        'api_secret' => env('RESELLERBRAIN_API_SECRET'),
        'webhook_secret' => env('RESELLERBRAIN_WEBHOOK_SECRET'),
        'default_markup_percent' => (float) env('RESELLERBRAIN_DEFAULT_MARKUP', 30),
        'delivery_charge' => 130,
    ],

];
