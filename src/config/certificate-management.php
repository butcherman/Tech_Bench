<?php

return [
    'sidecar' => [
        'url' => env('SIDECAR_API_URL', 'http://dockerManager:8080'),
        'api_key' => env('DOCKER_MANAGER_API_KEY'),
        'connect_timeout' => (int) env('SIDECAR_API_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('SIDECAR_API_TIMEOUT', 90),
    ],
];
