<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Flight Telemetry System Configuration
    |--------------------------------------------------------------------------
    */

    'host' => env('TELEMETRY_HOST', 'fts.onenex.dev'),
    'api_port' => env('TELEMETRY_API_PORT', 4000),
    'api_url' => env('TELEMETRY_API_URL', 'https://fts.onenex.dev:4000/flights'),

    /*
    |--------------------------------------------------------------------------
    | Memory Management
    |--------------------------------------------------------------------------
    */

    'memory_limit' => env('TELEMETRY_MEMORY_LIMIT', 20 * 1024 * 1024), // 20MB in bytes

    /*
    |--------------------------------------------------------------------------
    | Auto-Restart Configuration
    |--------------------------------------------------------------------------
    */

    'auto_restart' => [
        'enabled' => env('TELEMETRY_AUTO_RESTART', true),
        'restart_delay' => env('TELEMETRY_RESTART_DELAY', 5), // seconds
        'max_restarts' => env('TELEMETRY_MAX_RESTARTS', 0), // 0 = unlimited
    ],

    /*
    |--------------------------------------------------------------------------
    | Reconnection Settings
    |--------------------------------------------------------------------------
    */

    'reconnect' => [
        'initial_delay' => env('TELEMETRY_RECONNECT_INITIAL_DELAY', 1), // seconds
        'max_delay' => env('TELEMETRY_RECONNECT_MAX_DELAY', 60), // seconds
        'backoff_multiplier' => env('TELEMETRY_RECONNECT_BACKOFF', 2),
        'max_retries' => env('TELEMETRY_RECONNECT_MAX_RETRIES', null), // null = unlimited
    ],

    /*
    |--------------------------------------------------------------------------
    | Subscription Settings
    |--------------------------------------------------------------------------
    */

    'subscription' => [
        'interval_min' => 100, // milliseconds
        'interval_max' => 10000, // milliseconds
        'default_interval' => env('TELEMETRY_SUBSCRIPTION_INTERVAL', 5000), // milliseconds (100ms = 0.1 seconds)
    ],

    /*
    |--------------------------------------------------------------------------
    | Data Validation Ranges
    |--------------------------------------------------------------------------
    */

    'validation' => [
        'altitude' => [
            'min' => 9000,
            'max' => 12000,
            'unit' => 'm',
        ],
        'speed' => [
            'min' => 220,
            'max' => 260,
            'unit' => 'm/s',
        ],
        'acceleration' => [
            'min' => -2,
            'max' => 2,
            'unit' => 'm/s²',
        ],
        'thrust' => [
            'min' => 0,
            'max' => 200000,
            'unit' => 'N',
        ],
        'temperature' => [
            'min' => -50,
            'max' => 50,
            'unit' => '°C',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Packet Configuration
    |--------------------------------------------------------------------------
    */

    'packet' => [
        'size' => 36, // bytes
        'start_marker' => 0x82,
        'end_marker' => 0x80,
        'crc_calculation_range' => [0x00, 0x1E], // 31 bytes
    ],
];

