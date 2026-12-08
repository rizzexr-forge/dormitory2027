<?php
declare(strict_types=1);

/**
 * Общие помощники обработчиков: ввод, справочники, сборка таблицы этажа.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../permissions.php';
require_once __DIR__ . '/../layout.php';

class ValidationException extends RuntimeException
{
}

class ConflictException extends RuntimeException
{
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function req_str(array $data, string $key, int $maxLen = 255): string
{
    $v = $data[$key] ?? null;
    if (!is_string($v) || trim($v) === '') {
        throw new ValidationException("Не заполнено поле $key");
    }
    $v = trim($v);
    if (mb_strlen($v) > $maxLen) {
        throw new ValidationException("Слишком длинное поле $key");
    }
    return $v;
}

function opt_str(array $data, string $key, int $maxLen = 255): ?string
{
    if (!isset($data[$key]) || $data[$key] === null || $data[$key] === '') {
        return null;
    }
    return req_str($data, $key, $maxLen);
}

function req_int(array $data, string $key, int $min = 0, int $max = PHP_INT_MAX): int
{
    $v = $data[$key] ?? null;
    if (is_int($v)) {
        $n = $v;
    } elseif (is_string($v) && preg_match('/^-?\d+$/', $v)) {
        $n = (int)$v;
    } else {
        throw new ValidationException("Некорректное поле $key");
    }
    if ($n < $min || $n > $max) {
        throw new ValidationException("Поле $key вне диапазона");
    }
    return $n;
}

function opt_bool(array $data, string $key): ?bool
{
    if (!array_key_exists($key, $data) || $data[$key] === null) {
        return null;
    }
    $v = $data[$key];
    if (is_bool($v)) {
        return $v;
    }
    if ($v === 1 || $v === '1' || $v === 'true') {
        return true;
    }
    if ($v === 0 || $v === '0' || $v === 'false') {
        return false;
    }
    throw new ValidationException("Некорректное поле $key");
}

function req_date_str(array $data, string $key): string
{
    $v = req_str($data, $key, 10);
    $dt = DateTime::createFromFormat('Y-m-d', $v);
    if ($dt === false || $dt->format('Y-m-d') !== $v) {
        throw new ValidationException("Некорректная дата в поле $key");
    }
    return $v;
}

function req_request_id(array $data): string
{
    return req_str($data, 'request_id', 64);
}

function room_floor(int $room): int
{
    return intdiv($room, 100);
}

/** Комнаты 201–234, 301–334, 401–434, 501–534, без букв. */
function valid_room(int $room): bool
{
    $floor = room_floor($room);
    if (!in_array($floor, FLOORS, true)) {
        return false;
    }
    $n = $room % 100;
    return $n >= 1 && $n <= 34;
}

function room_from_string(string $s): int
{
    if (!preg_match('/^\d{3}$/', $s)) {
        throw new ValidationException('Комната — три цифры');
    }
    $room = (int)$s;
    if (!valid_room($room)) {
        throw new ValidationException('Нет такой комнаты');
    }
    return $room;
}

/** «Пресняков И.» */
function fio_short(string $lastName, string $firstName): string
{
    $initial = mb_substr($firstName, 0, 1);
    return $lastName . ' ' . $initial . '.';
}

function resident_row(PDO $pdo, int $residentId): array
{
    $stmt = $pdo->prepare('SELECT * FROM residents WHERE id = :id');
    $stmt->execute([':id' => $residentId]);
    $r = $stmt->fetch();
    if (!$r) {
        throw new ValidationException('Нет такого жильца');
    }
    $r['id'] = (int)$r['id'];
    $r['room'] = (int)$r['room'];
    return $r;
}

function active_stay(PDO $pdo, int $residentId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM stays WHERE resident_id = :id AND ended_at IS NULL');
    $stmt->execute([':id' => $residentId]);
    $s = $stmt->fetch();
    if (!$s) {
        return null;
    }
    $s['id'] = (int)$s['id'];
    $s['resident_id'] = (int)$s['resident_id'];
    $s['floor'] = (int)$s['floor'];
    $s['carried'] = (int)$s['carried'];
    return $s;
}

/**
 * Неотменённые даты этажа по возрастанию.
 *
 * @return list<array{id:int,date:string,is_mandatory:bool,day:string,month:string,year:string}>
 */
