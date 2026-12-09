<?php
declare(strict_types=1);

/**
 * Интеграционные тесты: настоящие action_* и SQL (MySQL/MariaDB).
 *
 * Запуск: php tests/integration_test.php
 * Параметры: config/config.test.php (см. config.test.example.php)
 * или переменные окружения DORM_TEST_DSN / DORM_TEST_USER / DORM_TEST_PASS.
 *
 * Тесты СОЗДАЮТ и ОЧИЩАЮТ таблицы базы из конфига — не указывайте боевую.
 * Проверяются: правила баланса, обязательные даты, оранжевые квадраты,
 * переселение с JSON-историей и инвариант
 * «balance_log.balance_after = свободные debit_units = resident_balance()».
 */

// ---------------------------------------------------------------------------
// Конфигурация: config.test.php или переменные окружения
// ---------------------------------------------------------------------------
$configPath = getenv('DORM_CONFIG') ?: (__DIR__ . '/../config/config.test.php');

if (!is_file($configPath)) {
    // Дополнительный путь через переменные окружения без файла
    $dsn = getenv('DORM_TEST_DSN');
    if ($dsn === false || $dsn === '') {
        fwrite(
            STDERR,
            "Нет config/config.test.php и переменных DORM_TEST_DSN/DORM_TEST_USER/DORM_TEST_PASS.\n"
            . "Скопируйте config/config.test.example.php в config/config.test.php и заполните.\n"
        );
        exit(2);
    }
    // Временный конфиг в памяти недоступен — пишем файл только ради require
    $configPath = sys_get_temp_dir() . '/dormitory_test_config.php';
    $user = getenv('DORM_TEST_USER') ?: 'root';
    $pass = getenv('DORM_TEST_PASS') ?: '';
    file_put_contents($configPath, '<?php return ' . var_export([
        'bot_token' => '123456:test_token',
        'db' => [
            'host' => '127.0.0.1',
            'port' => 3306,
            'name' => 'dormitory_test',
            'user' => $user,
            'pass' => $pass,
            'charset' => 'utf8mb4',
        ],
        'timezone' => 'Europe/Minsk',
        'log_file' => sys_get_temp_dir() . '/dormitory_test.log',
        'relocation_dir' => sys_get_temp_dir() . '/dormitory_relocations_test',
    ], true) . ';');
}

putenv('DORM_CONFIG=' . $configPath);

require __DIR__ . '/../src/actions/common.php';
require __DIR__ . '/../src/actions/duty.php';
require __DIR__ . '/../src/actions/debits.php';
require __DIR__ . '/../src/actions/relocation.php';
require __DIR__ . '/../src/actions/check.php';
require __DIR__ . '/../src/actions/admin.php';

$failures = 0;
$passed = 0;
$skipped = 0;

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

function skip(string $name, string $why): void
{
    global $skipped;
    echo "SKIP  $name — $why\n";
    $skipped++;
}

function expect_fail(string $name, callable $fn, string $expectMessage = ''): void
{
    try {
        $fn();
        check_true($name, false, 'ожидалась ошибка, но операция прошла');
    } catch (Throwable $e) {
        $ok = $expectMessage === '' || $e->getMessage() === $expectMessage;
        check_true($name, $ok, 'получено: ' . $e->getMessage() . ' (' . get_class($e) . ')');
    }
}

/** Дата со сдвигом от сегодня (Y-m-d). */
function rel(int $days): string
{
    return date('Y-m-d', strtotime(app_today() . sprintf(' %+d days', $days)));
}

function req_id(string $tag): string
{
    static $i = 0;
    return 'itest-' . $tag . '-' . (++$i);
}

function ctx_admin(): array
{
    return [
        'user' => [
            'id' => 1,
            'tg_id' => 1,
            'last_name' => 'Тестов',
            'first_name' => 'Админ',
            'is_admin' => true,
        ],
        'managed' => [2, 3, 4, 5],
    ];
}

/** Сброс схемы: удалить все таблицы и импортировать schema.sql. */
function reset_schema(): void
{
    $pdo = db();
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string)$table) . '`');
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

    $schemaPath = dirname(__DIR__) . '/database/schema.sql';
    $sql = (string)file_get_contents($schemaPath);
    foreach (explode("\n", $sql) as $line) {
        // строки-комментарии вырезаются, чтобы «;» внутри них не мешали
        $line = (string)preg_replace('/--.*$/', '', $line);
        foreach (explode(';', $line) as $stmt) {
            $stmt = trim($stmt);
            if ($stmt !== '') {
                $pdo->exec($stmt);
            }
        }
    }
}

