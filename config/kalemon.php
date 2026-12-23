<?php

return [
    /*
    | URL of the front-end app. Invitation and password-reset emails link here.
    */
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),

    /*
    | URL of the school portal app (schools, teachers, guardians, students). Their invitation and
    | password-reset emails link here. Defaults to FRONTEND_URL.
    */
    /*
    | Version of the platform terms a guardian accepts when a school creates their account
    | (recorded in the school's audit log).
    */
    'terms_version' => env('TERMS_VERSION', '2026-12'),

    /*
    | Audit log retention, decided by Kalemon (never by a school). Empty = keep forever. With a
    | number of years, `audit:purge` (monthly) archives older rows to a CSV on the private disk,
    | then deletes them through the database's purge window.
    */
    'audit_retention_years' => env('AUDIT_RETENTION_YEARS') !== null && env('AUDIT_RETENTION_YEARS') !== '' ? (int) env('AUDIT_RETENTION_YEARS') : null,

    'portal_frontend_url' => env('PORTAL_FRONTEND_URL', env('FRONTEND_URL', 'http://localhost:3000')),

    /*
    | BigBlueButton server used when a teacher joins a virtual session.
    | The secret stays on the server and is never returned to the portal.
    */
    'bbb' => [
        'url' => env('BBB_URL'),
        'secret' => env('BBB_SECRET'),
    ],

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
    | A blank API_DOCS_ENABLED means on everywhere except production.
    | (bool) "" is false, so an empty .env value must not count as "off".
    */
    'api_docs_enabled' => blank(env('API_DOCS_ENABLED'))
        ? env('APP_ENV') !== 'production'
        : filter_var(env('API_DOCS_ENABLED'), FILTER_VALIDATE_BOOLEAN),

    /*
    | Requests allowed per minute on /api/v1 for one user (or one IP when logged out).
    | Login stays on its own tighter limit.
    */
    'api_rate_limit_per_minute' => (int) env('API_RATE_LIMIT_PER_MINUTE', 1000),

    /*
    | The first platform owner, created by the seeders. In production set OWNER_PASSWORD;
    | if it is missing, a random password is generated and printed once in the seed output.
    */
    'owner' => [
        'name' => env('OWNER_NAME', 'سارة'),
        'email' => env('OWNER_EMAIL', 'sara@kalemon.app'),
        'password' => env('OWNER_PASSWORD'),
        // true: set the existing owner's password from OWNER_PASSWORD on the next start (docker/start.sh).
        'reset_password' => (bool) env('OWNER_RESET_PASSWORD', false),
    ],

    /*
    | Seed the prototype's demo data (demo courses, schools, learners, extra team members).
    | Always on in local and testing; set SEED_DEMO_DATA=true to seed it on a server too.
    */
    'seed_demo_data' => (bool) env('SEED_DEMO_DATA', false),

    /*
    | One demo school for the school portal (PortalDemoSchoolSeeder): an admin, a teacher, a
    | student and a guardian. Seeded by deploy.sh (and db:seed) when PORTAL_DEMO_PASSWORD is set (all four
    | accounts get that password); without it nothing is seeded on a server.
    */
    'portal_demo' => [
        'password' => env('PORTAL_DEMO_PASSWORD'),
    ],

    /*
    | Uploaded media (images, audio, transcripts, Excel files).
    | `disk` is a filesystem disk from config/filesystems.php. Locally `public` is fine; on hosts
    | whose disk is wiped on redeploy (Render free), point it at S3-compatible storage (`s3`).
    | Sizes are in kilobytes.
    */
    'media' => [
        'disk' => env('MEDIA_DISK', 'public'),
        'max_kb' => [
            'image' => 5 * 1024,
            'audio' => 10 * 1024,
            'video' => 100 * 1024,
            'archive' => 50 * 1024,
            'transcript' => 1024,
            'xlsx' => 10 * 1024,
        ],
        'extensions' => [
            'image' => ['jpg', 'jpeg', 'png', 'webp', 'gif'],
            'audio' => ['mp3', 'm4a', 'wav', 'ogg', 'aac'],
            'video' => ['mp4', 'webm', 'mov'],
            'archive' => ['zip'],
            'transcript' => ['vtt', 'srt', 'txt'],
            'xlsx' => ['xlsx'],
        ],
    ],
];
