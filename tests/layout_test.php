<?php
declare(strict_types=1);

/**
 * Быстрые тесты расчёта квадратиков (src/layout.php).
 * Запуск: php tests/layout_test.php — сервер и MySQL не нужны.
 *
 * Правила: фиолетовый = отметка, оранжевый = списанная половинка на своей
 * дате, тёмный = прошедшая пустая, чёрный = сегодня/будущая пустая.
 * Белых квадратов нет. «Отработано» = отметки и оранжевые на обычных
 * датах; обязательные не считаются. Оранжевый не перекрашивается со временем.
 *
 * Обозначения: Ф — фиолетовый, О — оранжевый, Ч — чёрный, Т — тёмный.
 * Быстрые проверки правил баланса и SQL-транзакций — в tests/integration_test.php.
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
// 1. Пустая строка: тёмные прошедшие, чёрные сегодня/будущие
// ---------------------------------------------------------------------------
$dates = dates_from([
    1 => ['date' => d(5)],                  // прошлая пустая → Т
    2 => ['date' => d(7), 'mandatory' => true], // обязательная прошлая → Т
    3 => ['date' => d(10)],                 // сегодня → Ч
    4 => ['date' => d(20)],                 // будущая → Ч
]);
$layout = layout_stay($dates, [], [], d(10), 1);
check('1. тёмные и чёрные, без белых', colors($layout), [
    CELL_DARK, CELL_DARK, CELL_BLACK, CELL_BLACK, CELL_BLACK,
]);
check_true('1. worked = 0', $layout['worked'] === 0, (string)$layout['worked']);

// ---------------------------------------------------------------------------
// 2. Отметка и оранжевый на своих датах
// ---------------------------------------------------------------------------
$oranges = [3 => ['unit_id' => 11, 'debit_id' => 101]]; // 10.12
$layout = layout_stay($dates, [1 => true], $oranges, d(10), 1);
check('2. отметка 05.12 и оранжевый 10.12', colors($layout), [
    CELL_VIOLET, CELL_DARK, CELL_ORANGE, CELL_BLACK, CELL_BLACK,
]);
check_true('2. worked = отметка + оранжевый', $layout['worked'] === 2, (string)$layout['worked']);

// ---------------------------------------------------------------------------
// 3. Оранжевый не перекрашивается со временем (в 00:00 и позже)
// ---------------------------------------------------------------------------
$layoutD10 = layout_stay($dates, [], $oranges, d(10), 1);
$layoutD11 = layout_stay($dates, [], $oranges, d(11), 1);
$layoutD12 = layout_stay($dates, [], $oranges, d(12), 1);
check('3a. 10.12 (дата) — оранжевый', colors($layoutD10), [CELL_DARK, CELL_DARK, CELL_ORANGE, CELL_BLACK]);
check('3b. 11.12 — всё ещё оранжевый', colors($layoutD11), [CELL_DARK, CELL_DARK, CELL_ORANGE, CELL_BLACK]);
check('3c. 12.12 — оранжевый не стал фиолетовым', colors($layoutD12), [CELL_DARK, CELL_DARK, CELL_ORANGE, CELL_BLACK]);

// ---------------------------------------------------------------------------
// 4. Обязательные: отметка видна, но не считается; оранжевая не считается
// ---------------------------------------------------------------------------
$layout = layout_stay($dates, [1 => true, 2 => true], $oranges, d(10), 1);
check('4. отметка на обязательной — фиолетовая', colors($layout), [
    CELL_VIOLET, CELL_VIOLET, CELL_ORANGE, CELL_BLACK, CELL_BLACK,
]);
check_true('4. worked = 2 (обязательная не считается)', $layout['worked'] === 2, (string)$layout['worked']);

// ---------------------------------------------------------------------------
// 5. Два оранжевых — два отдельных квадрата (без склейки)
// ---------------------------------------------------------------------------
$dates2 = dates_from([
    1 => ['date' => d(6)],
    2 => ['date' => d(7)],
]);
$oranges2 = [
    1 => ['unit_id' => 21, 'debit_id' => 201],
    2 => ['unit_id' => 22, 'debit_id' => 201],
];
$layout = layout_stay($dates2, [], $oranges2, d(7), 1);
check('5. два оранжевых — два квадрата', colors($layout), [CELL_ORANGE, CELL_ORANGE, CELL_BLACK]);
check_true(
    '5. у каждого своя половинка',
    $layout['cells'][0]['unit_id'] === 21 && $layout['cells'][1]['unit_id'] === 22
);
check_true('5. worked = 2', $layout['worked'] === 2, (string)$layout['worked']);

// ---------------------------------------------------------------------------
// 6. Отметка на прошедшей дате считается, на обязательной — нет
// ---------------------------------------------------------------------------
$dates3 = dates_from([
    1 => ['date' => d(5)],
    2 => ['date' => d(6), 'mandatory' => true],
]);
$layout = layout_stay($dates3, [1 => true, 2 => true], [], d(10), 1);
check('6. обе отметки фиолетовые', colors($layout), [CELL_VIOLET, CELL_VIOLET, CELL_BLACK]);
check_true('6. worked = 1 (обязательная не считается)', $layout['worked'] === 1, (string)$layout['worked']);

// ---------------------------------------------------------------------------
// 7. Пустые «запасные» квадраты справа
// ---------------------------------------------------------------------------
$layout = layout_stay(dates_from([1 => ['date' => d(6)]]), [], [], d(6), 3);
check('7. запасные чёрные справа', colors($layout), [CELL_BLACK, CELL_BLACK, CELL_BLACK, CELL_BLACK]);

echo "\n";
if ($failures > 0) {
    echo "ПРОВАЛЕНО: $failures, пройдено: $passed\n";
    exit(1);
}
echo "Все тесты пройдены: $passed\n";
exit(0);
