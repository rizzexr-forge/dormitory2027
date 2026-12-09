<?php
declare(strict_types=1);

/**
 * Переселение (делает админ).
 *
 * Тот же этаж — меняется только комната.
 * Другой этаж: история человека на старом этаже сохраняется в JSON-файл
 * (storage/relocations/), старое проживание закрывается, новое начинается
 * с чистой строки — жилец просто исчезает на старом этаже и появляется
 * на новом. Баланс свободных половинок остаётся у жильца.
 */

require_once __DIR__ . '/common.php';

/**
 * Даты закрываемого проживания для JSON-истории.
 * Только неотменённые даты, по возрастанию.
 *
 * @return array{0: list<string>, 1: list<string>, 2: list<string>}
 *         [present_dates, debit_dates, mandatory_dates]
 */
function stay_history_dates(PDO $pdo, int $stayId): array
{
    $stmt = $pdo->prepare(
        'SELECT a.kind, dd.duty_date, dd.is_mandatory
         FROM attendance a
         JOIN duty_dates dd ON dd.id = a.duty_date_id
         WHERE a.stay_id = :s AND dd.cancelled_at IS NULL
         ORDER BY dd.duty_date ASC, dd.id ASC'
    );
    $stmt->execute([':s' => $stayId]);
    $present = [];
    $debit = [];
    $mandatory = [];
    foreach ($stmt->fetchAll() as $r) {
        $date = (string)$r['duty_date'];
        if ($r['kind'] === 'debit') {
            $debit[] = $date;
        } else {
            $present[] = $date;
            if ((bool)$r['is_mandatory']) {
                $mandatory[] = $date;
            }
        }
    }
    return [$present, $debit, $mandatory];
}

/**
 * Безопасное базовое имя файла: «Фамилия Имя».
 * Разрешены буквы, цифры, пробел и дефис; всё остальное вырезается
 * (защита от ../ и спецсимволов), пробелы сворачиваются.
 */
function relocation_file_base(array $resident): string
{
    $raw = $resident['last_name'] . ' ' . $resident['first_name'];
    $clean = preg_replace('/[^\p{L}\p{N} \-]/u', '', (string)$raw);
    $clean = preg_replace('/ +/u', ' ', trim((string)$clean));
    if ($clean === '' || $clean === null) {
        $clean = 'resident_' . (int)$resident['id'];
    }
    return $clean;
}

/**
 * Запись JSON-файла истории: каталог создаётся автоматически (0750),
 * файл пишется во временный и переименовывается (0640), чтобы не осталось
 * полуфайла. Имя не перезаписывается: при совпадении добавляется « 2», « 3».
 *
 * @return array{name: string, path: string} имя файла (для audit_log) и полный путь
 */
function relocation_write_file(array $resident, array $payload): array
{
    $dir = app_config()['relocation_dir'] ?? (dirname(__DIR__, 2) . '/storage/relocations');
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $realDir = realpath($dir);
    if ($realDir === false) {
        throw new ConflictException('Не удалось сохранить историю жильца');
    }

    $base = relocation_file_base($resident);
    $n = 1;
    do {
        $name = $n === 1 ? $base : $base . ' ' . $n;
        $path = $realDir . DIRECTORY_SEPARATOR . $name . '.json';
        $n++;
    } while (file_exists($path));

    // Имя очищено от разделителей; дополнительно проверяем, что путь
    // остался внутри каталога
    if (dirname($path) !== $realDir) {
        throw new ConflictException('Не удалось сохранить историю жильца');
    }

    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        throw new ConflictException('Не удалось сохранить историю жильца');
    }
    $tmp = $path . '.tmp';
    if (@file_put_contents($tmp, $json) === false) {
        @unlink($tmp);
        throw new ConflictException('Не удалось сохранить историю жильца');
    }
    @chmod($tmp, 0640);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new ConflictException('Не удалось сохранить историю жильца');
    }

    $realFile = realpath($path);
    if ($realFile === false || strncmp($realFile, $realDir . DIRECTORY_SEPARATOR, strlen($realDir) + 1) !== 0) {
        @unlink($path);
        throw new ConflictException('Не удалось сохранить историю жильца');
    }

    return ['name' => $name . '.json', 'path' => $realFile];
}

/**
 * Счётчики для экрана подтверждения.
 */