function floor_dates(PDO $pdo, int $floor): array
{
    $stmt = $pdo->prepare(
        'SELECT id, duty_date, is_mandatory FROM duty_dates
         WHERE floor = :f AND cancelled_at IS NULL
         ORDER BY duty_date ASC, id ASC'
    );
    $stmt->execute([':f' => $floor]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[] = [
            'id' => (int)$r['id'],
            'date' => $r['duty_date'],
            'is_mandatory' => (bool)$r['is_mandatory'],
            'day' => substr($r['duty_date'], 8, 2),
            'month' => substr($r['duty_date'], 5, 2),
            'year' => substr($r['duty_date'], 0, 4),
        ];
    }
    return $out;
}

/**
 * Фиолетовые отметки и оранжевые квадраты одного проживания.
 *
 * @return array{marks: array<int,true>, oranges: array<int,array{unit_id:int,debit_id:int}>}
 */
function stay_attendance(PDO $pdo, int $stayId): array
{
    $stmt = $pdo->prepare(
        'SELECT a.duty_date_id, a.kind, a.debit_unit_id, u.debit_id
         FROM attendance a
         LEFT JOIN debit_units u ON u.id = a.debit_unit_id
         WHERE a.stay_id = :s'
    );
    $stmt->execute([':s' => $stayId]);
    $marks = [];
    $oranges = [];
    foreach ($stmt->fetchAll() as $row) {
        $dateId = (int)$row['duty_date_id'];
        if ($row['kind'] === 'debit') {
            $oranges[$dateId] = [
                'unit_id' => (int)$row['debit_unit_id'],
                'debit_id' => (int)$row['debit_id'],
            ];
        } else {
            $marks[$dateId] = true;
        }
    }
    return ['marks' => $marks, 'oranges' => $oranges];
}

