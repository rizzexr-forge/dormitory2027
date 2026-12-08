<?php
declare(strict_types=1);

/**
 * Единая точка входа API. Авторизация — заголовок Authorization: tma <initData>
 * с каждым запросом. Изменения — только через POST.
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header(
    "Content-Security-Policy: default-src 'self'; "
    . "script-src 'self' https://telegram.org; "
    . "style-src 'self'; "
    . "img-src 'self' data:; "
    . "font-src 'self'; "
    . "connect-src 'self'; "
    . "frame-ancestors https://web.telegram.org https://webk.telegram.org https://webz.telegram.org https://*.telegram.org"
);

require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/permissions.php';
require_once __DIR__ . '/../src/actions/common.php';
require_once __DIR__ . '/../src/actions/duty.php';
require_once __DIR__ . '/../src/actions/debits.php';
require_once __DIR__ . '/../src/actions/events.php';
require_once __DIR__ . '/../src/actions/check.php';
require_once __DIR__ . '/../src/actions/relocation.php';
require_once __DIR__ . '/../src/actions/admin.php';

function json_out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Лимит частоты запросов по IP. */
function rate_limit(): void
{
    $cfg = app_config()['rate_limit'] ?? ['max' => 120, 'window_seconds' => 60];
    $max = (int)$cfg['max'];
    $window = (int)$cfg['window_seconds'];
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
    $file = sys_get_temp_dir() . '/dormitory_rl_' . md5($ip);
    $now = time();

    $hits = [];
    if (is_file($file)) {
        $raw = file_get_contents($file);
        if ($raw !== false) {
            $hits = json_decode($raw, true);
            if (!is_array($hits)) {
                $hits = [];
            }
        }
    }
    $hits = array_values(array_filter($hits, static fn($t) => (int)$t > $now - $window));
    if (count($hits) >= $max) {
        json_out(['ok' => false, 'error' => 'Слишком много запросов', 'code' => 'rate_limit'], 429);
    }
    $hits[] = $now;
    @file_put_contents($file, json_encode($hits), LOCK_EX);
}

