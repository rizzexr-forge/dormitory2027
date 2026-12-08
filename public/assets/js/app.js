'use strict';

/* eslint-disable no-unused-vars */

// ---------------------------------------------------------------------------
// Мелкие помощники DOM
// ---------------------------------------------------------------------------

function el(tag, props, children) {
  const node = document.createElement(tag);
  if (props) {
    Object.keys(props).forEach((k) => {
      if (k === 'text') node.textContent = props[k];
      else if (k === 'html') node.innerHTML = props[k];
      else if (k === 'class') node.className = props[k];
      else if (k === 'style') Object.assign(node.style, props[k]);
      else if (k.slice(0, 2) === 'on') node.addEventListener(k.slice(2), props[k]);
      else if (k === 'dataset') Object.assign(node.dataset, props[k]);
      else if (props[k] != null) node.setAttribute(k, props[k]);
    });
  }
  (children || []).forEach((c) => {
    if (c == null) return;
    node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
  });
  return node;
}

function clear(node) {
  while (node.firstChild) node.removeChild(node.firstChild);
}

function toast(text) {
  const old = document.querySelector('.toast');
  if (old) old.remove();
  const t = el('div', { class: 'toast', text: text });
  document.body.appendChild(t);
  setTimeout(() => t.remove(), 2600);
}

/**
 * Модальное окно снизу (в стиле интерфейса).
 * fields: [{name, label, type, value, required, min, max, placeholder}]
 * actions: [{label, kind, value, onClick}]
 */
function showModal(opts) {
  const back = el('div', { class: 'modal-back' });
  const inputs = {};
  const box = el('div', { class: 'modal' });

  if (opts.title) box.appendChild(el('div', { class: 'modal-title', text: opts.title }));
  (opts.textLines || []).forEach((line) => {
    box.appendChild(el('div', { class: 'modal-text', text: line }));
  });

  (opts.fields || []).forEach((f) => {
    if (f.type === 'checkbox') {
      const cb = el('input', { type: 'checkbox' });
      cb.checked = !!f.checked;
      inputs[f.name] = cb;
      box.appendChild(el('label', { class: 'checkbox' }, [cb, el('span', { text: f.label })]));
      return;
    }
    const input = el(f.type === 'textarea' ? 'textarea' : 'input', {
      class: 'input',
      type: f.type === 'textarea' ? null : (f.type || 'text'),
      value: f.type === 'textarea' ? null : (f.value != null ? String(f.value) : ''),
      placeholder: f.placeholder || null,
      min: f.min != null ? String(f.min) : null,
      max: f.max != null ? String(f.max) : null
    });
    if (f.type === 'textarea' && f.value != null) input.value = String(f.value);
    inputs[f.name] = input;
    box.appendChild(el('div', { class: 'field' }, [
      el('label', { text: f.label || f.name }),
      input
    ]));
  });

  const actionsRow = el('div', { class: 'modal-actions' });
  (opts.actions || [{ label: 'Закрыть', kind: 'ghost', value: null }]).forEach((a) => {
    const btn = el('button', {
      class: 'btn ' + (a.kind || 'ghost'),
      text: a.label,
      onclick: () => {
        const values = {};
        Object.keys(inputs).forEach((k) => {
          const i = inputs[k];
          values[k] = i.type === 'checkbox' ? i.checked : i.value;
        });
        const keep = a.onClick ? a.onClick(values) : undefined;
        if (keep !== true) back.remove();
      }
    });
    if (a.disabled) btn.disabled = true;
    actionsRow.appendChild(btn);
  });
  box.appendChild(actionsRow);
  back.appendChild(box);
  back.addEventListener('click', (e) => {
    if (e.target === back) back.remove();
  });
  document.body.appendChild(back);
  return {
    close: () => back.remove(),
    inputs: inputs
  };
}

