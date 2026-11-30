<?php
declare(strict_types=1);

/**
 * Админ-панель: пользователи, должности, права, жильцы, архив, журнал.
 */

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/relocation.php';

/** Последнего активного админа нельзя удалить или лишить прав. */
function assert_not_last_admin(PDO $pdo, int $userId): void
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM users WHERE is_admin = 1 AND archived_at IS NULL AND id != :id'
    );
    $stmt->execute([':id' => $userId]);
    if ((int)$stmt->fetchColumn() === 0) {
        throw new ConflictException('Нельзя лишить прав последнего админа');
    }
}

// ---------------------------------------------------------------------------
// Пользователи
// ---------------------------------------------------------------------------

function action_admin_users(array $ctx, array $query): array
{
    require_admin($ctx['user']);
    $stmt = db()->query(
        'SELECT id, tg_id, last_name, first_name, is_admin, archived_at
         FROM users
         ORDER BY (archived_at IS NOT NULL), last_name, first_name'
    );
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[] = [
            'id' => (int)$r['id'],
            'tg_id' => (int)$r['tg_id'],
            'last_name' => $r['last_name'],
            'first_name' => $r['first_name'],
            'fio' => fio_short($r['last_name'], $r['first_name']),
            'is_admin' => (bool)$r['is_admin'],
            'archived_at' => $r['archived_at'],
        ];
    }
    return ['users' => $out];
}

