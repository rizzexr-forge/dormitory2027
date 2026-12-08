<?php
declare(strict_types=1);

/**
 * «Списать», «Штраф», оранжевые квадраты и «История списаний».
 *
 * «Списать» и «Штраф» разрешены всем пользователям по любому жильцу.
 * Половинка ставится на дату (оранжевый квадрат) только старостой/замом
 * этажа через spend_debit. Баланс жильца — число свободных debit_units.
 */

require_once __DIR__ . '/common.php';

/**
 * «Списать»: пополнение баланса на N половинок.
 * В таблице ничего не появляется — квадраты ставит староста.
 */
function action_create_debit(array $ctx, array $body): array
{
    $residentId = req_int($body, 'resident_id', 1);
    $amount = req_int($body, 'amount', 1, 50);
    $comment = req_str($body, 'comment', 1000);
    $requestId = req_request_id($body);
    $pdo = db();

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id FROM residents WHERE id = :id AND archived_at IS NULL FOR UPDATE');
        $stmt->execute([':id' => $residentId]);
        if (!$stmt->fetch()) {
            throw new ValidationException('Нет такого жильца');
        }

        if (!request_claim($pdo, $requestId, $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }

        $stmt = $pdo->prepare(
            'INSERT INTO debits (resident_id, amount, comment, created_by) VALUES (:r, :a, :c, :u)'
        );
        $stmt->execute([':r' => $residentId, ':a' => $amount, ':c' => $comment, ':u' => $ctx['user']['id']]);
        $debitId = (int)$pdo->lastInsertId();

        // Одна строка = одна половинка, привязка к жильцу (не к проживанию)
        $stmt = $pdo->prepare(
            'INSERT INTO debit_units (debit_id, resident_id) VALUES (:d, :r)'
        );
        for ($i = 0; $i < $amount; $i++) {
            $stmt->execute([':d' => $debitId, ':r' => $residentId]);
        }

        $balance = balance_log_add($pdo, $residentId, 'credit', $amount, $comment, null, $ctx['user']['id']);

        audit($pdo, $ctx['user']['id'], 'create_debit', 'debit', $debitId, null, [
            'resident_id' => $residentId,
            'amount' => $amount,
            'comment' => $comment,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['id' => $debitId, 'amount' => $amount, 'balance' => $balance];
}

/**
 * «Штраф»: снимает одну половинку с баланса (самую раннюю свободную).
 * Уже поставленные оранжевые и фиолетовые квадраты не трогаются.
 * Комментарий обязателен. При балансе 0 — «Нечего забирать».
 */
function action_create_fine(array $ctx, array $body): array
{
    $residentId = req_int($body, 'resident_id', 1);
    $comment = req_str($body, 'comment', 1000);
    $requestId = req_request_id($body);
    $pdo = db();

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id FROM residents WHERE id = :id AND archived_at IS NULL FOR UPDATE');
        $stmt->execute([':id' => $residentId]);
        if (!$stmt->fetch()) {
            throw new ValidationException('Нет такого жильца');
        }

        if (!request_claim($pdo, $requestId, $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }

        $unit = pick_free_unit($pdo, $residentId);
        if ($unit === null) {
            throw new ConflictException('Нечего забирать');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO fines (resident_id, unit_id, comment, created_by) VALUES (:r, :u, :c, :by)'
        );
        $stmt->execute([
            ':r' => $residentId,
            ':u' => $unit['id'],
            ':c' => $comment,
            ':by' => $ctx['user']['id'],
        ]);
        $fineId = (int)$pdo->lastInsertId();

        $stmt = $pdo->prepare(
            'UPDATE debit_units SET removed_at = :now, removed_by = :u, fine_id = :f
             WHERE id = :id AND spent_attendance_id IS NULL AND removed_at IS NULL'
        );
        $stmt->execute([
            ':now' => app_now(),
            ':u' => $ctx['user']['id'],
            ':f' => $fineId,
            ':id' => $unit['id'],
        ]);

        $balance = balance_log_add($pdo, $residentId, 'fine', -1, $comment, null, $ctx['user']['id']);

        audit($pdo, $ctx['user']['id'], 'fine', 'debit_unit', $unit['id'], [
            'resident_id' => $residentId,
        ], [
            'fine_id' => $fineId,
            'comment' => $comment,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['unit_id' => $unit['id'], 'fine_id' => $fineId, 'balance' => $balance];
}

/**
 * «Засч. списанную»: тратит одну половинку с баланса на дату (оранжевый).
 * Проверки как у отметки плюс «не в белой зоне» и «не обязательная».
 */
function action_spend_debit(array $ctx, array $body): array
{
    $dateId = req_int($body, 'date_id', 1);
    $stayId = req_int($body, 'stay_id', 1);
    $requestId = req_request_id($body);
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
    if ($d['duty_date'] > $today) {
        throw new ValidationException('Нельзя тратить половинку на будущую дату');
    }
    if ((bool)$d['is_mandatory']) {
        throw new ValidationException('На обязательную дату списанную половинку ставить нельзя');
    }
    // Белая зона: время до заселения на этаж
    $whiteUntil = $stay['white_until'] !== null ? (string)$stay['white_until'] : null;
    if ($whiteUntil !== null && $whiteUntil !== '' && $d['duty_date'] <= $whiteUntil) {
        throw new ValidationException('Дата в белом отрезке');
    }

    $stmt = $pdo->prepare('SELECT id FROM attendance WHERE stay_id = :s AND duty_date_id = :d');
    $stmt->execute([':s' => $stayId, ':d' => $dateId]);
    if ($stmt->fetchColumn()) {
        throw new ConflictException('Квадрат уже занят');
    }

    $residentId = (int)$stay['rid'];
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id FROM residents WHERE id = :id AND archived_at IS NULL FOR UPDATE');
        $stmt->execute([':id' => $residentId]);
        if (!$stmt->fetch()) {
            throw new ValidationException('Нет такого жильца');
        }

        if (!request_claim($pdo, $requestId, $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }

        $unit = pick_free_unit($pdo, $residentId);
        if ($unit === null) {
            throw new ConflictException('Нет списанных половинок');
        }

        $stmt = $pdo->prepare(
            "INSERT INTO attendance (stay_id, duty_date_id, kind, debit_unit_id, marked_by)
             VALUES (:s, :d, 'debit', :u, :by)"
        );
        $stmt->execute([':s' => $stayId, ':d' => $dateId, ':u' => $unit['id'], ':by' => $ctx['user']['id']]);
        $attendanceId = (int)$pdo->lastInsertId();

        $stmt = $pdo->prepare(
            'UPDATE debit_units SET spent_attendance_id = :a, spent_by = :by, spent_at = :now WHERE id = :id'
        );
        $stmt->execute([
            ':a' => $attendanceId,
            ':by' => $ctx['user']['id'],
            ':now' => app_now(),
            ':id' => $unit['id'],
        ]);

        $balance = balance_log_add($pdo, $residentId, 'spend', -1, null, $d['duty_date'], $ctx['user']['id']);

        audit($pdo, $ctx['user']['id'], 'spend_debit', 'debit_unit', $unit['id'], null, [
            'resident_id' => $residentId,
            'stay_id' => $stayId,
            'duty_date_id' => $dateId,
            'date' => $d['duty_date'],
            'attendance_id' => $attendanceId,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['unit_id' => $unit['id'], 'attendance_id' => $attendanceId, 'balance' => $balance];
}

/**
 * «Снять оранжевую»: квадрат пропадает, половинка возвращается на баланс.
 * Только менеджеру этажа, на котором стоит квадрат.
 */
function action_unspend_debit(array $ctx, array $body): array
{
    $unitId = req_int($body, 'unit_id', 1);
    $requestId = req_request_id($body);
    $pdo = db();

    $stmt = $pdo->prepare(
        'SELECT u.id, u.resident_id, u.spent_attendance_id,
                a.id AS attendance_id, a.stay_id, a.duty_date_id, a.marked_by, a.marked_at,
                dd.floor, dd.duty_date,
                s.ended_at
         FROM debit_units u
         JOIN attendance a ON a.id = u.spent_attendance_id
         JOIN duty_dates dd ON dd.id = a.duty_date_id
         JOIN stays s ON s.id = a.stay_id
         WHERE u.id = :id'
    );
    $stmt->execute([':id' => $unitId]);
    $row = $stmt->fetch();
    if (!$row) {
        throw new ValidationException('На половинке нет оранжевого квадрата');
    }
    require_floor($ctx['user'], $ctx['managed'], (int)$row['floor']);

    $residentId = (int)$row['resident_id'];
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id FROM residents WHERE id = :id FOR UPDATE');
        $stmt->execute([':id' => $residentId]);
        if (!$stmt->fetch()) {
            throw new ValidationException('Нет такого жильца');
        }

        if (!request_claim($pdo, $requestId, $ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }

        $stmt = $pdo->prepare(
            'UPDATE debit_units SET spent_attendance_id = NULL, spent_by = NULL, spent_at = NULL
             WHERE id = :id AND spent_attendance_id IS NOT NULL'
        );
        $stmt->execute([':id' => $unitId]);
        if ($stmt->rowCount() === 0) {
            throw new ConflictException('Оранжевая уже снята');
        }

        $stmt = $pdo->prepare('DELETE FROM attendance WHERE id = :a');
        $stmt->execute([':a' => (int)$row['attendance_id']]);

        $balance = balance_log_add($pdo, $residentId, 'unspend', 1, null, $row['duty_date'], $ctx['user']['id']);

        audit($pdo, $ctx['user']['id'], 'unspend_debit', 'debit_unit', $unitId, [
            'resident_id' => $residentId,
            'stay_id' => (int)$row['stay_id'],
            'duty_date_id' => (int)$row['duty_date_id'],
            'date' => $row['duty_date'],
        ], ['returned' => true]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['unit_id' => $unitId, 'balance' => $balance];
}

/**
 * Карточка оранжевого квадрата: кто списал половинку, когда, комментарий
 * списания, кто и когда потратил на эту дату.
 */
function action_debit_info(array $ctx, array $query): array
{
    $unitId = req_int($query, 'unit_id', 1);
    $stmt = db()->prepare(
        'SELECT u.id, u.debit_id, u.spent_at, u.removed_at,
                d.amount, d.comment, d.created_at,
                du.last_name AS author_last, du.first_name AS author_first,
                su.last_name AS spender_last, su.first_name AS spender_first,
                a.marked_at, dd.duty_date,
                r.last_name, r.first_name, r.room
         FROM debit_units u
         JOIN debits d ON d.id = u.debit_id
         JOIN users du ON du.id = d.created_by
         JOIN residents r ON r.id = u.resident_id
         LEFT JOIN attendance a ON a.id = u.spent_attendance_id
         LEFT JOIN duty_dates dd ON dd.id = a.duty_date_id
         LEFT JOIN users su ON su.id = a.marked_by
         WHERE u.id = :id'
    );
    $stmt->execute([':id' => $unitId]);
    $u = $stmt->fetch();
    if (!$u) {
        throw new ValidationException('Нет такой половинки');
    }
    return [
        'unit_id' => (int)$u['id'],
        'debit_id' => (int)$u['debit_id'],
        'amount' => (int)$u['amount'],
        'comment' => $u['comment'],
        'created_at' => $u['created_at'],
        'author' => fio_short($u['author_last'], $u['author_first']),
        'resident' => fio_short($u['last_name'], $u['first_name']),
        'room' => (int)$u['room'],
        'spent' => $u['spent_at'] !== null,
        'spent_by' => $u['spender_last'] !== null ? fio_short($u['spender_last'], $u['spender_first']) : null,
        'spent_at' => $u['marked_at'],
        'duty_date' => $u['duty_date'],
        'removed_at' => $u['removed_at'],
    ];
}

/**
 * «История списаний»: карточка жильца с балансом, короткие итоги
 * и полная история операций (новые сверху).
 */
function action_resident_history(array $ctx, array $query): array
{
    $residentId = req_int($query, 'resident_id', 1);
    $pdo = db();
    $resident = resident_row($pdo, $residentId);

    $balance = resident_balance($pdo, $residentId);

    $stmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM debits WHERE resident_id = :r');
    $stmt->execute([':r' => $residentId]);
    $totalCredited = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM debit_units
         WHERE resident_id = :r AND spent_attendance_id IS NOT NULL'
    );
    $stmt->execute([':r' => $residentId]);
    $spentOnSquares = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM fines WHERE resident_id = :r');
    $stmt->execute([':r' => $residentId]);
    $finedCount = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT bl.id, bl.type, bl.delta, bl.comment, bl.duty_date, bl.balance_after, bl.created_at,
                u.last_name AS author_last, u.first_name AS author_first
         FROM balance_log bl
         LEFT JOIN users u ON u.id = bl.created_by
         WHERE bl.resident_id = :r
         ORDER BY bl.id DESC
         LIMIT 300'
    );
    $stmt->execute([':r' => $residentId]);
    $history = [];
    foreach ($stmt->fetchAll() as $row) {
        $history[] = [
            'id' => (int)$row['id'],
            'type' => $row['type'],
            'delta' => (int)$row['delta'],
            'comment' => $row['comment'],
            'duty_date' => $row['duty_date'],
            'balance_after' => (int)$row['balance_after'],
            'created_at' => $row['created_at'],
            'author' => $row['author_last'] !== null
                ? fio_short($row['author_last'], $row['author_first'])
                : null,
        ];
    }

    return [
        'resident' => [
            'id' => (int)$resident['id'],
            'room' => (int)$resident['room'],
            'fio' => fio_short($resident['last_name'], $resident['first_name']),
        ],
        'balance' => $balance,
        'total_credited' => $totalCredited,
        'spent_on_squares' => $spentOnSquares,
        'fined_count' => $finedCount,
        'history' => $history,
    ];
}
