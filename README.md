# Мини-приложение общежития

Telegram Mini App для учёта четырёхчасовых и мероприятий.
Чистый PHP 8.2+ без фреймворков, HTML, CSS, JavaScript. Из внешнего — только `https://telegram.org/js/telegram-web-app.js`.

## Структура

```text
config/config.example.php        токен, доступ к БД, часовой пояс
config/config.test.example.php   конфиг для интеграционных тестов
src/db.php                       единственное подключение к БД
src/auth.php                     проверка initData и пользователя
src/permissions.php              права
src/layout.php                   расчёт квадратиков (раздел 3 ТЗ)
src/actions/                     обработчики по разделам
database/schema.sql
database/test_data.sql           тестовые жильцы (в прод НЕ импортировать)
storage/relocations/             JSON-история переселений (создаётся сама)
public/                          index.html, api.php, assets/ (css, js)
tests/layout_test.php            быстрые тесты, обычный php
tests/integration_test.php       интеграционные тесты (нужна MySQL/MariaDB)
```

**Репозиторий приватный.** Настоящий `config/config.php`, `config/config.test.php`
и токен бота в git не кладутся (`.gitignore`). Если токен бота когда-либо
попадал в коммиты — **перевыпустите его в BotFather**. Папки `logs/` и
`storage/` в git тоже не входят; в `logs/` лежит только пустой `.gitkeep`.

## Установка PHP

Нужен PHP 8.2+ с расширениями `pdo_mysql`, `mbstring`, `json` (обычно входят в стандартную сборку).

