<?php
declare(strict_types=1);

/**
 * Права (раздел «Права» ТЗ).
 *
 * Смотреть все этажи, мероприятия и «Проверить» — все из users.
 * «Списать» и «Штраф» по любому жильцу — все из users.
 * Даты этажа и отметки — староста и зам этого этажа, пользователь
 * с выданным доступом к этажу, админ.
 * Мероприятия — культмасс, воспитатель, админ.
 * Админ-панель — только админ.
 */

require_once __DIR__ . '/db.php';

const FLOORS = [2, 3, 4, 5];

const POS_FLOOR_HEAD = 'floor_head';
const POS_FLOOR_DEPUTY = 'floor_deputy';
const POS_CULTURAL = 'cultural';
const POS_EDUCATOR = 'educator';

function is_admin(array $user): bool
{
    return !empty($user['is_admin']);
}

/**
 * Коды статусов пользователя.
 *
 * @return list<array{position_code:string, floor:int, name:string, needs_floor:bool}>
 */
function user_positions(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT up.position_code, up.floor, p.name, p.needs_floor
         FROM user_positions up
         JOIN positions p ON p.code = up.position_code
         WHERE up.user_id = :uid
         ORDER BY p.name'
    );
    $stmt->execute([':uid' => $userId]);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) {
        $r['floor'] = (int)$r['floor'];
        $r['needs_floor'] = (bool)$r['needs_floor'];
    }
    return $rows;
}

/**
 * Этажи, которыми пользователь управляет: админ — все,
 * староста/зам своего этажа + выданные права.
 *
 * @return list<int>
 */
function managed_floors(PDO $pdo, array $user): array
{
    if (is_admin($user)) {
        return FLOORS;
    }
    $floors = [];
    $stmt = $pdo->prepare(
        'SELECT DISTINCT floor FROM user_positions
         WHERE user_id = :uid AND position_code IN (:h, :d) AND floor > 0'
    );
    $stmt->execute([':uid' => $user['id'], ':h' => POS_FLOOR_HEAD, ':d' => POS_FLOOR_DEPUTY]);
    foreach ($stmt->fetchAll() as $r) {
        $floors[] = (int)$r['floor'];
    }
    $stmt = $pdo->prepare('SELECT floor FROM user_floor_access WHERE user_id = :uid');
    $stmt->execute([':uid' => $user['id']]);
    foreach ($stmt->fetchAll() as $r) {
        $floors[] = (int)$r['floor'];
    }
    $floors = array_values(array_unique(array_filter($floors, static fn($f) => in_array($f, FLOORS, true))));
    sort($floors);
    return $floors;
}

/** Управление датами и отметками конкретного этажа. */
function can_manage_floor(array $user, array $managed, int $floor): bool
{
    return is_admin($user) || in_array($floor, $managed, true);
}

/** Создание, изменение, удаление мероприятий и участников. */
function can_manage_events(PDO $pdo, array $user): bool
{
    if (is_admin($user)) {
        return true;
    }
    $stmt = $pdo->prepare(
        'SELECT 1 FROM user_positions
         WHERE user_id = :uid AND position_code IN (:c, :e) LIMIT 1'
    );
    $stmt->execute([':uid' => $user['id'], ':c' => POS_CULTURAL, ':e' => POS_EDUCATOR]);
    return (bool)$stmt->fetchColumn();
}

/** Только админ. */
function require_admin(array $user): void
{
    if (!is_admin($user)) {
        throw new PermissionException('Нет прав: нужен админ');
    }
}

/** Право на конкретное действие и этаж; скрытая кнопка не является защитой. */
function require_floor(array $user, array $managed, int $floor): void
{
    if (!can_manage_floor($user, $managed, $floor)) {
        throw new PermissionException('Нет прав на этот этаж');
    }
}

function require_events(PDO $pdo, array $user): void
{
    if (!can_manage_events($pdo, $user)) {
        throw new PermissionException('Нет прав на мероприятия');
    }
}

class PermissionException extends RuntimeException
{
}
