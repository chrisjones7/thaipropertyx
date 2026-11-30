<?php

return [

    /*
     * TPX RESO API endpoint.
     */
    'prefix' => env('LODATA_PREFIX', 'api/reso'),

    /*
     * TPX RESO OAuth authentication.
     */
    'middleware' => [
        'reso.api',
    ],

    /*
     * Prevent data modification through the RESO API.
     */
    'readonly' => true,

    /*
     * Enable Laravel authorization gates.
     */
    'authorization' => false,

    /*
     * Enable streaming JSON responses.
     */
    'streaming' => true,

    /*
     * TPX RESO namespace.
     */
    'namespace' => env(
        'LODATA_NAMESPACE',
        'com.thaipropertyx.reso'
    ),

    /*
     * OData protocol version.
     */
    'version' => env('LODATA_VERSION', '4.01'),

    'disk' => env('LODATA_DISK', 'local'),

    'async' => [
        'queue' => env('LODATA_ASYNC_QUEUE'),
        'connection' => env('LODATA_ASYNC_CONNECTION'),
    ],

    'discovery' => [
        'store' => env('LODATA_DISCOVERY_STORE'),
        'ttl' => env('LODATA_DISCOVERY_TTL', 0),

        'blacklist' => [
            'password',
            'api_key',
            'api_token',
            'api_secret',
            'secret',
            'secret_hash',
            'remember_token',
        ],
    ],

    /*
     * Server-driven pagination.
     */
    'pagination' => [
        'max' => 1000,
        'default' => 200,
    ],

    'openapi' => [],

];