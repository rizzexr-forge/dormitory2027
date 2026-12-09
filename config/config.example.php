<?php
/**
 * Пример конфигурации. Скопируйте в config/config.php и заполните.
 * config.php с секретами в архив проекта не кладётся.
 */
return [
    // Токен бота из BotFather
    'bot_token' => '123456789:REPLACE_ME',

    // База данных (пользователь не root, только нужные права на эту базу)
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'dormitory',
        'user' => 'dormitory_app',
        'pass' => 'REPLACE_ME',
        'charset' => 'utf8mb4',
    ],

    // Все «сегодня» и «полночь» считаются по этому поясу на сервере
    'timezone' => 'Europe/Minsk',

    // Лог ошибок — вне публичной папки
    'log_file' => __DIR__ . '/../logs/app.log',

    // История переселений (JSON-файлы), вне публичной папки
    'relocation_dir' => __DIR__ . '/../storage/relocations',

    // Лимит частоты запросов: запросов на окно
    'rate_limit' => [
        'max' => 120,
        'window_seconds' => 60,
    ],
];
