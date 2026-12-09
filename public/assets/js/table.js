'use strict';

/**
 * Четырёхчасовые: выбор этажа и таблица-доска.
 * Квадрат ставится вручную: фиолетовый — «Засчитать по ФИО»,
 * оранжевый — «Засч. списанную» с баланса жильца.
 * Оранжевый остаётся оранжевым навсегда, соседние не склеиваются.
 */

/** Один квадрат = одна запись: без склейки соседних оранжевых. */
function buildRowCells(cells, meta) {
  return cells.map((c) => {
    const div = el('div', { class: 'cell ' + c.color });
    if (c.color === 'orange') {
      div.addEventListener('click', () => meta.onOrangeClick(c));
    } else if (c.source === 'mark') {
      div.addEventListener('click', () => meta.onMarkClick(c));
    } else if (c.source === 'miss' || c.source === 'empty') {
      div.addEventListener('click', () => meta.onEmptyClick(c));
    }
    return div;
  });
}

// ---------------------------------------------------------------------------
// Выбор этажа: кнопки 5, 4, 3, 2
// ---------------------------------------------------------------------------

Screens.floorSelect = function (root) {
  root.appendChild(topbar('Этаж', 'Выберите этаж общежития'));
  const grid = el('div', {
    style: {
      display: 'grid',
      gridTemplateColumns: '1fr 1fr',
      gap: '12px'
    }
  });
  [5, 4, 3, 2].forEach((f) => {
    grid.appendChild(el('button', {
      class: 'btn primary',
      text: 'Этаж ' + f,
      style: { minHeight: '76px', fontSize: '18px', fontWeight: '900' },
      onclick: () => App.go('floor', { floor: f })
    }));
  });
  root.appendChild(el('div', { class: 'card pad' }, [grid]));
};

// ---------------------------------------------------------------------------
// Таблица этажа
// ---------------------------------------------------------------------------

