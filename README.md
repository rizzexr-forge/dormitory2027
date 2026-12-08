# Мини-приложение общежития

Telegram Mini App для учёта четырёхчасовых и мероприятий.
Чистый PHP 8.2+ без фреймворков, HTML, CSS, JavaScript. Из внешнего — только `https://telegram.org/js/telegram-web-app.js`.

## Структура

```text
config/config.example.php   токен, доступ к БД, часовой пояс
src/db.php                  единственное подключение к БД
src/auth.php                проверка initData и пользователя
src/permissions.php         права
src/layout.php              расчёт квадратиков (раздел 3 ТЗ)
src/actions/                обработчики по разделам
database/schema.sql
public/                     index.html, api.php, assets/ (css, js)
tests/layout_test.php       запуск обычным php
```

На веб открыта только папка `public/`. Настоящий `config.php` с секретами в архив проекта не кладётся.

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

## Тесты расчёта

```bash
php tests/layout_test.php
```

Две части, PHP с расширениями для MySQL не нужен:

- **Расчёт квадратиков** (настоящий `src/layout.php`): фиолетовые, оранжевые
  на своих датах, белый отрезок, обязательные, тёмные, чёрные, перенесённые.
  Отдельно проверяется, что оранжевый остаётся оранжевым и после наступления
  даты, и «Отработано» = перенесённые + отметки вне белого + оранжевые.
- **Правила баланса**: модель тех же правил, что выполняют SQL-транзакции
  в `src/actions` (списание на баланс, траты на даты, штрафы, снятие оранжевых,
  отмена даты, FIFO, `request_id`, `balance_after`). Покрывает обязательные
  случаи: траты при балансе 0 и на обязательной/будущей дате, возврат
  половинок, обязательный комментарий штрафа, отсутствие дублей при двойном
  нажатии, сводку истории с балансом.

Сами SQL-транзакции тесты не выполняют — для этого нужна база (см. ручную
проверку).

## Ручная проверка

Помимо тестов расчёта, проверьте в Telegram на телефоне:

- подделанный и просроченный `initData` (запрос без валидной подписи должен получить отказ);
- пользователя не из таблицы `users` (экран «Нет доступа» с Telegram ID);
- чужой этаж через прямой запрос к API (ответ 403);
- «Засчитать» на оранжевом квадрате (сервер отклоняет);
- «Засч. списанную» при балансе 0 (кнопка неактивна, сервер отклоняет);
- «Засч. списанную» на обязательной дате (кнопка не показывается, сервер отклоняет);
- «Засч. списанную» на будущей дате (нельзя);
- снятие оранжевой (квадрат пропал, половинка вернулась на баланс);
- штраф без комментария (отклонён) и штраф при балансе 0 («Нечего забирать»);
- двойную отправку списания (второй запрос не создаёт дубль);
- комментарий с HTML-кодом (выводится как текст);
- переход даты в 00:00 по Минску (оранжевый остаётся оранжевым);
- отмену даты и перенос даты в будущее при фиолетовых и оранжевых
  (предупреждение показывает их раздельно, половинки возвращаются на баланс);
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
  (вне публичной папки), пользователю детали не показываются. Токен и `initData` не логируются.
- Все изменения записываются в `audit_log`.
