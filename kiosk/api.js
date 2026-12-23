// เรียก API ของตู้ คืน data หรือ throw Error ที่มี code / message (ไทย) / extra
(function () {
  const BASE = '../api/';
  const TIMEOUT_MS = 20000; // ตอบช้าเกินนี้ถือว่าขัดข้อง ไม่ให้หน้าจอค้าง

  async function call(method, path, body) {
    let res, json;
    const ctrl = new AbortController();
    const timer = setTimeout(function () { ctrl.abort(); }, TIMEOUT_MS);
    try {
      res = await fetch(BASE + path, {
        method: method,
        credentials: 'same-origin',
        headers: body ? { 'Content-Type': 'application/json' } : {},
        body: body ? JSON.stringify(body) : undefined,
        signal: ctrl.signal
      });
      json = await res.json();
    } catch (e) {
      if (e.name === 'AbortError') {
        throw apiError('TIMEOUT', 'ระบบตอบช้ากว่าปกติ กรุณาลองใหม่หรือติดต่อเจ้าหน้าที่', {});
      }
      throw apiError('NETWORK', 'ระบบขัดข้องชั่วคราว กรุณาลองใหม่หรือติดต่อเจ้าหน้าที่', {});
    } finally {
      clearTimeout(timer);
    }
    if (!json || !json.ok) {
      const err = (json && json.error) || {};
      throw apiError(err.code || 'SERVER_ERROR', err.message || 'ระบบขัดข้องชั่วคราว', err);
    }
    return json.data;
  }

  function apiError(code, message, extra) {
    const e = new Error(message);
    e.code = code;
    e.extra = extra;
    return e;
  }

  window.Api = {
    get: function (path) { return call('GET', path); },
    post: function (path, body) { return call('POST', path, body || {}); }
  };
})();
