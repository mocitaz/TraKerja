<?php

return [
    /*
    |--------------------------------------------------------------------------
    | BorderPay API Configuration
    |--------------------------------------------------------------------------
    |
    | API key prefix determines the mode:
    | - bp_test_... => sandbox / test mode
    | - bp_live_... => production / live mode
    |
    */

    'base_url' => rtrim((string) env('BORDERPAY_BASE_URL', 'https://borderpay.id/api/v1'), '/'),
    'api_key' => (string) env('BORDERPAY_API_KEY', ''),
    'webhook_token' => (string) env('BORDERPAY_WEBHOOK_TOKEN', ''),
    'slug' => (string) env('BORDERPAY_SLUG', ''),

    /*
    |--------------------------------------------------------------------------
    | Premium Configuration
    |--------------------------------------------------------------------------
    */

    'premium_price' => (int) env('PREMIUM_PRICE', 9999),
    'premium_duration_days' => (int) env('PREMIUM_DURATION_DAYS', 365),
];
