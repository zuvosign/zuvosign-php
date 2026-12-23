<?php

// config/zuvosign.php: the values come from .env, never from the code.

return [
    'api_key' => env('ZUVOSIGN_API_KEY'),
    'base_url' => env('ZUVOSIGN_BASE_URL'),
    'webhook_secret' => env('ZUVOSIGN_WEBHOOK_SECRET'),
    'timeout' => (float) env('ZUVOSIGN_TIMEOUT', 60),
];