try {
    rate_limit();

    $action = (string)($_GET['action'] ?? '');
    if ($action === '') {
        json_out(['ok' => false, 'error' => 'Не указан action', 'code' => 'bad_request'], 400);
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $query = $_GET;
    $body = read_json_body();

    // «Мягкий» ответ для неавторизованных: экран «Нет доступа» с Telegram ID
    if ($action === 'me') {
        $auth = auth_resolve();
        if (!$auth['ok']) {
            $payload = ['ok' => false, 'reason' => $auth['reason']];
            if ($auth['reason'] === 'unknown_user' || $auth['reason'] === 'archived') {
                $payload['tg_id'] = $auth['tg_id'];
            }
            if ($auth['reason'] === 'bad_signature' || $auth['reason'] === 'expired') {
                $payload['error'] = 'Откройте приложение заново из Telegram';
            }
            json_out($payload, 200);
        }
        $user = $auth['user'];
        $pdo = db();
        json_out([
            'ok' => true,
            'user' => [
                'id' => $user['id'],
                'tg_id' => $user['tg_id'],
                'last_name' => $user['last_name'],
                'first_name' => $user['first_name'],
                'is_admin' => $user['is_admin'],
                'fio' => fio_short($user['last_name'], $user['first_name']),
            ],
            'managed_floors' => managed_floors($pdo, $user),
            'can_manage_events' => can_manage_events($pdo, $user),
            'is_admin' => is_admin($user),
            'today' => app_today(),
        ]);
    }

    $auth = auth_resolve();
    if (!$auth['ok']) {
        $code = $auth['reason'] === 'expired' ? 401 : 403;
        $msg = $auth['reason'] === 'expired'
            ? 'Откройте приложение заново из Telegram'
            : 'Нет доступа';
        json_out(['ok' => false, 'error' => $msg, 'code' => $auth['reason']], $code);
    }

    $user = $auth['user'];
    $pdo = db();
    $ctx = [
        'user' => $user,
        'managed' => managed_floors($pdo, $user),
    ];

    $read = [
        'floor_table' => 'action_floor_table',
        'date_info' => 'action_date_info',
        'events_list' => 'action_events_list',
        'event_get' => 'action_event_get',
        'check' => 'action_check',
        'debit_info' => 'action_debit_info',
        'resident_history' => 'action_resident_history',
        'relocation_history' => 'action_relocation_history',
        'admin_users' => 'action_admin_users',
        'admin_positions' => 'action_admin_positions',
        'admin_floor_access' => 'action_admin_floor_access',
        'admin_residents' => 'action_admin_residents',
        'admin_archive' => 'action_admin_archive',
        'admin_audit' => 'action_admin_audit',
    ];

    $write = [
        'add_date' => 'action_add_date',
        'update_date' => 'action_update_date',
        'cancel_date' => 'action_cancel_date',
        'mark' => 'action_mark',
        'unmark' => 'action_unmark',
        'spend_debit' => 'action_spend_debit',
        'unspend_debit' => 'action_unspend_debit',
        'create_debit' => 'action_create_debit',
        'create_fine' => 'action_create_fine',
        'relocation_preview' => 'action_relocation_preview',
        'relocation_do' => 'action_relocation_do',
        'event_add' => 'action_event_add',
        'event_update' => 'action_event_update',
        'event_delete' => 'action_event_delete',
        'event_add_participant' => 'action_event_add_participant',
        'event_remove_participant' => 'action_event_remove_participant',
        'admin_user_add' => 'action_admin_user_add',
        'admin_user_update' => 'action_admin_user_update',
        'admin_user_archive' => 'action_admin_user_archive',
        'admin_user_restore' => 'action_admin_user_restore',
        'admin_positions_set' => 'action_admin_positions_set',
        'admin_floor_access_set' => 'action_admin_floor_access_set',
        'admin_resident_add' => 'action_admin_resident_add',
        'admin_resident_update' => 'action_admin_resident_update',
        'admin_resident_archive' => 'action_admin_resident_archive',
        'admin_resident_restore' => 'action_admin_resident_restore',
    ];

    if ($action === 'search_residents') {
        $q = (string)($query['q'] ?? $body['q'] ?? '');
        json_out(['ok' => true, 'results' => search_residents($pdo, $q)]);
    }

    if (isset($read[$action])) {
        if ($method !== 'GET') {
            json_out(['ok' => false, 'error' => 'Метод не поддерживается', 'code' => 'bad_method'], 405);
        }
        $fn = $read[$action];
        json_out(['ok' => true] + $fn($ctx, $query));
    }

    if (isset($write[$action])) {
        if ($method !== 'POST') {
            json_out(['ok' => false, 'error' => 'Изменения только через POST', 'code' => 'bad_method'], 405);
        }
        $fn = $write[$action];
        $result = $fn($ctx, $body);
        if (isset($result['duplicate']) && $result['duplicate']) {
            json_out(['ok' => true, 'duplicate' => true]);
        }
        if (isset($result['need_confirm_marks'])) {
            json_out(['ok' => true] + $result);
        }
        json_out(['ok' => true] + $result);
    }

    json_out(['ok' => false, 'error' => 'Неизвестный action', 'code' => 'bad_request'], 400);
} catch (PermissionException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage(), 'code' => 'forbidden'], 403);
} catch (ValidationException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage(), 'code' => 'invalid'], 400);
} catch (ConflictException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage(), 'code' => 'conflict'], 409);
} catch (Throwable $e) {
    log_error($e->getMessage(), ['file' => $e->getFile(), 'line' => $e->getLine()]);
    json_out(['ok' => false, 'error' => 'Внутренняя ошибка', 'code' => 'internal'], 500);
}
