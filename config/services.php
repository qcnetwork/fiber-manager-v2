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

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'qcnet_psb' => [
        'base_url' => env('QCNET_PSB_URL', 'https://qcnetwork.net/api'),
        'user' => env('QCNET_PSB_USER'),
        'pass' => env('QCNET_PSB_PASS'),
    ],

    // Read-only API of the Ticketing app, master of customer name/phone/address (see docs/API-INTEGRASI-TICKETING.md).
    'ticketing' => [
        'url' => env('TICKETING_API_URL', 'https://ticketing.qcnetwork.net/api/v1'),
        'token' => env('TICKETING_API_TOKEN'),
    ],

    // Token the Ticketing app sends to read FiberMap's network data (/api/v1). Empty = the API is closed.
    'fibermap_api' => [
        'token' => env('FIBERMAP_API_TOKEN'),
    ],

];