/** Первый пользователь (админ) — автор записей. */
function seed_user(): void
{
    db()->exec(
        "INSERT INTO users (id, tg_id, last_name, first_name, is_admin)
         VALUES (1, 1, 'Тестов', 'Админ', 1)"
    );
}

/** Жилец с проживанием (fixture; started_on можно задать в прошлом). */
function seed_resident(int $room, string $last, string $first, string $startedOn): int
{
    $pdo = db();
    $stmt = $pdo->prepare(
        'INSERT INTO residents (room, last_name, first_name) VALUES (:r, :l, :f)'
    );
    $stmt->execute([':r' => $room, ':l' => $last, ':f' => $first]);
    $residentId = (int)$pdo->lastInsertId();
    $stmt = $pdo->prepare(
        'INSERT INTO stays (resident_id, floor, started_on) VALUES (:r, :f, :s)'
    );
    $stmt->execute([':r' => $residentId, ':f' => room_floor($room), ':s' => $startedOn]);
    return $residentId;
}

/** Дата этажа (fixture; можно задать обязательной в прошлом). */
function seed_date(int $floor, string $date, bool $mandatory = false): int
{
    $pdo = db();
    $stmt = $pdo->prepare(
        'INSERT INTO duty_dates (floor, duty_date, is_mandatory, created_by)
         VALUES (:f, :d, :m, 1)'
    );
    $stmt->execute([':f' => $floor, ':d' => $date, ':m' => $mandatory ? 1 : 0]);
    return (int)$pdo->lastInsertId();
}

/** Инвариант: последний balance_after = свободные половинки = сумма операций. */
function assert_invariant(string $name, int $residentId): void
{
    $pdo = db();
    $free = resident_balance($pdo, $residentId);

    $stmt = $pdo->prepare('SELECT balance_after FROM balance_log WHERE resident_id = :r ORDER BY id DESC LIMIT 1');
    $stmt->execute([':r' => $residentId]);
    $last = $stmt->fetchColumn();
    $last = $last === false || $last === null ? 0 : (int)$last;

    $stmt = $pdo->prepare('SELECT COALESCE(SUM(delta), 0) FROM balance_log WHERE resident_id = :r');
    $stmt->execute([':r' => $residentId]);
    $sum = (int)$stmt->fetchColumn();

    check_true("$name: balance_after ($last) = свободные ($free)", $last === $free);
    check_true("$name: сумма операций ($sum) = баланс ($free)", $sum === $free);
}

/** Инвариант «нет расходящихся данных» + число свободных. */
function balance_of(int $residentId): int
{
    return resident_balance(db(), $residentId);
}

function stays_active_count(int $residentId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM stays WHERE resident_id = :r AND ended_at IS NULL');
    $stmt->execute([':r' => $residentId]);
    return (int)$stmt->fetchColumn();
}

function attendance_count(int $stayId, ?string $kind = null): int
{
    if ($kind === null) {
        $stmt = db()->prepare('SELECT COUNT(*) FROM attendance WHERE stay_id = :s');
        $stmt->execute([':s' => $stayId]);
    } else {
        $stmt = db()->prepare('SELECT COUNT(*) FROM attendance WHERE stay_id = :s AND kind = :k');
        $stmt->execute([':s' => $stayId, ':k' => $kind]);
    }
    return (int)$stmt->fetchColumn();
}

function floor_resident_row(int $floor, int $residentId): ?array
{
    $data = floor_table_data(db(), $floor, app_today());
    foreach ($data['residents'] as $row) {
        if ((int)$row['resident']['id'] === $residentId) {
            return $row;
        }
    }
    return null;
}

