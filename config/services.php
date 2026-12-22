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

    'aazovo_portal' => [
        'base_url' => rtrim((string) env('AAZOVO_PORTAL_API_URL', 'https://api.aazovo.com'), '/'),
        'token' => env('AAZOVO_PORTAL_API_TOKEN'),
        'default_password' => env('AAZOVO_IMPORT_DEFAULT_PASSWORD'),
        'scan_start_id' => (int) env('AAZOVO_IMPORT_START_ID', 1),
        'scan_end_id' => (int) env('AAZOVO_IMPORT_END_ID', 150),
    ],

    'expo_push' => [
        'endpoint' => env('EXPO_PUSH_ENDPOINT', 'https://exp.host/--/api/v2/push/send'),
        'queue_enabled' => filter_var(env('EXPO_PUSH_QUEUE', false), FILTER_VALIDATE_BOOLEAN),
        'queue_name' => env('EXPO_PUSH_QUEUE_NAME', 'default'),
        'timeout_seconds' => (int) env('EXPO_PUSH_TIMEOUT', 4),
    ],

];
