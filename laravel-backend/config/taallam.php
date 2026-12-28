<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Ta'allam settings
|--------------------------------------------------------------------------
|
| Mirrors every `taallam.*` key of the Kotlin backend: backend/app/src/main/resources/
| application.yml plus the `@Value("${taallam.…:default}")` placeholders in the modules,
| with the same defaults (03 §4.8). Keys are snake_case versions of the Kotlin ones
| (`security.jwt.access-ttl` → `security.jwt.access_ttl`).
|
| Environment variables keep the names the Kotlin deployment uses: the explicit names of
| application.yml (TAALLAM_MODE, TAALLAM_JWT_JWK, …) and otherwise Spring's relaxed binding
| (`taallam.finance.paymob.secret-key` → TAALLAM_FINANCE_PAYMOB_SECRETKEY), so an existing
| infra/deploy .env works unchanged.
|
| Value formats:
|  - durations are ISO-8601 strings as in Kotlin (`PT10M`), read with CarbonInterval/DateInterval;
|  - intervals named *_ms stay in milliseconds;
|  - Spring's 6-field crons (with seconds) become Laravel's 5-field crons (seconds dropped,
|    all Kotlin crons run at second 0).
|
*/

$list = static fn (mixed $value): array => array_values(array_filter(
    array_map(trim(...), explode(',', is_string($value) ? $value : '')),
    static fn (string $item): bool => $item !== '',
));