function cleanup_relocation_dir(): void
{
    $dir = app_config()['relocation_dir'] ?? '';
    if ($dir === '' || !is_dir($dir)) {
        return;
    }
    foreach (glob($dir . '/*') ?: [] as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
}

// ---------------------------------------------------------------------------
// Подготовка
// ---------------------------------------------------------------------------
echo "— Подготовка схемы и данных —\n";
reset_schema();
seed_user();
cleanup_relocation_dir();
check_true('схема импортирована', (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1);

$ctx = ctx_admin();

function stay_id_of(int $residentId): int
{
    $stmt = db()->prepare('SELECT id FROM stays WHERE resident_id = :r AND ended_at IS NULL');
    $stmt->execute([':r' => $residentId]);
    return (int)$stmt->fetchColumn();
}

function resident_room(int $residentId): int
{
    $stmt = db()->prepare('SELECT room FROM residents WHERE id = :id');
    $stmt->execute([':id' => $residentId]);
    return (int)$stmt->fetchColumn();
}

// ===========================================================================
echo "\n— 1. Баланс, оранжевые квадраты, штрафы —\n";

$ivanov = seed_resident(201, 'Иванов', 'Иван', rel(-10));
$sid = stay_id_of($ivanov);
$datePast1 = seed_date(2, rel(-4), false);
$datePast2 = seed_date(2, rel(-3), false);
$dateToday = seed_date(2, rel(0), false);
$dateFuture = seed_date(2, rel(2), false);
$dateMandatory = seed_date(2, rel(-1), true);
$dateFree = seed_date(2, rel(-5), false);

// 1. Списание +3 → в таблице ничего не появилось, баланс 3
$res = action_create_debit($ctx, [
    'resident_id' => $ivanov, 'amount' => 3, 'comment' => 'тест: уборка',
    'request_id' => req_id('debit'),
]);
check_true('1. списание +3: баланс 3', ($res['balance'] ?? null) === 3, json_encode($res));
check_true('1. квадратов не появилось', attendance_count($sid) === 0);
assert_invariant('1', $ivanov);

// 2. Потратить на дату → оранжевый, баланс 2, «отработано» +1
$before = floor_resident_row(2, $ivanov);
$res = action_spend_debit($ctx, [
    'date_id' => $dateToday, 'stay_id' => $sid, 'request_id' => req_id('sp'),
]);
check_true('2. трата: баланс 2', ($res['balance'] ?? null) === 2, json_encode($res));
check_true('2. оранжевый квадрат стоит', attendance_count($sid, 'debit') === 1);
$after = floor_resident_row(2, $ivanov);
check_true(
    '2. отработано +1',
    $after['worked'] === $before['worked'] + 1,
    $before['worked'] . '→' . $after['worked']
);
assert_invariant('2', $ivanov);

// 3. Оранжевый остаётся оранжевым и на следующий день
$att = stay_attendance(db(), $sid);
$layoutDates = array_map(
    static fn($d) => ['id' => $d['id'], 'date' => $d['date'], 'is_mandatory' => $d['is_mandatory']],
    floor_dates(db(), 2)
);
foreach ([-1, 0, 1] as $shift) {
    $layout = layout_stay($layoutDates, $att['marks'], $att['oranges'], rel($shift));
    $orange = 0;
    foreach ($layout['cells'] as $c) {
        if ($c['color'] === CELL_ORANGE) {
            $orange++;
        }
    }
    check_true('3. оранжевый цел при сдвиге дня ' . $shift, $orange === 1);
}

// 4. Снять оранжевую → баланс +1, квадрат пропал
$stmt = db()->prepare('SELECT debit_unit_id FROM attendance WHERE stay_id = :s AND kind = \'debit\'');
$stmt->execute([':s' => $sid]);
$unitId = (int)$stmt->fetchColumn();
$res = action_unspend_debit($ctx, ['unit_id' => $unitId, 'request_id' => req_id('un')]);
check_true('4. снятие оранжевой: баланс 3', ($res['balance'] ?? null) === 3, json_encode($res));
check_true('4. квадрат пропал', attendance_count($sid, 'debit') === 0);
assert_invariant('4', $ivanov);

// 5. Истощаем баланс и проверяем отказы
action_spend_debit($ctx, ['date_id' => $dateToday, 'stay_id' => $sid, 'request_id' => req_id('sp')]);
action_spend_debit($ctx, ['date_id' => $datePast1, 'stay_id' => $sid, 'request_id' => req_id('sp')]);
action_spend_debit($ctx, ['date_id' => $datePast2, 'stay_id' => $sid, 'request_id' => req_id('sp')]);
check_true('5. баланс 0', balance_of($ivanov) === 0, (string)balance_of($ivanov));
expect_fail(
    '5a. при балансе 0 — «Нет списанных половинок»',
    static fn() => action_spend_debit($ctx, [
        'date_id' => $dateFree, 'stay_id' => $sid, 'request_id' => req_id('sp'),
    ]),
    'Нет списанных половинок'
);
expect_fail(
    '5b. на обязательную дату тратить нельзя',
    static fn() => action_spend_debit($ctx, [
        'date_id' => $dateMandatory, 'stay_id' => $sid, 'request_id' => req_id('sp'),
    ]),
    'На обязательную дату списанную половинку ставить нельзя'
);
expect_fail(
    '5c. на будущую дату тратить нельзя',
    static fn() => action_spend_debit($ctx, [
        'date_id' => $dateFuture, 'stay_id' => $sid, 'request_id' => req_id('sp'),
    ]),
    'Нельзя тратить половинку на будущую дату'
);

// 6. Штраф: комментарий обязателен, −1 с баланса, квадраты не трогает
action_create_debit($ctx, [
    'resident_id' => $ivanov, 'amount' => 1, 'comment' => 'тест: ещё',
    'request_id' => req_id('debit'),
]);
$marksBefore = attendance_count($sid, 'present') + attendance_count($sid, 'debit');
expect_fail(
    '6a. штраф без комментария',
    static fn() => action_create_fine($ctx, [
        'resident_id' => $ivanov, 'comment' => '   ', 'request_id' => req_id('fine'),
    ]),
    'Не заполнено поле comment'
);
$res = action_create_fine($ctx, [
    'resident_id' => $ivanov, 'comment' => 'тест: штраф', 'request_id' => req_id('fine'),
]);
check_true('6b. штраф −1 с баланса (стало 0)', ($res['balance'] ?? null) === 0, json_encode($res));
check_true('6c. квадраты не тронуты', attendance_count($sid) === $marksBefore);
expect_fail(
    '6d. при балансе 0 — «Нечего забирать»',
    static fn() => action_create_fine($ctx, [
        'resident_id' => $ivanov, 'comment' => 'ещё', 'request_id' => req_id('fine'),
    ]),
    'Нечего забирать'
);
assert_invariant('6', $ivanov);

// 7. Отмена даты: фиолетовая удалена, оранжевая удалена, половинка вернулась
$petrov = seed_resident(203, 'Петров', 'Пётр', rel(-10));
$sidP = stay_id_of($petrov);
$dateBoth = seed_date(2, rel(-2), false);
action_mark($ctx, ['date_id' => $dateBoth, 'stay_id' => $sidP, 'request_id' => req_id('mk')]);
action_create_debit($ctx, [
    'resident_id' => $ivanov, 'amount' => 1, 'comment' => 'тест: одна',
    'request_id' => req_id('debit'),
]);
action_spend_debit($ctx, ['date_id' => $dateBoth, 'stay_id' => $sid, 'request_id' => req_id('sp')]);
$balBeforeCancel = balance_of($ivanov);
$res = action_cancel_date($ctx, [
    'id' => $dateBoth, 'confirmed_delete_marks' => true, 'request_id' => req_id('cd'),
]);
check_true('7. отметка и оранжевая удалены', ($res['marks_deleted'] ?? 0) === 1 && ($res['oranges_deleted'] ?? 0) === 1, json_encode($res));
check_true('7. половинка вернулась на баланс', balance_of($ivanov) === $balBeforeCancel + 1, (string)balance_of($ivanov));
assert_invariant('7', $ivanov);

// 8. Двойное нажатие (один request_id) не создаёт дубль
$rid = req_id('dup');
$res1 = action_create_debit($ctx, [
    'resident_id' => $petrov, 'amount' => 1, 'comment' => 'тест: дубль', 'request_id' => $rid,
]);
$res2 = action_create_debit($ctx, [
    'resident_id' => $petrov, 'amount' => 1, 'comment' => 'тест: дубль', 'request_id' => $rid,
]);
check_true('8a. второе списание — дубль', ($res2['duplicate'] ?? false) === true, json_encode($res2));
check_true('8b. половинка одна', balance_of($petrov) === 1, (string)balance_of($petrov));
$ridSp = req_id('dup-sp');
action_spend_debit($ctx, ['date_id' => $datePast1, 'stay_id' => $sidP, 'request_id' => $ridSp]);
$res = action_spend_debit($ctx, ['date_id' => $datePast1, 'stay_id' => $sidP, 'request_id' => $ridSp]);
check_true('8c. повторная трата не создала дубль', ($res['duplicate'] ?? false) === true || attendance_count($sidP, 'debit') === 1);
check_true('8d. оранжевый один', attendance_count($sidP, 'debit') === 1);
assert_invariant('8', $petrov);

// 9. История: операции полные, balance_after совпадает с балансом
$hist = action_resident_history($ctx, ['resident_id' => $ivanov]);
check_true('9a. история не пустая', count($hist['history']) > 0, (string)count($hist['history']));
check_true('9b. баланс карточки = балансу', $hist['balance'] === balance_of($ivanov));
check_true('9c. остаток последней операции = баланс', $hist['history'][0]['balance_after'] === $hist['balance']);
$types = array_map(static fn($e) => $e['type'], $hist['history']);
check_true('9d. типы операций известны', count(array_diff($types, ['credit', 'spend', 'unspend', 'fine', 'date_return'])) === 0, implode(',', $types));
assert_invariant('9', $ivanov);

// ===========================================================================
echo "\n— 2. Обязательные даты (A1) —\n";

// 2.1 Обычную прошедшую нельзя сделать обязательной при создании
expect_fail(
    '2.1 add_date: прошлая обязательная',
    static fn() => action_add_date($ctx, [
        'floor' => 2, 'date' => rel(-6), 'is_mandatory' => true, 'request_id' => req_id('ad'),
    ]),
    'Прошедшую дату нельзя сделать обязательной'
);

// 2.2 Будущую обязательную создать можно
$res = action_add_date($ctx, [
    'floor' => 2, 'date' => rel(6), 'is_mandatory' => true, 'request_id' => req_id('ad'),
]);
check_true('2.2 add_date: будущая обязательная', !empty($res['id']), json_encode($res));

// 2.3 Обычную прошедшую нельзя превратить в обязательную (итоговая пара «дата, флаг»)
$dateOrdinaryPast = seed_date(2, rel(-7), false);
expect_fail(
    '2.3 update_date: прошлая → обязательная',
    static fn() => action_update_date($ctx, [
        'id' => $dateOrdinaryPast, 'is_mandatory' => true, 'request_id' => req_id('ud'),
    ]),
    'Прошедшую дату нельзя сделать обязательной'
);

// 2.4 На дате с оранжевыми обязательную сделать нельзя
$dateWithOrange = seed_date(2, rel(-8), false);
action_create_debit($ctx, [
    'resident_id' => $petrov, 'amount' => 1, 'comment' => 'тест: оранжевая',
    'request_id' => req_id('debit'),
]);
action_spend_debit($ctx, [
    'date_id' => $dateWithOrange, 'stay_id' => $sidP, 'request_id' => req_id('sp'),
]);
expect_fail(
    '2.4 update_date: на дате есть списанные',
    static fn() => action_update_date($ctx, [
        'id' => $dateWithOrange, 'is_mandatory' => true, 'request_id' => req_id('ud'),
    ]),
    'На дате есть списанные половинки — сначала снимите их'
);

// 2.5 Перенос уже обязательной даты в прошлое не ограничивается
$dateMandatoryFuture = seed_date(2, rel(8), true);
$res = action_update_date($ctx, [
    'id' => $dateMandatoryFuture, 'date' => rel(-9), 'is_mandatory' => true, 'request_id' => req_id('ud'),
]);
check_true('2.5 перенос уже обязательной разрешён', ($res['id'] ?? null) === $dateMandatoryFuture, json_encode($res));

// 2.6 Обязательная → обычная не ограничивается
$res = action_update_date($ctx, [
    'id' => $dateMandatoryFuture, 'is_mandatory' => false, 'request_id' => req_id('ud'),
]);
check_true('2.6 обязательная → обычная', ($res['id'] ?? null) === $dateMandatoryFuture, json_encode($res));

// 2.7 Снять оранжевую, затем обязательную сделать можно
$res = action_unspend_debit($ctx, [
    'unit_id' => (int)db()->query(
        "SELECT debit_unit_id FROM attendance WHERE stay_id = $sidP AND kind = 'debit'"
    )->fetchColumn(),
    'request_id' => req_id('un'),
]);
$res = action_update_date($ctx, [
    'id' => $dateWithOrange, 'is_mandatory' => true, 'request_id' => req_id('ud'),
]);
check_true('2.7 после снятия оранжевой можно сделать обязательной', ($res['id'] ?? null) === $dateWithOrange, json_encode($res));

// ===========================================================================
echo "\n— 3. Переселение и JSON-история —\n";

$anna = seed_resident(305, 'Сидорова', 'Анна', rel(-20));
$sidA = stay_id_of($anna);
$dPresent1 = seed_date(3, rel(-10), false);
$dOrange = seed_date(3, rel(-5), false);
$dPresent2 = seed_date(3, rel(-2), false);
action_create_debit($ctx, [
    'resident_id' => $anna, 'amount' => 2, 'comment' => 'тест: до переезда',
    'request_id' => req_id('debit'),
]);
action_mark($ctx, ['date_id' => $dPresent1, 'stay_id' => $sidA, 'request_id' => req_id('mk')]);
action_spend_debit($ctx, ['date_id' => $dOrange, 'stay_id' => $sidA, 'request_id' => req_id('sp')]);
action_mark($ctx, ['date_id' => $dPresent2, 'stay_id' => $sidA, 'request_id' => req_id('mk')]);
$balanceAnna = balance_of($anna); // 1 свободная из 2
check_true('3.0 фикстура: баланс 1', $balanceAnna === 1, (string)$balanceAnna);

$relocDir = (string)(app_config()['relocation_dir'] ?? '');
$filesBefore = count(glob($relocDir . '/*') ?: []);

// 3.1 Тот же этаж: меняется только комната, файл не создаётся
$stayBefore = stay_id_of($anna);
$res = action_relocation_do($ctx, [
    'resident_id' => $anna, 'room' => '306', 'request_id' => req_id('rel'),
]);
check_true('3.1 тот же этаж', ($res['same_floor'] ?? null) === true && ($res['file'] ?? null) === null, json_encode($res));
check_true('3.1 комната сменилась', resident_room($anna) === 306);
check_true('3.1 проживание то же', stay_id_of($anna) === $stayBefore);
check_true('3.1 отметки и оранжевые на месте', attendance_count($sidA) === 3);
check_true('3.1 файл не создан', count(glob($relocDir . '/*') ?: []) === $filesBefore);
assert_invariant('3.1', $anna);

// 3.2 Другой этаж: чистая строка, история в JSON
$res = action_relocation_do($ctx, [
    'resident_id' => $anna, 'room' => '412', 'request_id' => req_id('rel'),
]);
check_true('3.2 файл создан', ($res['file'] ?? '') === 'Сидорова Анна.json', json_encode($res));
check_true('3.2 старое проживание закрыто', stays_active_count($anna) === 1 && stay_id_of($anna) !== $sidA);
check_true('3.2 исчезла со старого этажа', floor_resident_row(3, $anna) === null);
$row = floor_resident_row(4, $anna);
check_true('3.2 появилась на новом этаже', $row !== null);
check_true('3.2 worked = 0 (чистая строка)', $row !== null && $row['worked'] === 0, $row === null ? 'нет строки' : (string)$row['worked']);

$jsonFile = $relocDir . '/Сидорова Анна.json';
check_true('3.2 файл существует', is_file($jsonFile), $jsonFile);
$json = is_file($jsonFile) ? json_decode((string)file_get_contents($jsonFile), true) : [];
check_true('3.2 present_dates', ($json['present_dates'] ?? null) === [rel(-10), rel(-2)], json_encode($json['present_dates'] ?? null));
check_true('3.2 debit_dates', ($json['debit_dates'] ?? null) === [rel(-5)], json_encode($json['debit_dates'] ?? null));
check_true('3.2 old_room / old_floor', ($json['old_room'] ?? null) === 305 && ($json['old_floor'] ?? null) === 3);
check_true('3.2 balance_at_move', ($json['balance_at_move'] ?? null) === $balanceAnna, json_encode($json['balance_at_move'] ?? null));

// 3.3 Оранжевую закрытого проживания снять нельзя
$stmt = db()->prepare('SELECT debit_unit_id FROM attendance WHERE stay_id = :s AND kind = \'debit\'');
$stmt->execute([':s' => $sidA]);
$closedUnit = (int)$stmt->fetchColumn();
expect_fail(
    '3.3 «Снять оранжевую» закрытого проживания',
    static fn() => action_unspend_debit($ctx, ['unit_id' => $closedUnit, 'request_id' => req_id('un')]),
    'Проживание закрыто'
);

// 3.4 Баланс не изменился, оранжевые старого проживания не вернулись
check_true('3.4 баланс сохранился', balance_of($anna) === $balanceAnna, (string)balance_of($anna));
check_true('3.4 оранжевый остался в закрытом проживании', attendance_count($sidA, 'debit') === 1);
assert_invariant('3.4', $anna);

// 3.5 Отмена даты на старом этаже после переезда не меняет баланс
action_cancel_date($ctx, [
    'id' => $dOrange, 'confirmed_delete_marks' => true, 'request_id' => req_id('cd'),
]);
check_true('3.5 баланс не изменился', balance_of($anna) === $balanceAnna, (string)balance_of($anna));
check_true('3.5 оранжевый закрытого проживания цел', attendance_count($sidA, 'debit') === 1);
assert_invariant('3.5', $anna);

// 3.6 Повторный переезд того же человека → файл с суффиксом « 2»
$res = action_relocation_do($ctx, [
    'resident_id' => $anna, 'room' => '510', 'request_id' => req_id('rel'),
]);
check_true('3.6 повторный переезд: «Сидорова Анна 2.json»', ($res['file'] ?? '') === 'Сидорова Анна 2.json', json_encode($res));

// 3.7 Опасные символы в имени → безопасное имя внутри папки
$evil = seed_resident(501, '../etc/passwd "x"', 'a/b', rel(-20));
$action = action_relocation_do($ctx, [
    'resident_id' => $evil, 'room' => '401', 'request_id' => req_id('rel'),
]);
$evilName = (string)($action['file'] ?? '');
check_true(
    '3.7 имя без разделителей и ..',
    $evilName !== '' && strpos($evilName, '/') === false && strpos($evilName, '\\') === false && strpos($evilName, '..') === false,
    $evilName
);
check_true('3.7 файл внутри папки переселений', $evilName !== '' && is_file($relocDir . '/' . $evilName), $relocDir . '/' . $evilName);
check_true(
    '3.7 базовое имя очищено',
    relocation_file_base(['id' => 1, 'last_name' => '../etc/passwd "x"', 'first_name' => 'a/b']) === 'etc passwd x ab',
    relocation_file_base(['id' => 1, 'last_name' => '../etc/passwd "x"', 'first_name' => 'a/b'])
);

// 3.8 Сбой записи файла → переселения нет
$sidorov = seed_resident(520, 'Сидоров', 'Сергей', rel(-20));
$sidS = stay_id_of($sidorov);
@chmod($relocDir, 0555);
if (is_writable($relocDir)) {
    skip('3.8 сбой записи файла', 'ОС не запрещает запись в каталог (например, Windows)');
} else {
    expect_fail(
        '3.8 запись истории не удалась',
        static fn() => action_relocation_do($ctx, [
            'resident_id' => $sidorov, 'room' => '420', 'request_id' => req_id('rel'),
        ]),
        'Не удалось сохранить историю жильца'
    );
    check_true('3.8 проживание не закрыто', stays_active_count($sidorov) === 1 && stay_id_of($sidorov) === $sidS);
}
@chmod($relocDir, 0750);

// 3.9 Двойной запрос с одним request_id → одно переселение, один файл
$ridRel = req_id('rel-dup');
$filesBeforeP = count(glob($relocDir . '/Сидоров*') ?: []);
$res1 = action_relocation_do($ctx, [
    'resident_id' => $sidorov, 'room' => '420', 'request_id' => $ridRel,
]);
$res2 = action_relocation_do($ctx, [
    'resident_id' => $sidorov, 'room' => '420', 'request_id' => $ridRel,
]);
check_true('3.9a. второй запрос — дубль', ($res2['duplicate'] ?? false) === true, json_encode($res2));
check_true('3.9b. файл один', count(glob($relocDir . '/Сидоров*') ?: []) === $filesBeforeP + 1);
check_true('3.9c. проживание одно активное', stays_active_count($sidorov) === 1);
assert_invariant('3.9', $sidorov);

// ===========================================================================
echo "\n— Итог —\n";
if ($failures > 0) {
    echo "ПРОВАЛЕНО: $failures, пройдено: $passed, пропущено: $skipped\n";
    exit(1);
}
echo "Все тесты пройдены: $passed, пропущено: $skipped\n";
exit(0);


