'use strict';

/**
 * Админ-панель: пользователи, должности, права, жильцы, переселения, архив, журнал.
 */

const AdminSections = ['Пользователи', 'Должности', 'Права', 'Жильцы', 'Переселения', 'Архив', 'Журнал'];

Screens.admin = function (root, params) {
  const section = params.section || 'Пользователи';

  root.appendChild(topbar('Админ-панель', 'Управление общежитием'));

  const tabs = el('div', { class: 'panel tabs' });
  AdminSections.forEach((s) => {
    tabs.appendChild(el('button', {
      class: 'tab' + (s === section ? ' active' : ''),
      text: s,
      onclick: () => App.replace('admin', { section: s })
    }));
  });
  root.appendChild(tabs);

  const body = el('div', { class: 'stack' });
  root.appendChild(body);

  const renderers = {
    'Пользователи': renderAdminUsers,
    'Должности': renderAdminPositions,
    'Права': renderAdminAccess,
    'Жильцы': renderAdminResidents,
    'Переселения': renderAdminRelocations,
    'Архив': renderAdminArchive,
    'Журнал': renderAdminAudit
  };
  (renderers[section] || renderAdminUsers)(body);
};

function reload(section) {
  App.replace('admin', { section: section || 'Пользователи' });
}

// ---------------------------------------------------------------------------
// Пользователи
// ---------------------------------------------------------------------------

async function renderAdminUsers(root) {
  const res = await Api.get('admin_users');
  if (!res.ok) {
    root.appendChild(el('div', { class: 'card pad hint', text: res.error || 'Ошибка' }));
    return;
  }

  root.appendChild(el('div', { class: 'card pad' }, [
    el('button', {
      class: 'btn primary block',
      text: 'Добавить по Telegram ID',
      onclick: () => showModal({
        title: 'Новый пользователь',
        fields: [
          { name: 'tg_id', label: 'Telegram ID', type: 'text' },
          { name: 'last_name', label: 'Фамилия', type: 'text' },
          { name: 'first_name', label: 'Имя', type: 'text' },
          { name: 'is_admin', label: 'Админ', type: 'checkbox', checked: false }
        ],
        actions: [
          {
            label: 'Добавить',
            kind: 'primary',
            onClick: (v) => {
              Api.post('admin_user_add', {
                tg_id: v.tg_id,
                last_name: v.last_name,
                first_name: v.first_name,
                is_admin: !!v.is_admin,
                request_id: Api.requestId()
              }).then((r) => {
                if (!r.ok) toast(r.error || 'Не удалось');
                else reload('Пользователи');
              });
            }
          },
          { label: 'Отмена', kind: 'ghost', onClick: () => {} }
        ]
      })
    })
  ]));

  const panel = el('div', { class: 'card pad' });
  const list = el('div', { class: 'list' });
  res.users.forEach((u) => {
    const item = el('div', { class: 'item' }, [
      el('div', { class: 'grow' }, [
        el('div', { class: 'name-txt', text: u.fio + (u.is_admin ? ' · админ' : '') }),
        el('div', { class: 'meta', text: 'tg ' + u.tg_id + (u.archived_at ? ' · архив' : '') })
      ])
    ]);
    if (!u.archived_at) {
      item.appendChild(el('button', {
        class: 'item-btn',
        text: 'Изменить',
        onclick: () => showModal({
          title: 'Пользователь',
          fields: [
            { name: 'last_name', label: 'Фамилия', type: 'text', value: u.last_name },
            { name: 'first_name', label: 'Имя', type: 'text', value: u.first_name },
            { name: 'is_admin', label: 'Админ', type: 'checkbox', checked: !!u.is_admin }
          ],
          actions: [
            {
              label: 'Сохранить',
              kind: 'primary',
              onClick: (v) => {
                Api.post('admin_user_update', {
                  id: u.id,
                  last_name: v.last_name,
                  first_name: v.first_name,
                  is_admin: !!v.is_admin,
                  request_id: Api.requestId()
                }).then((r) => {
                  if (!r.ok) toast(r.error || 'Не удалось');
                  else reload('Пользователи');
                });
              }
            },
            {
              label: 'В архив',
              kind: 'danger',
              onClick: () => {
                confirmModal('В архив?', u.fio + ' сразу потеряет доступ.', 'В архив').then((yes) => {
                  if (!yes) return;
                  Api.post('admin_user_archive', { id: u.id, request_id: Api.requestId() }).then((r) => {
                    if (!r.ok) toast(r.error || 'Не удалось');
                    else reload('Пользователи');
                  });
                });
              }
            },
            { label: 'Закрыть', kind: 'ghost', onClick: () => {} }
          ]
        })
      }));
    }
    list.appendChild(item);
  });
  panel.appendChild(list);
  root.appendChild(panel);
}

