<?php
declare(strict_types=1);

/**
 * Переселение (делает админ).
 *
 * N — сколько половинок отработано: обычные отметки вне белого отрезка,
 * оранжевые квадраты и ранее перенесённые. Обязательные не считаются.
 * L — последняя добавленная дата нового этажа на момент переезда.
 * Свободные половинки остаются на жильце (баланс не зависит от проживания),
 * переносить их не нужно.
 */

require_once __DIR__ . '/common.php';

/**
 * Данные проживания для расчёта (даты этажа, отметки, оранжевые).
 *
 * @return array{0: array, 1: array, 2: array}
 */
function stay_layout_input(PDO $pdo, array $stay): array
{
    $dates = floor_dates($pdo, (int)$stay['floor']);
    $layoutDates = array_map(
        static fn($d) => ['id' => $d['id'], 'date' => $d['date'], 'is_mandatory' => $d['is_mandatory']],
        $dates
    );
    $att = stay_attendance($pdo, (int)$stay['id']);
    return [$layoutDates, $att['marks'], $att['oranges']];
}

/**
 * Счётчики для экрана подтверждения: N и текущий баланс половинок.
 */
function relocation_preview_data(PDO $pdo, array $resident, array $stay, int $newRoom, string $today): array
{
    [$dates, $marks, $oranges] = stay_layout_input($pdo, $stay);
    $n = relocation_n($stay, $dates, $marks, $oranges, $today);

    $newFloor = room_floor($newRoom);
    $sameFloor = $newFloor === (int)$stay['floor'];

    return [
        'resident_id' => (int)$resident['id'],
        'room' => (int)$resident['room'],
        'new_room' => $newRoom,
        'floor' => (int)$stay['floor'],
        'new_floor' => $newFloor,
        'same_floor' => $sameFloor,
        'n' => $n,
        'balance' => resident_balance($pdo, (int)$resident['id']),
    ];
}

function action_relocation_preview(array $ctx, array $body): array
{
    require_admin($ctx['user']);
    $pdo = db();
    $residentId = req_int($body, 'resident_id', 1);
    $newRoom = room_from_string((string)req_int($body, 'room', 100, 599));

    $resident = resident_row($pdo, $residentId);
    if ($resident['archived_at'] !== null) {
        throw new ValidationException('Жилец в архиве');
    }
    $stay = active_stay($pdo, $residentId);
    if (!$stay) {
        throw new ValidationException('У жильца нет активного проживания');
    }

    return relocation_preview_data($pdo, $resident, $stay, $newRoom, app_today());
}

/**
 * Ядро переселения в открытой транзакции (строка жильца уже закрыта FOR UPDATE).
 * Внутри того же этажа меняется только комната.
 *
 * @return array{n:int, same_floor:bool, white_until:?string, stay_id:int}
 */
