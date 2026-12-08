'use strict';

/**
 * «История списаний»: баланс и все операции по жильцу.
 * Поиск по всей общаге → карточка жильца (ФИО, комната, баланс)
 * и полная история по порядку, новые сверху.
 */

/** «05.12.2026 14:30» из 'Y-m-d H:i:s'. */
function formatDateTime(s) {
  if (!s) return '';
  const p = s.split(' ');
  const d = (p[0] || '').split('-');
  const t = (p[1] || '').slice(0, 5);
  return d[2] + '.' + d[1] + '.' + d[0] + (t ? ', ' + t : '');
}

/** «12.05» из 'Y-m-d'. */
function formatDayMonth(iso) {
  if (!iso) return '';
  const p = iso.split('-');
  return p[2] + '.' + p[1];
}

function historyRowText(e) {
  switch (e.type) {
    case 'credit':
      return { label: 'Списано', delta: '+' + e.delta, tint: 'badge green' };
    case 'spend':
      return {
        label: 'Потрачено на дату ' + formatDayMonth(e.duty_date),
        delta: String(e.delta),
        tint: 'badge orange'
      };
    case 'unspend':
    case 'date_return':
      return { label: 'Возврат', delta: '+' + e.delta, tint: 'badge violet' };
    case 'fine':
      return { label: 'Штраф', delta: String(e.delta), tint: 'badge red' };
    default:
      return { label: e.type, delta: String(e.delta), tint: 'badge' };
  }
}

Screens.history = function (root) {
  const state = { person: null };

  root.appendChild(topbar('История списаний', 'Баланс и операции по жильцу'));

  const content = el('div', { class: 'stack' });
  root.appendChild(content);

  function render() {
    clear(content);
    if (!state.person) {
      content.appendChild(searchCard('Фамилия или комната', (r) => {
        state.person = r;
        render();
      }));
      return;
    }

    const loading = el('div', { class: 'card pad hint', text: 'Загрузка…' });
    content.appendChild(loading);

    Api.get('resident_history', { resident_id: state.person.id }).then((res) => {
      clear(content);
      if (!res.ok) {
        content.appendChild(el('div', { class: 'card pad hint', text: res.error || 'Не удалось загрузить' }));
        content.appendChild(el('button', {
          class: 'btn ghost block',
          text: 'Другой жилец',
          onclick: () => { state.person = null; render(); }
        }));
        return;
      }

      // Карточка жильца: ФИО, комната, текущий баланс
      const card = el('div', { class: 'card pad' });
      card.appendChild(personCard({
        fio: res.resident.fio,
        room: res.resident.room
      }));
      card.appendChild(el('div', { class: 'divider' }));
      card.appendChild(el('div', {}, [
        el('div', { class: 'name-txt', text: 'Баланс: ' + res.balance }),
        el('div', {
          class: 'meta',
          text: 'Всего списано: ' + res.total_credited
            + ' · На квадраты: ' + res.spent_on_squares
            + ' · Штрафов: ' + res.fined_count
        })
      ]));
      content.appendChild(card);

      // Полная история, новые сверху
      const histCard = el('div', { class: 'card pad' }, [
        el('div', { class: 'title', text: 'История операций' })
      ]);
      const list = el('div', { class: 'list' });
      res.history.forEach((e) => {
        const t = historyRowText(e);
        list.appendChild(el('div', {
          class: 'item',
          style: { cursor: 'default', alignItems: 'flex-start' }
        }, [
          el('div', { class: 'grow' }, [
            el('div', { class: 'name-txt' }, [
              el('span', { text: t.label }),
              el('span', { class: t.tint, text: ' ' + t.delta, style: { marginLeft: '6px' } })
            ]),
            el('div', {
              class: 'meta',
              text: formatDateTime(e.created_at)
                + (e.author ? ' · ' + e.author : '')
                + ' · остаток ' + e.balance_after
            }),
            e.comment ? el('div', { class: 'meta', text: e.comment }) : null
          ])
        ]));
      });
      if (!res.history.length) {
        list.appendChild(el('div', { class: 'hint', text: 'Операций пока нет' }));
      }
      histCard.appendChild(list);
      content.appendChild(histCard);

      content.appendChild(el('button', {
        class: 'btn ghost block',
        text: 'Другой жилец',
        onclick: () => { state.person = null; render(); }
      }));
    });
  }

  render();
};