Screens.floor = async function (root, params) {
  const floor = params.floor;
  const canManage = App.me.is_admin || (App.me.managed_floors || []).indexOf(floor) !== -1;

  const top = el('div', { class: 'floor-bar' }, [
    el('button', {
      class: 'btn dark',
      text: 'Сменить этаж',
      onclick: () => App.replace('floorSelect', {})
    }),
    el('div', { class: 'title', text: 'Этаж ' + floor })
  ]);
  if (canManage) {
    top.appendChild(el('div', { class: 'grow', style: { flex: '1' } }));
    top.appendChild(el('button', {
      class: 'btn primary',
      text: '+ Дата',
      onclick: () => openAddDate(floor, () => App.replace('floor', { floor: floor }))
    }));
  }
  root.appendChild(top);

  const boardWrap = el('div', {});
  root.appendChild(boardWrap);

  const data = await Api.get('floor_table', { floor: floor });
  if (!data.ok) {
    boardWrap.appendChild(el('div', { class: 'card pad hint', text: data.error || 'Не удалось загрузить таблицу' }));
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

  const board = renderBoard(state);
  boardWrap.appendChild(board.el);

  // Открыть на сегодняшней дате, иначе на ближайшей будущей или последней прошедшей
  const target = targetColumn(state);
  if (target > 0) {
    requestAnimationFrame(() => {
      const nameEl = board.el.querySelector('.name');
      const dateEls = board.el.querySelectorAll('.row.head .date');
      const dateEl = dateEls[target];
      if (dateEl && nameEl) {
        board.el.scrollLeft = Math.max(0, dateEl.offsetLeft - nameEl.offsetWidth);
      }
    });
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
  const grid = el('div', { class: 'grid' });

  // Красный фон обязательных столбцов
  state.dates.forEach((d, i) => {
    if (!d.is_mandatory) return;
    const stripe = el('div', { class: 'mandatory-stripe' });
    stripe.style.left = 'calc(var(--name-w) + ' + i + ' * (var(--sq) + var(--gap)) - var(--gap) / 2)';
    grid.appendChild(stripe);
  });

  // Шапка
  const maxCols = Math.max(
    state.dates.length + 3,
    ...state.residents.map((r) => r.cells.length)
  );
  state.columns = maxCols;

  const headCells = el('div', { class: 'cells' });
  for (let i = 0; i < maxCols; i++) {
    const d = state.dates[i];
    const dateEl = el('div', { class: 'date' });
    if (d) {
      dateEl.appendChild(el('span', { text: d.day }));
      dateEl.appendChild(el('span', { text: d.month }));
      dateEl.addEventListener('click', () => openDateInfo(state, d, i));
    }
    headCells.appendChild(dateEl);
  }
  grid.appendChild(el('div', { class: 'row head' }, [
    el('div', { class: 'name' }, [el('div', { class: 'fio', text: 'ФИО' })]),
    headCells
  ]));

  // Строки жильцов
  const rowCells = [];
  state.residents.forEach((r) => {
    const cellsWrap = el('div', { class: 'cells' });
    const meta = {
      onMarkClick: (c) => onMarkClick(state, r, c),
      onEmptyClick: (c) => onEmptyClick(state, r, c),
      onOrangeClick: (c) => onOrangeClick(state, r, c)
    };
    const nodes = buildRowCells(r.cells, meta);
    nodes.forEach((n) => cellsWrap.appendChild(n));
    // выравнивание строк по числу колонок
    for (let i = r.cells.length; i < maxCols; i++) {
      cellsWrap.appendChild(el('div', { class: 'cell black' }));
    }
    rowCells.push(cellsWrap);

    grid.appendChild(el('div', { class: 'row' }, [
      el('div', { class: 'name' }, [
        el('div', { class: 'fam', text: r.fio }),
        el('div', { class: 'room', text: String(r.resident.room) })
      ]),
      cellsWrap
    ]));
  });

  const board = el('div', { class: 'board' }, [grid]);
  return { el: board, grid: grid, headCells: headCells, rowCells: rowCells };
}

/** Дозагрузка пустых квадратов справа. */
function extendBoard(state, board, n) {
  const newCols = state.columns + n;
  for (let i = state.columns; i < newCols; i++) {
    board.headCells.appendChild(el('div', { class: 'date' }));
  }
  // У каждой строки число логических колонок уже равно state.columns
  board.rowCells.forEach((wrap) => {
    for (let i = 0; i < n; i++) {
      wrap.appendChild(el('div', { class: 'cell black' }));
    }
  });
  state.columns = newCols;
}

// ---------------------------------------------------------------------------
// Действия по клетке
// ---------------------------------------------------------------------------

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
      else App.replace('floor', { floor: state.floor });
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
      label: 'Засчитать — ' + resident.fio,
      kind: 'primary',
      onClick: () => {
        Api.post('mark', {
          date_id: c.duty_date_id,
          stay_id: resident.stay.id,
          request_id: Api.requestId()
        }).then((res) => {
          if (!res.ok) toast(res.error || 'Не удалось');
          else App.replace('floor', { floor: state.floor });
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
          else App.replace('floor', { floor: state.floor });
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
              else App.replace('floor', { floor: state.floor });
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
function bindMandatoryLock(inputs, today) {
  const dateInput = inputs.date;
  const cb = inputs.is_mandatory;
  if (!dateInput || !cb) return;
  const hint = el('div', {
    class: 'hint',
    text: 'Прошедшую дату нельзя сделать обязательной',
    style: { display: 'none', marginTop: '6px' }
  });
  cb.closest('label').after(hint);
  function sync() {
    const past = !!dateInput.value && dateInput.value < today;
    const lock = past && !cb.checked;
    cb.disabled = lock;
    hint.style.display = lock ? 'block' : 'none';
    if (lock) cb.checked = false;
  }
  dateInput.addEventListener('change', sync);
  dateInput.addEventListener('input', sync);
  cb.addEventListener('change', sync);
  sync();
}

function openAddDate(floor, onDone) {
  const today = (App.me && App.me.today) || '';
  const modal = showModal({
    title: 'Новая дата',
    fields: [
      { name: 'date', label: 'Дата', type: 'date' },
      { name: 'is_mandatory', label: 'Обязательная (штрафная)', type: 'checkbox', checked: false }
    ],
    actions: [
      {
        label: 'Добавить',
        kind: 'primary',
        onClick: (v) => {
          if (!v.date) {
            toast('Укажите дату');
            return true;
          }
          Api.post('add_date', {
            floor: floor,
            date: v.date,
            is_mandatory: !!v.is_mandatory,
            request_id: Api.requestId()
          }).then((res) => {
            if (!res.ok) toast(res.error || 'Не удалось добавить');
            else onDone();
          });
        }
      },
      { label: 'Отмена', kind: 'ghost', onClick: () => {} }
    ]
  });
  bindMandatoryLock(modal.inputs, today);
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
  const modal = showModal({
    title: 'Изменить дату',
    fields: [
      { name: 'date', label: 'Дата', type: 'date', value: d.date },
      { name: 'is_mandatory', label: 'Обязательная (штрафная)', type: 'checkbox', checked: !!d.is_mandatory }
    ],
    actions: [
      {
        label: 'Сохранить',
        kind: 'primary',
        onClick: (v) => {
          if (!v.date) {
            toast('Укажите дату');
            return true;
          }
          const run = (confirmed) => {
            Api.post('update_date', {
              id: d.id,
              date: v.date,
              is_mandatory: !!v.is_mandatory,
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
      },
      { label: 'Отмена', kind: 'ghost', onClick: () => {} }
    ]
  });
  bindMandatoryLock(modal.inputs, state.today);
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
