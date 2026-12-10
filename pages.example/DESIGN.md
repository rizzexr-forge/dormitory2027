# Дизайн-справочник

**Зачем:** когда прилетает скрин новой страницы — читать этот файл **вместе со скрином**
и реализовывать страницу в этих же токенах и отступах. Каждое новое визуальное
решение добавлять в раздел «Решения» внизу, чтобы справочник не отставал от дизайна.

**Обновлять здесь:**
- новые цвета / токены;
- отступы, размеры, радиусы, шрифты;
- новые компоненты (кнопки, поля, карточки, пустые состояния);
- договорённости (формат имени, что не рисовать, поведение кнопок).

---

## 1. Где что лежит

| Файл | Что это |
|---|---|
| `pages.example/main.html` | эталонный макет главной страницы (отсюда сняты все значения ниже) |
| `pages.example/e-Ukraine-Regular.otf` | шрифт e-Ukraine; рабочая копия — `public/assets/fonts/e-Ukraine-Regular.otf` |
| `public/assets/css/home.css` | **актуальный** дизайн-стиль (новые страницы делаем сюда / на этих токенах) |
| `public/assets/css/app.css` | старый стиль (таблицы, модалки, формы) — живёт, пока страницы не переведены |
| `public/assets/js/app.js` | `ICONS` — текущий набор SVG-иконок (сторонние не подключаем) |

Перевод страниц на новый стиль — **постепенно**, сейчас живут оба CSS.

---

## 2. Токены (JSON)

```json
{
  "color": {
    "page":      "#171717",
    "surface":   "#202020",
    "surface-2": "#222222",
    "text":      "#f5f5f5",
    "muted":     "#929292",

    "tile-ink":    "#171717",
    "tile-purple": "#6500ed",
    "tile-lime":   "#aaff00",
    "tile-orange": "#ff8500",
    "tile-red":    "#ff3b0a",
    "tile-blue":   "#79a9c9",
    "tile-gray":   "#505057",
    "tile-teal":   "#00c9b1"
  },

  "font": {
    "family": "e-Ukraine",
    "file":   "e-Ukraine-Regular.otf",
    "note":   "только Regular (400); жирные начертания — синтетика браузера"
  },

  "radius": {
    "screen-card": "25px",
    "icon-tile":   "13px",
    "button":      "15px"
  },

  "layout": {
    "screen-max-width":   "456px",
    "screen-padding-x":   "16px",
    "screen-padding-bottom": "72px",
    "screen-padding-x-narrow": "12px",
    "narrow-breakpoint":  "380px",
    "wide-breakpoint":    "600px"
  }
}
```

В CSS токены лежат в `home.css` → `:root`. **Новые цвета не выдумывать** —
если на скрине новый оттенок, добавить токен сюда и в `:root`, назвать по смыслу
(`--tile-*` для плиток, `--text/--muted/--surface*` для поверхностей).

---

## 3. Типографика

| Роль | Размер / интерлиньяж | Трекинг | Начертание | Цвет |
|---|---|---|---|---|
| `h1` (имя, заголовок экрана) | 42px / 1.16 | −1.45px | 750 | `--text` |
| `h1` на узких (≤380px) | 36px / 1.16 | −1.45px | 750 | `--text` |
| Заголовок пункта / карточки (`menu-name`) | 22px / 1.12 | −0.45px | 700 | `--text` |
| То же на узких | 20px | −0.45px | 700 | `--text` |
| Подпись / описание (`menu-description`) | 15.5px / 1.2 | −0.12px | 450 | `--muted` |
| То же на узких | 14px | −0.12px | 450 | `--muted` |

- Шрифт: `e-Ukraine` (`@font-face` в `home.css`), fallback: `-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif`.
- `-webkit-font-smoothing: antialiased`.
- Заголовки — плотные (отрицательный трекинг), подписи — обычные, приглушённые.

---

## 4. Отступы и размеры (ключевые)

**Экран (`.screen`)**
- `max-width: 456px`, по центру;
- `padding: 0 16px 72px` (на узких ≤380px — по бокам `12px`);
- фон: `radial-gradient(ellipse at 50% 43%, rgba(0,0,0,.16), transparent 68%)` + `--page`;
- на широких ≥600px — тень вокруг экрана `0 0 50px rgba(0,0,0,.35)`;
- сверху шапку приложения **не рисовать** — в Telegram уже есть своя (крестик, название).

