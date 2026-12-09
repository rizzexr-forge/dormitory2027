<?php
declare(strict_types=1);

/**
 * Пример конфигурации для интеграционных тестов.
 *
 * Скопируйте в config/config.test.php и заполните. config.test.php в git
 * не кладётся (см. .gitignore); этот пример — кладётся.
 *
 * ВАЖНО: тесты создают и очищают таблицы указанной базы.
 * Указывайте отдельную тестовую базу, никогда не боевую.
 *
 * Запуск тестов: php tests/integration_test.php
 * (альтернатива параметрам файла — переменные окружения
 *  DORM_TEST_DSN, DORM_TEST_USER, DORM_TEST_PASS).
 */
return [
    // Токен для подписи initData в тестах (боевой не нужен)
    'bot_token' => '123456:test_token',

    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'dormitory_test',
        'user' => 'dormitory_test',
        'pass' => 'REPLACE_ME',
        'charset' => 'utf8mb4',
    ],

    'timezone' => 'Europe/Minsk',

    // Лог ошибок — вне публичной папки
    'log_file' => __DIR__ . '/../logs/test.log',

    // История переселений (JSON) для тестов — отдельная папка
    'relocation_dir' => __DIR__ . '/../storage/relocations_test',

    // Лимит запросов для тестов заведомо высокий
    'rate_limit' => [
        'max' => 1000000,
        'window_seconds' => 60,
    ],
];
