'use strict';

/**
 * Четырёхчасовые: выбор этажа и таблица-доска.
 * Квадрат ставится вручную: фиолетовый — «Засчитать по ФИО»,
 * оранжевый — «Засч. списанную» с баланса жильца.
 * Оранжевый остаётся оранжевым навсегда, соседние не склеиваются.
 *
 * Таблица — по макету pages.example/таблица четырехчасовой.html (home.css).
 */

const SCHEDULE_NAME_W = 148;
const SCHEDULE_SLOT_W = 60;

const TILE_PLUS_SVG = '<svg viewBox="0 0 24 24" fill="none"><path d="M12 5v14M5 12h14"/></svg>';

/** Класс квадрата: фиолетовый → purple, оранжевый → orange, пустые — без класса. */
function cellClassOf(c) {
  if (c.color === 'orange') return 'cell orange';
  if (c.color === 'violet') return 'cell purple';
  return 'cell';
}

/** Ячейки одной строки: одна ячейка = одна запись, без склейки. */
function buildRowCells(cells, meta) {
  return cells.map((c) => {
    const span = el('span', { class: cellClassOf(c) });
    if (c.color === 'orange') {
      span.addEventListener('click', () => meta.onOrangeClick(c));
    } else if (c.source === 'mark') {
      span.addEventListener('click', () => meta.onMarkClick(c));
    } else if (c.source === 'miss' || c.source === 'empty') {
      span.addEventListener('click', () => meta.onEmptyClick(c));
    }
    return el('td', { class: 'slot' + (c.mandatory ? ' mandatory' : '') }, [span]);
  });
}

function fillEmptyCells(row, from, to) {
  for (let i = from; i < to; i++) {
    row.appendChild(el('td', { class: 'slot' }));
  }
}

// ---------------------------------------------------------------------------
// Выбор этажа — по макету pages.example/выбор этажа.html (стили в home.css)
// ---------------------------------------------------------------------------

Screens.floorSelect = function (root) {
  const screen = el('div', { class: 'screen' });
  const main = el('main', {});

  // Заголовок раздела — целиком кнопка «назад»
  main.appendChild(el('section', {
    class: 'section-heading',
    role: 'button',
    'aria-label': 'Назад',
    onclick: () => App.back()
  }, [
    el('span', {
      class: 'back-icon',
      'aria-hidden': 'true',
      html: '<svg viewBox="0 0 24 24"><path d="M19 12H5"/><path d="m11 6-6 6 6 6"/></svg>'
    }),
    el('span', { class: 'heading-copy' }, [
      el('span', { class: 'heading-title', text: 'Этаж' }),
      el('span', { class: 'heading-description', text: 'выберите этаж общежития' })
    ])
  ]));

  // Список этажей
  const list = el('nav', { class: 'floor-list', 'aria-label': 'Этажи' });
  [2, 3, 4, 5].forEach((f) => {
    list.appendChild(el('div', {
      class: 'floor',
      text: 'Этаж ' + f,
      onclick: () => App.go('floor', { floor: f })
    }));
  });
  main.appendChild(list);

  screen.appendChild(main);
  root.appendChild(screen);
};

// ---------------------------------------------------------------------------
// Таблица этажа — по макету pages.example/таблица четырехчасовой.html
// ---------------------------------------------------------------------------

