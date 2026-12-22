<?php

return [
    'enabled' => filter_var(env('LICENSE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'key' => env('LICENSE_KEY', ''),
    'domain' => strtolower(trim((string) env('LICENSE_DOMAIN', ''))),
    'installation_id' => trim((string) env('LICENSE_INSTALLATION_ID', '')),
    'expires_at' => trim((string) env('LICENSE_EXPIRES_AT', '')),
    'support_until' => trim((string) env('LICENSE_SUPPORT_UNTIL', '')),
    'endpoint' => trim((string) env('LICENSE_ENDPOINT', '')),
    'hmac_secret' => (string) env('LICENSE_HMAC_SECRET', ''),
    'offline_grace_days' => max(0, (int) env('LICENSE_OFFLINE_GRACE_DAYS', 14)),
    'request_timeout_seconds' => max(1, (int) env('LICENSE_TIMEOUT_SECONDS', 4)),
    'state_file' => storage_path('app/license-state.json'),
    'installation_id_file' => storage_path('app/license-installation.id'),
];
