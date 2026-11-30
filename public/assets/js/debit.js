'use strict';

/**
 * «Списать» и «Штраф». Разрешены всем пользователям по любому жильцу.
 *
 * Списать: поиск по всей общаге → выбор человека → количество половинок
 * (целое от 1, предел 50) и обязательный комментарий.
 * Штраф: поиск → выбор человека → подтверждение; убирается одна оранжевая
 * половинка с самого конца, если их нет — «Нечего забирать».
 */

function personCard(r) {
  return el('div', { class: 'item selected', style: { cursor: 'default' } }, [
    el('div', { class: 'avatar', text: r.fio.slice(0, 1) }),
    el('div', { class: 'grow' }, [
      el('div', { class: 'name-txt', text: r.fio }),
      el('div', { class: 'meta', text: 'Комната ' + r.room })
    ])
  ]);
}

function searchCard(placeholder, onPick) {
  const results = el('div', { class: 'search-results' });
  const input = el('input', {
    class: 'input',
    type: 'search',
    placeholder: placeholder,
    oninput: (e) => doSearch(e.target.value, results, onPick, 'Выбрать')
  });
  const card = el('div', { class: 'card pad' }, [
    el('div', { class: 'field' }, [
      el('label', { text: 'Поиск по всей общаге' }),
      input
    ]),
    results
  ]);
  return card;
}

// ---------------------------------------------------------------------------
// Списать
// ---------------------------------------------------------------------------

Screens.debit = function (root) {
  const state = { person: null };

  root.appendChild(topbar('Списать', 'Списание половинок жильцу'));

  const content = el('div', { class: 'stack' });
  root.appendChild(content);

  function render() {
    clear(content);
    if (!state.person) {
      content.appendChild(searchCard('Фамилия или комната', (r) => {
        state.person = r;
        render();
      }));
      content.appendChild(el('div', {
        class: 'card pad hint',
        text: 'Половинки займут ближайшие свободные квадраты слева направо. Списывать можно в любой день, в том числе в день дежурства.'
      }));
      return;
    }

    const p = state.person;
    const card = el('div', { class: 'card pad' });
    card.appendChild(personCard(p));
    card.appendChild(el('div', { class: 'divider' }));

    // Количество половинок
    const amountInput = el('input', {
      class: 'input',
      type: 'number',
      min: '1',
      max: '50',
      value: '1'
    });
    const minus = el('button', {
      type: 'button',
      text: '−',
      onclick: () => {
        const v = Math.max(1, (parseInt(amountInput.value, 10) || 1) - 1);
        amountInput.value = String(v);
      }
    });
    const plus = el('button', {
      type: 'button',
      text: '+',
      onclick: () => {
        const v = Math.min(50, (parseInt(amountInput.value, 10) || 1) + 1);
        amountInput.value = String(v);
      }
    });
    card.appendChild(el('div', { class: 'field' }, [
      el('label', { text: 'Количество половинок (1–50)' }),
      el('div', { class: 'stepper' }, [minus, amountInput, plus])
    ]));

    // Комментарий обязателен
    const comment = el('textarea', {
      class: 'input',
      placeholder: 'Комментарий обязателен',
      maxlength: '1000'
    });
    card.appendChild(el('div', { class: 'field' }, [
      el('label', { text: 'Комментарий' }),
      comment
    ]));

    card.appendChild(el('div', { class: 'btn-row', style: { marginTop: '18px' } }, [
      el('button', {
        class: 'btn primary block',
        text: 'Списать',
        onclick: () => {
          const amount = parseInt(amountInput.value, 10);
          const text = comment.value.trim();
          if (!amount || amount < 1 || amount > 50) {
            toast('Количество — целое от 1 до 50');
            return;
          }
          if (!text) {
            toast('Комментарий обязателен');
            return;
          }
          Api.post('create_debit', {
            resident_id: p.id,
            amount: amount,
            comment: text,
            request_id: Api.requestId()
          }).then((res) => {
            if (!res.ok) {
              toast(res.error || 'Не удалось списать');
              return;
            }
            toast('Списано половинок: ' + amount);
            state.person = null;
            render();
          });
        }
      }),
      el('button', {
        class: 'btn ghost block',
        text: 'Другой жилец',
        onclick: () => {
          state.person = null;
          render();
        }
      })
    ]));
    content.appendChild(card);
  }

  render();
};

// ---------------------------------------------------------------------------
// Штраф
// ---------------------------------------------------------------------------

Screens.fine = function (root) {
  const state = { person: null };

  root.appendChild(topbar('Штраф', 'Забрать одну оранжевую половинку'));

  const content = el('div', { class: 'stack' });
  root.appendChild(content);

  function render() {
    clear(content);
    if (!state.person) {
      content.appendChild(searchCard('Фамилия или комната', (r) => {
        state.person = r;
        render();
      }));
      content.appendChild(el('div', {
        class: 'card pad hint',
        text: 'Убирается одна оранжевая половинка с самого конца. Фиолетовые не трогаются.'
      }));
      return;
    }

    const p = state.person;
    const card = el('div', { class: 'card pad' });
    card.appendChild(personCard(p));
    card.appendChild(el('div', { class: 'divider' }));
    card.appendChild(el('div', {
      class: 'hint',
      text: 'Будет убрана одна оранжевая половинка с самого конца. Кто и когда забрал — записывается в историю и журнал.'
    }));

    card.appendChild(el('div', { class: 'btn-row', style: { marginTop: '18px' } }, [
      el('button', {
        class: 'btn primary block',
        text: 'Забрать половинку',
        onclick: () => {
          confirmModal(
            'Забрать одну оранжевую половинку?',
            p.fio + ', комната ' + p.room,
            'Забрать'
          ).then((yes) => {
            if (!yes) return;
            Api.post('create_fine', {
              resident_id: p.id,
              request_id: Api.requestId()
            }).then((res) => {
              if (!res.ok) {
                showModal({
                  title: 'Штраф',
                  textLines: [res.error || 'Не удалось'],
                  actions: [{ label: 'Понятно', kind: 'dark', onClick: () => {} }]
                });
                return;
              }
              showModal({
                title: 'Готово',
                textLines: [
                  p.fio + ': оранжевая половинка забрана',
                  res.date ? ('Дата квадрата: ' + formatDate(res.date)) : ''
                ].filter(Boolean),
                actions: [{ label: 'Отлично', kind: 'primary', onClick: () => {} }]
              });
              state.person = null;
              render();
            });
          });
        }
      }),
      el('button', {
        class: 'btn ghost block',
        text: 'Другой жилец',
        onclick: () => {
          state.person = null;
          render();
        }
      })
    ]));
    content.appendChild(card);
  }

  render();
};
