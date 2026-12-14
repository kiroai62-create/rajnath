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

    // WhatsApp Web sidecar (deploy/whatsapp): internal URL and the shared secret both sides check.
    // Meta Cloud API credentials are entered in Admin › WhatsApp and stored encrypted.
    'whatsapp' => [
        'sidecar_url' => env('WA_SIDECAR_URL', 'http://whatsapp:3000'),
        'sidecar_secret' => env('WA_SIDECAR_SECRET'),
        'graph_version' => env('WA_GRAPH_VERSION', 'v21.0'),
    ],

    // Services booked with an advance until the owner changes it in Admin › Payments setup (tests switch it off).
    'payments' => ['advance_default' => (bool) env('ARJ_ADVANCE_DEFAULT', true)],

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

    // Allow admin-entered provider hosts (e.g. SMTP) on private networks. Keep false unless the
    // mail relay runs on the same VPS/LAN.
    'providers' => [
        'allow_private_hosts' => (bool) env('ARJ_ALLOW_PRIVATE_PROVIDER_HOSTS', false),
    ],

];
