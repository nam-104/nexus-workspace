<?php

return [

    /*
    | Where realtime events go. "reverb" is the WebSocket server of this project (config/reverb.php); "log" writes them to
    | the log, "null" drops them. Reverb speaks the Pusher protocol, but nothing is ever sent to Pusher.
    */

    'default' => env('BROADCAST_CONNECTION', 'null'),

    'connections' => [

        'reverb' => [
            'driver' => 'reverb',
            // "?: null": an empty value in .env is a missing one, and a missing one is refused.
            'key' => env('REVERB_APP_KEY') ?: null,
            'secret' => env('REVERB_APP_SECRET') ?: null,
            'app_id' => env('REVERB_APP_ID') ?: null,
            // Where the backend reaches the server, which need not be the address browsers use.
            'options' => [
                'host' => env('REVERB_HOST', '127.0.0.1'),
                'port' => (int) env('REVERB_PORT', 8080),
                'scheme' => env('REVERB_SCHEME', 'http'),
                'useTLS' => env('REVERB_SCHEME', 'http') === 'https',
            ],
            // Seconds. A server that is down or stuck must not hold up whoever publishes.
            'client_options' => [
                'connect_timeout' => 1,
                'timeout' => 2,
            ],
        ],

        'log' => ['driver' => 'log'],

        'null' => ['driver' => 'null'],

    ],

];
