<?php

return [

    /*
    | The WebSocket server (php artisan reverb:start, or the "reverb" service of docker compose). It knows no users: it lets
    | in to a private channel whoever shows a signature made with REVERB_APP_SECRET, which only the backend hands out.
    */

    'default' => 'reverb',

    'servers' => [

        'reverb' => [
            // This machine only, unless told otherwise (a container listens on 0.0.0.0 and publishes one local port).
            'host' => env('REVERB_SERVER_HOST', '127.0.0.1'),
            'port' => (int) env('REVERB_SERVER_PORT', 8080),
            'path' => env('REVERB_SERVER_PATH', ''),
            'hostname' => env('REVERB_HOST', '127.0.0.1'),
            'options' => ['tls' => []],
            // Bytes of one publish of the backend. An event may name 100 channels, so more than the 10,000 of Reverb.
            'max_request_size' => (int) env('REVERB_MAX_REQUEST_SIZE', 50_000),
            // One server for now; several need Redis between them (Phase 7).
            'scaling' => ['enabled' => false],
            'pulse_ingest_interval' => 15,
            'telescope_ingest_interval' => 15,
        ],

    ],

    'apps' => [

        'provider' => 'config',

        'apps' => [
            [
                'key' => env('REVERB_APP_KEY') ?: null,
                'secret' => env('REVERB_APP_SECRET') ?: null,
                'app_id' => env('REVERB_APP_ID') ?: null,
                'options' => [
                    'host' => env('REVERB_HOST', '127.0.0.1'),
                    'port' => (int) env('REVERB_PORT', 8080),
                    'scheme' => env('REVERB_SCHEME', 'http'),
                    'useTLS' => env('REVERB_SCHEME', 'http') === 'https',
                ],
                // Any origin: mobile apps send none, and a connection gives nothing by itself. No cookie counts here, only
                // the signature of each channel.
                'allowed_origins' => ['*'],
                'ping_interval' => 60,
                'activity_timeout' => 30,
                'max_connections' => (int) env('REVERB_APP_MAX_CONNECTIONS', 1_000),
                // What a client sends is a subscription or a ping, never more.
                'max_message_size' => 4_000,
                'max_channels_per_connection' => 50,
                // Clients only listen. With the default ("members") anyone on a channel could send events to the others
                // that look like those of the backend.
                'accept_client_events_from' => 'none',
                'rate_limiting' => [
                    'enabled' => true,
                    'max_attempts' => 120,
                    'decay_seconds' => 60,
                    'terminate_on_limit' => true,
                ],
            ],
        ],

    ],

];
