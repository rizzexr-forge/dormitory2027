'use strict';

/**
 * Четырёхчасовые: выбор этажа и таблица-доска.
 * Таблица строится точно по описанию и эталонному CSS из ТЗ.
 */

const SQ = 48;
const GAP = 10;

function colWidthFormula(k) {
  return 'calc(var(--sq) * ' + k + ' + var(--gap) * ' + (k - 1) + ')';
}

/** Слияние соседних оранжевых квадратов одного списания в один прямоугольник. */
function buildRowCells(cells, meta) {
  const out = [];
  let i = 0;
  while (i < cells.length) {
    const c = cells[i];
    if (c.color === 'orange' && c.source === 'debit') {
      let j = i;
      while (
        j + 1 < cells.length &&
        cells[j + 1].color === 'orange' &&
        cells[j + 1].source === 'debit' &&
        cells[j + 1].debit_id === c.debit_id
      ) {
        j++;
      }
      const k = j - i + 1;
      const div = el('div', {
        class: 'cell orange',
        onclick: () => meta.onDebitClick(c)
      });
      if (k > 1) {
        div.style.flexBasis = colWidthFormula(k);
      }
      out.push(div);
      i = j + 1;
    } else {
      out.push(el('div', {
        class: 'cell ' + c.color,
        onclick: () => meta.onCellClick(c)
      }));
      i++;
    }
  }
  return out;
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
      onCellClick: (c) => onCellClick(state, r, c),
      onDebitClick: (c) => onDebitClick(state, r, c)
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

function onCellClick(state, resident, c) {
  // Оранжевые — только информация о списании
  if (c.color === 'orange') {
    onDebitClick(state, resident, c);
    return;
  }
  const isManager = state.canManage;
  const hasDate = !!c.duty_date_id;

  if (c.source === 'mark') {
    if (!isManager) return;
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
    return;
  }

  if (!isManager || !hasDate) {
    if (c.source === 'debit' && c.color === 'violet') onDebitClick(state, resident, c);
    return;
  }

  // Не за будущую
  if (c.date && c.date > state.today) {
    toast('Нельзя отмечать за будущую дату');
    return;
  }

  confirmModal('Засчитать четырёхчасовую?', resident.fio + ', ' + formatDate(c.date), 'Засчитать').then((yes) => {
    if (!yes) return;
    Api.post('mark', {
      date_id: c.duty_date_id,
      stay_id: resident.stay.id,
      request_id: Api.requestId()
    }).then((res) => {
      if (!res.ok) toast(res.error || 'Не удалось');
      else App.replace('floor', { floor: state.floor });
    });
  });
}

function onDebitClick(state, resident, c) {
  Api.get('debit_info', { id: c.debit_id }).then((res) => {
    if (!res.ok) {
      toast(res.error || 'Не удалось загрузить списание');
      return;
    }
    const actions = [];
    // Отработанное списание: можно исправить отметкой — половинка сместится вправо
    if (c.color === 'violet' && state.canManage && c.duty_date_id && c.date && c.date <= state.today) {
      actions.push({
        label: 'Засчитать четырёхчасовую',
        kind: 'primary',
        onClick: () => {
          confirmModal('Засчитать четырёхчасовую?', resident.fio + ', ' + formatDate(c.date), 'Засчитать')
            .then((yes) => {
              if (!yes) return;
              Api.post('mark', {
                date_id: c.duty_date_id,
                stay_id: resident.stay.id,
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
      title: 'Списание',
      textLines: [
        res.resident + ', комната ' + res.room,
        'Автор: ' + res.author,
        'Когда: ' + res.created_at,
        'Половинок: ' + res.amount,
        'Комментарий: ' + res.comment
      ],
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

function openAddDate(floor, onDone) {
  showModal({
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
      d.mark_count ? ('Отметок: ' + d.mark_count) : 'Отметок нет'
    ],
    actions: actions
  });
}

function openEditDate(state, d) {
  showModal({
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
          const future = v.date > state.today;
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
                  'Отметки (' + res.mark_count + ') будут удалены. Продолжить?',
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
          'Отметки (' + res.mark_count + ') будут удалены. Продолжить?',
          'Отменить дату'
        ).then((yes) => { if (yes) run(true); });
      } else {
        App.replace('floor', { floor: state.floor });
      }
    });
  };
  if (d.mark_count) {
    // Предупреждение с числом отметок придёт от сервера
    run(false);
  } else {
    confirmModal('Отменить дату?', formatDate(d.date), 'Отменить дату')
      .then((yes) => { if (yes) run(false); });
  }
}
