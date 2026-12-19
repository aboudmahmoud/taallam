<?php

declare(strict_types=1);

/*
| Cross-origin requests as the Kotlin SecurityConfig allows them: only the configured web origins
| (TAALLAM_CORS_ORIGINS, as taallam.cors.allowed_origins, patterns such as https://*.example.com allowed),
| the methods and headers the clients use, and the response headers they read.
*/

return [
    'paths' => ['api/*', '.well-known/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    // Read from the environment here: config files load in name order, so taallam.php is not loaded yet.
    'allowed_origins' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('TAALLAM_CORS_ORIGINS', 'http://localhost:5173'))), static fn (string $o): bool => $o !== '')),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Authorization', 'Content-Type', 'If-Match', 'Idempotency-Key', 'Accept-Language', 'X-Tenant-Code', 'X-Request-Id', 'X-Device-Id'],
    'exposed_headers' => ['ETag', 'X-Request-Id', 'Location', 'X-Report-Cards', 'X-Missing-Students'],
    'max_age' => 3600,
    'supports_credentials' => false,
];