**Контент (`main`)**
- `padding-top: 23px`;
- `h1`: `margin: 0 0 17px 19px` (лишние 19px слева — заголовок утоплен сильнее карточек;
  на узких `margin-left: 14px`).

**Группа карточек (`.menu-group`)**
- `border-radius: 25px`, фон `--surface`, тень `0 7px 22px rgba(0,0,0,.13)`;
- между группами **23px** (`margin: 23px 0`), последняя группа снизу без отступа;
- внутренних паддингов нет — пункты прижаты к краям, разделены линиями.

**Пункт (`.menu-item`)**
- `min-height: 94px`, `padding: 17px 20px`, `gap: 21px` (иконка ↔ текст);
- на узких: `gap: 16px`, `padding-left: 16px`;
- разделитель между пунктами: `border-top: 1px solid rgba(0,0,0,.2)` + внутренняя
  световая линия `inset 0 1px 0 rgba(255,255,255,.012)`;
- нажатие: фон `rgba(255,255,255,.035)`, переход `.16s ease`.

**Иконка-плитка (`.icon-tile`)**
- `43×43px`, `border-radius: 13px`, flex не сжимается (`flex: 0 0 43px`);
- SVG внутри: `23×23px`, `stroke-width: 2.1`, `stroke-linecap/linejoin: round`,
  `fill: none`, штрих цветом `--tile-ink` (#171717) — **тёмный по цветной плитке**;
- фон плитки = токен `--tile-*` (см. ниже «Раскладка цветов»).

**Текст пункта (`.menu-copy`)**
- колонка, `gap: 5px` между названием и подписью;
- `min-width: 0` — чтобы длинный текст обрезался, а не рвал вёрстку.

---

## 5. Раскладка цветов (главная, как в макете)

| Пункт | Плитка | Токен | Иконка |
|---|---|---|---|
| Четырехчасовые | purple | `--tile-purple` | `ICONS.grid` |
| Мероприятия | lime | `--tile-lime` | `ICONS.calendar` |
| Списать | orange | `--tile-orange` | `ICONS.minus` |
| Штраф | red | `--tile-red` | `ICONS.fine` |
| Проверить | blue | `--tile-blue` | `ICONS.check` |
| История списаний | teal | `--tile-teal` | `ICONS.history` |
| Админ-панель | gray | `--tile-gray` | `ICONS.admin` |

Иконки — **только** из `ICONS` в `app.js` (сторонние не подключаем). Форма берётся
оттуда, цвет — из плитки. Для новых пунктов: взять ближайшую по смыслу иконку,
плитке придумать свой токен в той же насыщенности (см. «Решения» — там teal).

Структура групп на главной: `[Четырехчасовые, Мероприятия]` / `[Списать, Штраф]` /
`[Проверить, История]` / `[Админ-панель]` (админка — только `is_admin`).

---

## 6. Визуальный код (выжимка)

Эталонная разметка пункта:

```html
<section class="menu-group">
  <div class="menu-item">
    <span class="icon-tile purple"><!-- SVG из ICONS --></span>
    <span class="menu-copy">
      <span class="menu-name">Четырехчасовые</span>
      <span class="menu-description">в таблицах по этажам</span>
    </span>
  </div>
</section>
```

Ключевые CSS-правила (полный код — `home.css`):

```css
.screen   { max-width:456px; margin:0 auto; padding:0 16px 72px;
            background: radial-gradient(ellipse at 50% 43%, rgba(0,0,0,.16), transparent 68%), var(--page); }
h1        { margin:0 0 17px 19px; font-size:42px; line-height:1.16; letter-spacing:-1.45px; font-weight:750; }
.menu-group { border-radius:25px; background:var(--surface);
              box-shadow:0 7px 22px rgba(0,0,0,.13); margin:0 0 23px; overflow:hidden; }
.menu-item  { min-height:94px; display:flex; align-items:center; gap:21px; padding:17px 20px; }
.icon-tile  { width:43px; height:43px; border-radius:13px; display:grid; place-items:center; color:var(--tile-ink); }
.icon-tile svg { width:23px; height:23px; fill:none; stroke:currentColor; stroke-width:2.1; }
.menu-name  { font-size:22px; line-height:1.12; font-weight:700; letter-spacing:-.45px; }
.menu-description { color:var(--muted); font-size:15.5px; line-height:1.2; font-weight:450; letter-spacing:-.12px; }
```

Кнопки (пока в `app.css`, при переводе страниц — перенести сюда):
`.btn` — `min-height: 52px`, `border-radius: 15px`, `padding: 13px 20px`;
`.btn[disabled]` — приглушённые (`opacity: .45`), **серый** фон;
активная «Засч. списанную» — **оранжевая** (`.btn.orange`), неактивная — `.btn.dark`.

**Заголовок раздела с кнопкой «назад»** (страница «Выбор этажа», эталон —
`pages.example/выбор этажа.html`). **Весь блок — одна кнопка «назад»**
(клик в любом месте возвращает на шаг назад), стрелка внутри — декоративная:

```html
<section class="section-heading" role="button" aria-label="Назад">
  <span class="back-icon" aria-hidden="true"><!-- стрелка влево --></span>
  <span class="heading-copy">
    <span class="heading-title">Этаж</span>
    <span class="heading-description">выберите этаж общежития</span>
  </span>
</section>
```

```css
.section-heading { min-height:72px; margin-top:19px; padding:12px 19px;
                   display:flex; align-items:center; gap:18px;
                   border-radius:23px; background:var(--surface);
                   box-shadow:0 7px 22px rgba(0,0,0,.13);
                   cursor:pointer; transition:background .16s ease; }
.section-heading:active { background:rgba(255,255,255,.035); }
.back-icon       { width:37px; height:37px; flex:0 0 37px; border-radius:11px;
                   background:var(--tile-purple); color:var(--tile-ink); }
.back-icon svg   { width:23px; height:23px; stroke:currentColor; stroke-width:2.3; }
.heading-title   { font-size:20px; line-height:1.12; font-weight:700; letter-spacing:-.35px; }
.heading-description { color:var(--muted); font-size:14px; line-height:1.2; font-weight:450; }
```

**Список выбора (`.floor-list` / `.floor`)** — вертикальный список строк по центру:

```css
.floor-list { overflow:hidden; margin-top:66px; border-radius:25px;
              background:var(--surface); box-shadow:0 7px 22px rgba(0,0,0,.13); }
.floor      { min-height:84px; display:flex; align-items:center; justify-content:center;
              padding:20px; font-size:21px; line-height:1.2; font-weight:700; letter-spacing:-.25px; }
.floor + .floor { border-top:1px solid rgba(0,0,0,.24); }
.floor:active   { background:rgba(255,255,255,.045); }
```

На узких ≤380px отступ до списка `56px` (вместо 66px).

**Таблица четырёхчасовых** (эталон — `pages.example/таблица четырехчасовой.html`):
карточка-заголовок этажа (тот же `.section-heading` + кнопка «+» `.add-tile`)
и широкая таблица, которая вылезает за правый край экрана и прокручивается вбок.

```html
<section class="section-heading">   <!-- целиком кнопка «назад», + — отдельная -->
  <span class="back-icon"></span>
  <span class="heading-copy">
    <span class="heading-title">5 Этаж</span>
    <span class="heading-description">четырехчасовые</span>
  </span>
  <button class="add-tile">+</button>  <!-- только для старосты/админа -->
</section>

<div class="table-window">
  <table class="schedule">
    <colgroup><col class="name-col"><col class="slot-col">…</colgroup>
    <thead><tr><th>ФИО</th><th>02<br>12</th>…</tr></thead>
    <tbody>
      <tr>
        <td class="person"><span class="person-name">Фамилия И.</span><span class="person-id">520</span></td>
        <td class="slot"><span class="cell"></span></td>…
      </tr>
    </tbody>
  </table>
</div>
```

```css
.table-window { overflow-x:auto; border-radius:18px 0 0 18px;   /* обрезается справа */
                width:calc(100% + 16px); margin-right:-16px; }
.schedule     { table-layout:fixed; background:var(--surface); }
.name-col     { width:148px; }  .slot-col { width:60px; }
.schedule th  { height:48px; font-size:15px; font-weight:700; text-align:center; }
.schedule th:first-child, .schedule td.person { position:sticky; left:0; }
.schedule td  { height:65px; border-bottom:1px solid rgba(0,0,0,.28); }
.person-name  { font-size:16px; font-weight:700; letter-spacing:-.2px; }
.person-id    { color:var(--muted); font-size:14px; margin-top:5px; }
.schedule .cell { width:38px; height:38px; border-radius:11px; margin:0 auto;
                  background:var(--cell); }         /* пустой */
.schedule .cell.purple { background:var(--tile-purple); }  /* отметка */
.schedule .cell.orange { background:var(--tile-orange); }  /* списанная */
.schedule th.mandatory, .schedule td.slot.mandatory { background:rgba(255,60,60,.12); }
```

- Дата в шапке — день над месяцем (`02` / `12`), клик по дате — инфо/изменение.
- Имя колонки слева «липкое» (sticky) при прокрутке вбок.
- Квадрат `38×38` в колонке `60px` (шаг колонки 60px, имя — 148px).
- Пустой квадрат — `--cell` (#111114), без разделения «прошедшая/будущая»
  (в макете один цвет); логика кликов различие помнит.
- Обязательная дата — красная колонка (`rgba(255,60,60,.12)`).

**Оверлей выбора даты** (эталон — `pages.example/calendar.html`): тёмный фон
(`rgba(8,8,12,.66)` + blur) и лист-календарь на весь экран:

```html
<div class="date-back">                  <!-- затемнение, клик мимо — закрыть -->
  <div class="date-sheet">
    <div class="date-pill">7 декабря 2026</div>
    <div class="cal">
      <div class="cal-head"><h2>Декабрь 2026</h2> ‹ ›</div>
      <div class="cal-grid">…</div>       <!-- Пн–Вс, кружки дней -->
    </div>
    <div class="toggle-row">
      <div><div class="t1">Обязательная</div><div class="t2">штрафная</div></div>
      <div class="switch"></div>
    </div>
    <div class="date-hint">Прошедшую дату нельзя сделать обязательной</div>
    <button class="btn primary">Добавить</button>
    <button class="btn ghost">Отмена</button>
  </div>
</div>
```

```css
.date-back  { position:fixed; inset:0; background:rgba(8,8,12,.66);
              backdrop-filter:blur(3px); display:flex; align-items:center;
              justify-content:center; padding:14px 20px; z-index:50; }
.date-sheet { max-width:416px; max-height:calc(100svh - 28px); overflow-y:auto;
              background:var(--surface-2); border-radius:28px; padding:18px 20px 24px; }
.date-pill  { background:var(--page); border-radius:24px; height:64px;
              display:flex; align-items:center; justify-content:center;
              font-size:19px; font-weight:600; }
.cal        { background:var(--page); border-radius:24px; margin-top:14px; padding:16px 14px 14px; }
.cal-grid   { display:grid; grid-template-columns:repeat(7,1fr); row-gap:8px; text-align:center; }
.dow        { font-size:9.5px; font-weight:600; color:var(--muted); }
.day        { width:32px; height:32px; margin:0 auto; border-radius:50%;
              display:flex; align-items:center; justify-content:center;
              font-size:19px; font-weight:600; cursor:pointer; }
.day.we     { color:var(--tile-red); }        /* выходные */
.day.dim    { color:var(--muted); }           /* уже занятые даты */
.day.mark::after { content:""; position:absolute; bottom:-5px; left:50%;
              transform:translateX(-50%); width:5px; height:5px; border-radius:50%;
              background:var(--tile-orange); } /* точка — дата этажа уже есть */
.day.mark.mand::after { background:var(--tile-red); } /* обязательная — красная точка */
.day.sel    { background:var(--tile-purple); color:var(--tile-ink); }
.toggle-row { background:var(--page); border-radius:22px; min-height:64px;
              display:flex; align-items:center; justify-content:space-between; }
.switch     { width:70px; height:34px; border-radius:17px; background:#2e2e2e; }
.switch::after { content:""; position:absolute; top:2px; left:2px; width:30px; height:30px;
              border-radius:50%; background:#555; transition:.2s; }
.switch.on::after { left:38px; background:var(--tile-purple); }
.date-sheet .btn { height:48px; border-radius:24px; font-size:20px; font-weight:700; }
.date-sheet .btn.primary { background:var(--tile-purple); color:var(--tile-ink); margin-top:32px; }
.date-sheet .btn.ghost   { background:var(--page); color:var(--tile-purple); margin-top:20px; }
```

- Дата в пилюле словами: «7 декабря 2026» (родительный падеж).
- День недели: Пн–Вс, выходные красным, выбранный день — фиолетовый кружок.
- Точка под днём — на этой дате у этажа уже есть дата: обычная — оранжевая,
  обязательная — красная (`.mand`). Выбираемая дата — серая (`.dim`).
- Сетка всегда 6 недель (42 ячейки) — высота календаря не скачет при смене месяца.
- Переключатель «Обязательная / штрафная»: на прошедшей дате включить нельзя
  (серый + подсказка), выключить уже включённую — можно.
- Кнопки: «Добавить» (новая дата) / «Сохранить» (изменение) и «Отмена».

---

## 7. Как делать страницу по скрину

1. Открыть этот файл + скрин. Ничего не выдумывать сверх скрина — цвета, размеры,
   радиусы и отступы взять отсюда; если на скрине иначе — сверить по пикселям
   и при расхождении **спросить**, затем записать решение вниз.
2. Обёртка страницы — `.screen` (та же ширина, фон, паддинги). Шапку приложения
   не рисовать (см. «Решения»).
3. Имя пользователя — **«Фамилия И.»** (фамилия + инициал с точкой).
4. Текст из базы — только через `textContent` / `el({text})`.
5. Стили класть в `home.css` (или в новый css на тех же токенах, подключив его
   в `index.html`). Имена классов — в стиле макета (`menu-*`, `icon-tile`, …).
6. Иконки — из `ICONS`, на плитках `--tile-*`. Для нового действия — новый токен,
   не переиспользовать чужой цвет подряд.
7. После реализации — дописать сюда новые решения/значения.

---

## 8. Решения (журнал, дописывать сверху)

- **2026-12-09 · «Проверить»: колонка «Баланс»** (непотраченные списанные
  половинки) между «Половинками» и «Мероприятиями». 0 — обычным цветом текста,
  1 и больше — оранжевым (`--tile-orange`).
- **2026-12-09 · Текст на фиолетовых кнопках/вкладках — токен `--on-primary`:**
  в тёмной теме светлый (`--text`), в светлой — цвет фона темы (`--page`).
  Если светлые hex-коды меняются — текст кнопок подстраивается сам.
- **2026-12-09 · Токены цветов вынесены в `public/assets/css/tokens.css`**
  (тёмная тема — значения по умолчанию). Светлая тема — блок
  `:root[data-theme="light"]` с теми же переменными: hex-коды туда вписывает
  дизайнер (сейчас заглушки). Переключение темы — по теме Telegram
  (`Telegram.WebApp.colorScheme` → `data-theme` на `<html>`), живое обновление
  по событию `themeChanged`; без Telegram — по системной теме устройства.
- **2026-12-09 · Ритм отступов внутри карточек:** `.card` — flex-колонка с
  gap 14px, поэтому текст и кнопки больше не прижимаются друг к другу;
  убраны продублированные inline-отступы. Неактивная кнопка «Засч. списанную»
  (`btn dark`) — фон `--page` (видно на листе `--surface-2`), disabled приглушён
  до .6. Мероприятия: слева иконка — выездное «пин» геолокации, обычное —
  домик (тint плитки зелёный/фиолетовый).
- **2026-12-09 · Мелочи после ревизии:** зона тапа у плиток «назад»/«+» больше
  визуальной (через `::after inset:-8px`); текст на фиолетовых кнопках — светлый;
  шторки оверлеев скруглены только сверху (`28px 28px 0 0`); кнопка отметки —
  просто «Засчитать», без ФИО (ФИО и дата — в тексте окна).
- **2026-12-09 · Все оставшиеся экраны переведены на новый стиль** (новые
  примитивы поверх `app.css`, файл `home.css`):
  - каркас перенесён на `#app` (max-width 456px, отступы 16/12px, фон-градиент,
    e-Ukraine) — все экраны, включая старые, живут в одной рамке;
  - `topbar()` теперь рендерит `.section-heading` (кнопка «назад» + заголовок) —
    шапки «Проверить», «Истории», «Списать», «Штрафа», «Мероприятий»,
    «Админ-панели» в стиле новых страниц;
  - кнопки — пилюли 48px/r24 (`primary` фиолетовая с тёмным текстом,
    `ghost` — панель с фиолетовым текстом, `dark`, `orange`, `danger`);
  - карточки `--surface` радиусом 25px с тенью, ритм между блоками 23px;
  - формы: поля на `--page` радиусом 16px, фокус фиолетовый;
  - списки/строки (`item`, `item-btn`, `avatar`), таблицы данных, вкладки,
    бейджи, тосты — в палитре токенов;
  - модалки — нижняя шторка без скруглений (как оверлей даты);
  - удалены мёртвые `actionRow`/`iconBox` и старые `.topbar`/`.floor-bar`.
- **2026-12-09 · Оверлей даты — нижняя шторка без скруглений:** лист прижат
  к низу экрана (как выезжает из нижней части телефона), `border-radius: 0`,
  ширина как у экрана (456px), выезд снизу (анимация `rise`).
- **2026-12-09 · Календарь: точки дат.** Обычная дата этажа — оранжевая точка,
  обязательная — красная (`--tile-red`). Сетка календаря всегда на 6 недель
  (42 ячейки), чтобы интерфейс не прыгал при смене месяца.
- **2026-12-09 · Оверлей выбора даты** (`calendar.html`) вместо нативного поля
  даты в «Новая дата» / «Изменить дату»: пилюля, календарь, переключатель
  «Обязательная», кнопки «Добавить/Сохранить» и «Отмена».
  - Точки под днями — даты, которые уже есть у этажа (в макете «дни с точкой»).
  - Переключатель «Обязательная» на прошедшей дате заблокирован + подсказка
    (правило «прошедшую нельзя сделать обязательной»); уже включённую — можно выключить.
  - Добавил переключение месяцев ‹ › у заголовка — в макете его нет, но без
    него нельзя выбрать дату в другом месяце.
  - Цвета макета (card #262626 / panel #1c1c1c / purple #6a00ff) сведены к
    токенам: лист `--surface-2`, панели `--page`, акцент `--tile-purple`;
    микро-оттенки переключателя (#2e2e2e/#555) оставлены как в макете.
- **2026-12-09 · Страница «Четырёхчасовые» (таблица этажа) на новом css**,
  эталон — `pages.example/таблица четырехчасовой.html`. Заголовок этажа —
  тот же `.section-heading` (целиком «назад»), внутри кнопка «+» (добавить
  дату, только управляющим) с `stopPropagation`. Таблица — `table.schedule`
  в `.table-window` (липкая колонка ФИО, прокрутка вбок, квадраты 38×38
  в колонках 60px). Старая доска из `app.css` (`.board/.grid/.row`) этой
  страницей больше не используется.
- **2026-12-09 · Пустые квадраты без разделения «тёмный/чёрный»** — один цвет
  `--cell: #111114` (как в макете). Логика прошедших/будущих дат осталась,
  визуально пустые одинаковые. Если нужно различать — сказать.
- **2026-12-09 · Цвета в макете таблицы** (`panel #222` / `row #202020`)
  унифицированы в `--surface` — разница 2 пункта, на глаз одинаково.
- **2026-12-09 · Заголовок-раздел — целиком кнопка «назад»** (на «Выборе этажа»
  и дальше для подобных шапок): клик в любом месте блока, включая текст,
  возвращает назад. Стрелка внутри — только картинка, своей кнопки не имеет.
- **2026-12-09 · Страница «Выбор этажа» на новом css** (`home.css`), эталон —
  `pages.example/выбор этажа.html`. Компоненты: `.section-heading` (карточка-
  заголовок с кнопкой «назад» на фиолетовой плитке) и `.floor-list`/`.floor`
  (список этажей по центру). Значения — в разделе «Визуальный код».
- **2026-12-09 · Разночтения макета выбора этажа унифицированы:**
  фон `#191919`→`--page` (#171717), surface `#222`→`--surface` (#202020),
  боковые отступы 32px→16px (как на главной), радиус заголовка 23px оставлен
  как в макете (у списка — 25px). Разница в 2 пункта RGB — на глаз одинаково.
- **2026-12-09 · Порядок этажей: 2 → 5** (как в макете; было 5 → 2).
- **2026-12-09 · Шапку приложения не рисовать.** В макете `main.html` есть строка
  с крестиком и «Общежитие» — это штатная шапка Telegram, дублировать нельзя.
  Внутри страницы сразу `h1` и контент.
- **2026-12-09 · Имя — «Фамилия И.»** (не «И. Фамилия», не «Имя Фамилия»).
- **2026-12-09 · Боковые отступы меньше макета:** в макете 27px — в работе 16px
  (на узких 12px), чтобы карточки были шире.
- **2026-12-09 · Шрифт — e-Ukraine** (`e-Ukraine-Regular.otf`), подключён ко всей
  странице, а не к отдельным блокам.
- **2026-12-09 · На главной 7 пунктов, в макете 6.** Лишний — «История списаний»,
  плитка `--tile-teal: #00c9b1`, подпись «списания и баланс».
- **2026-12-09 · Кнопка «Засч. списанную»:** активная — оранжевая (`--tile-orange`
  / `.btn.orange`), неактивная (баланс 0) — серая `.btn.dark` + `disabled`.
- **2026-12-09 · Цвета — только переменные** (`:root` в `home.css`). Новых hex
  мимо токенов не добавлять.
