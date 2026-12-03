<?php

return [
    /*
    | URL of the front-end app. Invitation and password-reset emails link here.
    */
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),

    /*
    | Invitation links expire after this many days (business rule 13).
    */
    'invitation_ttl_days' => (int) env('INVITATION_TTL_DAYS', 7),

    /*
    | How long a user has to enter their 2FA code after a correct password.
    */
    'two_factor_challenge_minutes' => 5,

    /*
    | Issuer name shown in authenticator apps.
    */
    'two_factor_issuer' => env('APP_NAME', 'Kalemon'),

    /*
    | Swagger UI at /docs and the raw spec at /docs/openapi.yaml.
    | On by default everywhere except production.
    */
    'api_docs_enabled' => (bool) env('API_DOCS_ENABLED', env('APP_ENV') !== 'production'),
];
