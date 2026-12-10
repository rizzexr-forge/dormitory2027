'use strict';

/**
 * «Проверить»: таблица по всей общаге.
 * Поиск не фильтрует, а прокручивает к совпадению и подсвечивает его.
 * При поиске по комнате подсвечиваются все её жильцы.
 */

Screens.check = async function (root) {
  root.appendChild(topbar('Проверить', 'Половинки и мероприятия по всей общаге'));

  const searchPanel = el('div', { class: 'card pad' }, [
    el('div', { class: 'field' }, [
      el('label', { text: 'Поиск по фамилии или комнате' }),
      el('input', { class: 'input', type: 'search', placeholder: 'Поиск', id: 'check-search' })
    ]),
    el('div', { class: 'btn-row', id: 'check-search-actions' })
  ]);
  root.appendChild(searchPanel);

  const tablePanel = el('div', { class: 'card pad' });
  root.appendChild(tablePanel);

  const res = await Api.get('check');
  if (!res.ok) {
    tablePanel.appendChild(el('div', { class: 'hint', text: res.error || 'Не удалось загрузить' }));
    return;
  }

  const table = el('table', { class: 'table' });
  table.appendChild(el('thead', {}, [
    el('tr', {}, [
      el('th', { text: 'Комната' }),
      el('th', { text: 'ФИО' }),
      el('th', { text: 'Половинки' }),
      el('th', { text: 'Баланс' }),
      el('th', { text: 'Мероприятия' })
    ])
  ]));
  const tbody = el('tbody');
  const rowRefs = [];
  res.rows.forEach((r) => {
    // Баланс: 0 — обычным цветом, 1 и больше — оранжевым
    const balStyle = r.balance > 0 ? { color: 'var(--tile-orange)' } : null;
    const tr = el('tr', { dataset: { room: String(r.room), last: (r.last_name || '').toLowerCase() } }, [
      el('td', { class: 'strong', text: String(r.room) }),
      el('td', { class: 'strong', text: r.fio }),
      el('td', { text: String(r.worked) }),
      el('td', { text: String(r.balance), style: balStyle }),
      el('td', { text: String(r.events) })
    ]);
    tbody.appendChild(tr);
    rowRefs.push(tr);
  });
  table.appendChild(tbody);
  tablePanel.appendChild(el('div', { class: 'table-wrap' }, [table]));

  // Поиск: прокрутка и подсветка, без фильтрации
  const input = searchPanel.querySelector('#check-search');
  const actions = searchPanel.querySelector('#check-search-actions');
  let matches = [];
  let matchIndex = 0;

  function applySearch() {
    const q = input.value.trim().toLowerCase();
    matches = [];
    rowRefs.forEach((tr) => tr.classList.remove('highlight'));
    if (!q) {
      clear(actions);
      return;
    }
    const isRoom = /^\d{1,3}$/.test(q);
    rowRefs.forEach((tr) => {
      const roomHit = isRoom && tr.dataset.room === q;
      const nameHit = !isRoom && tr.dataset.last.indexOf(q) === 0;
      if (roomHit || nameHit) {
        matches.push(tr);
        tr.classList.add('highlight');
      }
    });
    matchIndex = 0;
    clear(actions);
    if (matches.length) {
      matches[0].scrollIntoView({ block: 'center', behavior: 'smooth' });
      if (matches.length > 1) {
        actions.appendChild(el('button', {
          class: 'btn',
          text: 'Следующий (' + (1) + '/' + matches.length + ')',
          onclick: () => {
            matchIndex = (matchIndex + 1) % matches.length;
            matches[matchIndex].scrollIntoView({ block: 'center', behavior: 'smooth' });
            const btn = actions.querySelector('button');
            if (btn) btn.textContent = 'Следующий (' + (matchIndex + 1) + '/' + matches.length + ')';
          }
        }));
      }
    } else {
      actions.appendChild(el('div', { class: 'hint', text: 'Ничего не найдено' }));
    }
  }

  input.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') applySearch();
  });
  input.addEventListener('change', applySearch);
};
