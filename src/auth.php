<?php
declare(strict_types=1);

/**
 * Проверка initData и загрузка пользователя.
 *
 * JS отправляет сырую строку Telegram.WebApp.initData в заголовке
 * `Authorization: tma <initData>` с каждым запросом. Данным initDataUnsafe
 * и ID из тела запроса сервер не верит.
 */

require_once __DIR__ . '/db.php';

/**
 * Разбор строки запроса без превращения точек/пробелов в подчёркивания
 * (в отличие от parse_str).
 *
 * @return array<string, string>
 */
function parse_query_string(string $qs): array
{
    $out = [];
    foreach (explode('&', $qs) as $pair) {
        if ($pair === '') {
            continue;
        }
        $eq = strpos($pair, '=');
        if ($eq === false) {
            $key = urldecode($pair);
            $val = '';
        } else {
            $key = urldecode(substr($pair, 0, $eq));
            $val = urldecode(substr($pair, $eq + 1));
        }
        if ($key !== '' && $key !== 'hash') {
            $out[$key] = $val;
        }
    }
    return $out;
}

/**
 * Проверка подписи initData по алгоритму Telegram (без проверки свежести).
 *
 * @return array<string, string>|null поля initData или null, если подпись неверна
 */
function parse_init_data(string $rawInitData, string $botToken): ?array
{
    if ($rawInitData === '' || $botToken === '') {
        return null;
    }

    $params = [];
    $hash = '';
    foreach (explode('&', $rawInitData) as $pair) {
        if ($pair === '') {
            continue;
        }
        $eq = strpos($pair, '=');
        if ($eq === false) {
            continue;
        }
        $key = urldecode(substr($pair, 0, $eq));
        $val = urldecode(substr($pair, $eq + 1));
        if ($key === 'hash') {
            $hash = $val;
        } else {
            $params[$key] = $val;
        }
    }
    if ($hash === '' || !isset($params['auth_date'])) {
        return null;
    }

    // data-check-string: отсортировать поля, соединить key=value через \n
    ksort($params);
    $pairs = [];
    foreach ($params as $k => $v) {
        $pairs[] = $k . '=' . $v;
    }
    $dataCheckString = implode("\n", $pairs);

    // secret_key = HMAC-SHA256 токена бота с ключом WebAppData
    $secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);
    $computed = hash_hmac('sha256', $dataCheckString, $secretKey);
    if (!hash_equals($computed, $hash)) {
        return null;
    }

    return $params;
}

/**
 * Проверка подписи и свежести initData.
 *
 * @return array<string, string>|null поля initData или null, если подпись неверна
 *         или auth_date старше $maxAgeSeconds
 */
function validate_init_data(string $rawInitData, string $botToken, int $maxAgeSeconds = 86400): ?array
{
    $params = parse_init_data($rawInitData, $botToken);
    if ($params === null) {
        return null;
    }

    $authDate = (int)($params['auth_date'] ?? 0);
    if ($authDate <= 0 || (time() - $authDate) > $maxAgeSeconds) {
        return null; // просрочен
    }

    return $params;
}

/**
 * Текущий Telegram ID из заголовка Authorization.
 *
 * @return array{ok: bool, tg_id: ?int, user: ?array, reason: ?string}
 *   reason: 'no_header' | 'bad_signature' | 'expired' | 'unknown_user' | 'archived'
 */
function auth_resolve(): array
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($header === '') {
        $header = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    }
    if ($header === '') {
        return ['ok' => false, 'tg_id' => null, 'user' => null, 'reason' => 'no_header'];
    }
    if (stripos($header, 'tma ') !== 0) {
        return ['ok' => false, 'tg_id' => null, 'user' => null, 'reason' => 'no_header'];
    }
    $raw = trim(substr($header, 4));
    if ($raw === '') {
        return ['ok' => false, 'tg_id' => null, 'user' => null, 'reason' => 'no_header'];
    }

    $botToken = app_config()['bot_token'] ?? '';
    $fields = parse_init_data($raw, $botToken);
    if ($fields === null) {
        return ['ok' => false, 'tg_id' => null, 'user' => null, 'reason' => 'bad_signature'];
    }

    // auth_date не старше 24 часов, иначе попросить открыть приложение заново
    $authDate = (int)($fields['auth_date'] ?? 0);
    if ($authDate <= 0 || (time() - $authDate) > 86400) {
        return ['ok' => false, 'tg_id' => null, 'user' => null, 'reason' => 'expired'];
    }

    $userJson = $fields['user'] ?? '';
    if ($userJson === '') {
        return ['ok' => false, 'tg_id' => null, 'user' => null, 'reason' => 'bad_signature'];
    }
    $tgUser = json_decode($userJson, true);
    if (!is_array($tgUser) || !isset($tgUser['id'])) {
        return ['ok' => false, 'tg_id' => null, 'user' => null, 'reason' => 'bad_signature'];
    }
    $tgId = (int)$tgUser['id'];

    $stmt = db()->prepare(
        'SELECT id, tg_id, last_name, first_name, is_admin, archived_at
         FROM users WHERE tg_id = :tg_id'
    );
    $stmt->execute([':tg_id' => $tgId]);
    $user = $stmt->fetch();
    if (!$user) {
        return ['ok' => false, 'tg_id' => $tgId, 'user' => null, 'reason' => 'unknown_user'];
    }
    if ($user['archived_at'] !== null) {
        return ['ok' => false, 'tg_id' => $tgId, 'user' => null, 'reason' => 'archived'];
    }

    $user['id'] = (int)$user['id'];
    $user['tg_id'] = (int)$user['tg_id'];
    $user['is_admin'] = (bool)$user['is_admin'];

    return ['ok' => true, 'tg_id' => $tgId, 'user' => $user, 'reason' => null];
}