// ---------------------------------------------------------------------------
// Должности
// ---------------------------------------------------------------------------

async function renderAdminPositions(root) {
  const res = await Api.get('admin_positions');
  const usersRes = await Api.get('admin_users');
  if (!res.ok || !usersRes.ok) {
    root.appendChild(el('div', { class: 'card pad hint', text: 'Ошибка загрузки' }));
    return;
  }
  const users = usersRes.users.filter((u) => !u.archived_at);

  const panel = el('div', { class: 'card pad' });
  panel.appendChild(el('div', { class: 'field' }, [
    el('label', { text: 'Пользователь' })
  ]));
  const sel = el('select', { class: 'input' });
  users.forEach((u) => {
    sel.appendChild(el('option', { value: String(u.id), text: u.fio + ' (tg ' + u.tg_id + ')' }));
  });
  panel.appendChild(sel);

  const formWrap = el('div', { class: 'list', style: { marginTop: '12px' } });
  panel.appendChild(formWrap);

  function renderForm() {
    clear(formWrap);
    const uid = parseInt(sel.value, 10);
    const current = res.assigned.filter((a) => a.user_id === uid);
    res.positions.forEach((p) => {
      const cur = current.find((a) => a.position_code === p.code);
      const cb = el('input', { type: 'checkbox' });
      cb.checked = !!cur;
      const row = el('label', { class: 'checkbox' }, [cb, el('span', { text: p.name })]);
      let floorSel = null;
      if (p.needs_floor) {
        floorSel = el('select', { class: 'input', style: { maxWidth: '90px', minHeight: '38px' } });
        [5, 4, 3, 2].forEach((f) => {
          floorSel.appendChild(el('option', {
            value: String(f),
            text: String(f),
            selected: cur && cur.floor === f ? 'selected' : null
          }));
        });
        row.appendChild(floorSel);
      }
      formWrap.appendChild(row);
      if (floorSel) floorSel.dataset.forCode = p.code;
      cb.dataset.forCode = p.code;
    });

    formWrap.appendChild(el('button', {
      class: 'btn primary block',
      text: 'Сохранить статусы',
      onclick: () => {
        const positions = [];
        formWrap.querySelectorAll('input[type=checkbox]').forEach((cb) => {
          if (!cb.checked) return;
          const code = cb.dataset.forCode;
          const floorEl = formWrap.querySelector('select[data-for-code="' + code + '"]');
          const item = { code: code };
          if (floorEl) item.floor = parseInt(floorEl.value, 10);
          positions.push(item);
        });
        Api.post('admin_positions_set', {
          user_id: uid,
          positions: positions,
          request_id: Api.requestId()
        }).then((r) => {
          if (!r.ok) toast(r.error || 'Не удалось');
          else {
            toast('Сохранено');
            reload('Должности');
          }
        });
      }
    }));
  }

  sel.addEventListener('change', renderForm);
  if (users.length) renderForm();
  root.appendChild(panel);
}

// ---------------------------------------------------------------------------
// Права (этажи)
// ---------------------------------------------------------------------------

