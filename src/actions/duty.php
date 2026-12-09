<?php
declare(strict_types=1);

/**
 * Четырёхчасовые: таблица этажа, даты, отметки.
 */

require_once __DIR__ . '/common.php';

function action_floor_table(array $ctx, array $query): array
{
    $floor = req_int($query, 'floor', 2, 5);
    $today = app_today();
    $data = floor_table_data(db(), $floor, $today);

    // Число отметок и оранжевых на каждую дату — для предупреждения при отмене/переносе.
    // Только активные проживания: закрытые не удаляются и не возвращаются.
    $counts = [];
    if ($data['residents']) {
        $stayIds = array_map(static fn($r) => $r['stay']['id'], $data['residents']);
        $in = implode(',', array_fill(0, count($stayIds), '?'));
        $stmt = db()->prepare(
            "SELECT duty_date_id, kind, COUNT(*) AS c FROM attendance
             WHERE stay_id IN ($in) GROUP BY duty_date_id, kind"
        );
        $stmt->execute($stayIds);
        foreach ($stmt->fetchAll() as $row) {
            $key = $row['kind'] === 'debit' ? 'orange' : 'mark';
            $counts[(int)$row['duty_date_id']][$key] = (int)$row['c'];
        }
    }
    foreach ($data['dates'] as &$d) {
        $d['mark_count'] = $counts[$d['id']]['mark'] ?? 0;
        $d['orange_count'] = $counts[$d['id']]['orange'] ?? 0;
    }
    unset($d);

    return [
        'today' => $today,
        'floor' => $floor,
        'dates' => $data['dates'],
        'residents' => $data['residents'],
    ];
}

function action_date_info(array $ctx, array $query): array
{
    $id = req_int($query, 'id', 1);
    $row = db()->prepare('SELECT * FROM duty_dates WHERE id = :id');
    $row->execute([':id' => $id]);
    $d = $row->fetch();
    if (!$d) {
        throw new ValidationException('Нет такой даты');
    }
    require_floor($ctx['user'], $ctx['managed'], (int)$d['floor']);

    $stmt = db()->prepare(
        "SELECT a.kind, COUNT(*) AS c
         FROM attendance a
         JOIN stays s ON s.id = a.stay_id AND s.ended_at IS NULL
         WHERE a.duty_date_id = :id
         GROUP BY a.kind"
    );
    $stmt->execute([':id' => $id]);
    $markCount = 0;
    $orangeCount = 0;
    foreach ($stmt->fetchAll() as $row) {
        if ($row['kind'] === 'debit') {
            $orangeCount = (int)$row['c'];
        } else {
            $markCount = (int)$row['c'];
        }
    }

    return [
        'id' => (int)$d['id'],
        'floor' => (int)$d['floor'],
        'date' => $d['duty_date'],
        'is_mandatory' => (bool)$d['is_mandatory'],
        'cancelled_at' => $d['cancelled_at'],
        'mark_count' => $markCount,
        'orange_count' => $orangeCount,
    ];
}

