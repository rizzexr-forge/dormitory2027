'use strict';

/**
 * Мероприятия: список (новые даты сверху), участники.
 * Выездные зелёные, в общежитии фиолетовые.
 * Смотрят все; кнопки изменения — культмасс, воспитатель, админ.
 */

Screens.events = async function (root) {
  root.appendChild(topbar('Мероприятия', 'Список и участники'));

  const listWrap = el('div', { class: 'card pad' });
  root.appendChild(listWrap);

  const res = await Api.get('events_list');
  if (!res.ok) {
    listWrap.appendChild(el('div', { class: 'hint', text: res.error || 'Не удалось загрузить' }));
    return;
  }

  if (res.can_manage) {
    listWrap.appendChild(el('button', {
      class: 'btn primary block',
      text: 'Добавить',
      onclick: () => openEventForm(null, () => App.replace('events', {}))
    }));
    listWrap.appendChild(el('div', { class: 'spacer' }));
  }

  if (!res.events.length) {
    listWrap.appendChild(el('div', { class: 'hint', text: 'Мероприятий пока нет' }));
    return;
  }

  const list = el('div', { class: 'list' });
  res.events.forEach((ev) => {
    list.appendChild(el('div', {
      class: 'item ' + (ev.is_offsite ? 'offsite' : 'ondorm'),
      onclick: () => App.go('event', { id: ev.id })
    }, [
      el('div', {
        class: 'avatar',
        'aria-hidden': 'true',
        html: ev.is_offsite ? ICONS.pin : ICONS.house
      }),
      el('div', { class: 'grow' }, [
        el('div', { class: 'name-txt', text: ev.title }),
        el('div', { class: 'meta', text: formatDate(ev.date) + ' · участников: ' + ev.participants })
      ])
    ]));
  });
  listWrap.appendChild(list);
};

Screens.event = async function (root, params) {
  const res = await Api.get('event_get', { id: params.id });
  if (!res.ok) {
    root.appendChild(el('div', { class: 'card pad hint', text: res.error || 'Не удалось загрузить' }));
    return;
  }
  const ev = res.event;

  root.appendChild(topbar(ev.title, formatDate(ev.date) + (ev.is_offsite ? ' · выездное' : ' · в общежитии')));

  if (res.can_manage) {
    root.appendChild(el('div', { class: 'card pad btn-row' }, [
      el('button', {
        class: 'btn',
        text: 'Изменить',
        onclick: () => openEventForm(ev, () => App.replace('event', { id: ev.id }))
      }),
      el('button', {
        class: 'btn danger',
        text: 'Удалить',
        onclick: () => {
          confirmModal('Удалить мероприятие?', ev.title, 'Удалить').then((yes) => {
            if (!yes) return;
            Api.post('event_delete', { id: ev.id, request_id: Api.requestId() }).then((r) => {
              if (!r.ok) toast(r.error || 'Не удалось');
              else App.back();
            });
          });
        }
      })
    ]));
  }

  // Поиск по всей общаге
  const searchPanel = el('div', { class: 'card pad' }, [
    el('div', { class: 'title', text: 'Добавить участника' }),
    el('div', { class: 'field' }, [
      el('label', { text: 'Фамилия или комната' }),
      el('input', {
        class: 'input',
        type: 'search',
        placeholder: 'Поиск',
        oninput: (e) => doSearch(e.target.value, resultsEl, (r) => {
          if (!res.can_manage) return;
          Api.post('event_add_participant', {
            event_id: ev.id,
            resident_id: r.id,
            request_id: Api.requestId()
          }).then((x) => {
            if (!x.ok) toast(x.error || 'Не удалось');
            else App.replace('event', { id: ev.id });
          });
        }, res.can_manage ? 'Добавить' : null)
      })
    ])
  ]);
  const resultsEl = el('div', { class: 'search-results' });
  searchPanel.appendChild(resultsEl);
  root.appendChild(searchPanel);

  // Уже добавленные
  const listPanel = el('div', { class: 'card pad' }, [
    el('div', { class: 'title', text: 'Участники' })
  ]);
  if (!res.participants.length) {
    listPanel.appendChild(el('div', { class: 'hint', text: 'Пока никого нет' }));
  } else {
    const list = el('div', { class: 'list' });
    res.participants.forEach((p) => {
      const item = el('div', { class: 'item' }, [
        el('div', { class: 'grow' }, [
          el('div', { class: 'name-txt', text: p.fio }),
          el('div', { class: 'meta', text: 'Комната ' + p.room })
        ])
      ]);
      if (res.can_manage) {
        item.appendChild(el('button', {
          class: 'item-btn danger',
          text: 'Убрать',
          onclick: () => {
            confirmDigitsModal('Убрать участника?', p.fio + ', комната ' + p.room, 'Подтвердить').then((yes) => {
              if (!yes) return;
              Api.post('event_remove_participant', {
                event_id: ev.id,
                resident_id: p.id,
                request_id: Api.requestId()
              }).then((x) => {
                if (!x.ok) toast(x.error || 'Не удалось');
                else App.replace('event', { id: ev.id });
              });
            });
          }
        }));
      }
      list.appendChild(item);
    });
    listPanel.appendChild(list);
  }
  root.appendChild(listPanel);
};

function openEventForm(ev, onDone) {
  showModal({
    title: ev ? 'Изменить мероприятие' : 'Новое мероприятие',
    fields: [
      { name: 'title', label: 'Название', type: 'text', value: ev ? ev.title : '' },
      { name: 'date', label: 'Дата', type: 'date', value: ev ? ev.date : '' },
      { name: 'is_offsite', label: 'Выездное', type: 'checkbox', checked: ev ? !!ev.is_offsite : false }
    ],
    actions: [
      {
        label: ev ? 'Сохранить' : 'Создать',
        kind: 'primary',
        onClick: (v) => {
          if (!v.title || !v.date) {
            toast('Заполните название и дату');
            return true;
          }
          const payload = {
            title: v.title,
            date: v.date,
            is_offsite: !!v.is_offsite,
            request_id: Api.requestId()
          };
          const req = ev
            ? Api.post('event_update', Object.assign({ id: ev.id }, payload))
            : Api.post('event_add', payload);
          req.then((r) => {
            if (!r.ok) {
              toast(r.error || 'Не удалось');
            } else if (!ev) {
              App.replace('event', { id: r.id });
            } else {
              onDone();
            }
          });
        }
      },
      { label: 'Отмена', kind: 'ghost', onClick: () => {} }
    ]
  });
}

/** Поиск по фамилии или комнате сразу по всей общаге. */
function doSearch(q, container, onPick, actionLabel) {
  clear(container);
  if (!q || q.length < 2) return;
  Api.get('search_residents', { q: q }).then((res) => {
    if (!res.ok) return;
    clear(container);
    res.results.forEach((r) => {
      const item = el('div', { class: 'item' }, [
        el('div', { class: 'grow' }, [
          el('div', { class: 'name-txt', text: r.fio }),
          el('div', { class: 'meta', text: 'Комната ' + r.room })
        ])
      ]);
      if (actionLabel) {
        item.appendChild(el('button', {
          class: 'item-btn',
          text: actionLabel,
          onclick: () => onPick(r)
        }));
      } else {
        item.addEventListener('click', () => onPick(r));
      }
      container.appendChild(item);
    });
    if (!res.results.length) {
      container.appendChild(el('div', { class: 'hint', text: 'Никого не нашлось' }));
    }
  });
}
