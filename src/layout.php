<?php
declare(strict_types=1);

/**
 * Расчёт квадратиков (раздел 3 ТЗ).
 *
 * Цвета и позиции не хранятся: сервер каждый раз вычисляет их из дат,
 * отметок и оранжевых квадратов. Белых квадратов нет: прошедшая пустая —
 * тёмная, сегодня/будущая пустая — чёрная, отметка — фиолетовая,
 * списанная половинка — оранжевая ровно на своей дате.
 *
 * Эту функцию используют таблица этажа и «Проверить».
 */

/** Фиолетовый: отметка «засчитать по ФИО». */
const CELL_VIOLET = 'violet';
/** Тёмно-фиолетовый: дата прошла, нет ни отметки, ни списания. */
const CELL_DARK = 'dark';
/** Оранжевый: списанная половинка, поставленная вручную на эту дату. */
const CELL_ORANGE = 'orange';
/** Чёрный: даты нет или дата сегодня/в будущем без отметки. */
const CELL_BLACK = 'black';

/**
 * Полный расчёт квадратиков одного проживания.
 *
 * @param array $dates   неотменённые даты этажа по возрастанию:
 *                       [['id'=>int,'date'=>'Y-m-d','is_mandatory'=>bool], ...]
 * @param array $marks   фиолетовые отметки: [duty_date_id => true]
 * @param array $oranges оранжевые квадраты: [duty_date_id => ['unit_id'=>int,'debit_id'=>int]]
 * @param string $today  сегодняшний день (Y-m-d) по Europe/Minsk
 * @param int   $spare   запас пустых квадратов справа
 *
 * @return array{
 *   cells: list<array{column:int,date:?string,duty_date_id:?int,mandatory:bool,color:string,
 *                     source:string,unit_id:?int,debit_id:?int}>,
 *   worked: int
 * }
 */
function layout_stay(
    array $dates,
    array $marks,
    array $oranges,
    string $today,
    int $spare = 3
): array {
    $cells = [];

    $place = static function (array $c) use (&$cells, $today, $marks, $oranges): void {
        $isMandatory = !empty($c['mandatory']);
        $hasMark = $c['duty_date_id'] !== null && isset($marks[$c['duty_date_id']]);
        $orange = $c['duty_date_id'] !== null ? ($oranges[$c['duty_date_id']] ?? null) : null;
        $isPast = $c['date'] !== null && $c['date'] < $today;
        $col = count($cells);

        if ($isMandatory) {
            // Оранжевая на обязательной дате не должна возникать
            // (spend_debit и перевод даты в обязательные это запрещают).
            if ($hasMark) {
                $cells[] = layout_cell($col, $c, CELL_VIOLET, 'mark', null, null);
            } elseif ($orange !== null) {
                $cells[] = layout_cell($col, $c, CELL_ORANGE, 'debit', (int)$orange['unit_id'], (int)$orange['debit_id']);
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

        if ($orange !== null) {
            $cells[] = layout_cell($col, $c, CELL_ORANGE, 'debit', (int)$orange['unit_id'], (int)$orange['debit_id']);
            return;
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

    // Пустые «запасные» квадраты справа
    for ($i = 0; $i < max(0, $spare); $i++) {
        $place([
            'date' => null,
            'duty_date_id' => null,
            'mandatory' => false,
        ]);
    }

    // «Отработано» = фиолетовые отметки и оранжевые квадраты,
    // реально стоящие на обычных датах. Обязательные не считаются.
    $worked = 0;
    foreach ($cells as $cell) {
        if ($cell['mandatory']) {
            continue;
        }
        if ($cell['source'] === 'mark' || $cell['color'] === CELL_ORANGE) {
            $worked++;
        }
    }

    return [
        'cells' => $cells,
        'worked' => $worked,
    ];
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
