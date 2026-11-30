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

    $marks = [];
    $queue = [];
    if ($stayIds) {
        $in = implode(',', array_fill(0, count($stayIds), '?'));
        $stmt = $pdo->prepare("SELECT stay_id, duty_date_id FROM attendance WHERE stay_id IN ($in)");
        $stmt->execute($stayIds);
        foreach ($stmt->fetchAll() as $m) {
            $marks[(int)$m['stay_id']][(int)$m['duty_date_id']] = true;
        }

        $stmt = $pdo->prepare(
            "SELECT u.id, u.debit_id, u.stay_id, u.eligible_from
             FROM debit_units u
             WHERE u.stay_id IN ($in) AND u.removed_at IS NULL
             ORDER BY u.id ASC"
        );
        $stmt->execute($stayIds);
        foreach ($stmt->fetchAll() as $u) {
            $queue[(int)$u['stay_id']][] = [
                'id' => (int)$u['id'],
                'debit_id' => (int)$u['debit_id'],
                'eligible_from' => $u['eligible_from'],
            ];
        }
    }

    $layoutDates = array_map(
        static fn($d) => ['id' => $d['id'], 'date' => $d['date'], 'is_mandatory' => $d['is_mandatory']],
        $dates
    );

    $residents = [];
    foreach ($rows as $r) {
        $stayId = (int)$r['stay_id'];
        $layout = layout_stay(
            [
                'started_on' => $r['started_on'],
                'white_until' => $r['white_until'],
                'carried' => (int)$r['carried'],
            ],
            $layoutDates,
            $marks[$stayId] ?? [],
            $queue[$stayId] ?? [],
            $today
        );
        $residents[] = [
            'resident' => [
                'id' => (int)$r['rid'],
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
 * Обычные отметки (сегодняшняя входит), отработанные списания и ранее
 * перенесённые. Обязательные не считаются.
 */
function relocation_n(array $stay, array $dates, array $marks, array $queue, string $today): int
{
    $n = max(0, (int)$stay['carried']);
    foreach ($dates as $d) {
        if (!$d['is_mandatory'] && isset($marks[$d['id']])) {
            $n++;
        }
    }
    $layout = layout_stay($stay, $dates, $marks, $queue, $today);
    foreach ($layout['units'] as $u) {
        if ($u['past']) {
            $n++;
        }
    }
    return $n;
}
