<?php
declare(strict_types=1);

/**
 * Обязательные тесты расчёта квадратиков (раздел 3 ТЗ).
 * Запуск: php tests/layout_test.php
 *
 * Обозначения: Ф — фиолетовый, О — оранжевый, Ч — чёрный, Т — тёмный, Б — белый.
 */

require __DIR__ . '/../src/layout.php';

$failures = 0;
$passed = 0;

function d(int $day, int $month = 12, int $year = 2026): string
{
    return sprintf('%04d-%02d-%02d', $year, $month, $day);
}

/**
 * @param array $datesSpec [id => ['date'=>Y-m-d, 'mandatory'=>bool]]
 */
function dates_from(array $datesSpec): array
{
    $out = [];
    foreach ($datesSpec as $id => $spec) {
        $out[] = [
            'id' => $id,
            'date' => $spec['date'],
            'is_mandatory' => !empty($spec['mandatory']),
        ];
    }
    usort($out, static fn($a, $b) => strcmp($a['date'], $b['date']));
    return $out;
}

function units_from(array $specs): array
{
    $out = [];
    $i = 1;
    foreach ($specs as $spec) {
        $count = $spec['amount'] ?? 1;
        for ($k = 0; $k < $count; $k++) {
            $out[] = [
                'id' => $spec['unit_ids'][$k] ?? ($spec['unit_id'] ?? $i),
                'debit_id' => $spec['debit_id'] ?? 1,
                'eligible_from' => $spec['eligible_from'],
            ];
            $i++;
        }
    }
    return $out;
}

function check(string $name, array $actualColors, array $expectedColors): void
{
    global $failures, $passed;
    $n = count($expectedColors);
    $slice = array_slice($actualColors, 0, $n);
    if ($slice === $expectedColors) {
        echo "PASS  $name\n";
        $passed++;
    } else {
        echo "FAIL  $name\n";
        echo '      ожидалось: ' . implode(' ', $expectedColors) . "\n";
        echo '      получено:  ' . implode(' ', $slice) . "\n";
        if (count($actualColors) > $n) {
            echo '      полный ряд: ' . implode(' ', $actualColors) . "\n";
        }
        $failures++;
    }
}

function check_true(string $name, bool $cond, string $detail = ''): void
{
    global $failures, $passed;
    if ($cond) {
        echo "PASS  $name\n";
        $passed++;
    } else {
        echo "FAIL  $name" . ($detail !== '' ? " — $detail" : '') . "\n";
        $failures++;
    }
}

function colors(array $layout): array
{
    return array_map(static fn($c) => $c['color'], $layout['cells']);
}

// ---------------------------------------------------------------------------
// Тест 1. 01.12 отмечен; 02.12 списано 3; есть 05.12 → Ф, О(05.12), О, О, Ч
// ---------------------------------------------------------------------------
$stay1 = ['started_on' => d(1), 'white_until' => null, 'carried' => 0];
$dates1 = dates_from([
    1 => ['date' => d(1)],
    2 => ['date' => d(5)],
]);
$marks1 = [1 => true];
$queue1 = units_from([
    ['amount' => 3, 'unit_ids' => [11, 12, 13], 'debit_id' => 101, 'eligible_from' => d(2)],
]);
$layout1 = layout_stay($stay1, $dates1, $marks1, $queue1, d(2), 1);
check('1. отметка + списание 3', colors($layout1), [CELL_VIOLET, CELL_ORANGE, CELL_ORANGE, CELL_ORANGE, CELL_BLACK]);
check_true('1. первая половинка на дате 05.12', ($layout1['units'][11]['date'] ?? null) === d(5));
check_true('1. остальные половинки в пустых слотах', ($layout1['units'][12]['date'] ?? null) === null && ($layout1['units'][13]['date'] ?? null) === null);

// ---------------------------------------------------------------------------
// Тест 2. К тесту 1 добавлена обязательная 03.12 → Ф, Ч(обяз.), О, О, О
// ---------------------------------------------------------------------------
$dates2 = dates_from([
    1 => ['date' => d(1)],
    2 => ['date' => d(3), 'mandatory' => true],
    3 => ['date' => d(5)],
]);
$layout2 = layout_stay($stay1, $dates2, $marks1, $queue1, d(2), 1);
check('2. обязательная 03.12', colors($layout2), [CELL_VIOLET, CELL_BLACK, CELL_ORANGE, CELL_ORANGE, CELL_ORANGE]);