Screens.floor = async function (root, params) {
  const floor = params.floor;
  const canManage = App.me.is_admin || (App.me.managed_floors || []).indexOf(floor) !== -1;

  const screen = el('div', { class: 'screen' });
  const main = el('main', {});
  screen.appendChild(main);
  root.appendChild(screen);

  // Даты этажа для точек в календаре; заполняются после загрузки таблицы
  let markedDates = {};

  // Заголовок: целиком кнопка «назад», справа «+» — добавить дату
  main.appendChild(el('section', {
    class: 'section-heading',
    role: 'button',
    'aria-label': 'Назад',
    onclick: () => App.back()
  }, [
    el('span', { class: 'back-icon', 'aria-hidden': 'true', html: TILE_BACK_SVG }),
    el('span', { class: 'heading-copy' }, [
      el('span', { class: 'heading-title', text: floor + ' Этаж' }),
      el('span', { class: 'heading-description', text: 'четырехчасовые' })
    ]),
    canManage ? el('button', {
      class: 'add-tile',
      'aria-label': 'Добавить дату',
      html: TILE_PLUS_SVG,
      onclick: (e) => {
        e.stopPropagation();
        openAddDate(floor, () => App.replace('floor', { floor: floor }), markedDates);
      }
    }) : null
  ]));

  const data = await Api.get('floor_table', { floor: floor });
  if (!data.ok) {
    main.appendChild(el('div', {
      class: 'section-heading',
      style: { marginTop: '20px', cursor: 'default' }
    }, [
      el('span', { class: 'heading-copy' }, [
        el('span', { class: 'heading-description', text: data.error || 'Не удалось загрузить таблицу' })
      ])
    ]));
    return;
  }

  const state = {
    floor: floor,
    dates: data.dates,
    residents: data.residents,
    today: data.today,
    canManage: canManage,
    columns: 0
  };
  markedDates = markedMap(state.dates);

  const board = renderBoard(state);
  state.boardEl = board.el;
  main.appendChild(board.el);

  // После отметки возвращаем доску в прежнюю позицию;
  // при входе — на сегодняшнюю дату, иначе на ближайшую будущую или последнюю прошедшую
  if (params.scrollLeft != null) {
    board.el.scrollLeft = params.scrollLeft;
    window.scrollTo(0, params.scrollTop || 0);
  } else {
    const target = targetColumn(state);
    if (target > 0) {
      requestAnimationFrame(() => {
        board.el.scrollLeft = Math.max(0, target * SCHEDULE_SLOT_W);
      });
    }
  }

  // Пустые квадраты подгружаются по мере прокрутки
  board.el.addEventListener('scroll', () => {
    const b = board.el;
    if (b.scrollLeft + b.clientWidth >= b.scrollWidth - 120) {
      extendBoard(state, board, 4);
    }
  });
};

function targetColumn(state) {
  const dates = state.dates;
  const today = state.today;
  for (let i = 0; i < dates.length; i++) {
    if (dates[i].date === today) return i;
  }
  for (let i = 0; i < dates.length; i++) {
    if (dates[i].date > today) return i;
  }
  return dates.length > 0 ? dates.length - 1 : 0;
}

function renderBoard(state) {
  const maxCols = Math.max(
    state.dates.length + 3,
    ...state.residents.map((r) => r.cells.length)
  );
  state.columns = maxCols;

  const table = el('table', { class: 'schedule', 'aria-label': 'Таблица четырехчасовых' });

  // Ширина колонок
  const colgroup = el('colgroup');
  colgroup.appendChild(el('col', { class: 'name-col' }));
  for (let i = 0; i < maxCols; i++) {
    colgroup.appendChild(el('col', { class: 'slot-col' }));
  }
  table.appendChild(colgroup);
  table.style.width = (SCHEDULE_NAME_W + SCHEDULE_SLOT_W * maxCols) + 'px';

  // Шапка: ФИО + даты
  const headRow = el('tr');
  headRow.appendChild(el('th', { text: 'ФИО' }));
  for (let i = 0; i < maxCols; i++) {
    const d = state.dates[i];
    const th = el('th', { class: d && d.is_mandatory ? 'mandatory' : '' });
    if (d) {
      th.appendChild(el('span', { class: 'd', text: d.day }));
      th.appendChild(el('span', { class: 'd', text: d.month }));
      th.addEventListener('click', () => openDateInfo(state, d, i));
    }
    headRow.appendChild(th);
  }
  table.appendChild(el('thead', {}, [headRow]));

  // Строки жильцов
  const tbody = el('tbody');
  const bodyRows = [];
  state.residents.forEach((r) => {
    const tr = el('tr');
    tr.appendChild(el('td', { class: 'person' }, [
      el('span', { class: 'person-name', text: r.fio }),
      el('span', { class: 'person-id', text: String(r.resident.room) })
    ]));
    const meta = {
      onMarkClick: (c) => onMarkClick(state, r, c),
      onEmptyClick: (c) => onEmptyClick(state, r, c),
      onOrangeClick: (c) => onOrangeClick(state, r, c)
    };
    buildRowCells(r.cells, meta).forEach((td) => tr.appendChild(td));
    fillEmptyCells(tr, r.cells.length, maxCols);
    tbody.appendChild(tr);
    bodyRows.push(tr);
  });
  table.appendChild(tbody);

  const wrap = el('div', { class: 'table-window' }, [table]);
  return { el: wrap, table: table, colgroup: colgroup, headRow: headRow, bodyRows: bodyRows };
}

/** Дозагрузка пустых квадратов справа. */
function extendBoard(state, board, n) {
  const newCols = state.columns + n;
  for (let i = 0; i < n; i++) {
    board.colgroup.appendChild(el('col', { class: 'slot-col' }));
    board.headRow.appendChild(el('th'));
    board.bodyRows.forEach((tr) => tr.appendChild(el('td', { class: 'slot' })));
  }
  board.table.style.width = (SCHEDULE_NAME_W + SCHEDULE_SLOT_W * newCols) + 'px';
  state.columns = newCols;
}