/** Баланс жильца: число свободных (не потраченных и не снятых) половинок. */
function resident_balance(PDO $pdo, int $residentId): int
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM debit_units
         WHERE resident_id = :r AND spent_attendance_id IS NULL AND removed_at IS NULL'
    );
    $stmt->execute([':r' => $residentId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Самая ранняя свободная половинка жильца (FIFO), строка закрыта FOR UPDATE.
 * Вызывать внутри транзакции после блокировки строки жильца.
 */
function pick_free_unit(PDO $pdo, int $residentId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT id, debit_id FROM debit_units
         WHERE resident_id = :r AND spent_attendance_id IS NULL AND removed_at IS NULL
         ORDER BY id ASC LIMIT 1 FOR UPDATE'
    );
    $stmt->execute([':r' => $residentId]);
    $u = $stmt->fetch();
    if (!$u) {
        return null;
    }
    return ['id' => (int)$u['id'], 'debit_id' => (int)$u['debit_id']];
}

/**
 * Запись в журнал баланса. Пишется в той же транзакции, что и операция,
 * после изменения половинок: balance_after — по свободным половинкам
 * (источник истины), поэтому два числа всегда совпадают.
 */
function balance_log_add(
    PDO $pdo,
    int $residentId,
    string $type,
    int $delta,
    ?string $comment,
    ?string $dutyDate,
    ?int $userId
): int {
    $balanceAfter = resident_balance($pdo, $residentId);
    $stmt = $pdo->prepare(
        'INSERT INTO balance_log (resident_id, type, delta, comment, duty_date, balance_after, created_by)
         VALUES (:r, :t, :d, :c, :dd, :ba, :u)'
    );
    $stmt->execute([
        ':r' => $residentId,
        ':t' => $type,
        ':d' => $delta,
        ':c' => $comment,
        ':dd' => $dutyDate,
        ':ba' => $balanceAfter,
        ':u' => $userId,
    ]);
    return $balanceAfter;
}

/**
 * Жильцы этажа с расчётом квадратиков. Сортировка: комната, затем фамилия.
 *
 * @return array{dates: array, residents: array}
 */
function floor_table_data(PDO $pdo, int $floor, string $today): array
{
    $dates = floor_dates($pdo, $floor);
    $dateIds = array_map(static fn($d) => $d['id'], $dates);

    $stmt = $pdo->prepare(
        'SELECT s.id AS stay_id, s.resident_id, s.floor, s.started_on, s.white_until, s.carried,
                r.id AS rid, r.room, r.last_name, r.first_name, r.patronymic
         FROM stays s
         JOIN residents r ON r.id = s.resident_id
         WHERE s.floor = :f AND s.ended_at IS NULL AND r.archived_at IS NULL
         ORDER BY r.room ASC, r.last_name ASC, r.first_name ASC'
    );
    $stmt->execute([':f' => $floor]);
    $rows = $stmt->fetchAll();

    $stayIds = array_map(static fn($r) => (int)$r['stay_id'], $rows);
    $residentIds = array_map(static fn($r) => (int)$r['rid'], $rows);

    $attendance = [];
    $balances = [];
    if ($stayIds) {
        $in = implode(',', array_fill(0, count($stayIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT a.stay_id, a.duty_date_id, a.kind, a.debit_unit_id, u.debit_id
             FROM attendance a
             LEFT JOIN debit_units u ON u.id = a.debit_unit_id
             WHERE a.stay_id IN ($in)"
        );
        $stmt->execute($stayIds);
        foreach ($stmt->fetchAll() as $row) {
            $stayId = (int)$row['stay_id'];
            $dateId = (int)$row['duty_date_id'];
            if ($row['kind'] === 'debit') {
                $attendance[$stayId]['oranges'][$dateId] = [
                    'unit_id' => (int)$row['debit_unit_id'],
                    'debit_id' => (int)$row['debit_id'],
                ];
            } else {
                $attendance[$stayId]['marks'][$dateId] = true;
            }
        }

        $inR = implode(',', array_fill(0, count($residentIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT resident_id, COUNT(*) AS c FROM debit_units
             WHERE resident_id IN ($inR) AND spent_attendance_id IS NULL AND removed_at IS NULL
             GROUP BY resident_id"
        );
        $stmt->execute($residentIds);
        foreach ($stmt->fetchAll() as $row) {
            $balances[(int)$row['resident_id']] = (int)$row['c'];
        }
    }

    $layoutDates = array_map(
        static fn($d) => ['id' => $d['id'], 'date' => $d['date'], 'is_mandatory' => $d['is_mandatory']],
        $dates
    );

    $residents = [];
    foreach ($rows as $r) {
        $stayId = (int)$r['stay_id'];
        $residentId = (int)$r['rid'];
        $layout = layout_stay(
            [
                'started_on' => $r['started_on'],
                'white_until' => $r['white_until'],
                'carried' => (int)$r['carried'],
            ],
            $layoutDates,
            $attendance[$stayId]['marks'] ?? [],
            $attendance[$stayId]['oranges'] ?? [],
            $today
        );
        $residents[] = [
            'resident' => [
                'id' => $residentId,
                'room' => (int)$r['room'],
                'last_name' => $r['last_name'],
                'first_name' => $r['first_name'],
                'patronymic' => $r['patronymic'],
            ],
            'fio' => fio_short($r['last_name'], $r['first_name']),
            'stay' => [
                'id' => $stayId,
                'started_on' => $r['started_on'],
                'white_until' => $r['white_until'],
                'carried' => (int)$r['carried'],
            ],
            'balance' => $balances[$residentId] ?? 0,
            'cells' => $layout['cells'],
            'worked' => $layout['worked'],
        ];
    }

    return [
        'dates' => $dates,
        'date_ids' => $dateIds,
        'residents' => $residents,
    ];
}

/** Поиск по фамилии или комнате сразу по всей общаге. */
function search_residents(PDO $pdo, string $q, int $limit = 20): array
{
    $q = trim($q);
    if ($q === '') {
        return [];
    }
    $like = '%' . $q . '%';
    $isRoom = (bool)preg_match('/^\d{1,3}$/', $q);
    $sql = 'SELECT id, room, last_name, first_name, patronymic, archived_at
            FROM residents
            WHERE archived_at IS NULL AND (last_name LIKE :q';
    $params = [':q' => $like];
    if ($isRoom) {
        $sql .= ' OR room = :room';
        $params[':room'] = (int)$q;
    }
    $sql .= ') ORDER BY room ASC, last_name ASC LIMIT ' . (int)$limit;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[] = [
            'id' => (int)$r['id'],
            'room' => (int)$r['room'],
            'last_name' => $r['last_name'],
            'first_name' => $r['first_name'],
            'patronymic' => $r['patronymic'],
            'fio' => fio_short($r['last_name'], $r['first_name']),
        ];
    }
    return $out;
}

/**
 * N для переселения: сколько половинок отработано.
 * Обычные отметки вне белого отрезка, оранжевые квадраты в таблице
 * и ранее перенесённые. Обязательные не считаются. То же число, что
 * «Отработано» в таблице и в «Проверить».
 */
function relocation_n(array $stay, array $dates, array $marks, array $oranges, string $today): int
{
    return layout_stay($stay, $dates, $marks, $oranges, $today)['worked'];
}