// ---------------------------------------------------------------------------
// Тест 3. Даты 01 и 05.12; списана 1 половинка 04.12; смотрим 05.12 и 06.12
//         05.12: Т, О;  06.12: Т, Ф
// ---------------------------------------------------------------------------
$stay3 = ['started_on' => d(1), 'white_until' => null, 'carried' => 0];
$dates3 = dates_from([
    1 => ['date' => d(1)],
    2 => ['date' => d(5)],
]);
$queue3 = units_from([
    ['amount' => 1, 'unit_id' => 21, 'debit_id' => 102, 'eligible_from' => d(4)],
]);
$layout3a = layout_stay($stay3, $dates3, [], $queue3, d(5), 1);
check('3a. смотрим 05.12', colors($layout3a), [CELL_DARK, CELL_ORANGE]);
$layout3b = layout_stay($stay3, $dates3, [], $queue3, d(6), 1);
check('3b. смотрим 06.12', colors($layout3b), [CELL_DARK, CELL_VIOLET]);

// ---------------------------------------------------------------------------
// Тест 4. Дата 01.12 без отметки; списано 02.12 → Т на 01.12, О в следующем слоте
// ---------------------------------------------------------------------------
$stay4 = ['started_on' => d(1), 'white_until' => null, 'carried' => 0];
$dates4 = dates_from([1 => ['date' => d(1)]]);
$queue4 = units_from([
    ['amount' => 1, 'unit_id' => 31, 'debit_id' => 103, 'eligible_from' => d(2)],
]);
$layout4 = layout_stay($stay4, $dates4, [], $queue4, d(3), 1);
check('4. прошедшая дата не занята списанием', colors($layout4), [CELL_DARK, CELL_ORANGE]);
check_true('4. половинка в следующем слоте', array_key_exists(31, $layout4['units']) && $layout4['units'][31]['date'] === null);

// ---------------------------------------------------------------------------
// Тест 5. Переезд 13.12, N=2; даты 01, 05, 08 (обяз.), 12.12 → Б, Ф, Б, Ф
// ---------------------------------------------------------------------------
$stay5 = ['started_on' => d(13), 'white_until' => d(12), 'carried' => 2];
$dates5 = dates_from([
    1 => ['date' => d(1)],
    2 => ['date' => d(5)],
    3 => ['date' => d(8), 'mandatory' => true],
    4 => ['date' => d(12)],
]);
$layout5 = layout_stay($stay5, $dates5, [], [], d(13), 1);
check('5. переселение N=2, L=12.12', colors($layout5), [CELL_WHITE, CELL_VIOLET, CELL_WHITE, CELL_VIOLET]);

// ---------------------------------------------------------------------------
// Тест 6. Переезд 08.12, N=7; обычные даты 01, 03, 05, 07.12; 1 перенесённая оранжевая
//         → 7 Ф подряд, затем О
// ---------------------------------------------------------------------------
$stay6 = ['started_on' => d(8), 'white_until' => d(7), 'carried' => 7];
$dates6 = dates_from([
    1 => ['date' => d(1)],
    2 => ['date' => d(3)],
    3 => ['date' => d(5)],
    4 => ['date' => d(7)],
]);
$queue6 = units_from([
    ['amount' => 1, 'unit_id' => 41, 'debit_id' => 104, 'eligible_from' => d(8)],
]);
$layout6 = layout_stay($stay6, $dates6, [], $queue6, d(8), 1);
check('6. N=7 с переносом', colors($layout6), [
    CELL_VIOLET, CELL_VIOLET, CELL_VIOLET, CELL_VIOLET,
    CELL_VIOLET, CELL_VIOLET, CELL_VIOLET,
    CELL_ORANGE,
]);
check_true('6. перенесённая оранжевая в пустом слоте', array_key_exists(41, $layout6['units']) && $layout6['units'][41]['date'] === null);

// ---------------------------------------------------------------------------
// Тест 7. К тесту 6 добавлены обычная 09.12 и обязательная 11.12
//         → Ф×4, Ф(09), Ч(11), Ф, Ф, О
// ---------------------------------------------------------------------------
$dates7 = dates_from([
    1 => ['date' => d(1)],
    2 => ['date' => d(3)],
    3 => ['date' => d(5)],
    4 => ['date' => d(7)],
    5 => ['date' => d(9)],
    6 => ['date' => d(11), 'mandatory' => true],
]);
$layout7 = layout_stay($stay6, $dates7, [], $queue6, d(8), 1);
check('7. добавлены 09.12 и обязательная 11.12', colors($layout7), [
    CELL_VIOLET, CELL_VIOLET, CELL_VIOLET, CELL_VIOLET,
    CELL_VIOLET,
    CELL_BLACK,
    CELL_VIOLET, CELL_VIOLET,
    CELL_ORANGE,
]);