- **Ubuntu/Debian:** `sudo apt install php8.2-fpm php8.2-mysql php8.2-mbstring`
- **Windows:** сборка с сайта [windows.php.net](https://windows.php.net/download/) или `winget install PHP.PHP.8.2`
- Проверка: `php -v` — версия 8.2 или выше.

## Импорт базы

1. Создайте пустую базу MySQL 8 или MariaDB 10.6+ (например, в phpMyAdmin).
2. Создайте пользователя БД **не root** только с правами на эту базу:
   `GRANT SELECT, INSERT, UPDATE, DELETE ON dormitory.* TO 'dormitory_app'@'localhost';`
3. Импортируйте `database/schema.sql` через phpMyAdmin в пустую базу без правок
   (файл не содержит `CREATE DATABASE`).
4. Скопируйте `config/config.example.php` в `config/config.php` и заполните:
   токен бота, доступ к БД. Часовой пояс менять не нужно — `Europe/Minsk`.

## BotFather и HTTPS

1. Создайте бота через [@BotFather](https://t.me/BotFather), получите токен.
2. Разверните приложение на HTTPS-домене (Mini App работает только по HTTPS).
   Корень веб-сервера указывайте на папку `public/`.
3. В BotFather: `/newapp` (или `/myapps` → выберите бота → Web App) и укажите
   URL вида `https://example.com/`. Для отладки можно использовать
   `http://localhost:8080` через `/setmenubutton` или настройки приложения.
4. Политика встраивания (CSP `frame-ancestors`) уже разрешает Telegram Web —
   отдельно настраивать не нужно.

### Apache

`public/.htaccess` уже содержит нужные заголовки (CSP, nosniff) и запрет листинга.
Включите `mod_headers` и `AllowOverride All` для папки `public/`.

### nginx

Настройте root на `public/` и добавьте заголовки:

```nginx
server {
  listen 443 ssl;
  server_name example.com;
  root /var/www/dormitory/public;
  index index.html;

  location / {
    try_files $uri $uri/ =404;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "no-referrer" always;
    add_header Content-Security-Policy "default-src 'self'; script-src 'self' https://telegram.org; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors https://web.telegram.org https://webk.telegram.org https://webz.telegram.org https://*.telegram.org" always;
  }

  # HTML/CSS/JS не кэшировать жёстко — правки подхватываются сразу
  location ~* \.(css|js)$ {
    add_header Cache-Control "no-cache, must-revalidate, max-age=0" always;
  }
  location ~* \.(html)$ {
    add_header Cache-Control "no-store, no-cache, must-revalidate, max-age=0" always;
  }

  location ~ \.php$ {
    fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_param HTTP_AUTHORIZATION $http_authorization;
  }
}
```

Важно: `fastcgi_param HTTP_AUTHORIZATION $http_authorization;` — иначе PHP не увидит
заголовок `Authorization` и все запросы будут «Нет доступа».

## Первый админ

Первого админа добавляют в базу вручную. В `database/schema.sql` внизу есть
закомментированный пример:

```sql
INSERT INTO users (tg_id, last_name, first_name, is_admin)
VALUES (123456789, 'Иванов', 'Иван', 1);
```

Узнать свой Telegram ID: откройте приложение без учётной записи — экран «Нет доступа»
покажет ID и кнопку «Скопировать ID» (ID выводится только после проверки подписи Telegram).

Последнего активного админа нельзя удалить или лишить прав.

## Тесты

### Быстрые (MySQL не нужна)

```bash
php tests/layout_test.php
```

Настоящий `src/layout.php`: фиолетовые отметки,
оранжевые квадраты на своих датах, обязательные, тёмные, чёрные.
Отдельно проверяется, что оранжевый остаётся оранжевым после наступления
даты, и «Отработано» = отметки и оранжевые только на обычных датах.

### Интеграционные (нужна тестовая MySQL/MariaDB)

```bash
php tests/integration_test.php
```

Тесты вызывают **настоящие** `action_*` против базы из `config/config.test.php`
(скопируйте `config/config.test.example.php`) или переменных окружения
`DORM_TEST_DSN` / `DORM_TEST_USER` / `DORM_TEST_PASS`. База будет очищена
и заполнена заново — указывайте отдельную тестовую, никогда не боевую.

Покрытие: баланс и оранжевые квадраты, штрафы, отмена даты, обязательные
даты (прошлые нельзя делать обязательными, при оранжевых — нельзя),
переселение (тот же этаж / другой этаж, JSON-история, суффиксия имён,
безопасные имена, сбой записи файла, двойной запрос), инвариант
`balance_log.balance_after` = свободные `debit_units` = `resident_balance()`.

## Переселение и JSON-история

Переезд **на другой этаж** закрывает старое проживание и открывает новое
с чистой строки: без перенесённых фиолетовых и без «N». Баланс свободных
половинок остаётся у жильца. История человека на старом этаже сохраняется
в JSON-файл (UTF-8, `JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE`):

- папка `storage/relocations/` (путь — `relocation_dir` в `config/config.php`),
  создаётся автоматически с правами 0750, файлы 0640; в git не входит;
- имя — «Фамилия Имя.json», например `Иванов Иван.json`; разрешены буквы,
  цифры, пробел и дефис, всё остальное вырезается; при совпадении имени
  добавляется суффикс ` 2`, ` 3` (файл не перезаписывается);
- содержимое: ФИО, старая/новая комната и этаж, кто и когда переселял,
  `present_dates` (фиолетовые отметки), `debit_dates` (оранжевые),
  `mandatory_dates`, `balance_at_move`;
- файл пишется **до** commit транзакции (временный файл + `rename`);
  если запись не удалась — переселение не выполняется, если commit не
  удался — файл удаляется. Имя файла попадает в `audit_log`.

Переезд **в пределах этажа** меняет только комнату, файл не создаётся.
Восстановление из архива — тоже чистое проживание с сегодняшнего дня,
без файла.

## Ручная проверка

Помимо быстрых и интеграционных тестов, проверьте в Telegram на телефоне:

- подделанный и просроченный `initData` (запрос без валидной подписи должен получить отказ);
- пользователя не из таблицы `users` (экран «Нет доступа» с Telegram ID);
- чужой этаж через прямой запрос к API (ответ 403);
- «Засчитать» на оранжевом квадрате (сервер отклоняет);
- «Засч. списанную» при балансе 0 (кнопка неактивна, сервер отклоняет);
- «Засч. списанную» на обязательной дате (кнопка не показывается, сервер отклоняет);
- «Засч. списанную» на будущей дате (нельзя);
- снятие оранжевой (квадрат пропал, половинка вернулась на баланс);
- снятие оранжевой после переселения («Проживание закрыто»);
- штраф без комментария (отклонён) и штраф при балансе 0 («Нечего забирать»);
- двойную отправку списания (второй запрос не создаёт дубль);
- комментарий с HTML-кодом (выводится как текст);
- переход даты в 00:00 по Минску (оранжевый остаётся оранжевым);
- перевод обычной прошедшей даты в обязательную (чекбокс заблокирован, сервер отклоняет);
- перевод даты с оранжевыми в обязательную («сначала снимите их»);
- отмену даты и перенос даты в будущее при фиолетовых и оранжевых
  (предупреждение показывает их раздельно, половинки возвращаются на баланс);
- переселение на другой этаж (жилец исчезает со старого, появляется на новом
  с чистой строкой, JSON-файл в `storage/relocations/`);
- повторный переезд того же человека (создаётся файл с суффиксом « 2»);
- «Историю списаний»: остаток в конце списка совпадает с балансом в карточке.

## Безопасность

- Авторизация по подписи `initData` (заголовок `Authorization: tma <initData>` с каждым запросом),
  `auth_date` не старше 24 часов. Без cookie, изменения только через POST.
- Только PDO с подготовленными запросами, `ATTR_EMULATE_PREPARES = false`.
- В интерфейсе текст из базы выводится через `textContent`, в PHP — через `htmlspecialchars`.
- Списание, штраф, траты и снятие половинок, переселение — в транзакциях
  с блокировкой строки жильца (`FOR UPDATE`);
  `request_id` защищает от двойного нажатия.
- Лимит частоты запросов, CSP и `nosniff`. Ошибки пишутся в `logs/app.log`
  (вне публичной папки), пользователю детали не показываются. Токен, `initData`
  и содержимое JSON-файлов переселений не логируются.
- Все изменения записываются в `audit_log`.
