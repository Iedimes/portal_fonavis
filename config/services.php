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

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'sii' => [
        'enabled' => filter_var(env('SII_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'base_url' => env('SII_BASE_URL', 'https://sii.paraguay.gov.py'),
        'username' => env('SII_USERNAME', 'muvhConsulta'),
        'password' => env('SII_PASSWORD', '*Sipp*2025**'),
        'connect_timeout' => (float) env('SII_CONNECT_TIMEOUT', 3),
        'timeout' => (float) env('SII_TIMEOUT', 5),
        'token_ttl_seconds' => (int) env('SII_TOKEN_TTL_SECONDS', 600),
        'circuit_breaker_seconds' => (int) env('SII_CIRCUIT_BREAKER_SECONDS', 0),
    ],

];