function relocation_core(
    PDO $pdo,
    array $resident,
    array $stay,
    int $newRoom,
    int $userId,
    string $today
): array {
    $residentId = (int)$resident['id'];
    $newFloor = room_floor($newRoom);

    // Внутри того же этажа меняется только комната
    if ($newFloor === (int)$stay['floor']) {
        $stmt = $pdo->prepare('UPDATE residents SET room = :room WHERE id = :id');
        $stmt->execute([':room' => $newRoom, ':id' => $residentId]);
        audit($pdo, $userId, 'room_change', 'resident', $residentId, ['room' => (int)$resident['room']], ['room' => $newRoom]);
        return [
            'n' => 0,
            'same_floor' => true,
            'white_until' => null,
            'stay_id' => (int)$stay['id'],
        ];
    }

    [$dates, $marks, $oranges] = stay_layout_input($pdo, $stay);
    $n = relocation_n($stay, $dates, $marks, $oranges, $today);

    // L — последняя добавленная дата нового этажа, даже если она в будущем
    $stmt = $pdo->prepare(
        'SELECT duty_date FROM duty_dates
         WHERE floor = :f AND cancelled_at IS NULL
         ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([':f' => $newFloor]);
    $lastAdded = $stmt->fetchColumn();
    $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));
    $whiteUntil = $lastAdded !== false
        ? ($lastAdded > $yesterday ? $lastAdded : $yesterday)
        : $yesterday;

    // Закрыть старое проживание
    $stmt = $pdo->prepare('UPDATE stays SET ended_at = :now, moved_by = :u WHERE id = :id');
    $stmt->execute([':now' => app_now(), ':u' => $userId, ':id' => (int)$stay['id']]);

    // Создать новое: N входит в carried. Потраченные оранжевые уже в N,
    // свободные половинки остаются на жильце — переносить нечего.
    $stmt = $pdo->prepare(
        'INSERT INTO stays (resident_id, floor, started_on, white_until, carried, moved_by)
         VALUES (:r, :f, :s, :w, :c, :u)'
    );
    $stmt->execute([
        ':r' => $residentId,
        ':f' => $newFloor,
        ':s' => $today,
        ':w' => $whiteUntil,
        ':c' => $n,
        ':u' => $userId,
    ]);
    $newStayId = (int)$pdo->lastInsertId();

    // Новая комната
    $stmt = $pdo->prepare('UPDATE residents SET room = :room WHERE id = :id');
    $stmt->execute([':room' => $newRoom, ':id' => $residentId]);

    audit($pdo, $userId, 'relocation', 'resident', $residentId, [
        'stay_id' => (int)$stay['id'], 'floor' => (int)$stay['floor'], 'room' => (int)$resident['room'],
    ], [
        'stay_id' => $newStayId, 'floor' => $newFloor, 'room' => $newRoom,
        'n' => $n, 'white_until' => $whiteUntil,
    ]);

    return [
        'n' => $n,
        'same_floor' => false,
        'white_until' => $whiteUntil,
        'stay_id' => $newStayId,
    ];
}

/**
 * Переселение одной транзакцией: посчитать N, закрыть старое проживание,
 * создать новое. Баланс половинок не трогается.
 */
function action_relocation_do(array $ctx, array $body): array
{
    require_admin($ctx['user']);
    $pdo = db();
    $residentId = req_int($body, 'resident_id', 1);
    $newRoom = room_from_string((string)req_int($body, 'room', 100, 599));
    $requestId = req_request_id($body);
    $today = app_today();
    $userId = $ctx['user']['id'];

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id FROM residents WHERE id = :id AND archived_at IS NULL FOR UPDATE');
        $stmt->execute([':id' => $residentId]);
        if (!$stmt->fetch()) {
            throw new ValidationException('Нет такого жильца');
        }

        if (!request_claim($pdo, $requestId, $userId)) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }

        $resident = resident_row($pdo, $residentId);
        $stay = active_stay($pdo, $residentId);
        if (!$stay) {
            throw new ValidationException('У жильца нет активного проживания');
        }

        $result = relocation_core($pdo, $resident, $stay, $newRoom, $userId, $today);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'resident_id' => $residentId,
        'new_room' => $newRoom,
        'same_floor' => $result['same_floor'],
        'n' => $result['n'],
        'white_until' => $result['white_until'],
    ];
}

/** История переселений: закрытые проживания с указанием, кто переселял. */
function action_relocation_history(array $ctx, array $query): array
{
    require_admin($ctx['user']);
    $stmt = db()->query(
        'SELECT s.id, s.resident_id, s.floor, s.started_on, s.ended_at, s.white_until, s.carried,
                r.room, r.last_name, r.first_name,
                u.last_name AS moved_last, u.first_name AS moved_first
         FROM stays s
         JOIN residents r ON r.id = s.resident_id
         LEFT JOIN users u ON u.id = s.moved_by
         WHERE s.ended_at IS NOT NULL
         ORDER BY s.ended_at DESC
         LIMIT 200'
    );
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[] = [
            'stay_id' => (int)$r['id'],
            'resident_id' => (int)$r['resident_id'],
            'resident' => fio_short($r['last_name'], $r['first_name']),
            'room' => (int)$r['room'],
            'floor' => (int)$r['floor'],
            'started_on' => $r['started_on'],
            'ended_at' => $r['ended_at'],
            'carried' => (int)$r['carried'],
            'moved_by' => $r['moved_last'] !== null ? fio_short($r['moved_last'], $r['moved_first']) : null,
        ];
    }
    return ['history' => $out];
}