// ---------------------------------------------------------------------------
// Действия по клетке
// ---------------------------------------------------------------------------

/** Перерисовать этаж, не теряя прокрутку доски (после отметки квадрата). */
function refreshFloor(state) {
  App.replace('floor', {
    floor: state.floor,
    scrollLeft: state.boardEl.scrollLeft,
    scrollTop: window.scrollY
  });
}

/** Фиолетовая отметка: снять с подтверждением. */
function onMarkClick(state, resident, c) {
  if (!state.canManage) return;
  confirmModal('Снять отметку?', resident.fio + ', ' + formatDate(c.date), 'Снять').then((yes) => {
    if (!yes) return;
    Api.post('unmark', {
      date_id: c.duty_date_id,
      stay_id: resident.stay.id,
      request_id: Api.requestId()
    }).then((res) => {
      if (!res.ok) toast(res.error || 'Не удалось');
      else refreshFloor(state);
    });
  });
}

/**
 * Пустой квадрат (чёрный или тёмный) с датой не в будущем:
 * окно с кнопками «Засчитать — ФИО» и «Засч. списанную».
 * На обязательной дате — только «Засчитать».
 */
function onEmptyClick(state, resident, c) {
  if (!state.canManage || !c.duty_date_id) return;
  if (c.date && c.date > state.today) {
    toast('Нельзя отмечать за будущую дату');
    return;
  }

  const balance = resident.balance || 0;
  const isMandatory = !!c.mandatory;

  const actions = [
    {
      label: 'Засчитать',
      kind: 'primary',
      onClick: () => {
        Api.post('mark', {
          date_id: c.duty_date_id,
          stay_id: resident.stay.id,
          request_id: Api.requestId()
        }).then((res) => {
          if (!res.ok) toast(res.error || 'Не удалось');
          else refreshFloor(state);
        });
      }
    }
  ];
  if (!isMandatory) {
    actions.push({
      label: 'Засч. списанную',
      kind: balance === 0 ? 'dark' : 'orange',
      disabled: balance === 0,
      onClick: () => {
        Api.post('spend_debit', {
          date_id: c.duty_date_id,
          stay_id: resident.stay.id,
          request_id: Api.requestId()
        }).then((res) => {
          if (!res.ok) toast(res.error || 'Не удалось');
          else refreshFloor(state);
        });
      }
    });
  }
  actions.push({ label: 'Отмена', kind: 'ghost', onClick: () => {} });

  const lines = [resident.fio + ', ' + formatDate(c.date)];
  if (isMandatory) {
    lines.push('Обязательная дата — только отметка по ФИО');
  } else {
    lines.push('Баланс: ' + balance + (balance === 0 ? ' · списанных нет' : ''));
  }

  showModal({
    title: 'Четырёхчасовая',
    textLines: lines,
    actions: actions
  });
}

/** Оранжевый квадрат: кто списал, кто потратил; можно снять (вернуть на баланс). */
function onOrangeClick(state, resident, c) {
  Api.get('debit_info', { unit_id: c.unit_id }).then((res) => {
    if (!res.ok) {
      toast(res.error || 'Не удалось загрузить списание');
      return;
    }
    const actions = [];
    if (state.canManage) {
      actions.push({
        label: 'Снять оранжевую',
        kind: 'danger',
        onClick: () => {
          confirmModal(
            'Снять оранжевую?',
            resident.fio + ', ' + formatDate(c.date) + '. Половинка вернётся на баланс.',
            'Снять'
          ).then((yes) => {
            if (!yes) return;
            Api.post('unspend_debit', {
              unit_id: c.unit_id,
              request_id: Api.requestId()
            }).then((r2) => {
              if (!r2.ok) toast(r2.error || 'Не удалось');
              else refreshFloor(state);
            });
          });
        }
      });
    }
    actions.push({ label: 'Закрыть', kind: 'ghost', onClick: () => {} });

    showModal({
      title: 'Списанная половинка',
      textLines: [
        res.resident + ', комната ' + res.room,
        'Дата: ' + formatDate(c.date),
        'Списал: ' + res.author + ', ' + res.created_at,
        'Комментарий: ' + res.comment,
        res.spent ? ('Потратил: ' + res.spent_by + ', ' + res.spent_at) : ''
      ].filter(Boolean),
      actions: actions
    });
  });
}