async function renderAdminAccess(root) {
  const usersRes = await Api.get('admin_users');
  const accessRes = await Api.get('admin_floor_access');
  if (!usersRes.ok || !accessRes.ok) {
    root.appendChild(el('div', { class: 'card pad hint', text: 'Ошибка загрузки' }));
    return;
  }
  const users = usersRes.users.filter((u) => !u.archived_at);

  const panel = el('div', { class: 'card pad' });
  panel.appendChild(el('div', { class: 'field' }, [el('label', { text: 'Пользователь' })]));
  const sel = el('select', { class: 'input' });
  users.forEach((u) => {
    sel.appendChild(el('option', { value: String(u.id), text: u.fio }));
  });
  panel.appendChild(sel);

  const boxes = el('div', { style: { marginTop: '12px' } });
  const floorBoxes = {};
  [5, 4, 3, 2].forEach((f) => {
    const cb = el('input', { type: 'checkbox' });
    floorBoxes[f] = cb;
    boxes.appendChild(el('label', { class: 'checkbox' }, [cb, el('span', { text: 'Этаж ' + f })]));
  });
  panel.appendChild(boxes);

  function syncBoxes() {
    const uid = parseInt(sel.value, 10);
    const cur = accessRes.access.filter((a) => a.user_id === uid).map((a) => a.floor);
    Object.keys(floorBoxes).forEach((f) => {
      floorBoxes[f].checked = cur.indexOf(parseInt(f, 10)) !== -1;
    });
  }
  sel.addEventListener('change', syncBoxes);
  if (users.length) syncBoxes();

  panel.appendChild(el('button', {
    class: 'btn primary block',
    text: 'Сохранить права',
    onclick: () => {
      const floors = [];
      Object.keys(floorBoxes).forEach((f) => {
        if (floorBoxes[f].checked) floors.push(parseInt(f, 10));
      });
      Api.post('admin_floor_access_set', {
        user_id: parseInt(sel.value, 10),
        floors: floors,
        request_id: Api.requestId()
      }).then((r) => {
        if (!r.ok) toast(r.error || 'Не удалось');
        else {
          toast('Сохранено');
          reload('Права');
        }
      });
    }
  }));
  root.appendChild(panel);

  const listPanel = el('div', { class: 'card pad' }, [el('div', { class: 'title', text: 'Выданные права' })]);
  const list = el('div', { class: 'list' });
  accessRes.access.forEach((a) => {
    list.appendChild(el('div', { class: 'item' }, [
      el('div', { class: 'grow' }, [
        el('div', { class: 'name-txt', text: a.user }),
        el('div', { class: 'meta', text: 'Этаж ' + a.floor + (a.granted_by ? ' · выдал ' + a.granted_by : '') })
      ])
    ]));
  });
  if (!accessRes.access.length) list.appendChild(el('div', { class: 'hint', text: 'Пока нет' }));
  listPanel.appendChild(list);
  root.appendChild(listPanel);
}

// ---------------------------------------------------------------------------
// Жильцы
// ---------------------------------------------------------------------------

async function renderAdminResidents(root) {
  const res = await Api.get('admin_residents');
  if (!res.ok) {
    root.appendChild(el('div', { class: 'card pad hint', text: res.error || 'Ошибка' }));
    return;
  }

  root.appendChild(el('div', { class: 'card pad' }, [
    el('button', {
      class: 'btn primary block',
      text: 'Добавить жильца',
      onclick: () => showModal({
        title: 'Новый жилец',
        fields: [
          { name: 'room', label: 'Комната', type: 'text', placeholder: '520' },
          { name: 'last_name', label: 'Фамилия', type: 'text' },
          { name: 'first_name', label: 'Имя', type: 'text' },
          { name: 'patronymic', label: 'Отчество', type: 'text' }
        ],
        actions: [
          {
            label: 'Добавить',
            kind: 'primary',
            onClick: (v) => {
              Api.post('admin_resident_add', {
                room: v.room,
                last_name: v.last_name,
                first_name: v.first_name,
                patronymic: v.patronymic || null,
                request_id: Api.requestId()
              }).then((r) => {
                if (!r.ok) toast(r.error || 'Не удалось');
                else reload('Жильцы');
              });
            }
          },
          { label: 'Отмена', kind: 'ghost', onClick: () => {} }
        ]
      })
    })
  ]));

  const panel = el('div', { class: 'card pad' });
  const list = el('div', { class: 'list' });
  res.residents.forEach((r) => {
    const item = el('div', { class: 'item' }, [
      el('div', { class: 'grow' }, [
        el('div', { class: 'name-txt', text: r.fio + (r.patronymic ? ' ' + r.patronymic : '') }),
        el('div', { class: 'meta', text: 'Комната ' + r.room + (r.archived_at ? ' · архив' : '') })
      ])
    ]);
    if (!r.archived_at) {
      item.appendChild(el('button', {
        class: 'item-btn',
        text: 'Изменить',
        onclick: () => showModal({
          title: 'Жилец',
          fields: [
            { name: 'room', label: 'Комната', type: 'text', value: String(r.room) },
            { name: 'last_name', label: 'Фамилия', type: 'text', value: r.last_name },
            { name: 'first_name', label: 'Имя', type: 'text', value: r.first_name },
            { name: 'patronymic', label: 'Отчество', type: 'text', value: r.patronymic || '' }
          ],
          actions: [
            {
              label: 'Сохранить',
              kind: 'primary',
              onClick: (v) => {
                Api.post('admin_resident_update', {
                  id: r.id,
                  room: v.room,
                  last_name: v.last_name,
                  first_name: v.first_name,
                  patronymic: v.patronymic || null,
                  request_id: Api.requestId()
                }).then((x) => {
                  if (!x.ok) toast(x.error || 'Не удалось');
                  else reload('Жильцы');
                });
              }
            },
            {
              label: 'В архив',
              kind: 'danger',
              onClick: () => {
                confirmModal('В архив?', r.fio + ' скрыт из таблиц. История сохранится.', 'В архив').then((yes) => {
                  if (!yes) return;
                  Api.post('admin_resident_archive', { id: r.id, request_id: Api.requestId() }).then((x) => {
                    if (!x.ok) toast(x.error || 'Не удалось');
                    else reload('Жильцы');
                  });
                });
              }
            },
            { label: 'Закрыть', kind: 'ghost', onClick: () => {} }
          ]
        })
      }));
    }
    list.appendChild(item);
  });
  panel.appendChild(list);
  root.appendChild(panel);
}

