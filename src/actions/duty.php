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

    // Число отметок на каждую дату — для предупреждения при отмене/переносе
    $counts = [];
    if ($data['residents']) {
        $stayIds = array_map(static fn($r) => $r['stay']['id'], $data['residents']);
        $in = implode(',', array_fill(0, count($stayIds), '?'));
        $stmt = db()->prepare("SELECT duty_date_id, COUNT(*) AS c FROM attendance WHERE stay_id IN ($in) GROUP BY duty_date_id");
        $stmt->execute($stayIds);
        foreach ($stmt->fetchAll() as $row) {
            $counts[(int)$row['duty_date_id']] = (int)$row['c'];
        }
    }
    foreach ($data['dates'] as &$d) {
        $d['mark_count'] = $counts[$d['id']] ?? 0;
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

    $stmt = db()->prepare('SELECT COUNT(*) AS c FROM attendance WHERE duty_date_id = :id');
    $stmt->execute([':id' => $id]);
    $markCount = (int)$stmt->fetchColumn();

    return [
        'id' => (int)$d['id'],
        'floor' => (int)$d['floor'],
        'date' => $d['duty_date'],
        'is_mandatory' => (bool)$d['is_mandatory'],
        'cancelled_at' => $d['cancelled_at'],
        'mark_count' => $markCount,
    ];
}

function action_add_date(array $ctx, array $body): array
{
    $floor = req_int($body, 'floor', 2, 5);
    require_floor($ctx['user'], $ctx['managed'], $floor);
    $date = req_date_str($body, 'date');
    $isMandatory = opt_bool($body, 'is_mandatory') ?? false;
    $requestId = req_request_id($body);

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
    $willClearMarks = $newDate > $today;

    $stmt = $pdo->prepare('SELECT COUNT(*) AS c FROM attendance WHERE duty_date_id = :id');
    $stmt->execute([':id' => $id]);
    $markCount = (int)$stmt->fetchColumn();

    if ($willClearMarks && $markCount > 0 && !$confirmed) {
        return ['need_confirm_marks' => true, 'mark_count' => $markCount];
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
        if ($willClearMarks && $markCount > 0) {
            $stmt = $pdo->prepare('DELETE FROM attendance WHERE duty_date_id = :id');
            $stmt->execute([':id' => $id]);
        }
        audit($pdo, $ctx['user']['id'], 'update_date', 'duty_date', $id, [
            'date' => $d['duty_date'], 'is_mandatory' => (bool)$d['is_mandatory'],
        ], [
            'date' => $newDate, 'is_mandatory' => $newMandatory,
            'marks_deleted' => $willClearMarks ? $markCount : 0,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['id' => $id, 'marks_deleted' => $willClearMarks ? $markCount : 0];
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

    $stmt = $pdo->prepare('SELECT COUNT(*) AS c FROM attendance WHERE duty_date_id = :id');
    $stmt->execute([':id' => $id]);
    $markCount = (int)$stmt->fetchColumn();

    $confirmed = opt_bool($body, 'confirmed_delete_marks') ?? false;
    if ($markCount > 0 && !$confirmed) {
        return ['need_confirm_marks' => true, 'mark_count' => $markCount];
    }

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        $stmt = $pdo->prepare('UPDATE duty_dates SET cancelled_at = :now WHERE id = :id');
        $stmt->execute([':now' => app_now(), ':id' => $id]);
        if ($markCount > 0) {
            $stmt = $pdo->prepare('DELETE FROM attendance WHERE duty_date_id = :id');
            $stmt->execute([':id' => $id]);
        }
        audit($pdo, $ctx['user']['id'], 'cancel_date', 'duty_date', $id, [
            'date' => $d['duty_date'], 'is_mandatory' => (bool)$d['is_mandatory'],
        ], ['cancelled' => true, 'marks_deleted' => $markCount]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['id' => $id, 'marks_deleted' => $markCount];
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

    $stmt = $pdo->prepare('SELECT id FROM attendance WHERE stay_id = :s AND duty_date_id = :d');
    $stmt->execute([':s' => $stayId, ':d' => $dateId]);
    $existing = $stmt->fetchColumn();

    if ($mark && $existing) {
        throw new ConflictException('Отметка уже стоит');
    }
    if (!$mark && !$existing) {
        throw new ConflictException('Отметки нет');
    }

    if ($mark) {
        // Оранжевый квадрат — жилец не приходит, отметку отклоняем
        $layout = layout_for_stay($pdo, (int)$stay['floor'], (int)$stayId, $stay, $today);
        foreach ($layout['cells'] as $cell) {
            if ($cell['duty_date_id'] === $dateId && $cell['color'] === CELL_ORANGE) {
                throw new ConflictException('На эту дату стоит списание — отметка невозможна');
            }
        }
    }

    $pdo->beginTransaction();
    try {
        if (!request_claim($pdo, req_request_id($body), $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }
        if ($mark) {
            $stmt = $pdo->prepare(
                'INSERT INTO attendance (stay_id, duty_date_id, marked_by) VALUES (:s, :d, :u)'
            );
            $stmt->execute([':s' => $stayId, ':d' => $dateId, ':u' => $ctx['user']['id']]);
        } else {
            $stmt = $pdo->prepare('DELETE FROM attendance WHERE id = :id');
            $stmt->execute([':id' => $existing]);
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

/** Расчёт квадратиков одного проживания (для проверки оранжевого). */
function layout_for_stay(PDO $pdo, int $floor, int $stayId, array $stayRow, string $today): array
{
    $dates = floor_dates($pdo, $floor);
    $layoutDates = array_map(
        static fn($d) => ['id' => $d['id'], 'date' => $d['date'], 'is_mandatory' => $d['is_mandatory']],
        $dates
    );
    $stmt = $pdo->prepare('SELECT duty_date_id FROM attendance WHERE stay_id = :s');
    $stmt->execute([':s' => $stayId]);
    $marks = [];
    foreach ($stmt->fetchAll() as $m) {
        $marks[(int)$m['duty_date_id']] = true;
    }
    $stmt = $pdo->prepare(
        'SELECT id, debit_id, eligible_from FROM debit_units
         WHERE stay_id = :s AND removed_at IS NULL ORDER BY id ASC'
    );
    $stmt->execute([':s' => $stayId]);
    $queue = [];
    foreach ($stmt->fetchAll() as $u) {
        $queue[] = [
            'id' => (int)$u['id'],
            'debit_id' => (int)$u['debit_id'],
            'eligible_from' => $u['eligible_from'],
        ];
    }
    return layout_stay(
        [
            'started_on' => $stayRow['started_on'],
            'white_until' => $stayRow['white_until'],
            'carried' => (int)$stayRow['carried'],
        ],
        $layoutDates,
        $marks,
        $queue,
        $today
    );
}