function formatDate(iso) {
  if (!iso) return '';
  const p = iso.split('-');
  return p[2] + '.' + p[1] + '.' + p[0];
}

// ---------------------------------------------------------------------------
// Даты: добавление, изменение, отмена
// ---------------------------------------------------------------------------

/**
 * Чекбокс «Обязательная»: прошедшую дату нельзя сделать обязательной.
 * Уже обязательную в прошлом разрешаем снять (обратный переход не ограничен).
 */
// ---------------------------------------------------------------------------
// Оверлей выбора даты — по макету pages.example/calendar.html
// ---------------------------------------------------------------------------

const MONTHS_NOM = ['Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'];
const MONTHS_GEN = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];

function isoOf(y, m, d) {
  return y + '-' + String(m).padStart(2, '0') + '-' + String(d).padStart(2, '0');
}

/** Даты этажа в карту {Y-m-d: обязательная?} — точки в календаре. */
function markedMap(dates) {
  const map = {};
  (dates || []).forEach((d) => { map[d.date] = !!d.is_mandatory; });
  return map;
}

/**
 * Выбор даты: пилюля с датой, календарь (точки — уже занятые даты этажа),
 * переключатель «Обязательная», кнопки действия.
 * opts: { date, today, mandatory, marked, submitLabel, onSubmit(date, mandatory) }
 */
function showDatePicker(opts) {
  const today = opts.today || '';
  const marked = opts.marked || {};
  let selected = opts.date || today;
  let mandatory = !!opts.mandatory;
  let view = selected.split('-').map(Number); // [y, m, d]

  const back = el('div', { class: 'date-back' });
  const pill = el('div', { class: 'date-pill' });
  const monthTitle = el('h2', {});
  const grid = el('div', { class: 'cal-grid' });
  const switchEl = el('div', { class: 'switch' });
  const hint = el('div', {
    class: 'date-hint',
    text: 'Прошедшую дату нельзя сделать обязательной',
    style: { display: 'none' }
  });

  function renderPill() {
    const p = selected.split('-').map(Number);
    pill.textContent = p[2] + ' ' + MONTHS_GEN[p[1] - 1] + ' ' + p[0];
  }

  function renderCal() {
    const y = view[0];
    const m = view[1];
    monthTitle.textContent = MONTHS_NOM[m - 1] + ' ' + y;
    clear(grid);
    ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'].forEach((d) => {
      grid.appendChild(el('div', { class: 'dow', text: d }));
    });
    const offset = (new Date(y, m - 1, 1).getDay() + 6) % 7;
    const daysInMonth = new Date(y, m, 0).getDate();
    for (let i = 0; i < offset; i++) {
      grid.appendChild(el('div', { class: 'pad' }));
    }
    for (let d = 1; d <= daysInMonth; d++) {
      const iso = isoOf(y, m, d);
      const dow = (offset + d - 1) % 7;
      const cls = ['day'];
      if (dow >= 5) cls.push('we');
      if (marked[iso] !== undefined) {
        cls.push('dim', 'mark');
        if (marked[iso]) cls.push('mand'); // обязательная — красная точка
      }
      if (iso === selected) cls.push('sel');
      grid.appendChild(el('div', {
        class: cls.join(' '),
        text: String(d),
        onclick: () => {
          selected = iso;
          renderPill();
          renderCal();
          syncToggle();
        }
      }));
    }
    // Резерв до 6 недель: заглушки держат высоту — интерфейс не скачет
    for (let i = offset + daysInMonth; i < 42; i++) {
      grid.appendChild(el('div', { class: 'pad' }));
    }
  }

  function isLocked() {
    return selected < today && !mandatory;
  }

  function syncToggle() {
    switchEl.classList.toggle('on', mandatory);
    switchEl.classList.toggle('locked', isLocked());
    hint.style.display = isLocked() ? 'block' : 'none';
  }

  switchEl.addEventListener('click', () => {
    if (isLocked()) return; // прошедшую нельзя сделать обязательной
    mandatory = !mandatory;
    syncToggle();
  });

  function shiftMonth(step) {
    let y = view[0];
    let m = view[1] + step;
    if (m < 1) { m = 12; y--; }
    if (m > 12) { m = 1; y++; }
    view = [y, m, view[2]];
    renderCal();
  }

  const sheet = el('div', { class: 'date-sheet' }, [
    pill,
    el('div', { class: 'cal' }, [
      el('div', { class: 'cal-head' }, [
        monthTitle,
        el('button', { class: 'cal-nav', text: '‹', 'aria-label': 'Предыдущий месяц', onclick: () => shiftMonth(-1) }),
        el('button', { class: 'cal-nav', text: '›', 'aria-label': 'Следующий месяц', onclick: () => shiftMonth(1) })
      ]),
      grid
    ]),
    el('div', { class: 'toggle-row' }, [
      el('div', {}, [
        el('div', { class: 't1', text: 'Обязательная' }),
        el('div', { class: 't2', text: 'штрафная' })
      ]),
      switchEl
    ]),
    hint,
    el('button', {
      class: 'btn primary',
      text: opts.submitLabel || 'Добавить',
      onclick: () => {
        back.remove();
        opts.onSubmit(selected, mandatory);
      }
    }),
    el('button', {
      class: 'btn ghost',
      text: 'Отмена',
      onclick: () => back.remove()
    })
  ]);

  back.appendChild(sheet);
  back.addEventListener('click', (e) => {
    if (e.target === back) back.remove();
  });

  renderPill();
  renderCal();
  syncToggle();
  document.body.appendChild(back);
}

