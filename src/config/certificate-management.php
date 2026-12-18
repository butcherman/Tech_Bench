<?php

return [
    'sidecar' => [
        'url' => env('SIDECAR_API_URL', 'http://dockerManager:8080'),
        'api_key' => env('DOCKER_MANAGER_API_KEY'),
        'connect_timeout' => (int) env('SIDECAR_API_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('SIDECAR_API_TIMEOUT', 90),
    ],

    'renewal' => [
        'window_days' => (int) env('CERTIFICATE_RENEWAL_WINDOW_DAYS', 30),
        'acme_retry_delays_minutes' => [60, 240, 720],
        'dns_reminder_initial_delay_hours' => (int) env('CERTIFICATE_DNS_REMINDER_INITIAL_DELAY_HOURS', 24),
        'dns_reminder_interval_days' => (int) env('CERTIFICATE_DNS_REMINDER_INTERVAL_DAYS', 7),
    ],

    'acme' => [
        'enabled' => (bool) env('ACME_ENABLED', false),
        'directory' => env('ACME_DIRECTORY_URL', 'https://acme-v02.api.letsencrypt.org/directory'),
        'connect_timeout' => (int) env('ACME_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('ACME_TIMEOUT', 30),
        'challenge_ttl_minutes' => (int) env('ACME_CHALLENGE_TTL_MINUTES', 15),
        'dns_verification_attempts' => (int) env('ACME_DNS_VERIFICATION_ATTEMPTS', 3),
        'dns_verification_delay_ms' => (int) env('ACME_DNS_VERIFICATION_DELAY_MS', 2000),
        'authorization_poll_attempts' => (int) env('ACME_AUTHORIZATION_POLL_ATTEMPTS', 3),
        'authorization_poll_delay_ms' => (int) env('ACME_AUTHORIZATION_POLL_DELAY_MS', 1500),
        'order_poll_attempts' => (int) env('ACME_ORDER_POLL_ATTEMPTS', 3),
        'order_poll_delay_ms' => (int) env('ACME_ORDER_POLL_DELAY_MS', 1500),
        'http_challenge_preflight_enabled' => (bool) env('ACME_HTTP_CHALLENGE_PREFLIGHT_ENABLED', false),
        'http_challenge_connect_timeout' => (int) env('ACME_HTTP_CHALLENGE_CONNECT_TIMEOUT', 5),
        'http_challenge_timeout' => (int) env('ACME_HTTP_CHALLENGE_TIMEOUT', 10),
    ],
];
