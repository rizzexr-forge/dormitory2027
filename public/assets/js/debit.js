'use strict';

/**
 * «Списать» и «Штраф». Разрешены всем пользователям по любому жильцу.
 *
 * Списать: поиск по всей общаге → выбор человека → количество половинок
 * (целое от 1, предел 50) и обязательный комментарий. Половинки
 * пополняют баланс, в таблице ничего не появляется.
 * Штраф: поиск → выбор человека → обязательный комментарий → подтверждение;
 * с баланса забирается одна половинка, если баланс 0 — «Нечего забирать».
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
        text: 'Половинки пополнят баланс жильца — в таблице ничего не появится. Ставить их на даты будет староста.'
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

  root.appendChild(topbar('Штраф', 'Забрать одну половинку с баланса'));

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
        text: 'Забирается одна половинка с баланса. Уже поставленные оранжевые и фиолетовые квадраты не трогаются.'
      }));
      return;
    }

    const p = state.person;
    const card = el('div', { class: 'card pad' });
    card.appendChild(personCard(p));
    card.appendChild(el('div', { class: 'divider' }));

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

    card.appendChild(el('div', {
      class: 'hint',
      text: 'С баланса будет забрана одна половинка. Кто, когда и с каким комментарием — в историю и журнал.'
    }));

    card.appendChild(el('div', { class: 'btn-row', style: { marginTop: '18px' } }, [
      el('button', {
        class: 'btn primary block',
        text: 'Забрать половинку',
        onclick: () => {
          const text = comment.value.trim();
          if (!text) {
            toast('Комментарий обязателен');
            return;
          }
          confirmModal(
            'Забрать одну половинку с баланса?',
            p.fio + ', комната ' + p.room,
            'Забрать'
          ).then((yes) => {
            if (!yes) return;
            Api.post('create_fine', {
              resident_id: p.id,
              comment: text,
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
                  p.fio + ': с баланса забрана одна половинка',
                  'Остаток: ' + res.balance
                ],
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
