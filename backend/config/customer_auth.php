<?php

return [
    // No provider or customer session is activated merely by installing this code.
    'enabled' => (bool) env('CUSTOMER_AUTH_ENABLED', false),
    'cookie' => '__Host-drivephangan_customer',
    'challenge_ttl_seconds' => 300,
    'email' => [
        'enabled' => (bool) env('CUSTOMER_EMAIL_ENABLED', false),
        'delivery_ready' => (bool) env('CUSTOMER_EMAIL_DELIVERY_READY', false),
    ],
    'bot' => [
        'enabled' => (bool) env('CUSTOMER_BOT_LOGIN_ENABLED', false),
        'username' => env('CUSTOMER_BOT_USERNAME'),
    ],
    'providers' => [
        'google' => [
            'enabled' => (bool) env('CUSTOMER_GOOGLE_ENABLED', false),
            'client_id' => env('CUSTOMER_GOOGLE_CLIENT_ID'),
            'client_secret' => env('CUSTOMER_GOOGLE_CLIENT_SECRET'),
        ],
        'telegram' => [
            'enabled' => (bool) env('CUSTOMER_TELEGRAM_ENABLED', false),
            'client_id' => env('CUSTOMER_TELEGRAM_CLIENT_ID'),
            'client_secret' => env('CUSTOMER_TELEGRAM_CLIENT_SECRET'),
            'request_phone' => (bool) env('CUSTOMER_TELEGRAM_REQUEST_PHONE', false),
        ],
    ],
];
