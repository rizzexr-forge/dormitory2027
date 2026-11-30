<?php
declare(strict_types=1);

/**
 * «Проверить»: таблица по всей общаге.
 * Половинки — по разделу 3; обязательные, тёмные, белые и оранжевые не входят.
 * Мероприятие считается посещённым для участников начиная с его даты.
 */

require_once __DIR__ . '/common.php';

function action_check(array $ctx, array $query): array
{
    $pdo = db();
    $today = app_today();

    $stmt = $pdo->query(
        'SELECT s.id AS stay_id, s.resident_id, s.floor, s.started_on, s.white_until, s.carried,
                r.id AS rid, r.room, r.last_name, r.first_name
         FROM stays s
         JOIN residents r ON r.id = s.resident_id
         WHERE s.ended_at IS NULL AND r.archived_at IS NULL
         ORDER BY r.room ASC, r.last_name ASC, r.first_name ASC'
    );
    $rows = $stmt->fetchAll();
    $stayIds = array_map(static fn($r) => (int)$r['stay_id'], $rows);
    $residentIds = array_map(static fn($r) => (int)$r['rid'], $rows);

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
            "SELECT id, debit_id, stay_id, eligible_from FROM debit_units
             WHERE stay_id IN ($in) AND removed_at IS NULL ORDER BY id ASC"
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
        $floor = (int)$r['floor'];
        $layout = layout_stay(
            [
                'started_on' => $r['started_on'],
                'white_until' => $r['white_until'],
                'carried' => (int)$r['carried'],
            ],
            $floorDates[$floor] ?? [],
            $marks[$stayId] ?? [],
            $queue[$stayId] ?? [],
            $today
        );
        $out[] = [
            'resident_id' => (int)$r['rid'],
            'room' => (int)$r['room'],
            'fio' => fio_short($r['last_name'], $r['first_name']),
            'last_name' => $r['last_name'],
            'first_name' => $r['first_name'],
            'worked' => $layout['worked'],
            'events' => $eventsVisited[(int)$r['rid']] ?? 0,
        ];
    }

    return [
        'today' => $today,
        'rows' => $out,
    ];
}
