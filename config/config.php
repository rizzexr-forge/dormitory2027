<?php
return [
    'bot_token' => '123456:test_token',
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'dormitory',
        'user' => 'dormitory_app',
        'pass' => 'testpass',
        'charset' => 'utf8mb4',
    ],
    'timezone' => 'Europe/Minsk',
    'log_file' => __DIR__ . '/../logs/app.log',
    'rate_limit' => [
        'max' => 120,
        'window_seconds' => 60,
    ],
];