function confirmModal(title, text, okLabel) {
  return new Promise((resolve) => {
    showModal({
      title: title,
      textLines: [text],
      actions: [
        {
          label: okLabel || 'Да',
          kind: 'primary',
          onClick: () => resolve(true)
        },
        {
          label: 'Отмена',
          kind: 'ghost',
          onClick: () => resolve(false)
        }
      ]
    });
  });
}

// ---------------------------------------------------------------------------
// Иконки (inline SVG, обводка currentColor)
// ---------------------------------------------------------------------------

const ICONS = {
  grid: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="7" rx="2"/><rect x="3" y="14" width="7" height="7" rx="2"/><rect x="14" y="14" width="7" height="7" rx="2"/></svg>',
  calendar: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M3 10h18M8 3v4M16 3v4"/></svg>',
  minus: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M8 12h8"/></svg>',
  fine: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l9 16H3z"/><path d="M12 10v4M12 17h.01"/></svg>',
  check: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M8 12l3 3 5-6"/></svg>',
  history: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 4v5h5"/><path d="M12 7v5l3 2"/></svg>',
  admin: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l8 3v6c0 4.5-3.2 7.8-8 9-4.8-1.2-8-4.5-8-9V6z"/><path d="M9 12l2 2 4-4"/></svg>',
  chevron: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 6l6 6-6 6"/></svg>'
};

function iconBox(name) {
  const div = el('div', { class: 'ico' });
  div.innerHTML = ICONS[name] || '';
  return div;
}

/** Строка-действие: иконка, подпись, шеврон. */
function actionRow(opts) {
  return el('div', {
    class: 'action ' + (opts.tint || 'tint-gray'),
    onclick: opts.onclick
  }, [
    iconBox(opts.icon),
    el('div', { class: 'grow' }, [
      el('div', { class: 'label', text: opts.label }),
      opts.meta ? el('div', { class: 'meta', text: opts.meta }) : null
    ]),
    el('div', { class: 'chev', html: ICONS.chevron, style: { width: '20px', height: '20px' } })
  ]);
}

/** Верхняя панель экрана. */
function topbar(title, subtitle) {
  return el('div', { class: 'topbar' }, [
    App.stack.length > 1 ? el('div', {
      class: 'back',
      onclick: () => App.back(),
      html: '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 6l-6 6 6 6"/></svg>'
    }) : null,
    el('div', {}, [
      el('div', { class: 'title', text: title }),
      subtitle ? el('div', { class: 'sub', text: subtitle }) : null
    ]),
    el('div', { class: 'grow' })
  ]);
}

// ---------------------------------------------------------------------------
// Приложение: стек экранов, BackButton
// ---------------------------------------------------------------------------

const Screens = {};

const App = {
  me: null,
  stack: [],

  go(name, params) {
    this.stack.push({ name: name, params: params || {} });
    this.render();
  },

  replace(name, params) {
    this.stack.pop();
    this.stack.push({ name: name, params: params || {} });
    this.render();
  },

  back() {
    if (this.stack.length > 1) {
      this.stack.pop();
      this.render();
    }
  },

  updateBackButton() {
    const tg = Api.tg();
    if (!tg || !tg.BackButton) return;
    tg.BackButton.offClick(App._backHandler);
    if (this.stack.length > 1) {
      tg.BackButton.show();
      App._backHandler = () => App.back();
      tg.BackButton.onClick(App._backHandler);
    } else {
      tg.BackButton.hide();
    }
  },

  render() {
    const cur = this.stack[this.stack.length - 1];
    const root = document.getElementById('app');
    clear(root);
    const fn = Screens[cur.name];
    if (fn) fn(root, cur.params);
    this.updateBackButton();
    window.scrollTo(0, 0);
  },

  async start() {
    const tg = Api.tg();
    if (tg) {
      tg.ready();
      tg.expand();
    }
    const res = await Api.get('me');
    if (!res.ok) {
      this.me = null;
      this.stack = [{ name: 'noAccess', params: { reason: res.reason, tgId: res.tg_id, error: res.error } }];
    } else {
      this.me = res;
      this.stack = [{ name: 'home', params: {} }];
    }
    this.render();
  }
};