// ---------------------------------------------------------------------------
// Переселения
// ---------------------------------------------------------------------------

async function renderAdminRelocations(root) {
  const panel = el('div', { class: 'card pad' }, [
    el('div', { class: 'title', text: 'Переселение' }),
    el('div', { class: 'hint', text: 'Выберите жильца и новую комнату' })
  ]);

  const searchBox = el('div', { class: 'search-results' });
  panel.appendChild(el('div', { class: 'field', style: { marginTop: '12px' } }, [
    el('label', { text: 'Поиск жильца' }),
    el('input', {
      class: 'input',
      type: 'search',
      placeholder: 'Фамилия или комната',
      oninput: (e) => doSearch(e.target.value, searchBox, (r) => openRelocate(r), 'Выбрать')
    })
  ]));
  panel.appendChild(searchBox);
  root.appendChild(panel);

  const histRes = await Api.get('relocation_history');
  const histPanel = el('div', { class: 'card pad' }, [el('div', { class: 'title', text: 'История' })]);
  if (histRes.ok && histRes.history.length) {
    const list = el('div', { class: 'list' });
    histRes.history.forEach((h) => {
      list.appendChild(el('div', { class: 'item' }, [
        el('div', { class: 'grow' }, [
          el('div', { class: 'name-txt', text: h.resident + ' → этаж ' + h.floor + ', к. ' + h.room }),
          el('div', { class: 'meta', text: h.ended_at + (h.moved_by ? ' · ' + h.moved_by : '') + ' · N=' + h.carried })
        ])
      ]));
    });
    histPanel.appendChild(list);
  } else {
    histPanel.appendChild(el('div', { class: 'hint', text: 'Пока пусто' }));
  }
  root.appendChild(histPanel);
}

function openRelocate(resident) {
  showModal({
    title: 'Переселение',
    textLines: [resident.fio + ', комната ' + resident.room],
    fields: [
      { name: 'room', label: 'Новая комната', type: 'text', placeholder: '320' }
    ],
    actions: [
      {
        label: 'Далее',
        kind: 'primary',
        onClick: (v) => {
          if (!v.room) {
            toast('Укажите комнату');
            return true;
          }
          Api.post('relocation_preview', {
            resident_id: resident.id,
            room: v.room
          }).then((p) => {
            if (!p.ok) {
              toast(p.error || 'Не удалось');
              return;
            }
            const lines = p.same_floor
              ? [
                resident.fio + ': комната ' + resident.room + ' → ' + p.new_room,
                'Этаж не меняется — изменится только комната.'
              ]
              : [
                resident.fio + ': этаж ' + p.floor + ' → ' + p.new_floor + ', комната ' + p.new_room,
                'Отработано половинок (N): ' + p.n,
                'Баланс половинок сохранится: ' + p.balance
              ];
            showModal({
              title: 'Подтвердить переселение',
              textLines: lines,
              actions: [
                {
                  label: 'Подтвердить',
                  kind: 'primary',
                  onClick: () => {
                    Api.post('relocation_do', {
                      resident_id: resident.id,
                      room: p.new_room,
                      request_id: Api.requestId()
                    }).then((r) => {
                      if (!r.ok) toast(r.error || 'Не удалось');
                      else {
                        toast('Готово');
                        reload('Переселения');
                      }
                    });
                  }
                },
                { label: 'Отмена', kind: 'ghost', onClick: () => {} }
              ]
            });
          });
        }
      },
      { label: 'Отмена', kind: 'ghost', onClick: () => {} }
    ]
  });
}

// ---------------------------------------------------------------------------
// Архив
// ---------------------------------------------------------------------------

