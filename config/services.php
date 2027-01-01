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

    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        'demo_phone' => env('SMS_DEMO_PHONE', '79990000001'),
        'demo_code' => env('SMS_DEMO_CODE', '1111'),
        'fixed_code' => filter_var(env('SMS_FIXED_CODE', true), FILTER_VALIDATE_BOOLEAN),
        // Comma separated ISO codes (RU,KZ,FI). Empty allows every country.
        'allowed_countries' => env('SMS_ALLOWED_COUNTRIES', ''),
        // Codes the whole service may send per day before sign-in stops (the admin gets mail at 80%).
        'daily_limit' => (int) env('SMS_DAILY_LIMIT', 300),
    ],

    'admin' => [
        'phones' => env('ADMIN_PHONES', ''),
        'email' => env('ADMIN_EMAIL'),
    ],

    'llm' => [
        'driver' => env('LLM_DRIVER', 'fake'),
    ],

    'payments' => [
        'driver' => env('PAYMENT_DRIVER', 'fake'),
        'recurring' => filter_var(env('PAYMENT_RECURRING_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'robokassa' => [
        'merchant_login' => env('ROBOKASSA_MERCHANT_LOGIN'),
        'password1' => env('ROBOKASSA_PASSWORD1'),
        'password2' => env('ROBOKASSA_PASSWORD2'),
        'password3' => env('ROBOKASSA_PASSWORD3'),
        'test_password1' => env('ROBOKASSA_TEST_PASSWORD1'),
        'test_password2' => env('ROBOKASSA_TEST_PASSWORD2'),
        'test_mode' => filter_var(env('ROBOKASSA_TEST_MODE', true), FILTER_VALIDATE_BOOLEAN),
        'hash_algorithm' => env('ROBOKASSA_HASH_ALGORITHM', 'md5'),
        'send_receipt' => filter_var(env('ROBOKASSA_SEND_RECEIPT', true), FILTER_VALIDATE_BOOLEAN),
    ],

    'cpi' => [
        'provider' => env('CPI_PROVIDER', 'auto'),
    ],

    'rosstat' => [
        'base_url' => env('ROSSTAT_BASE_URL', 'https://rosstat.gov.ru'),
        'timeout' => (float) env('ROSSTAT_TIMEOUT', 60.0),
        'ca_bundle' => env('ROSSTAT_CA_BUNDLE', resource_path('certs/russian-trusted-ca.pem')),
    ],

    'emiss' => [
        'base_url' => env('EMISS_BASE_URL', 'https://www.fedstat.ru'),
        'timeout' => (float) env('EMISS_TIMEOUT', 30.0),
    ],

    'gigachat' => [
        'client_id' => env('GIGACHAT_CLIENT_ID', ''),
        'client_secret' => env('GIGACHAT_CLIENT_SECRET', ''),
        'scope' => env('GIGACHAT_SCOPE', 'GIGACHAT_API_PERS'),
        'model' => env('GIGACHAT_MODEL', 'GigaChat-2'),
        'base_url' => env('GIGACHAT_BASE_URL', 'https://api.giga.chat/v1'),
        'verify_ssl' => filter_var(env('GIGACHAT_VERIFY_SSL', true), FILTER_VALIDATE_BOOLEAN),
        'ca_bundle' => env('GIGACHAT_CA_BUNDLE', resource_path('certs/russian-trusted-ca.pem')),
        'timeout' => (float) env('GIGACHAT_TIMEOUT', 30.0),
    ],

    'sms_aero' => [
        'email' => env('SMSAERO_EMAIL'),
        'api_key' => env('SMSAERO_API_KEY'),
        'sign' => env('SMSAERO_SIGN', 'Entropiq'),
        'test_mode' => filter_var(env('SMSAERO_TEST_MODE', true), FILTER_VALIDATE_BOOLEAN),
    ],

];