function openAddDate(floor, onDone, marked) {
  const today = (App.me && App.me.today) || '';
  showDatePicker({
    date: today,
    today: today,
    mandatory: false,
    marked: marked || {},
    submitLabel: 'Добавить',
    onSubmit: (date, mandatory) => {
      Api.post('add_date', {
        floor: floor,
        date: date,
        is_mandatory: mandatory,
        request_id: Api.requestId()
      }).then((res) => {
        if (!res.ok) toast(res.error || 'Не удалось добавить');
        else onDone();
      });
    }
  });
}

function openDateInfo(state, d, colIndex) {
  const actions = [];
  if (state.canManage) {
    actions.push({
      label: 'Изменить',
      kind: 'primary',
      onClick: () => openEditDate(state, d)
    });
    actions.push({
      label: 'Отменить',
      kind: 'danger',
      onClick: () => doCancelDate(state, d)
    });
  }
  actions.push({ label: 'Закрыть', kind: 'ghost', onClick: () => {} });

  showModal({
    title: formatDate(d.date),
    textLines: [
      d.is_mandatory ? 'Обязательная (штрафная)' : 'Обычная дата',
      'Отметок: ' + (d.mark_count || 0) + ', списаний: ' + (d.orange_count || 0)
    ],
    actions: actions
  });
}

/** Предупреждение при удалении отметок и оранжевых с даты. */
function marksWarning(res) {
  const parts = [];
  if (res.mark_count) parts.push('фиолетовые отметки (' + res.mark_count + ') будут удалены');
  if (res.orange_count) {
    parts.push('оранжевые (' + res.orange_count + ') будут сняты — половинки вернутся на баланс');
  }
  return parts.join('; ') + '. Продолжить?';
}

function openEditDate(state, d) {
  showDatePicker({
    date: d.date,
    today: state.today,
    mandatory: !!d.is_mandatory,
    marked: markedMap(state.dates),
    submitLabel: 'Сохранить',
    onSubmit: (date, mandatory) => {
      const run = (confirmed) => {
        Api.post('update_date', {
          id: d.id,
          date: date,
          is_mandatory: !!mandatory,
          confirmed_delete_marks: !!confirmed,
          request_id: Api.requestId()
        }).then((res) => {
          if (!res.ok) {
            toast(res.error || 'Не удалось сохранить');
          } else if (res.need_confirm_marks) {
            confirmModal(
              'Перенести в будущее?',
              marksWarning(res),
              'Перенести'
            ).then((yes) => { if (yes) run(true); });
          } else {
            App.replace('floor', { floor: state.floor });
          }
        });
      };
      run(false);
    }
  });
}

function doCancelDate(state, d) {
  const run = (confirmed) => {
    Api.post('cancel_date', {
      id: d.id,
      confirmed_delete_marks: !!confirmed,
      request_id: Api.requestId()
    }).then((res) => {
      if (!res.ok) {
        toast(res.error || 'Не удалось отменить');
      } else if (res.need_confirm_marks) {
        confirmModal(
          'Отменить дату?',
          marksWarning(res),
          'Отменить дату'
        ).then((yes) => { if (yes) run(true); });
      } else {
        App.replace('floor', { floor: state.floor });
      }
    });
  };
  if (d.mark_count || d.orange_count) {
    // Предупреждение с числом отметок и списаний придёт от сервера
    run(false);
  } else {
    confirmModal('Отменить дату?', formatDate(d.date), 'Отменить дату')
      .then((yes) => { if (yes) run(false); });
  }
}
