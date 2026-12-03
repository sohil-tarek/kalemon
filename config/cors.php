<?php

/*
| Cross-origin requests to the API. The API uses Bearer tokens (not cookies), so allowing
| every origin is safe by default. To restrict it, set CORS_ALLOWED_ORIGINS to a
| comma-separated list, e.g. "https://admin.kalemon.app,http://localhost:3000".
*/
return [
    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_map('trim', explode(',', env('CORS_ALLOWED_ORIGINS', '*'))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Content-Disposition'],

    'max_age' => 86400,

    'supports_credentials' => false,
];