async function renderAdminArchive(root) {
  const res = await Api.get('admin_archive');
  if (!res.ok) {
    root.appendChild(el('div', { class: 'card pad hint', text: res.error || 'Ошибка' }));
    return;
  }

  const up = el('div', { class: 'card pad' }, [el('div', { class: 'title', text: 'Пользователи' })]);
  const ul = el('div', { class: 'list' });
  res.users.forEach((u) => {
    const item = el('div', { class: 'item' }, [
      el('div', { class: 'grow' }, [
        el('div', { class: 'name-txt', text: u.fio }),
        el('div', { class: 'meta', text: 'tg ' + u.tg_id })
      ]),
      el('button', {
        class: 'item-btn',
        text: 'Восстановить',
        onclick: () => {
          Api.post('admin_user_restore', { id: u.id, request_id: Api.requestId() }).then((r) => {
            if (!r.ok) toast(r.error || 'Не удалось');
            else reload('Архив');
          });
        }
      })
    ]);
    ul.appendChild(item);
  });
  if (!res.users.length) ul.appendChild(el('div', { class: 'hint', text: 'Пусто' }));
  up.appendChild(ul);
  root.appendChild(up);

  const rp = el('div', { class: 'card pad' }, [el('div', { class: 'title', text: 'Жильцы' })]);
  const rl = el('div', { class: 'list' });
  res.residents.forEach((r) => {
    const item = el('div', { class: 'item' }, [
      el('div', { class: 'grow' }, [
        el('div', { class: 'name-txt', text: r.fio }),
        el('div', { class: 'meta', text: 'Комната ' + r.room })
      ]),
      el('button', {
        class: 'item-btn',
        text: 'Восстановить',
        onclick: () => {
          confirmModal(
            'Восстановить?',
            'Жилец вернётся как при заселении с переносом: N и баланс половинок сохранятся.',
            'Восстановить'
          ).then((yes) => {
            if (!yes) return;
            Api.post('admin_resident_restore', { id: r.id, request_id: Api.requestId() }).then((x) => {
              if (!x.ok) toast(x.error || 'Не удалось');
              else reload('Архив');
            });
          });
        }
      })
    ]);
    rl.appendChild(item);
  });
  if (!res.residents.length) rl.appendChild(el('div', { class: 'hint', text: 'Пусто' }));
  rp.appendChild(rl);
  root.appendChild(rp);
}

// ---------------------------------------------------------------------------
// Журнал
// ---------------------------------------------------------------------------

async function renderAdminAudit(root) {
  const panel = el('div', { class: 'card pad' }, [
    el('div', { class: 'title', text: 'Журнал' })
  ]);
  const row = el('div', { class: 'btn-row', style: { marginTop: '12px' } });
  const fFrom = el('input', { class: 'input', type: 'date' });
  const fTo = el('input', { class: 'input', type: 'date' });
  const fAction = el('input', { class: 'input', type: 'text', placeholder: 'action (mark, create_debit...)' });
  row.appendChild(fFrom);
  row.appendChild(fTo);
  row.appendChild(fAction);
  row.appendChild(el('button', {
    class: 'btn primary',
    text: 'Показать',
    onclick: () => loadLog()
  }));
  panel.appendChild(row);
  root.appendChild(panel);

  const logPanel = el('div', { class: 'card pad' });
  root.appendChild(logPanel);

  async function loadLog() {
    clear(logPanel);
    const q = {};
    if (fFrom.value) q.date_from = fFrom.value;
    if (fTo.value) q.date_to = fTo.value;
    if (fAction.value.trim()) q.action = fAction.value.trim();
    const res = await Api.get('admin_audit', q);
    if (!res.ok) {
      logPanel.appendChild(el('div', { class: 'hint', text: res.error || 'Ошибка' }));
      return;
    }
    const list = el('div', { class: 'list' });
    res.log.forEach((e) => {
      list.appendChild(el('div', { class: 'item', style: { cursor: 'default' } }, [
        el('div', { class: 'grow' }, [
          el('div', { class: 'name-txt', text: e.action + ' · ' + e.entity + (e.entity_id ? ' #' + e.entity_id : '') }),
          el('div', { class: 'meta', text: e.created_at + (e.user ? ' · ' + e.user : '') })
        ])
      ]));
    });
    if (!res.log.length) list.appendChild(el('div', { class: 'hint', text: 'Записей нет' }));
    logPanel.appendChild(list);
  }
  loadLog();
}
