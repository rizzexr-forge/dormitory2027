'use strict';

/**
 * API-клиент. Сырая строка Telegram.WebApp.initData уходит в заголовке
 * Authorization: tma <initData> с каждым запросом.
 */
const Api = {
  tg() {
    return (window.Telegram && window.Telegram.WebApp) ? window.Telegram.WebApp : null;
  },

  requestId() {
    if (window.crypto && window.crypto.randomUUID) {
      return window.crypto.randomUUID();
    }
    return 'r-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
  },

  async call(action, opts) {
    opts = opts || {};
    const method = opts.method || 'GET';
    const query = Object.assign({ action: action }, opts.query || {});
    const qs = Object.keys(query)
      .map((k) => encodeURIComponent(k) + '=' + encodeURIComponent(query[k] == null ? '' : query[k]))
      .join('&');
    const headers = {};
    const tg = this.tg();
    headers['Authorization'] = 'tma ' + (tg && tg.initData ? tg.initData : '');
    const fetchOpts = { method: method, headers: headers };
    if (method === 'POST') {
      headers['Content-Type'] = 'application/json';
      fetchOpts.body = JSON.stringify(opts.body || {});
    }
    let res;
    try {
      res = await fetch('api.php?' + qs, fetchOpts);
    } catch (e) {
      return { ok: false, error: 'Нет связи с сервером', code: 'network' };
    }
    try {
      return await res.json();
    } catch (e) {
      return { ok: false, error: 'Ошибка ответа сервера', code: 'bad_json' };
    }
  },

  get(action, query) {
    return this.call(action, { method: 'GET', query: query || {} });
  },

  post(action, body) {
    return this.call(action, { method: 'POST', body: body || {} });
  }
};