// ---------------------------------------------------------------------------
// Тест 8. Переезд 06.12, N=1; даты 05, 08 (обяз.), 12.12 → Б, Ч, Ф
// ---------------------------------------------------------------------------
$stay8 = ['started_on' => d(6), 'white_until' => d(12), 'carried' => 1];
$dates8 = dates_from([
    1 => ['date' => d(5)],
    2 => ['date' => d(8), 'mandatory' => true],
    3 => ['date' => d(12)],
]);
$layout8 = layout_stay($stay8, $dates8, [], [], d(6), 1);
check('8. переселение N=1, обязательная после переезда', colors($layout8), [CELL_WHITE, CELL_BLACK, CELL_VIOLET]);

// ---------------------------------------------------------------------------
// Тест 9. Списано 01.12 на дату 05.12, дату отменили → О переходит в следующий слот
// ---------------------------------------------------------------------------
$stay9 = ['started_on' => d(1), 'white_until' => null, 'carried' => 0];
$dates9 = dates_from([1 => ['date' => d(5)]]); // дата 05.12 активна
$queue9 = units_from([
    ['amount' => 1, 'unit_id' => 51, 'debit_id' => 105, 'eligible_from' => d(1)],
]);
$layout9before = layout_stay($stay9, $dates9, [], $queue9, d(1), 1);
check('9a. до отмены даты — О на 05.12', colors($layout9before), [CELL_ORANGE]);
// дата отменена: в cols её больше нет
$layout9after = layout_stay($stay9, [], [], $queue9, d(2), 1);
check('9b. после отмены даты — О в следующем слоте', colors($layout9after), [CELL_ORANGE, CELL_BLACK]);
check_true('9b. половинка без даты', array_key_exists(51, $layout9after['units']) && $layout9after['units'][51]['date'] === null);

// ---------------------------------------------------------------------------
// Штраф: снимается последняя половинка, не размещённая на прошедшей дате
// ---------------------------------------------------------------------------
$stayF = ['started_on' => d(1), 'white_until' => null, 'carried' => 0];
$datesF = dates_from([
    1 => ['date' => d(1)],
    2 => ['date' => d(5)],
]);
$queueF = units_from([
    ['amount' => 3, 'unit_ids' => [61, 62, 63], 'debit_id' => 106, 'eligible_from' => d(1)],
]);
// 01.12 отметим, чтобы первая половинка встала на 05.12 (прошедшую) — нет,
// лучше без отметки: 01.12 = сегодняшняя дата, 05.12 прошлая.
$layoutF = layout_stay($stayF, $datesF, [], $queueF, d(6), 1);
// 01.12 < 06.12 → единица 61 на 01.12 (прошедшая, фиолетовая),
// 62 на 05.12 (прошедшая), 63 в пустом слоте (непрошедшая).
$target = layout_fine_target($layoutF, $queueF);
check_true('штраф снимает последнюю непрошедшую', $target !== null && $target['unit_id'] === 63, json_encode($target));
check_true('прошедшие половинки не снимаются штрафом', count($layoutF['units']) === 3 && $layoutF['units'][61]['past'] && $layoutF['units'][62]['past']);

// ---------------------------------------------------------------------------
// Отработано сейчас = carried + обычные отметки вне белого + половинки на прошедших
// ---------------------------------------------------------------------------
// в тесте 1: отметка 01.12 вне белого отрезка → worked = 1
check_true('worked: тест 1 = 1 (отметка)', $layout1['worked'] === 1, (string)$layout1['worked']);
// в тесте 3b: половинка 21 на 05.12 прошедшая → worked = 1
check_true('worked: тест 3b = 1', $layout3b['worked'] === 1, (string)$layout3b['worked']);
// в тесте 5: carried = 2, отметок нет → worked = 2
check_true('worked: тест 5 = carried', $layout5['worked'] === 2, (string)$layout5['worked']);

// ---------------------------------------------------------------------------
echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛЕНО: $failures, пройдено: $passed\n";
    exit(1);
}
echo "Все тесты пройдены: $passed\n";
exit(0);
