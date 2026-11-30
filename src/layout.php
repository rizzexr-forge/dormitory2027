<?php
declare(strict_types=1);

/**
 * Расчёт квадратиков (раздел 3 ТЗ).
 *
 * Цвета и позиции не хранятся: сервер каждый раз вычисляет их из дат,
 * отметок и списанных половинок. Эту функцию используют таблица этажа,
 * «Штраф», «Проверить» и переселение.
 */

/** Белый: время до заселения на этот этаж. */
const CELL_WHITE = 'white';
/** Фиолетовый: отметка, перенесённая или отработанная половинка. */
const CELL_VIOLET = 'violet';
/** Тёмно-фиолетовый: дата прошла, нет ни отметки, ни списания. */
const CELL_DARK = 'dark';
/** Оранжевый: активная списанная половинка. */
const CELL_ORANGE = 'orange';
/** Чёрный: даты нет или дата сегодня/в будущем без отметки. */
const CELL_BLACK = 'black';

/**
 * Полный расчёт квадратиков одного проживания.
 *
 * @param array $stay    started_on (Y-m-d), white_until (Y-m-d|null), carried (int)
 * @param array $dates   неотменённые даты этажа по возрастанию:
 *                       [['id'=>int,'date'=>'Y-m-d','is_mandatory'=>bool], ...]
 * @param array $marks   отметки: [duty_date_id => true]
 * @param array $queue   неснятые половинки по порядку создания:
 *                       [['id'=>int,'debit_id'=>int,'eligible_from'=>'Y-m-d'], ...]
 * @param string $today  сегодняшний день (Y-m-d) по Europe/Minsk
 * @param int   $spare   запас пустых квадратов после размещения очереди
 *
 * @return array{
 *   cells: list<array{column:int,date:?string,duty_date_id:?int,mandatory:bool,color:string,
 *                     source:string,unit_id:?int,debit_id:?int}>,
 *   units: array<int, array{column:int,date:?string,past:bool}>,
 *   worked: int
 * }
 */