function action_admin_user_add(array $ctx, array $body): array
{
    require_admin($ctx['user']);
    $tgId = req_int($body, 'tg_id', 1);
    $lastName = req_str($body, 'last_name', 100);
    $firstName = req_str($body, 'first_name', 100);
    $isAdmin = opt_bool($body, 'is_admin') ?? false;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO users (tg_id, last_name, first_name, is_admin) VALUES (:t, :l, :f, :a)'
            );
            $stmt->execute([':t' => $tgId, ':l' => $lastName, ':f' => $firstName, ':a' => $isAdmin ? 1 : 0]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new ConflictException('Пользователь с таким Telegram ID уже есть');
            }
            throw $e;
        }
        $id = (int)$pdo->lastInsertId();
        audit($pdo, $ctx['user']['id'], 'user_add', 'user', $id, null, [
            'tg_id' => $tgId, 'last_name' => $lastName, 'first_name' => $firstName, 'is_admin' => $isAdmin,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['id' => $id];
}

function action_admin_user_update(array $ctx, array $body): array
{
    require_admin($ctx['user']);
    $id = req_int($body, 'id', 1);
    $pdo = db();

    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $u = $stmt->fetch();
    if (!$u) {
        throw new ValidationException('Нет такого пользователя');
    }

    $lastName = opt_str($body, 'last_name', 100) ?? $u['last_name'];
    $firstName = opt_str($body, 'first_name', 100) ?? $u['first_name'];
    $isAdmin = opt_bool($body, 'is_admin');
    if ($isAdmin === null) {
        $isAdmin = (bool)$u['is_admin'];
    }

    if ($u['archived_at'] === null && (bool)$u['is_admin'] && !$isAdmin) {
        assert_not_last_admin($pdo, $id);
    }

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        $stmt = $pdo->prepare('UPDATE users SET last_name = :l, first_name = :f, is_admin = :a WHERE id = :id');
        $stmt->execute([':l' => $lastName, ':f' => $firstName, ':a' => $isAdmin ? 1 : 0, ':id' => $id]);
        audit($pdo, $ctx['user']['id'], 'user_update', 'user', $id, [
            'last_name' => $u['last_name'], 'first_name' => $u['first_name'], 'is_admin' => (bool)$u['is_admin'],
        ], ['last_name' => $lastName, 'first_name' => $firstName, 'is_admin' => $isAdmin]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['id' => $id];
}

function action_admin_user_archive(array $ctx, array $body): array
{
    require_admin($ctx['user']);
    $id = req_int($body, 'id', 1);
    $pdo = db();

    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $u = $stmt->fetch();
    if (!$u || $u['archived_at'] !== null) {
        throw new ValidationException('Нет такого пользователя');
    }
    if ((bool)$u['is_admin']) {
        assert_not_last_admin($pdo, $id);
    }

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        $stmt = $pdo->prepare('UPDATE users SET archived_at = :now WHERE id = :id');
        $stmt->execute([':now' => app_now(), ':id' => $id]);
        audit($pdo, $ctx['user']['id'], 'user_archive', 'user', $id, null, ['archived' => true]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['id' => $id];
}

function action_admin_user_restore(array $ctx, array $body): array
{
    require_admin($ctx['user']);
    $id = req_int($body, 'id', 1);
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id AND archived_at IS NOT NULL');
    $stmt->execute([':id' => $id]);
    $u = $stmt->fetch();
    if (!$u) {
        throw new ValidationException('Нет такого пользователя в архиве');
    }

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        $stmt = $pdo->prepare('UPDATE users SET archived_at = NULL WHERE id = :id');
        $stmt->execute([':id' => $id]);
        audit($pdo, $ctx['user']['id'], 'user_restore', 'user', $id, null, ['archived' => false]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['id' => $id];
}

// ---------------------------------------------------------------------------
// Должности
// ---------------------------------------------------------------------------

function action_admin_positions(array $ctx, array $query): array
{
    require_admin($ctx['user']);
    $pdo = db();
    $positions = [];
    foreach ($pdo->query('SELECT code, name, needs_floor FROM positions ORDER BY name')->fetchAll() as $r) {
        $positions[] = [
            'code' => $r['code'],
            'name' => $r['name'],
            'needs_floor' => (bool)$r['needs_floor'],
        ];
    }
    $assigned = [];
    foreach ($pdo->query(
        'SELECT up.user_id, up.position_code, up.floor, u.last_name, u.first_name
         FROM user_positions up
         JOIN users u ON u.id = up.user_id
         WHERE u.archived_at IS NULL
         ORDER BY u.last_name, u.first_name'
    )->fetchAll() as $r) {
        $assigned[] = [
            'user_id' => (int)$r['user_id'],
            'position_code' => $r['position_code'],
            'floor' => (int)$r['floor'],
            'user' => fio_short($r['last_name'], $r['first_name']),
        ];
    }
    return ['positions' => $positions, 'assigned' => $assigned];
}

/** Назначить и снять статусы: полный список статусов пользователя. */
function action_admin_positions_set(array $ctx, array $body): array
{
    require_admin($ctx['user']);
    $userId = req_int($body, 'user_id', 1);
    $list = $body['positions'] ?? null;
    if (!is_array($list)) {
        throw new ValidationException('Не передан список статусов');
    }
    $pdo = db();

    $valid = [];
    foreach ($pdo->query('SELECT code, needs_floor FROM positions')->fetchAll() as $r) {
        $valid[$r['code']] = (bool)$r['needs_floor'];
    }

    $rows = [];
    foreach ($list as $item) {
        if (!is_array($item) || !isset($item['code'])) {
            throw new ValidationException('Некорректный статус');
        }
        $code = (string)$item['code'];
        if (!isset($valid[$code])) {
            throw new ValidationException("Нет статуса $code");
        }
        $floor = 0;
        if ($valid[$code]) {
            $floor = req_int($item, 'floor', 2, 5);
        }
        $rows[] = [$code, $floor];
    }

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        $stmt = $pdo->prepare('SELECT * FROM user_positions WHERE user_id = :u');
        $stmt->execute([':u' => $userId]);
        $before = $stmt->fetchAll();

        $stmt = $pdo->prepare('DELETE FROM user_positions WHERE user_id = :u');
        $stmt->execute([':u' => $userId]);
        $stmt = $pdo->prepare(
            'INSERT INTO user_positions (user_id, position_code, floor) VALUES (:u, :c, :f)'
        );
        foreach ($rows as [$code, $floor]) {
            $stmt->execute([':u' => $userId, ':c' => $code, ':f' => $floor]);
        }
        audit($pdo, $ctx['user']['id'], 'positions_set', 'user', $userId, ['positions' => $before], [
            'positions' => $rows,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['user_id' => $userId, 'count' => count($rows)];
}

// ---------------------------------------------------------------------------
// Права на этажи
// ---------------------------------------------------------------------------

function action_admin_floor_access(array $ctx, array $query): array
{
    require_admin($ctx['user']);
    $rows = db()->query(
        'SELECT a.id, a.user_id, a.floor, a.granted_at,
                u.last_name, u.first_name,
                g.last_name AS granter_last, g.first_name AS granter_first
         FROM user_floor_access a
         JOIN users u ON u.id = a.user_id
         LEFT JOIN users g ON g.id = a.granted_by
         ORDER BY u.last_name, u.first_name, a.floor'
    )->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id' => (int)$r['id'],
            'user_id' => (int)$r['user_id'],
            'floor' => (int)$r['floor'],
            'user' => fio_short($r['last_name'], $r['first_name']),
            'granted_by' => $r['granter_last'] !== null ? fio_short($r['granter_last'], $r['granter_first']) : null,
            'granted_at' => $r['granted_at'],
        ];
    }
    return ['access' => $out];
}

/** Выдать и забрать управление дополнительными этажами: полный список этажей. */
function action_admin_floor_access_set(array $ctx, array $body): array
{
    require_admin($ctx['user']);
    $userId = req_int($body, 'user_id', 1);
    $floors = $body['floors'] ?? null;
    if (!is_array($floors)) {
        throw new ValidationException('Не передан список этажей');
    }
    $list = [];
    foreach ($floors as $f) {
        $n = (int)$f;
        if (!in_array($n, FLOORS, true)) {
            throw new ValidationException('Нет такого этажа');
        }
        $list[] = $n;
    }
    $list = array_values(array_unique($list));

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        $stmt = $pdo->prepare('DELETE FROM user_floor_access WHERE user_id = :u');
        $stmt->execute([':u' => $userId]);
        $stmt = $pdo->prepare(
            'INSERT INTO user_floor_access (user_id, floor, granted_by) VALUES (:u, :f, :g)'
        );
        foreach ($list as $f) {
            $stmt->execute([':u' => $userId, ':f' => $f, ':g' => $ctx['user']['id']]);
        }
        audit($pdo, $ctx['user']['id'], 'floor_access_set', 'user', $userId, null, ['floors' => $list]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['user_id' => $userId, 'floors' => $list];
}

// ---------------------------------------------------------------------------
// Жильцы
// ---------------------------------------------------------------------------

function action_admin_residents(array $ctx, array $query): array
{
    require_admin($ctx['user']);
    $rows = db()->query(
        'SELECT id, room, last_name, first_name, patronymic, archived_at
         FROM residents
         ORDER BY (archived_at IS NOT NULL), room, last_name'
    )->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id' => (int)$r['id'],
            'room' => (int)$r['room'],
            'last_name' => $r['last_name'],
            'first_name' => $r['first_name'],
            'patronymic' => $r['patronymic'],
            'fio' => fio_short($r['last_name'], $r['first_name']),
            'archived_at' => $r['archived_at'],
        ];
    }
    return ['residents' => $out];
}

function action_admin_resident_add(array $ctx, array $body): array
{
    require_admin($ctx['user']);
    $pdo = db();
    $room = room_from_string((string)req_int($body, 'room', 100, 599));
    $lastName = req_str($body, 'last_name', 100);
    $firstName = req_str($body, 'first_name', 100);
    $patronymic = opt_str($body, 'patronymic', 100);
    $today = app_today();

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        $stmt = $pdo->prepare(
            'INSERT INTO residents (room, last_name, first_name, patronymic) VALUES (:r, :l, :f, :p)'
        );
        $stmt->execute([':r' => $room, ':l' => $lastName, ':f' => $firstName, ':p' => $patronymic]);
        $residentId = (int)$pdo->lastInsertId();

        // Новый жилец: белые квадраты на датах до дня добавления
        $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));
        $stmt = $pdo->prepare(
            'INSERT INTO stays (resident_id, floor, started_on, white_until, carried)
             VALUES (:r, :f, :s, :w, 0)'
        );
        $stmt->execute([
            ':r' => $residentId,
            ':f' => room_floor($room),
            ':s' => $today,
            ':w' => $yesterday,
        ]);
        $stayId = (int)$pdo->lastInsertId();

        audit($pdo, $ctx['user']['id'], 'resident_add', 'resident', $residentId, null, [
            'room' => $room, 'last_name' => $lastName, 'first_name' => $firstName,
            'patronymic' => $patronymic, 'stay_id' => $stayId,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['id' => $residentId, 'stay_id' => $stayId];
}

function action_admin_resident_update(array $ctx, array $body): array
{
    require_admin($ctx['user']);
    $pdo = db();
    $id = req_int($body, 'id', 1);

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id FROM residents WHERE id = :id AND archived_at IS NULL FOR UPDATE');
        $stmt->execute([':id' => $id]);
        if (!$stmt->fetch()) {
            throw new ValidationException('Нет такого жильца');
        }

        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }

        $resident = resident_row($pdo, $id);
        $lastName = opt_str($body, 'last_name', 100) ?? $resident['last_name'];
        $firstName = opt_str($body, 'first_name', 100) ?? $resident['first_name'];
        $patronymic = array_key_exists('patronymic', $body)
            ? opt_str($body, 'patronymic', 100)
            : $resident['patronymic'];

        $newRoom = isset($body['room']) && $body['room'] !== null && $body['room'] !== ''
            ? room_from_string((string)req_int($body, 'room', 100, 599))
            : (int)$resident['room'];

        $stmt = $pdo->prepare(
            'UPDATE residents SET last_name = :l, first_name = :f, patronymic = :p WHERE id = :id'
        );
        $stmt->execute([':l' => $lastName, ':f' => $firstName, ':p' => $patronymic, ':id' => $id]);

        $relocated = false;
        if ($newRoom !== (int)$resident['room']) {
            $stay = active_stay($pdo, $id);
            if ($stay) {
                // relocation_core: внутри этажа — только комната, иначе переселение с переносом
                $result = relocation_core($pdo, $resident, $stay, $newRoom, (int)$ctx['user']['id'], app_today());
                $relocated = !$result['same_floor'];
            } else {
                $stmt = $pdo->prepare('UPDATE residents SET room = :room WHERE id = :id');
                $stmt->execute([':room' => $newRoom, ':id' => $id]);
            }
        }

        audit($pdo, $ctx['user']['id'], 'resident_update', 'resident', $id, [
            'room' => $resident['room'], 'last_name' => $resident['last_name'],
            'first_name' => $resident['first_name'], 'patronymic' => $resident['patronymic'],
        ], [
            'room' => $newRoom, 'last_name' => $lastName,
            'first_name' => $firstName, 'patronymic' => $patronymic,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['id' => $id, 'room' => $newRoom, 'relocated' => $relocated];
}

function action_admin_resident_archive(array $ctx, array $body): array
{
    require_admin($ctx['user']);
    $id = req_int($body, 'id', 1);
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM residents WHERE id = :id AND archived_at IS NULL');
    $stmt->execute([':id' => $id]);
    $r = $stmt->fetch();
    if (!$r) {
        throw new ValidationException('Нет такого жильца');
    }

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        $stmt = $pdo->prepare('UPDATE residents SET archived_at = :now WHERE id = :id');
        $stmt->execute([':now' => app_now(), ':id' => $id]);
        audit($pdo, $ctx['user']['id'], 'resident_archive', 'resident', $id, [
            'room' => (int)$r['room'], 'last_name' => $r['last_name'],
        ], ['archived' => true]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['id' => $id];
}

/**
 * Восстановление работает как заселение с переносом:
 * N и оранжевые сохраняются.
 */
function action_admin_resident_restore(array $ctx, array $body): array
{
    require_admin($ctx['user']);
    $id = req_int($body, 'id', 1);
    $pdo = db();
    $today = app_today();

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id FROM residents WHERE id = :id AND archived_at IS NOT NULL FOR UPDATE');
        $stmt->execute([':id' => $id]);
        if (!$stmt->fetch()) {
            throw new ValidationException('Нет такого жильца в архиве');
        }

        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }

        $resident = resident_row($pdo, $id);
        $stay = active_stay($pdo, $id);
        if ($stay) {
            relocation_core($pdo, $resident, $stay, (int)$resident['room'], (int)$ctx['user']['id'], $today);
        } else {
            // Проживание уже закрыто: просто заселение заново
            $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));
            $stmt = $pdo->prepare(
                'INSERT INTO stays (resident_id, floor, started_on, white_until, carried)
                 VALUES (:r, :f, :s, :w, 0)'
            );
            $stmt->execute([
                ':r' => $id,
                ':f' => room_floor((int)$resident['room']),
                ':s' => $today,
                ':w' => $yesterday,
            ]);
        }
        $stmt = $pdo->prepare('UPDATE residents SET archived_at = NULL WHERE id = :id');
        $stmt->execute([':id' => $id]);
        audit($pdo, $ctx['user']['id'], 'resident_restore', 'resident', $id, [
            'archived' => true,
        ], ['archived' => false]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['id' => $id];
}

// ---------------------------------------------------------------------------
// Архив и журнал
// ---------------------------------------------------------------------------

function action_admin_archive(array $ctx, array $query): array
{
    require_admin($ctx['user']);
    $pdo = db();
    $users = [];
    foreach ($pdo->query(
        'SELECT id, tg_id, last_name, first_name, is_admin, archived_at
         FROM users WHERE archived_at IS NOT NULL ORDER BY last_name, first_name'
    )->fetchAll() as $r) {
        $users[] = [
            'id' => (int)$r['id'],
            'tg_id' => (int)$r['tg_id'],
            'last_name' => $r['last_name'],
            'first_name' => $r['first_name'],
            'fio' => fio_short($r['last_name'], $r['first_name']),
            'is_admin' => (bool)$r['is_admin'],
            'archived_at' => $r['archived_at'],
        ];
    }
    $residents = [];
    foreach ($pdo->query(
        'SELECT id, room, last_name, first_name, patronymic, archived_at
         FROM residents WHERE archived_at IS NOT NULL ORDER BY room, last_name'
    )->fetchAll() as $r) {
        $residents[] = [
            'id' => (int)$r['id'],
            'room' => (int)$r['room'],
            'last_name' => $r['last_name'],
            'first_name' => $r['first_name'],
            'patronymic' => $r['patronymic'],
            'fio' => fio_short($r['last_name'], $r['first_name']),
            'archived_at' => $r['archived_at'],
        ];
    }
    return ['users' => $users, 'residents' => $residents];
}

function action_admin_audit(array $ctx, array $query): array
{
    require_admin($ctx['user']);
    $where = [];
    $params = [];

    if (!empty($query['date_from'])) {
        $where[] = 'a.created_at >= :from';
        $params[':from'] = req_date_str($query, 'date_from') . ' 00:00:00';
    }
    if (!empty($query['date_to'])) {
        $where[] = 'a.created_at <= :to';
        $params[':to'] = req_date_str($query, 'date_to') . ' 23:59:59';
    }
    if (!empty($query['user_id'])) {
        $where[] = 'a.user_id = :uid';
        $params[':uid'] = req_int($query, 'user_id', 1);
    }
    if (!empty($query['action'])) {
        $where[] = 'a.action = :action';
        $params[':action'] = req_str($query, 'action', 64);
    }

    $sql = 'SELECT a.id, a.action, a.entity, a.entity_id, a.data_before, a.data_after, a.created_at,
                   u.last_name, u.first_name
            FROM audit_log a
            LEFT JOIN users u ON u.id = a.user_id';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY a.id DESC LIMIT 300';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[] = [
            'id' => (int)$r['id'],
            'action' => $r['action'],
            'entity' => $r['entity'],
            'entity_id' => $r['entity_id'] !== null ? (int)$r['entity_id'] : null,
            'data_before' => $r['data_before'] !== null ? json_decode($r['data_before'], true) : null,
            'data_after' => $r['data_after'] !== null ? json_decode($r['data_after'], true) : null,
            'created_at' => $r['created_at'],
            'user' => $r['last_name'] !== null ? fio_short($r['last_name'], $r['first_name']) : null,
        ];
    }
    return ['log' => $out];
}
