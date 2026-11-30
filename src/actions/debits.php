<?php
declare(strict_types=1);

/**
 * «Списать» и «Штраф»: разрешены всем пользователям по любому жильцу.
 */

require_once __DIR__ . '/common.php';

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

        $stmt = $pdo->prepare('SELECT id FROM stays WHERE resident_id = :id AND ended_at IS NULL');
        $stmt->execute([':id' => $residentId]);
        $stayId = $stmt->fetchColumn();
        if (!$stayId) {
            throw new ValidationException('У жильца нет активного проживания');
        }

        $today = app_today();
        $stmt = $pdo->prepare(
            'INSERT INTO debits (resident_id, amount, comment, created_by) VALUES (:r, :a, :c, :u)'
        );
        $stmt->execute([':r' => $residentId, ':a' => $amount, ':c' => $comment, ':u' => $ctx['user']['id']]);
        $debitId = (int)$pdo->lastInsertId();

        $stmt = $pdo->prepare(
            'INSERT INTO debit_units (debit_id, stay_id, eligible_from) VALUES (:d, :s, :e)'
        );
        for ($i = 0; $i < $amount; $i++) {
            $stmt->execute([':d' => $debitId, ':s' => $stayId, ':e' => $today]);
        }

        audit($pdo, $ctx['user']['id'], 'create_debit', 'debit', $debitId, null, [
            'resident_id' => $residentId,
            'stay_id' => (int)$stayId,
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

    return ['id' => $debitId, 'amount' => $amount];
}

/**
 * «Штраф»: убирается одна оранжевая половинка с самого конца.
 * Фиолетовые не трогаются. Если оранжевых нет — «Нечего забирать».
 */
function action_create_fine(array $ctx, array $body): array
{
    $residentId = req_int($body, 'resident_id', 1);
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

        $stmt = $pdo->prepare('SELECT * FROM stays WHERE resident_id = :id AND ended_at IS NULL');
        $stmt->execute([':id' => $residentId]);
        $stay = $stmt->fetch();
        if (!$stay) {
            throw new ValidationException('У жильца нет активного проживания');
        }
        $stayId = (int)$stay['id'];

        $today = app_today();
        $dates = floor_dates($pdo, (int)$stay['floor']);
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

        $layout = layout_stay(
            [
                'started_on' => $stay['started_on'],
                'white_until' => $stay['white_until'],
                'carried' => (int)$stay['carried'],
            ],
            $layoutDates,
            $marks,
            $queue,
            $today
        );
        $target = layout_fine_target($layout, $queue);
        if ($target === null) {
            throw new ConflictException('Нечего забирать');
        }

        $stmt = $pdo->prepare(
            'UPDATE debit_units SET removed_by = :u, removed_at = :now WHERE id = :id AND removed_at IS NULL'
        );
        $stmt->execute([':u' => $ctx['user']['id'], ':now' => app_now(), ':id' => $target['unit_id']]);

        audit($pdo, $ctx['user']['id'], 'fine', 'debit_unit', $target['unit_id'], [
            'resident_id' => $residentId, 'stay_id' => $stayId,
        ], [
            'removed_by' => $ctx['user']['id'],
            'date' => $target['date'],
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['unit_id' => $target['unit_id'], 'date' => $target['date']];
}

/** Кто списал, когда и комментарий — по нажатию на оранжевую или отработанную половинку. */
function action_debit_info(array $ctx, array $query): array
{
    $id = req_int($query, 'id', 1);
    $stmt = db()->prepare(
        'SELECT d.id, d.amount, d.comment, d.created_at, d.resident_id,
                u.last_name AS author_last, u.first_name AS author_first,
                r.last_name, r.first_name, r.room
         FROM debits d
         JOIN users u ON u.id = d.created_by
         JOIN residents r ON r.id = d.resident_id
         WHERE d.id = :id'
    );
    $stmt->execute([':id' => $id]);
    $d = $stmt->fetch();
    if (!$d) {
        throw new ValidationException('Нет такого списания');
    }
    return [
        'id' => (int)$d['id'],
        'amount' => (int)$d['amount'],
        'comment' => $d['comment'],
        'created_at' => $d['created_at'],
        'author' => fio_short($d['author_last'], $d['author_first']),
        'resident' => fio_short($d['last_name'], $d['first_name']),
        'room' => (int)$d['room'],
    ];
}