function layout_stay(
    array $stay,
    array $dates,
    array $marks,
    array $queue,
    string $today,
    int $spare = 3
): array {
    $startedOn = (string)$stay['started_on'];
    $whiteUntil = isset($stay['white_until']) && $stay['white_until'] !== null
        ? (string)$stay['white_until']
        : null;
    $carried = max(0, (int)$stay['carried']);

    // zone — даты из cols, где date <= white_until
    $zone = [];
    $regular = [];
    if ($whiteUntil !== null && $whiteUntil !== '') {
        foreach ($dates as $d) {
            if ($d['date'] <= $whiteUntil) {
                $zone[$d['id']] = true;
                if (!$d['is_mandatory']) {
                    $regular[] = $d['id'];
                }
            }
        }
    }

    // painted — последние min(carried, count(regular)) дат из regular
    $paintedCount = min($carried, count($regular));
    $painted = [];
    if ($paintedCount > 0) {
        foreach (array_slice($regular, -$paintedCount) as $id) {
            $painted[$id] = true;
        }
    }
    $overflow = $carried - $paintedCount;

    $cells = [];
    $unitPlacement = [];
    $queueIdx = 0;
    $queueCount = count($queue);

    $place = static function (array $c) use (
        &$overflow,
        &$queue,
        &$queueIdx,
        &$queueCount,
        &$unitPlacement,
        &$cells,
        $today,
        $marks,
        $painted,
        $zone,
        $startedOn
    ): void {
        $isMandatory = !empty($c['mandatory']);
        $inZone = $c['duty_date_id'] !== null && isset($zone[$c['duty_date_id']]);
        $hasMark = $c['duty_date_id'] !== null && isset($marks[$c['duty_date_id']]);
        $isPast = $c['date'] !== null && $c['date'] < $today;
        $col = count($cells);

        // Правило обязательной даты
        $mandatoryRule = false;
        if ($isMandatory) {
            if ($inZone) {
                // Обязательная в белом отрезке работает как для всех,
                // если она в день переезда или позже; иначе остаётся белой.
                if ($c['date'] >= $startedOn) {
                    $mandatoryRule = true;
                }
            } else {
                $mandatoryRule = true;
            }
        }

        if ($inZone && !$mandatoryRule) {
            if ($c['duty_date_id'] !== null && isset($painted[$c['duty_date_id']])) {
                $cells[] = layout_cell($col, $c, CELL_VIOLET, 'carried', null, null);
            } else {
                $cells[] = layout_cell($col, $c, CELL_WHITE, 'before', null, null);
            }
            return;
        }

        if ($mandatoryRule) {
            if ($hasMark) {
                $cells[] = layout_cell($col, $c, CELL_VIOLET, 'mark', null, null);
            } elseif ($isPast) {
                $cells[] = layout_cell($col, $c, CELL_DARK, 'miss', null, null);
            } else {
                $cells[] = layout_cell($col, $c, CELL_BLACK, 'empty', null, null);
            }
            return;
        }

        if ($hasMark) {
            $cells[] = layout_cell($col, $c, CELL_VIOLET, 'mark', null, null);
            return;
        }

        if ($overflow > 0) {
            $overflow--;
            $cells[] = layout_cell($col, $c, CELL_VIOLET, 'carried', null, null);
            return;
        }

        if ($queueIdx < $queueCount) {
            $u = $queue[$queueIdx];
            $fits = $c['date'] === null || $c['date'] >= $u['eligible_from'];
            if ($fits) {
                $queueIdx++;
                $unitPlacement[$u['id']] = [
                    'column' => $col,
                    'date' => $c['date'],
                    'past' => $isPast,
                ];
                if ($isPast) {
                    $cells[] = layout_cell($col, $c, CELL_VIOLET, 'debit', (int)$u['id'], (int)$u['debit_id']);
                } else {
                    $cells[] = layout_cell($col, $c, CELL_ORANGE, 'debit', (int)$u['id'], (int)$u['debit_id']);
                }
                return;
            }
        }

        if ($c['date'] !== null && $isPast) {
            $cells[] = layout_cell($col, $c, CELL_DARK, 'miss', null, null);
            return;
        }

        $cells[] = layout_cell($col, $c, CELL_BLACK, 'empty', null, null);
    };

    // Даты слева направо
    foreach ($dates as $d) {
        $place([
            'date' => $d['date'],
            'duty_date_id' => (int)$d['id'],
            'mandatory' => !empty($d['is_mandatory']),
        ]);
    }

    // Пустые слоты: пока не разместятся overflow и вся queue, плюс запас
    $need = $overflow + ($queueCount - $queueIdx) + max(0, $spare);
    for ($i = 0; $i < $need; $i++) {
        $place([
            'date' => null,
            'duty_date_id' => null,
            'mandatory' => false,
        ]);
    }

    // Отработано сейчас = carried + обычные отметки вне белого отрезка
    // + половинки на прошедших датах. Только по текущему проживанию.
    $worked = $carried;
    foreach ($dates as $d) {
        if (
            empty($d['is_mandatory'])
            && isset($marks[$d['id']])
            && !isset($zone[$d['id']])
        ) {
            $worked++;
        }
    }
    foreach ($unitPlacement as $u) {
        if ($u['past']) {
            $worked++;
        }
    }

    return [
        'cells' => $cells,
        'units' => $unitPlacement,
        'worked' => $worked,
    ];
}

/**
 * Штраф: последняя в порядке очереди половинка, не размещённая на прошедшей дате.
 *
 * @return array{unit_id:int,column:int,date:?string,past:bool}|null
 */
function layout_fine_target(array $layout, array $queue): ?array
{
    $target = null;
    foreach ($queue as $u) {
        $p = $layout['units'][(int)$u['id']] ?? null;
        if ($p === null) {
            continue;
        }
        if (!$p['past']) {
            $target = [
                'unit_id' => (int)$u['id'],
                'column' => $p['column'],
                'date' => $p['date'],
                'past' => $p['past'],
            ];
        }
    }
    return $target;
}

function layout_cell(
    int $column,
    array $c,
    string $color,
    string $source,
    ?int $unitId,
    ?int $debitId
): array {
    return [
        'column' => $column,
        'date' => $c['date'],
        'duty_date_id' => $c['duty_date_id'],
        'mandatory' => !empty($c['mandatory']),
        'color' => $color,
        'source' => $source,
        'unit_id' => $unitId,
        'debit_id' => $debitId,
    ];
}