function relocation_preview_data(PDO $pdo, array $resident, array $stay, int $newRoom): array
{
    [$present, $debit] = stay_history_dates($pdo, (int)$stay['id']);

    $newFloor = room_floor($newRoom);
    $sameFloor = $newFloor === (int)$stay['floor'];

    return [
        'resident_id' => (int)$resident['id'],
        'room' => (int)$resident['room'],
        'new_room' => $newRoom,
        'floor' => (int)$stay['floor'],
        'new_floor' => $newFloor,
        'same_floor' => $sameFloor,
        'mark_count' => count($present),
        'orange_count' => count($debit),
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

    return relocation_preview_data($pdo, $resident, $stay, $newRoom);
}

/**
 * Ядро переселения в открытой транзакции (строка жильца уже закрыта FOR UPDATE).
 *
 * Тот же этаж — только комната. Другой этаж — JSON-файл, закрытие старого
 * проживания и новое проживание с чистой строки.
 *
 * @return array{same_floor:bool, file:?string, file_path:?string, stay_id:int,
 *               mark_count:int, orange_count:int}
 */
function relocation_core(
    PDO $pdo,
    array $resident,
    array $stay,
    int $newRoom,
    array $user,
    string $today
): array {
    $residentId = (int)$resident['id'];
    $newFloor = room_floor($newRoom);
    $userId = (int)$user['id'];

    // Внутри того же этажа меняется только комната, файл не создаётся
    if ($newFloor === (int)$stay['floor']) {
        $stmt = $pdo->prepare('UPDATE residents SET room = :room WHERE id = :id');
        $stmt->execute([':room' => $newRoom, ':id' => $residentId]);
        audit($pdo, $userId, 'room_change', 'resident', $residentId, ['room' => (int)$resident['room']], ['room' => $newRoom]);
        return [
            'same_floor' => true,
            'file' => null,
            'file_path' => null,
            'stay_id' => (int)$stay['id'],
            'mark_count' => 0,
            'orange_count' => 0,
        ];
    }

    // Другой этаж: сначала собрать данные и записать файл, потом менять БД.
    [$present, $debit, $mandatory] = stay_history_dates($pdo, (int)$stay['id']);
    $payload = [
        'resident_id' => $residentId,
        'last_name' => $resident['last_name'],
        'first_name' => $resident['first_name'],
        'patronymic' => $resident['patronymic'],
        'old_room' => (int)$resident['room'],
        'old_floor' => (int)$stay['floor'],
        'new_room' => $newRoom,
        'new_floor' => $newFloor,
        'moved_at' => app_now(),
        'moved_by' => fio_short((string)$user['last_name'], (string)$user['first_name']),
        'stay_started_on' => (string)$stay['started_on'],
        'present_dates' => $present,
        'debit_dates' => $debit,
        'mandatory_dates' => $mandatory,
        'balance_at_move' => resident_balance($pdo, $residentId),
    ];

    $written = relocation_write_file($resident, $payload);

    try {
        // Старое проживание закрывается — жилец исчезает со старого этажа
        $stmt = $pdo->prepare('UPDATE stays SET ended_at = :now, moved_by = :u WHERE id = :id');
        $stmt->execute([':now' => app_now(), ':u' => $userId, ':id' => (int)$stay['id']]);

        // Новое проживание с чистой строки: жилец просто появляется
        // на новом этаже как все остальные
        $stmt = $pdo->prepare(
            'INSERT INTO stays (resident_id, floor, started_on, moved_by)
             VALUES (:r, :f, :s, :u)'
        );
        $stmt->execute([
            ':r' => $residentId,
            ':f' => $newFloor,
            ':s' => $today,
            ':u' => $userId,
        ]);
        $newStayId = (int)$pdo->lastInsertId();

        $stmt = $pdo->prepare('UPDATE residents SET room = :room WHERE id = :id');
        $stmt->execute([':room' => $newRoom, ':id' => $residentId]);

        audit($pdo, $userId, 'relocation', 'resident', $residentId, [
            'stay_id' => (int)$stay['id'], 'floor' => (int)$stay['floor'], 'room' => (int)$resident['room'],
        ], [
            'stay_id' => $newStayId, 'floor' => $newFloor, 'room' => $newRoom,
            'file' => $written['name'],
        ]);
    } catch (Throwable $e) {
        // Переселения не было — файл истории не должен остаться
        @unlink($written['path']);
        throw $e;
    }

    return [
        'same_floor' => false,
        'file' => $written['name'],
        'file_path' => $written['path'],
        'stay_id' => $newStayId,
        'mark_count' => count($present),
        'orange_count' => count($debit),
    ];
}

/**
 * Переселение одной транзакцией. Порядок надёжности: файл истории
 * пишется до commit; если commit не удался, файл удаляется.
 */
function action_relocation_do(array $ctx, array $body): array
{
    require_admin($ctx['user']);
    $pdo = db();
    $residentId = req_int($body, 'resident_id', 1);
    $newRoom = room_from_string((string)req_int($body, 'room', 100, 599));
    $requestId = req_request_id($body);
    $today = app_today();

    $result = null;
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id FROM residents WHERE id = :id AND archived_at IS NULL FOR UPDATE');
        $stmt->execute([':id' => $residentId]);
        if (!$stmt->fetch()) {
            throw new ValidationException('Нет такого жильца');
        }

        if (!request_claim($pdo, $requestId, (int)$ctx['user']['id'])) {
            $pdo->rollBack();
            return ['duplicate' => true];
        }

        $resident = resident_row($pdo, $residentId);
        $stay = active_stay($pdo, $residentId);
        if (!$stay) {
            throw new ValidationException('У жильца нет активного проживания');
        }

        $result = relocation_core($pdo, $resident, $stay, $newRoom, $ctx['user'], $today);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // Файл уже мог записаться: если транзакции нет — переселения нет
        if ($result !== null && !empty($result['file_path']) && is_file($result['file_path'])) {
            @unlink($result['file_path']);
        }
        throw $e;
    }

    return [
        'resident_id' => $residentId,
        'new_room' => $newRoom,
        'same_floor' => $result['same_floor'],
        'file' => $result['file'],
    ];
}

/** История переселений: закрытые проживания с указанием, кто переселял. */
function action_relocation_history(array $ctx, array $query): array
{
    require_admin($ctx['user']);
    $stmt = db()->query(
        'SELECT s.id, s.resident_id, s.floor, s.started_on, s.ended_at,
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
            'moved_by' => $r['moved_last'] !== null ? fio_short($r['moved_last'], $r['moved_first']) : null,
        ];
    }
    return ['history' => $out];
}
