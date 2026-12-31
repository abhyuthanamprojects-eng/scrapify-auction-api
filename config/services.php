<?php

return [

    'gstinapi' => [
        'key' => env('GSTINAPI_KEY'),
    ],

    'msg91' => [
        'otp_test_mode' => (bool) env('OTP_TEST_MODE', false),
        'otp_test_code' => (string) env('OTP_TEST_CODE', '0000'),
        'otp_test_identifiers' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('OTP_TEST_IDENTIFIERS', '')),
        ))),
    ],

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

];