function action_add_date(array $ctx, array $body): array
{
    $floor = req_int($body, 'floor', 2, 5);
    require_floor($ctx['user'], $ctx['managed'], $floor);
    $date = req_date_str($body, 'date');
    $isMandatory = opt_bool($body, 'is_mandatory') ?? false;
    $requestId = req_request_id($body);

    $today = app_today();
    if ($isMandatory && $date < $today) {
        throw new ValidationException('Прошедшую дату нельзя сделать обязательной');
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, $requestId, $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO duty_dates (floor, duty_date, is_mandatory, created_by)
                 VALUES (:f, :d, :m, :u)'
            );
            $stmt->execute([
                ':f' => $floor,
                ':d' => $date,
                ':m' => $isMandatory ? 1 : 0,
                ':u' => $ctx['user']['id'],
            ]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new ConflictException('На этот день на этаже уже есть дата');
            }
            throw $e;
        }
        $id = (int)$pdo->lastInsertId();
        audit($pdo, $ctx['user']['id'], 'add_date', 'duty_date', $id, null, [
            'floor' => $floor, 'date' => $date, 'is_mandatory' => $isMandatory,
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

/**
 * Удаление отметок и оранжевых квадратов даты (отмена даты или перенос
 * в будущее). Только активные проживания: отметки и оранжевые закрытых
 * проживаний (после переселения) не трогаются, половинки с них на баланс
 * не возвращаются — их история лежит в JSON-файле переселения.
 * Оранжевые активных проживаний возвращаются на баланс (date_return).
 *
 * @return array{marks_deleted:int, oranges_deleted:int}
 */
function clear_date_attendance(PDO $pdo, int $dateId, ?int $userId): array
{
    $stmt = $pdo->prepare(
        "SELECT a.id, a.kind, a.debit_unit_id, u.resident_id
         FROM attendance a
         JOIN stays s ON s.id = a.stay_id AND s.ended_at IS NULL
         LEFT JOIN debit_units u ON u.id = a.debit_unit_id
         WHERE a.duty_date_id = :id"
    );
    $stmt->execute([':id' => $dateId]);
    $rows = $stmt->fetchAll();

    // Порядок блокировок как в spend_debit: сначала строки жильцов
    $residentIds = [];
    $attendanceIds = [];
    foreach ($rows as $row) {
        $attendanceIds[] = (int)$row['id'];
        if ($row['resident_id'] !== null) {
            $residentIds[] = (int)$row['resident_id'];
        }
    }
    if ($residentIds) {
        $in = implode(',', array_fill(0, count($residentIds), '?'));
        $pdo->prepare("SELECT id FROM residents WHERE id IN ($in) FOR UPDATE")->execute($residentIds);
    }

    $marksDeleted = 0;
    $orangesDeleted = 0;
    $stmtDate = $pdo->prepare('SELECT duty_date FROM duty_dates WHERE id = :id');
    $stmtDate->execute([':id' => $dateId]);
    $dutyDate = (string)$stmtDate->fetchColumn();

    foreach ($rows as $row) {
        if ($row['kind'] !== 'debit') {
            $marksDeleted++;
            continue;
        }
        $orangesDeleted++;
        $unitId = (int)$row['debit_unit_id'];
        $residentId = (int)$row['resident_id'];
        $pdo->prepare(
            'UPDATE debit_units SET spent_attendance_id = NULL, spent_by = NULL, spent_at = NULL
             WHERE id = :id'
        )->execute([':id' => $unitId]);
        balance_log_add($pdo, $residentId, 'date_return', 1, null, $dutyDate, $userId);
    }

    if ($attendanceIds) {
        $in = implode(',', array_fill(0, count($attendanceIds), '?'));
        $pdo->prepare("DELETE FROM attendance WHERE id IN ($in)")->execute($attendanceIds);
    }

    return ['marks_deleted' => $marksDeleted, 'oranges_deleted' => $orangesDeleted];
}

function action_update_date(array $ctx, array $body): array
{
    $id = req_int($body, 'id', 1);
    $pdo = db();

    $stmt = $pdo->prepare('SELECT * FROM duty_dates WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $d = $stmt->fetch();
    if (!$d || $d['cancelled_at'] !== null) {
        throw new ValidationException('Нет такой даты');
    }
    $floor = (int)$d['floor'];
    require_floor($ctx['user'], $ctx['managed'], $floor);

    $newDate = isset($body['date']) && $body['date'] !== null && $body['date'] !== ''
        ? req_date_str($body, 'date')
        : $d['duty_date'];
    $newMandatory = opt_bool($body, 'is_mandatory');
    if ($newMandatory === null) {
        $newMandatory = (bool)$d['is_mandatory'];
    }
    $confirmed = opt_bool($body, 'confirmed_delete_marks') ?? false;

    $today = app_today();

    // Переход обычная → обязательная: только сегодня/в будущем (по итоговой
    // паре «новая дата, новый флаг») и только без оранжевых на дате.
    // Обязательная → обычная и перенос уже обязательной не ограничиваются.
    $wasMandatory = (bool)$d['is_mandatory'];
    if ($newMandatory && !$wasMandatory) {
        if ($newDate < $today) {
            throw new ValidationException('Прошедшую дату нельзя сделать обязательной');
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM attendance WHERE duty_date_id = :id AND kind = 'debit'");
        $stmt->execute([':id' => $id]);
        if ((int)$stmt->fetchColumn() > 0) {
            throw new ValidationException('На дате есть списанные половинки — сначала снимите их');
        }
    }

    $willClearMarks = $newDate > $today;

    $stmt = $pdo->prepare(
        "SELECT a.kind, COUNT(*) AS c
         FROM attendance a
         JOIN stays s ON s.id = a.stay_id AND s.ended_at IS NULL
         WHERE a.duty_date_id = :id
         GROUP BY a.kind"
    );
    $stmt->execute([':id' => $id]);
    $markCount = 0;
    $orangeCount = 0;
    foreach ($stmt->fetchAll() as $row) {
        if ($row['kind'] === 'debit') {
            $orangeCount = (int)$row['c'];
        } else {
            $markCount = (int)$row['c'];
        }
    }

    if ($willClearMarks && ($markCount > 0 || $orangeCount > 0) && !$confirmed) {
        return [
            'need_confirm_marks' => true,
            'mark_count' => $markCount,
            'orange_count' => $orangeCount,
        ];
    }

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, $requestId = req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        try {
            $stmt = $pdo->prepare('UPDATE duty_dates SET duty_date = :d, is_mandatory = :m WHERE id = :id');
            $stmt->execute([':d' => $newDate, ':m' => $newMandatory ? 1 : 0, ':id' => $id]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new ConflictException('На этот день на этаже уже есть дата');
            }
            throw $e;
        }
        $cleared = ['marks_deleted' => 0, 'oranges_deleted' => 0];
        if ($willClearMarks && ($markCount > 0 || $orangeCount > 0)) {
            $cleared = clear_date_attendance($pdo, $id, $ctx['user']['id']);
        }
        audit($pdo, $ctx['user']['id'], 'update_date', 'duty_date', $id, [
            'date' => $d['duty_date'], 'is_mandatory' => (bool)$d['is_mandatory'],
        ], [
            'date' => $newDate, 'is_mandatory' => $newMandatory,
            'marks_deleted' => $cleared['marks_deleted'],
            'oranges_deleted' => $cleared['oranges_deleted'],
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['id' => $id] + $cleared;
}

function action_cancel_date(array $ctx, array $body): array
{
    $id = req_int($body, 'id', 1);
    $pdo = db();

    $stmt = $pdo->prepare('SELECT * FROM duty_dates WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $d = $stmt->fetch();
    if (!$d || $d['cancelled_at'] !== null) {
        throw new ValidationException('Нет такой даты');
    }
    require_floor($ctx['user'], $ctx['managed'], (int)$d['floor']);

    $stmt = $pdo->prepare(
        "SELECT a.kind, COUNT(*) AS c
         FROM attendance a
         JOIN stays s ON s.id = a.stay_id AND s.ended_at IS NULL
         WHERE a.duty_date_id = :id
         GROUP BY a.kind"
    );
    $stmt->execute([':id' => $id]);
    $markCount = 0;
    $orangeCount = 0;
    foreach ($stmt->fetchAll() as $row) {
        if ($row['kind'] === 'debit') {
            $orangeCount = (int)$row['c'];
        } else {
            $markCount = (int)$row['c'];
        }
    }

    $confirmed = opt_bool($body, 'confirmed_delete_marks') ?? false;
    if (($markCount > 0 || $orangeCount > 0) && !$confirmed) {
        return [
            'need_confirm_marks' => true,
            'mark_count' => $markCount,
            'orange_count' => $orangeCount,
        ];
    }

    $cleared = ['marks_deleted' => 0, 'oranges_deleted' => 0];
    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        $stmt = $pdo->prepare('UPDATE duty_dates SET cancelled_at = :now WHERE id = :id');
        $stmt->execute([':now' => app_now(), ':id' => $id]);
        if ($markCount > 0 || $orangeCount > 0) {
            $cleared = clear_date_attendance($pdo, $id, $ctx['user']['id']);
        }
        audit($pdo, $ctx['user']['id'], 'cancel_date', 'duty_date', $id, [
            'date' => $d['duty_date'], 'is_mandatory' => (bool)$d['is_mandatory'],
        ], [
            'cancelled' => true,
            'marks_deleted' => $cleared['marks_deleted'],
            'oranges_deleted' => $cleared['oranges_deleted'],
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['id' => $id] + $cleared;
}

/**
 * «Засчитать четырёхчасовую?» — за сегодня и за дату любой давности, не за будущую.
 * На оранжевом квадрате сервер отметку отклоняет.
 */
function action_mark(array $ctx, array $body): array
{
    return toggle_mark($ctx, $body, true);
}

/** Снятие отметки тем же нажатием с подтверждением. */
function action_unmark(array $ctx, array $body): array
{
    return toggle_mark($ctx, $body, false);
}

function toggle_mark(array $ctx, array $body, bool $mark): array
{
    $dateId = req_int($body, 'date_id', 1);
    $stayId = req_int($body, 'stay_id', 1);
    $pdo = db();

    $stmt = $pdo->prepare('SELECT * FROM duty_dates WHERE id = :id AND cancelled_at IS NULL');
    $stmt->execute([':id' => $dateId]);
    $d = $stmt->fetch();
    if (!$d) {
        throw new ValidationException('Нет такой даты');
    }
    require_floor($ctx['user'], $ctx['managed'], (int)$d['floor']);

    $stmt = $pdo->prepare(
        'SELECT s.*, r.id AS rid, r.room, r.last_name, r.first_name, r.archived_at
         FROM stays s JOIN residents r ON r.id = s.resident_id
         WHERE s.id = :id AND s.ended_at IS NULL'
    );
    $stmt->execute([':id' => $stayId]);
    $stay = $stmt->fetch();
    if (!$stay || $stay['archived_at'] !== null) {
        throw new ValidationException('Нет такого проживания');
    }
    if ((int)$stay['floor'] !== (int)$d['floor']) {
        throw new ValidationException('Этаж не совпадает');
    }

    $today = app_today();
    if ($mark && $d['duty_date'] > $today) {
        throw new ValidationException('Нельзя отмечать за будущую дату');
    }

    $stmt = $pdo->prepare('SELECT id, kind FROM attendance WHERE stay_id = :s AND duty_date_id = :d');
    $stmt->execute([':s' => $stayId, ':d' => $dateId]);
    $existing = $stmt->fetch();

    if ($mark && $existing) {
        if ($existing['kind'] === 'debit') {
            throw new ConflictException('На эту дату стоит списание — отметка невозможна');
        }
        throw new ConflictException('Отметка уже стоит');
    }
    if (!$mark && !$existing) {
        throw new ConflictException('Отметки нет');
    }
    if (!$mark && $existing && $existing['kind'] === 'debit') {
        throw new ConflictException('Это оранжевый квадрат — снимается через «Снять оранжевую»');
    }

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        if ($mark) {
            $stmt = $pdo->prepare(
                "INSERT INTO attendance (stay_id, duty_date_id, kind, marked_by) VALUES (:s, :d, 'present', :u)"
            );
            $stmt->execute([':s' => $stayId, ':d' => $dateId, ':u' => $ctx['user']['id']]);
        } else {
            $stmt = $pdo->prepare('DELETE FROM attendance WHERE id = :id');
            $stmt->execute([':id' => (int)$existing['id']]);
        }
        audit($pdo, $ctx['user']['id'], $mark ? 'mark' : 'unmark', 'attendance', (int)$stay['rid'], [
            'stay_id' => $stayId, 'duty_date_id' => $dateId, 'date' => $d['duty_date'],
        ], ['marked' => $mark]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['ok_mark' => $mark];
}