// ---------------------------------------------------------------------------
// Экран «Нет доступа»
// ---------------------------------------------------------------------------

Screens.noAccess = function (root, params) {
  const panel = el('div', { class: 'card pad' }, [
    el('div', { class: 'title', text: 'Нет доступа' })
  ]);
  if (params.error) {
    panel.appendChild(el('div', { class: 'hint', text: params.error }));
  }
  if (params.tgId != null) {
    panel.appendChild(el('div', { class: 'hint', text: 'Ваш Telegram ID:' }));
    panel.appendChild(el('div', { class: 'code-block', text: String(params.tgId) }));
    panel.appendChild(el('button', {
      class: 'btn primary block',
      text: 'Скопировать ID',
      onclick: async () => {
        const val = String(params.tgId);
        try {
          await navigator.clipboard.writeText(val);
          toast('ID скопирован');
        } catch (e) {
          const ta = el('textarea', { class: 'input' });
          ta.value = val;
          document.body.appendChild(ta);
          ta.select();
          try { document.execCommand('copy'); toast('ID скопирован'); } catch (e2) { toast('Не удалось скопировать'); }
          ta.remove();
        }
      }
    }));
    panel.appendChild(el('div', {
      class: 'hint',
      text: 'Передайте ID администратору, чтобы вас добавили.'
    }));
  }
  root.appendChild(panel);
};

// ---------------------------------------------------------------------------
// Главный экран
// ---------------------------------------------------------------------------

Screens.home = function (root) {
  const me = App.me;
  const floors = me.managed_floors || [];

  root.appendChild(topbar('Общежитие', me.user.fio));

  // Кнопки «Четырёхчасовые» и «Мероприятия»
  root.appendChild(el('div', { class: 'card' }, [
    actionRow({
      icon: 'grid',
      tint: 'tint-violet',
      label: 'Четырёхчасовые',
      meta: floors.length === 1 ? ('Этаж ' + floors[0]) : 'Таблица по этажам',
      onclick: () => {
        if (floors.length === 1) {
          App.go('floor', { floor: floors[0] });
        } else {
          App.go('floorSelect', {});
        }
      }
    }),
    actionRow({
      icon: 'calendar',
      tint: 'tint-green',
      label: 'Мероприятия',
      meta: 'Список и участники',
      onclick: () => App.go('events', {})
    })
  ]));

  // Заметный отступ, затем «Списать» и «Штраф»
  root.appendChild(el('div', { class: 'section-gap' }));

  root.appendChild(el('div', { class: 'card' }, [
    actionRow({
      icon: 'minus',
      tint: 'tint-orange',
      label: 'Списать',
      meta: 'Выдать половинки жильцу',
      onclick: () => App.go('debit', {})
    }),
    actionRow({
      icon: 'fine',
      tint: 'tint-red',
      label: 'Штраф',
      meta: 'Забрать половинку с баланса',
      onclick: () => App.go('fine', {})
    })
  ]));

  // «Проверить» и «История списаний»
  root.appendChild(el('div', { class: 'card' }, [
    actionRow({
      icon: 'check',
      tint: 'tint-blue',
      label: 'Проверить',
      meta: 'Половинки и мероприятия по общаге',
      onclick: () => App.go('check', {})
    }),
    actionRow({
      icon: 'history',
      tint: 'tint-orange',
      label: 'История списаний',
      meta: 'Баланс и операции по жильцу',
      onclick: () => App.go('history', {})
    })
  ]));

  if (me.is_admin) {
    root.appendChild(el('div', { class: 'card' }, [
      actionRow({
        icon: 'admin',
        tint: 'tint-gray',
        label: 'Админ-панель',
        meta: 'Пользователи, жильцы, журнал',
        onclick: () => App.go('admin', {})
      })
    ]));
  }
};

// Запуск после загрузки всех скриптов
document.addEventListener('DOMContentLoaded', () => {
  App.start();
});
