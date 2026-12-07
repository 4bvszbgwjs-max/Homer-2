<?php

$parseEndpoints = static function (string $value): array {
    $endpoints = [];
    foreach (explode(',', $value) as $entry) {
        [$endpoint, $privateIp] = array_pad(explode('=', $entry, 2), 2, null);
        if (trim($endpoint) !== '') {
            $endpoints[strtolower(trim($endpoint))] = $privateIp === null ? null : trim($privateIp);
        }
    }

    return $endpoints;
};

$parseKeyed = static function (string $value): array {
    $result = [];
    foreach (explode(',', $value) as $entry) {
        [$key, $secret] = array_pad(explode('=', trim($entry), 2), 2, null);
        if ($key !== null && $secret !== null && preg_match('/\A[A-Za-z0-9_.-]{1,32}\z/D', $key) === 1 && $secret !== '') {
            $result[$key] = $secret;
        }
    }

    return $result;
};

$parseChannels = static function (string $value): array {
    $result = [];
    foreach (explode(',', $value) as $entry) {
        [$key, $channels] = array_pad(explode('=', trim($entry), 2), 2, null);
        if ($key === null || $channels === null || preg_match('/\A[A-Za-z0-9_.-]{1,32}\z/D', $key) !== 1) {
            continue;
        }
        $result[$key] = array_values(array_filter(array_map('trim', explode('|', $channels)), 'strlen'));
    }

    return $result;
};

return [
    'api_token' => env('HOMER_API_TOKEN'),
    'allow_legacy_api' => (bool) env('HOMER_ALLOW_LEGACY_API', false),
    'callback_api_token' => env('HOMER_CALLBACK_API_TOKEN'),
    'callback_secret' => env('HOMER_CALLBACK_SECRET'),
    'callback_secrets' => $parseKeyed((string) env('HOMER_CALLBACK_SECRETS', '')),
    'callback_key_channels' => $parseChannels((string) env('HOMER_CALLBACK_KEY_CHANNELS', '')),
    'allow_legacy_admin' => (bool) env('HOMER_ALLOW_LEGACY_ADMIN', false),
    'admin_session_idle' => max(60, (int) env('HOMER_ADMIN_SESSION_IDLE', 1800)),
    'admin_session_absolute' => max(300, (int) env('HOMER_ADMIN_SESSION_ABSOLUTE', 43200)),
    'admin_login_max_attempts' => max(1, (int) env('HOMER_ADMIN_LOGIN_MAX_ATTEMPTS', 5)),
    'admin_login_lockout' => max(60, (int) env('HOMER_ADMIN_LOGIN_LOCKOUT', 900)),
    'rate_limit_api' => max(0, (int) env('HOMER_API_RATE_LIMIT', 10000)),
    'rate_limit_callback' => max(0, (int) env('HOMER_CALLBACK_RATE_LIMIT', 10000)),
    'rate_limit_unauthenticated' => max(0, (int) env('HOMER_UNAUTHENTICATED_RATE_LIMIT', 60)),
    'admin_password_hash' => env('HOMER_ADMIN_PASSWORD_HASH'),
    'rabbitmq_url' => env('RMQ_BROKER_URL'),
    'rabbitmq_exchange' => env('RMQ_CREATE_MESSAGE_EXCHANGE'),
    'amqp_internal_hosts' => array_values(array_filter(array_map(
        static fn (string $host): string => strtolower(rtrim(trim($host), '.')),
        explode(',', (string) env('HOMER_AMQP_INTERNAL_HOSTS', 'localhost,127.0.0.1,::1')),
    ))),
    'deliver_batch' => max(1, min(1000, (int) env('HOMER_DELIVER_BATCH', 100))),
    'prepare_batch' => max(1, min(1000, (int) env('HOMER_PREPARE_BATCH', 1000))),
    'consumer_prefetch' => max(1, min(500, (int) env('HOMER_CONSUMER_PREFETCH', 50))),
    'prepare_sendings_limit' => max(1, (int) env('HOMER_PREPARE_SENDINGS_LIMIT', 5000)),
    'provider_breaker_threshold' => max(1, (int) env('HOMER_PROVIDER_BREAKER_THRESHOLD', 5)),
    'provider_breaker_cooldown' => max(1, (int) env('HOMER_PROVIDER_BREAKER_COOLDOWN', 60)),
    'enforce_consent' => (bool) env('HOMER_ENFORCE_CONSENT', true),
    'export_max_rows' => max(1, (int) env('HOMER_EXPORT_MAX_ROWS', 10_000)),
    'export_dir' => env('HOMER_EXPORT_DIR', storage_path('app/exports')),
    'export_max_attempts' => max(1, (int) env('HOMER_EXPORT_MAX_ATTEMPTS', 3)),
    'export_retention_days' => max(1, (int) env('HOMER_EXPORT_RETENTION_DAYS', 7)),
    'export_max_bytes' => max(1, (int) env('HOMER_EXPORT_MAX_BYTES', 64 * 1024 * 1024)),
    'admin_export_rate_limit' => max(0, (int) env('HOMER_ADMIN_EXPORT_RATE_LIMIT', 10)),
    'readiness_check_broker' => (bool) env('HOMER_READINESS_CHECK_BROKER', true),
    'consumer_max_reconnects' => max(0, (int) env('HOMER_CONSUMER_MAX_RECONNECTS', 0)),
    'metrics_cache_seconds' => max(0, (int) env('HOMER_METRICS_CACHE_SECONDS', 10)),
    'metrics_snapshot_ttl' => max(1, (int) env('HOMER_METRICS_SNAPSHOT_TTL', 120)),
    'metrics_token' => env('HOMER_METRICS_TOKEN'),
    'metrics_channel_breakdown' => (bool) env('HOMER_METRICS_CHANNEL_BREAKDOWN', true),
    'response_timezone' => env('HOMER_RESPONSE_TIMEZONE', 'Europe/Moscow'),
    'purge_expired' => (bool) env('HOMER_PURGE_EXPIRED', false),
    'log_retention_days' => max(1, (int) env('HOMER_LOG_RETENTION_DAYS', 30)),
    'runtime_retention_days' => max(1, (int) env('HOMER_RUNTIME_RETENTION_DAYS', 30)),
    'provider_smtp_relays' => $parseEndpoints((string) env('HOMER_PROVIDER_SMTP_RELAYS', '')),
    'provider_amqp_brokers' => $parseEndpoints((string) env('HOMER_PROVIDER_AMQP_BROKERS', '')),
    'provider_amqp_allow_intake_broker' => (bool) env('HOMER_PROVIDER_AMQP_ALLOW_INTAKE_BROKER', false),
    'provider_http_hosts' => [
        'api.telegram.org',
        'fcm.googleapis.com',
        'oauth2.googleapis.com',
        ...array_filter(array_map(
            fn (string $host): string => strtolower(rtrim(trim($host), '.')),
            explode(',', (string) env('HOMER_PROVIDER_HTTP_HOSTS', '')),
        )),
    ],
];
