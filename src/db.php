<?php
declare(strict_types=1);

/**
 * Единственное подключение к БД и общая инфраструктура:
 * конфиг, часовой пояс, лог ошибок.
 */

function app_config(): array
{
    static $config = null;
    if ($config === null) {
        // DORM_CONFIG — путь к конфигу для тестов (см. config.test.example.php)
        $path = getenv('DORM_CONFIG') ?: (__DIR__ . '/../config/config.php');
        if (!is_file($path)) {
            throw new RuntimeException('Нет config/config.php — скопируйте config.example.php и заполните');
        }
        $config = require $path;
        date_default_timezone_set($config['timezone'] ?? 'Europe/Minsk');
    }
    return $config;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $cfg = app_config()['db'];
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $cfg['host'],
            (int)$cfg['port'],
            $cfg['name'],
            $cfg['charset'] ?? 'utf8mb4'
        );
        $pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdo;
}

/** Сегодняшний день (Y-m-d) по Europe/Minsk. Часы телефона не используются. */
function app_today(): string
{
    app_config();
    return date('Y-m-d');
}

/** Текущий момент (Y-m-d H:i:s) по Europe/Minsk. */
function app_now(): string
{
    app_config();
    return date('Y-m-d H:i:s');
}

/**
 * Ошибки пишутся в лог вне публичной папки.
 * Токен и initData не логируются — вызывающий код их сюда не передаёт.
 */
function log_error(string $message, array $context = []): void
{
    try {
        $cfg = app_config();
        $file = $cfg['log_file'] ?? (__DIR__ . '/../logs/app.log');
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $line = sprintf(
            "[%s] %s %s\n",
            date('Y-m-d H:i:s'),
            $message,
            $context ? json_encode($context, JSON_UNESCAPED_UNICODE) : ''
        );
        file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    } catch (Throwable $e) {
        // логирование не должно ронять приложение
    }
}

/** Запись в журнал действий (audit_log). */
function audit(
    PDO $pdo,
    ?int $userId,
    string $action,
    string $entity,
    ?int $entityId = null,
    ?array $before = null,
    ?array $after = null
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO audit_log (user_id, action, entity, entity_id, data_before, data_after)
         VALUES (:user_id, :action, :entity, :entity_id, :data_before, :data_after)'
    );
    $stmt->execute([
        ':user_id' => $userId,
        ':action' => $action,
        ':entity' => $entity,
        ':entity_id' => $entityId,
        ':data_before' => $before !== null ? json_encode($before, JSON_UNESCAPED_UNICODE) : null,
        ':data_after' => $after !== null ? json_encode($after, JSON_UNESCAPED_UNICODE) : null,
    ]);
}

/**
 * Регистрация request_id для защиты от двойного нажатия.
 * Возвращает true, если запрос новый; false, если уже был.
 */
function request_claim(PDO $pdo, string $requestId, int $userId): bool
{
    if ($requestId === '' || strlen($requestId) > 64) {
        throw new InvalidArgumentException('Некорректный request_id');
    }
    try {
        $stmt = $pdo->prepare('INSERT INTO requests (request_id, user_id) VALUES (:rid, :uid)');
        $stmt->execute([':rid' => $requestId, ':uid' => $userId]);
        return true;
    } catch (PDOException $e) {
        // 23000 — нарушение уникальности: запрос уже был
        if (($e->errorInfo[1] ?? null) === 1062) {
            return false;
        }
        throw $e;
    }
}