return [

    // stage, beta or production (ADR-0024).
    'mode' => env('TAALLAM_MODE', 'production'),

    // Seed the demo institutions on start.
    'demo_data' => (bool) env('TAALLAM_DEMO_DATA', false),

    // Zone of the school day ("today", day boundaries of sweeps). Storage stays UTC.
    'time_zone' => env('TAALLAM_TIMEZONE', 'Africa/Cairo'),

    'stage' => [
        // The only tenants that open without credentials in stage mode.
        'tenants' => $list(env('TAALLAM_STAGE_TENANTS', 'demo,demo-tutor,demo-center,demo-university,demo-nursery,taallam-platform')),
    ],

    'security' => [
        'jwt' => [
            'issuer' => env('TAALLAM_JWT_ISSUER', 'https://taallam.app'),
            // ES256 private JWK (JSON). Required in production; stage and beta fall back to an ephemeral key.
            'jwk' => env('TAALLAM_JWT_JWK', ''),
            // Laravel only: public JWK or JWK Set of earlier signing keys, still accepted during a key rotation.
            'previous_jwks' => env('TAALLAM_JWT_PREVIOUS_JWKS', ''),
            'access_ttl' => env('TAALLAM_SECURITY_JWT_ACCESSTTL', 'PT10M'),
        ],
        // Base64 32-byte key for field encryption (AES-256-GCM v1) and derived keys (files, links).
        'field_key' => env('TAALLAM_FIELD_KEY', ''),
        // Laravel only: codes one address may ask for per minute, on top of the per-phone limits Kotlin has. 0 (the default, as Kotlin) turns it off.
        'otp_requests_per_minute' => (int) env('TAALLAM_SECURITY_OTP_PER_MINUTE', 0),
    ],

    'search' => [
        // Laravel only: narrow word searches with the FULLTEXT indexes. Off where searches run inside the transaction
        // that wrote the rows (the test suite), since InnoDB shows FULLTEXT changes only after commit.
        'fulltext' => (bool) env('TAALLAM_SEARCH_FULLTEXT', true),
    ],

    'database' => [
        // Laravel only. auto (default): the migrations create the triggers when the database user may, and skip them
        // where it may not (MariaDB or MySQL with binary logging and no SUPER, as on shared hosting: error 1419); the
        // application then does their work ({@see \App\Platform\Database\Triggers}). true requires them, false skips them.
        'triggers' => env('TAALLAM_DB_TRIGGERS', 'auto'),
    ],

    'cors' => [
        'allowed_origins' => $list(env('TAALLAM_CORS_ORIGINS', 'http://localhost:5173')),
    ],

    'outbox' => [
        'relay_enabled' => (bool) env('TAALLAM_OUTBOX_RELAYENABLED', true),
        'poll_interval_ms' => (int) env('TAALLAM_OUTBOX_POLLINTERVALMS', 500),
    ],

    'delayed_events' => [
        'poll_interval_ms' => (int) env('TAALLAM_DELAYEDEVENTS_POLLINTERVALMS', 5000),
    ],

    'web' => [
        // Printed on certificates and used in links sent to people.
        'base_url' => env('TAALLAM_WEB_URL', 'http://localhost:5173'),
    ],

    'platform' => [
        'metering_cron' => env('TAALLAM_PLATFORM_METERINGCRON', '30 2 * * *'),
        'operator_name' => env('TAALLAM_PLATFORM_OPERATORNAME', 'Platform operator'),
        'operator_phone' => env('TAALLAM_PLATFORM_OPERATORPHONE', ''),
    ],

    // Chat in real time (P09): the STOMP gateway (`php artisan realtime:serve`) and the bus between it and the API.
    'realtime' => [
        'bus' => env('TAALLAM_REALTIME_BUS', 'database'),
        'host' => env('TAALLAM_REALTIME_HOST', '0.0.0.0'),
        'port' => (int) env('TAALLAM_REALTIME_PORT', 8090),
        'heartbeat_ms' => (int) env('TAALLAM_REALTIME_HEARTBEATMS', 10000),
        'presence_seconds' => (int) env('TAALLAM_REALTIME_PRESENCESECONDS', 30),
        'keep_seconds' => (int) env('TAALLAM_REALTIME_KEEPSECONDS', 300),
        'redis_connection' => env('TAALLAM_REALTIME_REDISCONNECTION', 'default'),
    ],

    'sync' => [
        'purge_cron' => env('TAALLAM_SYNC_PURGECRON', '30 3 * * *'),
    ],

    'files' => [
        'root' => env('TAALLAM_FILES_ROOT', 'data/files'),
        'clamav' => [
            // Empty: uploads are not scanned.
            'host' => env('TAALLAM_FILES_CLAMAV_HOST', ''),
            'port' => (int) env('TAALLAM_FILES_CLAMAV_PORT', 3310),
        ],
    ],

    'documents' => [
        // Empty: PDF rendering through Gotenberg is off.
        'gotenberg_url' => env('TAALLAM_DOCUMENTS_GOTENBERGURL', ''),
        'chromium_path' => env('TAALLAM_DOCUMENTS_CHROMIUMPATH', ''),
    ],

    'notification' => [
        // SMS provider settings; empty means SMS is not sent.
        'sms' => env('TAALLAM_NOTIFICATION_SMS', ''),
        'sweep_interval_ms' => (int) env('TAALLAM_NOTIFICATION_SWEEPINTERVALMS', 30000),
    ],

    'push' => [
        'fcm' => [
            'project_id' => env('TAALLAM_PUSH_FCM_PROJECTID', ''),
            'credentials_file' => env('TAALLAM_PUSH_FCM_CREDENTIALSFILE', ''),
        ],
    ],

    'announcements' => [
        'initial_delay_ms' => (int) env('TAALLAM_ANNOUNCEMENTS_INITIALDELAYMS', 60000),
        'interval_ms' => (int) env('TAALLAM_ANNOUNCEMENTS_INTERVALMS', 60000),
    ],

    'attendance' => [
        'absence_notify_delay' => env('TAALLAM_ATTENDANCE_ABSENCENOTIFYDELAY', 'PT3M'),
        'late_grace_minutes' => (int) env('TAALLAM_ATTENDANCE_LATEGRACEMINUTES', 10),
        'teacher_backfill_days' => (int) env('TAALLAM_ATTENDANCE_TEACHERBACKFILLDAYS', 7),
    ],

    'scheduling' => [
        'teacher_max_daily' => (int) env('TAALLAM_SCHEDULING_TEACHERMAXDAILY', 7),
    ],

    'exams' => [
        'auto_submit_interval_ms' => (int) env('TAALLAM_EXAMS_AUTOSUBMITINTERVALMS', 30000),
    ],

    'analytics' => [
        'result_cache' => env('TAALLAM_ANALYTICS_RESULTCACHE', 'PT30S'),
        'warnings_cron' => env('TAALLAM_ANALYTICS_WARNINGSCRON', '30 5 * * *'),
    ],

    'chat' => [
        'presence_interval_ms' => (int) env('TAALLAM_CHAT_PRESENCEINTERVALMS', 30000),
        'retention_initial_delay_ms' => (int) env('TAALLAM_CHAT_RETENTIONINITIALDELAYMS', 600000),
        'retention_interval_ms' => (int) env('TAALLAM_CHAT_RETENTIONINTERVALMS', 21600000),
    ],

    'support' => [
        'sweep_initial_delay_ms' => (int) env('TAALLAM_SUPPORT_SWEEPINITIALDELAYMS', 120000),
        'sweep_interval_ms' => (int) env('TAALLAM_SUPPORT_SWEEPINTERVALMS', 600000),
    ],

    'nursery' => [
        'sweep_interval_ms' => (int) env('TAALLAM_NURSERY_SWEEPINTERVALMS', 300000),
    ],

    'tutoring' => [
        'check_in_opens_minutes' => (int) env('TAALLAM_TUTORING_CHECKINOPENSMINUTES', 60),
        'hold_minutes' => (int) env('TAALLAM_TUTORING_HOLDMINUTES', 10),
        'promotion_hold_minutes' => (int) env('TAALLAM_TUTORING_PROMOTIONHOLDMINUTES', 120),
        'sweep_initial_ms' => (int) env('TAALLAM_TUTORING_SWEEPINITIALMS', 30000),
        'sweep_ms' => (int) env('TAALLAM_TUTORING_SWEEPMS', 60000),
    ],

    'finance' => [
        'daily_cron' => env('TAALLAM_FINANCE_DAILYCRON', '10 2 * * *'),
        // Base of the payment callback URLs given to the gateways.
        'public_base_url' => env('TAALLAM_FINANCE_PUBLICBASEURL', 'http://localhost:8080'),
        'paymob' => [
            'base_url' => env('TAALLAM_FINANCE_PAYMOB_BASEURL', 'https://accept.paymob.com'),
            'secret_key' => env('TAALLAM_FINANCE_PAYMOB_SECRETKEY', ''),
            'public_key' => env('TAALLAM_FINANCE_PAYMOB_PUBLICKEY', ''),
            'hmac_secret' => env('TAALLAM_FINANCE_PAYMOB_HMACSECRET', ''),
            'card_integration_id' => (int) env('TAALLAM_FINANCE_PAYMOB_CARDINTEGRATIONID', 0),
            'wallet_integration_id' => (int) env('TAALLAM_FINANCE_PAYMOB_WALLETINTEGRATIONID', 0),
        ],
        'fawry' => [
            'base_url' => env('TAALLAM_FINANCE_FAWRY_BASEURL', 'https://atfawry.fawrystaging.com'),
            'merchant_code' => env('TAALLAM_FINANCE_FAWRY_MERCHANTCODE', ''),
            'secure_key' => env('TAALLAM_FINANCE_FAWRY_SECUREKEY', ''),
        ],
    ],

    'addons' => [
        'canteen' => [
            'sweep_initial_ms' => (int) env('TAALLAM_ADDONS_CANTEEN_SWEEPINITIALMS', 300000),
            'sweep_ms' => (int) env('TAALLAM_ADDONS_CANTEEN_SWEEPMS', 3600000),
        ],
    ],

    // Off until a key is set; each institution also has to accept the terms.
    'ai' => [
        'api_key' => env('TAALLAM_AI_API_KEY', ''),
        'model' => env('TAALLAM_AI_MODEL', 'claude-opus-5-5'),
        // true: take whatever credentials the SDK finds in the environment.
        'use_environment' => (bool) env('TAALLAM_AI_USEENVIRONMENT', false),
    ],

    // A provider is offered once its settings are there.
    'liveclass' => [
        'jitsi' => [
            'base_url' => env('TAALLAM_JITSI_URL', ''),
        ],
        'zoom' => [
            'account_id' => env('TAALLAM_ZOOM_ACCOUNT_ID', ''),
            'client_id' => env('TAALLAM_ZOOM_CLIENT_ID', ''),
            'client_secret' => env('TAALLAM_ZOOM_CLIENT_SECRET', ''),
        ],
    ],

];
