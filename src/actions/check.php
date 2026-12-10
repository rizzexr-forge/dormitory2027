<?php
declare(strict_types=1);

/**
 * «Проверить»: таблица по всей общаге.
 * «Половинки» — квадратики, которые стоят по факту: фиолетовые отметки
 * и оранжевые квадраты на обычных датах. Обязательные не считаются.
 * «Баланс» — списанные половинки, которые ещё не потрачены.
 * «Мероприятия» — посещённые начиная с даты.
 */

require_once __DIR__ . '/common.php';

function action_check(array $ctx, array $query): array
{
    $pdo = db();
    $today = app_today();

    $stmt = $pdo->query(
        'SELECT s.id AS stay_id, s.resident_id, s.floor, s.started_on,
                r.id AS rid, r.room, r.last_name, r.first_name
         FROM stays s
         JOIN residents r ON r.id = s.resident_id
         WHERE s.ended_at IS NULL AND r.archived_at IS NULL
         ORDER BY r.room ASC, r.last_name ASC, r.first_name ASC'
    );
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

    // Даты каждого этажа
    $floorDates = [];
    foreach (FLOORS as $f) {
        $dates = floor_dates($pdo, $f);
        $floorDates[$f] = array_map(
            static fn($d) => ['id' => $d['id'], 'date' => $d['date'], 'is_mandatory' => $d['is_mandatory']],
            $dates
        );
    }

    // Посещённые мероприятия: начиная с даты мероприятия, удалённые не считаются
    $eventsVisited = [];
    if ($residentIds) {
        $placeholders = [];
        $params = [':today' => $today];
        foreach ($residentIds as $i => $rid) {
            $placeholders[] = ":r$i";
            $params[":r$i"] = $rid;
        }
        $stmt = $pdo->prepare(
            'SELECT ep.resident_id, COUNT(*) AS c
             FROM event_participants ep
             JOIN events e ON e.id = ep.event_id
             WHERE ep.resident_id IN (' . implode(',', $placeholders) . ')
               AND e.deleted_at IS NULL
               AND e.event_date <= :today
             GROUP BY ep.resident_id'
        );
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $r) {
            $eventsVisited[(int)$r['resident_id']] = (int)$r['c'];
        }
    }

    $out = [];
    foreach ($rows as $r) {
        $stayId = (int)$r['stay_id'];
        $residentId = (int)$r['rid'];
        $floor = (int)$r['floor'];
        $layout = layout_stay(
            $floorDates[$floor] ?? [],
            $attendance[$stayId]['marks'] ?? [],
            $attendance[$stayId]['oranges'] ?? [],
            $today
        );
        $out[] = [
            'resident_id' => $residentId,
            'room' => (int)$r['room'],
            'fio' => fio_short($r['last_name'], $r['first_name']),
            'last_name' => $r['last_name'],
            'first_name' => $r['first_name'],
            'worked' => $layout['worked'],
            'balance' => $balances[$residentId] ?? 0,
            'events' => $eventsVisited[$residentId] ?? 0,
        ];
    }

    return [
        'today' => $today,
        'rows' => $out,
    ];
}
