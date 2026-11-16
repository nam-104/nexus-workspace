<?php

return [

    /*
    | Browsers may call the API from the origins listed in CORS_ALLOWED_ORIGINS (comma separated, no wildcard),
    | with cookies (the SPA session) and the headers the API reads. Nothing else is allowed cross-origin.
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173,http://app.nexus.local:5173'))))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Requested-With', 'X-XSRF-TOKEN', 'X-Tenant-ID', 'X-Request-ID'],

    'exposed_headers' => ['X-Request-ID', 'Retry-After'],

    'max_age' => 600,

    'supports_credentials' => true,

];
