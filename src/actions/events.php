<?php
declare(strict_types=1);

/**
 * Мероприятия: список, участники, создание и изменение.
 * Смотрят все; кнопки изменения — культмасс, воспитатель, админ.
 */

require_once __DIR__ . '/common.php';

function action_events_list(array $ctx, array $query): array
{
    $stmt = db()->query(
        'SELECT e.id, e.title, e.event_date, e.is_offsite,
                (SELECT COUNT(*) FROM event_participants ep WHERE ep.event_id = e.id) AS participants
         FROM events e
         WHERE e.deleted_at IS NULL
         ORDER BY e.event_date DESC, e.id DESC'
    );
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[] = [
            'id' => (int)$r['id'],
            'title' => $r['title'],
            'date' => $r['event_date'],
            'is_offsite' => (bool)$r['is_offsite'],
            'participants' => (int)$r['participants'],
        ];
    }
    return [
        'events' => $out,
        'can_manage' => can_manage_events(db(), $ctx['user']),
    ];
}

function action_event_get(array $ctx, array $query): array
{
    $id = req_int($query, 'id', 1);
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM events WHERE id = :id AND deleted_at IS NULL');
    $stmt->execute([':id' => $id]);
    $e = $stmt->fetch();
    if (!$e) {
        throw new ValidationException('Нет такого мероприятия');
    }

    $stmt = $pdo->prepare(
        'SELECT r.id, r.room, r.last_name, r.first_name, r.patronymic
         FROM event_participants ep
         JOIN residents r ON r.id = ep.resident_id
         WHERE ep.event_id = :id AND r.archived_at IS NULL
         ORDER BY r.room ASC, r.last_name ASC'
    );
    $stmt->execute([':id' => $id]);
    $participants = [];
    foreach ($stmt->fetchAll() as $r) {
        $participants[] = [
            'id' => (int)$r['id'],
            'room' => (int)$r['room'],
            'last_name' => $r['last_name'],
            'first_name' => $r['first_name'],
            'patronymic' => $r['patronymic'],
            'fio' => fio_short($r['last_name'], $r['first_name']),
        ];
    }

    return [
        'event' => [
            'id' => (int)$e['id'],
            'title' => $e['title'],
            'date' => $e['event_date'],
            'is_offsite' => (bool)$e['is_offsite'],
        ],
        'participants' => $participants,
        'can_manage' => can_manage_events($pdo, $ctx['user']),
    ];
}

function action_event_add(array $ctx, array $body): array
{
    $pdo = db();
    require_events($pdo, $ctx['user']);
    $title = req_str($body, 'title', 255);
    $date = req_date_str($body, 'date');
    $isOffsite = opt_bool($body, 'is_offsite') ?? false;

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        $stmt = $pdo->prepare(
            'INSERT INTO events (title, event_date, is_offsite, created_by) VALUES (:t, :d, :o, :u)'
        );
        $stmt->execute([':t' => $title, ':d' => $date, ':o' => $isOffsite ? 1 : 0, ':u' => $ctx['user']['id']]);
        $id = (int)$pdo->lastInsertId();
        audit($pdo, $ctx['user']['id'], 'event_add', 'event', $id, null, [
            'title' => $title, 'date' => $date, 'is_offsite' => $isOffsite,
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

function action_event_update(array $ctx, array $body): array
{
    $pdo = db();
    require_events($pdo, $ctx['user']);
    $id = req_int($body, 'id', 1);

    $stmt = $pdo->prepare('SELECT * FROM events WHERE id = :id AND deleted_at IS NULL');
    $stmt->execute([':id' => $id]);
    $e = $stmt->fetch();
    if (!$e) {
        throw new ValidationException('Нет такого мероприятия');
    }

    $title = opt_str($body, 'title', 255) ?? $e['title'];
    $date = isset($body['date']) && $body['date'] !== null && $body['date'] !== ''
        ? req_date_str($body, 'date')
        : $e['event_date'];
    $isOffsite = opt_bool($body, 'is_offsite');
    if ($isOffsite === null) {
        $isOffsite = (bool)$e['is_offsite'];
    }

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        $stmt = $pdo->prepare('UPDATE events SET title = :t, event_date = :d, is_offsite = :o WHERE id = :id');
        $stmt->execute([':t' => $title, ':d' => $date, ':o' => $isOffsite ? 1 : 0, ':id' => $id]);
        audit($pdo, $ctx['user']['id'], 'event_update', 'event', $id, [
            'title' => $e['title'], 'date' => $e['event_date'], 'is_offsite' => (bool)$e['is_offsite'],
        ], ['title' => $title, 'date' => $date, 'is_offsite' => $isOffsite]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['id' => $id];
}

function action_event_delete(array $ctx, array $body): array
{
    $pdo = db();
    require_events($pdo, $ctx['user']);
    $id = req_int($body, 'id', 1);

    $stmt = $pdo->prepare('SELECT * FROM events WHERE id = :id AND deleted_at IS NULL');
    $stmt->execute([':id' => $id]);
    $e = $stmt->fetch();
    if (!$e) {
        throw new ValidationException('Нет такого мероприятия');
    }

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        $stmt = $pdo->prepare('UPDATE events SET deleted_at = :now WHERE id = :id');
        $stmt->execute([':now' => app_now(), ':id' => $id]);
        audit($pdo, $ctx['user']['id'], 'event_delete', 'event', $id, [
            'title' => $e['title'], 'date' => $e['event_date'],
        ], ['deleted' => true]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['id' => $id];
}

function action_event_add_participant(array $ctx, array $body): array
{
    $pdo = db();
    require_events($pdo, $ctx['user']);
    $eventId = req_int($body, 'event_id', 1);
    $residentId = req_int($body, 'resident_id', 1);

    $stmt = $pdo->prepare('SELECT id FROM events WHERE id = :id AND deleted_at IS NULL');
    $stmt->execute([':id' => $eventId]);
    if (!$stmt->fetch()) {
        throw new ValidationException('Нет такого мероприятия');
    }
    $stmt = $pdo->prepare('SELECT id FROM residents WHERE id = :id AND archived_at IS NULL');
    $stmt->execute([':id' => $residentId]);
    if (!$stmt->fetch()) {
        throw new ValidationException('Нет такого жильца');
    }

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO event_participants (event_id, resident_id) VALUES (:e, :r)'
            );
            $stmt->execute([':e' => $eventId, ':r' => $residentId]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new ConflictException('Этот жилец уже добавлен');
            }
            throw $e;
        }
        audit($pdo, $ctx['user']['id'], 'event_add_participant', 'event', $eventId, null, [
            'resident_id' => $residentId,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['event_id' => $eventId, 'resident_id' => $residentId];
}

function action_event_remove_participant(array $ctx, array $body): array
{
    $pdo = db();
    require_events($pdo, $ctx['user']);
    $eventId = req_int($body, 'event_id', 1);
    $residentId = req_int($body, 'resident_id', 1);

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        $stmt = $pdo->prepare(
            'DELETE FROM event_participants WHERE event_id = :e AND resident_id = :r'
        );
        $stmt->execute([':e' => $eventId, ':r' => $residentId]);
        if ($stmt->rowCount() === 0) {
            throw new ConflictException('Такого участника нет');
        }
        audit($pdo, $ctx['user']['id'], 'event_remove_participant', 'event', $eventId, [
            'resident_id' => $residentId,
        ], null);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['event_id' => $eventId, 'resident_id' => $residentId];
}
