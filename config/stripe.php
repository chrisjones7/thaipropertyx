<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Stripe Integration
    |--------------------------------------------------------------------------
    */

    'enabled' => env('STRIPE_ENABLED', false),

    'mode' => env('STRIPE_MODE', 'test'),

    /*
    |--------------------------------------------------------------------------
    | Stripe API Credentials
    |--------------------------------------------------------------------------
    */

    'publishable_key' => env('STRIPE_KEY'),

    'secret_key' => env('STRIPE_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Stripe Webhook Configuration
    |--------------------------------------------------------------------------
    */

    'webhook' => [

        'secrets' => [

            'test' => env(
                'STRIPE_TEST_WEBHOOK_SECRET',
                env('STRIPE_WEBHOOK_SECRET')
            ),

            'live' => env(
                'STRIPE_LIVE_WEBHOOK_SECRET',
                env('STRIPE_WEBHOOK_SECRET')
            ),

        ],

        'tolerance' => 300,

    ],

    /*
    |--------------------------------------------------------------------------
    | Stripe API Configuration
    |--------------------------------------------------------------------------
    */

    'api_version' => env('STRIPE_API_VERSION'),

    'max_network_retries' => 2,

    /*
    |--------------------------------------------------------------------------
    | Stripe Checkout
    |--------------------------------------------------------------------------
    */

    'checkout' => [

        'success_url' => env('STRIPE_CHECKOUT_SUCCESS_URL'),

        'cancel_url' => env('STRIPE_CHECKOUT_CANCEL_URL'),

        'allow_promotion_codes' => false,

    ],

    /*
    |--------------------------------------------------------------------------
    | Stripe Customer Portal
    |--------------------------------------------------------------------------
    */

    'portal' => [

        'return_url' => env('STRIPE_PORTAL_RETURN_URL'),

        'configuration_id' => env(
            'STRIPE_PORTAL_CONFIGURATION_ID'
        ),

    ],

];
