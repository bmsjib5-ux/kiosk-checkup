// หน้าจอตู้ Kiosk ตรวจสุขภาพ — อ่านข้อมูลผ่าน API (api/) ตู้ไม่คำนวณสิทธิ์เอง
(function () {
  const IDLE_MS = 90 * 1000; // ไม่มีการใช้งาน 90 วินาที กลับหน้าแรก (กันข้อมูลค้างจอ)

  const fmtFull = new Intl.DateTimeFormat('th-TH-u-ca-buddhist', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
  const fmtShort = new Intl.DateTimeFormat('th-TH-u-ca-buddhist', { day: 'numeric', month: 'short', year: 'numeric' });
  const fmtMonth = new Intl.DateTimeFormat('th-TH-u-ca-buddhist', { month: 'long', year: 'numeric' });
  const DOW = ['อา', 'จ', 'อ', 'พ', 'พฤ', 'ศ', 'ส'];

  const app = document.getElementById('app');
  const footer = document.getElementById('footer');

  let cfg = null, today = null, state = null, idleTimer = null, busy = false;

  // ---------- utils ----------
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function parseDate(s) { const p = s.split('-').map(Number); return new Date(p[0], p[1] - 1, p[2]); }
  function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  function ym(d) { return iso(d).slice(0, 7); }
  function period(p) { return p.replace('-', '–'); }
  function price(n) { return Number(n).toLocaleString('th-TH') + ' บาท'; }
  function on(id, fn) { const el = document.getElementById(id); if (el) el.addEventListener('click', fn); }
  function toggle(set, v) { if (set.has(v)) set.delete(v); else set.add(v); }

  function fresh() {
    return { step: 1, view: 'card', cid: '', data: null, free: new Set(), extras: new Set(),
             monthOffset: 0, slots: {}, day: null, period: null, slip: null, notice: null, error: null };
  }

  // ---------- flow ----------
  // คำตอบที่มาถึงหลังกลับหน้าแรกแล้ว (state ถูกแทนด้วยอันใหม่) ต้องทิ้ง ห้ามแสดงข้อมูลผู้ป่วยคนก่อน
  function reset() {
    busy = false;
    state = fresh();
    Api.post('kiosk/reset').catch(function () {});
    render();
  }

  function go(step) { state.step = step; state.view = null; render(); }

  function showError(err, opts) {
    state.view = 'error';
    state.error = Object.assign({ code: err.code, message: err.message }, opts || {});
    render();
  }

  async function lookup(cid) {
    if (busy) return;
    busy = true;
    const mine = state = fresh();
    state.view = 'loading';
    state.loadingText = 'กำลังตรวจสอบสิทธิ์…';
    render();
    try {
      const data = await Api.post('kiosk/lookup', { cid: cid });
      if (state !== mine) return;
      state.data = data;
      state.free = new Set(data.free.map(function (r) { return r.rule_id; }));
      go(2);
    } catch (e) {
      if (state !== mine) return;
      showError(e, { retryKeypad: e.code === 'CID_INVALID' });
    } finally {
      if (state === mine) busy = false;
    }
  }

  async function loadMonth(d) {
    const key = ym(d);
    if (state.slots[key]) return;
    state.slots[key] = 'loading';
    try {
      state.slots[key] = await Api.get('kiosk/slots?month=' + key);
    } catch (e) {
      state.slots[key] = 'error';
    }
    if (state.step === 3) renderDate();
  }

  // ---------- render ----------
  function setSteps() {
    document.querySelectorAll('#steps li').forEach(function (li, i) {
      const n = i + 1;
      li.className = n < state.step ? 'done' : (n === state.step ? 'current' : '');
      if (state.step > 4) li.className = 'done';
    });
  }

  function render() {
    setSteps();
    if (state.view === 'loading') return renderLoading();
    if (state.view === 'error') return renderError();
    if (state.view === 'keypad') return renderKeypad();
    if (state.view === 'help') return renderHelp();
    [renderCard, renderItems, renderDate, renderConfirm, renderDone][state.step - 1]();
    app.scrollTop = 0;
  }

  function renderLoading() {
    app.className = 'content center';
    app.innerHTML = '<div class="spinner" aria-hidden="true"></div><p class="lead" role="status">' + esc(state.loadingText || 'กำลังโหลด…') + '</p>';
    footer.innerHTML = '';
  }

  function renderError() {
    const e = state.error;
    app.className = 'content center';
    app.innerHTML =
      '<div class="err-mark" aria-hidden="true">!</div>' +
      '<h1>' + esc(e.title || 'ทำรายการไม่สำเร็จ') + '</h1>' +
      '<div class="errbox" role="alert">' + esc(e.message) + '</div>';
    footer.innerHTML = (e.retryKeypad ? '<button class="btn primary" id="again">กรอกเลขบัตรใหม่</button>' : '') +
      (e.retryConfig ? '<button class="btn primary" id="retry">ลองใหม่</button>' : '') +
      (e.retryConfig ? '' : '<button class="btn' + (e.retryKeypad ? '' : ' primary') + '" id="home">กลับหน้าแรก</button>');
    on('again', function () { state.view = 'keypad'; state.cid = ''; render(); });
    on('retry', start);
    on('home', reset);
  }

  function renderCard() {
    app.className = 'content center';
    const reader = CardReader.available();
    app.innerHTML =
      '<svg aria-hidden="true" width="260" height="260" viewBox="0 0 300 300" fill="none">' +
      '<rect x="40" y="170" width="220" height="90" rx="16" fill="#DDE7E4"/><rect x="70" y="200" width="160" height="10" rx="5" fill="#10201E"/>' +
      '<rect x="95" y="40" width="110" height="170" rx="12" fill="#fff" stroke="#0E6B63" stroke-width="4"/>' +
      '<rect x="112" y="62" width="34" height="42" rx="4" fill="#E3F1EF" stroke="#0E6B63" stroke-width="3"/>' +
      '<rect x="156" y="66" width="34" height="6" rx="3" fill="#9FB5B0"/><rect x="112" y="120" width="76" height="6" rx="3" fill="#9FB5B0"/>' +
      '<path d="M150 0 L150 26 M138 14 L150 26 L162 14" stroke="#0E6B63" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/></svg>' +
      '<h1>เสียบบัตรประชาชน</h1>' +
      '<p class="lead">ระบบจะตรวจสอบสิทธิ์และแสดงรายการตรวจสุขภาพที่คุณตรวจได้ฟรี</p>' +
      '<div class="chip">ใช้เวลาประมาณ 2 นาที</div>';
    footer.innerHTML =
      (reader ? '<button class="btn primary" id="read">อ่านบัตรแล้ว เริ่มตรวจสอบสิทธิ์</button>'
              : '<button class="btn primary" id="keypad">กรอกเลขบัตรประชาชน 13 หลัก</button>') +
      '<div class="row">' +
      (reader ? '<button class="btn small" style="flex:1" id="keypad">กรอกเลขบัตรแทน</button>' : '') +
      '<button class="btn small" style="flex:1" id="help">ไม่มีบัตร / ติดต่อเจ้าหน้าที่</button></div>';
    on('read', function () { CardReader.readNow(); });
    on('keypad', function () { state.view = 'keypad'; state.cid = ''; render(); });
    on('help', function () { state.view = 'help'; render(); });
  }

  function renderHelp() {
    app.className = 'content center';
    app.innerHTML = '<h1>ติดต่อเจ้าหน้าที่</h1><p class="lead">กรุณาติดต่อเจ้าหน้าที่ที่' + esc(cfg.location || 'จุดตรวจสุขภาพ') +
      '<br>เจ้าหน้าที่จะช่วยตรวจสอบสิทธิ์และนัดหมายให้</p>';
    footer.innerHTML = '<button class="btn primary" id="home">กลับหน้าแรก</button>';
    on('home', reset);
  }

  function cidDisplay(c) {
    const groups = [1, 4, 5, 2, 1];
    let out = '', i = 0;
    groups.forEach(function (g, gi) {
      let part = '';
      for (let k = 0; k < g; k++, i++) part += i < c.length ? c[i] : '_';
      out += (gi ? '-' : '') + part;
    });
    return out;
  }

  function renderKeypad() {
    app.className = 'content center';
    const keys = ['1', '2', '3', '4', '5', '6', '7', '8', '9', 'clear', '0', 'back'];
    app.innerHTML = '<h1 style="font-size:34px">กรอกเลขบัตรประชาชน</h1>' +
      '<div class="cid-display" aria-live="polite" aria-label="เลขที่กรอก ' + state.cid.length + ' จาก 13 หลัก">' + cidDisplay(state.cid) + '</div>' +
      '<div class="keypad">' + keys.map(function (k) {
        const label = k === 'clear' ? 'ล้าง' : k === 'back' ? 'ลบ' : k;
        return '<button class="key' + (k.length > 1 ? ' fn' : '') + '" data-key="' + k + '">' + label + '</button>';
      }).join('') + '</div>';
    footer.innerHTML = '<div class="row"><button class="btn" style="width:200px" id="back">ย้อนกลับ</button>' +
      '<button class="btn primary" id="go"' + (state.cid.length === 13 ? '' : ' disabled') + '>ตรวจสอบสิทธิ์</button></div>';
    app.querySelectorAll('[data-key]').forEach(function (el) {
      el.addEventListener('click', function () { keypadInput(el.dataset.key); });
    });
    on('back', function () { state.view = 'card'; render(); });
    on('go', function () { if (state.cid.length === 13) lookup(state.cid); });
  }

  function keypadInput(k) {
    if (k === 'clear') state.cid = '';
    else if (k === 'back') state.cid = state.cid.slice(0, -1);
    else if (/^\d$/.test(k) && state.cid.length < 13) state.cid += k;
    renderKeypad();
  }

  function patientCard() {
    const p = state.data.patient;
    const n = p.nhso || {};
    // เซิร์ฟเวอร์เช็ก สปสช. ไม่ได้ (ไม่ใช่ปิดไว้) = แสดงรายการตามกฎ HOSxP พร้อมแจ้งว่ายังไม่ยืนยัน
    const unverified = n.checked === false && n.reason && n.reason !== 'DISABLED';
    const source = p.right_source === 'NHSO' ? 'ตรวจสอบกับ สปสช. แล้ว' : (unverified ? 'ยังไม่ยืนยันกับ สปสช.' : 'สิทธิ์ตามข้อมูลโรงพยาบาล');
    return '<div class="card"><div style="display:flex;justify-content:space-between;align-items:baseline">' +
      '<div class="name">' + esc(p.name) + '</div><div class="s">HN ' + esc(p.hn) + '</div></div>' +
      '<div style="font-size:19px">อายุ ' + p.age + ' ปี · ' + ({ '1': 'เพศชาย', '2': 'เพศหญิง' }[p.sex] || 'ไม่ระบุเพศ') + '</div>' +
      '<div class="chip">สิทธิ์' + esc(p.right_name) + ' · ' + source + '</div>' +
      (unverified ? '<div class="warn" style="margin-top:8px">ขณะนี้ตรวจสอบสิทธิ์กับ สปสช. ไม่ได้ รายการด้านล่างเป็นไปตามข้อมูลโรงพยาบาล เจ้าหน้าที่จะยืนยันสิทธิ์อีกครั้งในวันนัด</div>' : '') +
      '</div>';
  }

  function renderExisting() {
    const b = state.data.existing;
    app.className = 'content';
    let html = patientCard() + '<div class="card"><h2>คุณมีนัดตรวจสุขภาพอยู่แล้ว</h2>' +
      '<div class="big">' + fmtFull.format(parseDate(b.date)) + '</div>' +
      '<div style="font-size:20px">เวลา ' + period(b.period) + ' น.</div>' +
      '<div style="font-size:19px">' + esc(b.location) + '</div>' +
      '<div class="s" style="margin-top:8px;font-weight:600">รายการตรวจ</div>';
    b.items.forEach(function (it) {
      html += '<div class="slip-line"><span>' + esc(it.item_name) + '</span><b>' + (it.free ? 'ฟรี' : esc(price(it.price))) + '</b></div>';
    });
    html += '</div><div class="warn">หากต้องการเปลี่ยนวันนัด กรุณาติดต่อเจ้าหน้าที่ที่จุดตรวจสุขภาพ</div>';
    app.innerHTML = html;
    footer.innerHTML = '<button class="btn primary" id="reprint">พิมพ์ใบนัดอีกครั้ง</button>' +
      '<div class="row"><button class="btn small" style="flex:1" id="home">กลับหน้าแรก</button></div>';
    on('reprint', function () { printSlip(b); });
    on('home', reset);
  }

  function renderItems() {
    if (state.data.existing) return renderExisting();
    const r = state.data;
    app.className = 'content';
    let html = patientCard();

    html += '<div class="section"><h2>ตรวจฟรีตามสิทธิ์</h2>';
    if (r.free.length === 0) html += '<div class="empty">ขณะนี้ไม่มีรายการตรวจฟรีตามสิทธิ์สำหรับคุณ เลือกรายการเสริมด้านล่างได้</div>';
    r.free.forEach(function (it) {
      const onCls = state.free.has(it.rule_id) ? ' on' : '';
      html += '<label class="item' + onCls + '"><input type="checkbox" data-free="' + it.rule_id + '"' + (onCls ? ' checked' : '') + '>' +
        '<div style="flex:1"><div class="t">' + esc(it.item_name) + '</div>' + (it.prep_note ? '<div class="s">' + esc(it.prep_note) + '</div>' : '') +
        '</div><span class="pill">ฟรี</span></label>';
    });
    html += '</div>';

    if (r.nhsoDenied && r.nhsoDenied.length) {
      html += '<div class="section"><h2>สปสช. ไม่พบสิทธิ์ตรวจฟรี</h2>';
      r.nhsoDenied.forEach(function (it) {
        html += '<div class="item wait"><div style="flex:1"><div class="t">' + esc(it.item_name) + '</div>' +
          '<div class="s">ข้อมูล สปสช. ณ วันนี้ไม่มีสิทธิ์รายการนี้ สอบถามเจ้าหน้าที่ได้</div></div></div>';
      });
      html += '</div>';
    }

    if (r.notDue.length) {
      html += '<div class="section"><h2>ยังไม่ครบรอบตรวจ</h2>';
      r.notDue.forEach(function (it) {
        html += '<div class="item wait"><div style="flex:1"><div class="t">' + esc(it.item_name) + '</div>' +
          '<div class="s">' + (it.reason_text && it.reason !== 'ROUND' ? esc(it.reason_text) + ' · ' : '') + 'ตรวจล่าสุด ' + fmtShort.format(parseDate(it.last_date)) + ' · ' + (it.next_date ? 'ตรวจได้อีกครั้งตั้งแต่ ' + fmtShort.format(parseDate(it.next_date)) : 'สิทธิ์นี้ตรวจได้ครั้งเดียว') + '</div></div></div>';
      });
      html += '</div>';
    }

    if (cfg.extras.length) {
      html += '<div class="section"><h2>รายการเสริม (ชำระเงินเอง)</h2>';
      cfg.extras.forEach(function (x) {
        const onCls = state.extras.has(x.item_code) ? ' on' : '';
        html += '<label class="item' + onCls + '"><input type="checkbox" data-extra="' + esc(x.item_code) + '"' + (onCls ? ' checked' : '') + '>' +
          '<div class="t" style="flex:1">' + esc(x.item_name) + '</div><div style="font-size:18px;font-weight:600">' + esc(price(x.price)) + '</div></label>';
      });
      html += '</div>';
    }
    app.innerHTML = html;

    app.querySelectorAll('input[data-free]').forEach(function (el) {
      el.addEventListener('change', function () { toggle(state.free, Number(el.dataset.free)); renderItems(); });
    });
    app.querySelectorAll('input[data-extra]').forEach(function (el) {
      el.addEventListener('change', function () { toggle(state.extras, el.dataset.extra); renderItems(); });
    });

    const total = state.free.size + state.extras.size;
    footer.innerHTML =
      '<div style="text-align:center;font-size:20px">เลือกตรวจฟรี <b>' + state.free.size + '</b> รายการ · ชำระเอง <b>' + state.extras.size + '</b> รายการ</div>' +
      '<div class="row"><button class="btn" style="width:200px" id="back">ย้อนกลับ</button>' +
      '<button class="btn primary" id="next"' + (total ? '' : ' disabled') + '>ถัดไป: เลือกวันนัด</button></div>';
    on('back', reset);
    on('next', function () { go(3); });
  }

  function slotsOf(d) {
    const list = state.slots[ym(d)];
    if (!Array.isArray(list)) return [];
    const key = iso(d);
    return list.filter(function (s) { return s.date === key; });
  }

  function dayStatus(d) {
    const s = slotsOf(d);
    if (!s.length) return 'off';
    const left = s.reduce(function (a, x) { return a + (x.closed ? 0 : x.left); }, 0);
    if (left === 0) return 'off';
    return left <= 6 ? 'few' : 'ok';
  }

  function renderDate() {
    app.className = 'content';
    const base = new Date(today.getFullYear(), today.getMonth() + state.monthOffset, 1);
    const monthState = state.slots[ym(base)];
    if (!monthState) loadMonth(base);
    const daysInMonth = new Date(base.getFullYear(), base.getMonth() + 1, 0).getDate();
    let cells = '';
    for (let i = 0; i < base.getDay(); i++) cells += '<div></div>';
    for (let n = 1; n <= daysInMonth; n++) {
      const d = new Date(base.getFullYear(), base.getMonth(), n);
      const st = dayStatus(d);
      const sel = state.day && iso(state.day) === iso(d);
      const label = n + ' ' + fmtMonth.format(d) + (st === 'off' ? ' ไม่เปิดรับ' : st === 'few' ? ' เหลือน้อย' : ' ว่าง');
      cells += '<button class="day' + (sel ? ' sel' : '') + '" data-day="' + iso(d) + '" aria-label="' + esc(label) + '"' + (st === 'off' ? ' disabled' : '') + '>' +
        '<span>' + n + '</span><span class="dot ' + (st === 'ok' ? '' : st) + '"></span></button>';
    }

    let html = state.notice ? '<div class="warn" role="alert">' + esc(state.notice) + '</div>' : '';
    html +=
      '<div class="card" style="gap:12px"><div class="cal-head">' +
      '<button class="icon-btn" id="prev" aria-label="เดือนก่อนหน้า"' + (state.monthOffset === 0 ? ' disabled' : '') + '>‹</button>' +
      '<h2 style="font-size:26px">' + fmtMonth.format(base) + '</h2>' +
      '<button class="icon-btn" id="nextm" aria-label="เดือนถัดไป"' + (state.monthOffset >= cfg.booking_months - 1 ? ' disabled' : '') + '>›</button></div>' +
      '<div class="grid7">' + DOW.map(function (x) { return '<div class="dow">' + x + '</div>'; }).join('') + '</div>' +
      '<div class="grid7">' + cells + '</div>' +
      (monthState === 'loading' || !monthState ? '<div class="s" role="status">กำลังโหลดวันที่ว่าง…</div>' : '') +
      (monthState === 'error' ? '<div class="errbox">โหลดวันที่ว่างไม่สำเร็จ <button class="btn small" id="reload">ลองใหม่</button></div>' : '') +
      '<div class="legend"><span><i class="dot"></i>ว่าง</span><span><i class="dot few"></i>เหลือน้อย</span><span><i class="dot off"></i>เต็ม / ไม่เปิดรับ</span></div></div>';

    if (state.day) {
      html += '<div class="section"><h2>ช่วงเวลา · ' + fmtFull.format(state.day) + '</h2><div class="grid2">';
      slotsOf(state.day).forEach(function (s) {
        const left = s.closed ? 0 : s.left;
        const sel = state.period === s.period;
        html += '<button class="slot' + (sel ? ' sel' : '') + (left > 0 && left <= 3 ? ' few' : '') + '" data-period="' + esc(s.period) + '"' + (left ? '' : ' disabled') + '>' +
          '<span class="tm">' + period(s.period) + '</span><span class="lf">' + (left ? 'ว่าง ' + left + ' ที่' : 'เต็ม') + '</span></button>';
      });
      html += '</div>';
      if (selectedItems().some(function (x) { return x.need_fasting; })) {
        html += '<div class="warn">มีรายการที่ต้องงดน้ำงดอาหาร แนะนำให้เลือกช่วงเวลาเช้าที่สุดที่ว่าง</div>';
      }
      html += '</div>';
    } else {
      html += '<div class="empty">แตะวันที่บนปฏิทินเพื่อดูช่วงเวลาที่ว่าง</div>';
    }
    app.innerHTML = html;

    on('prev', function () { state.monthOffset--; renderDate(); });
    on('nextm', function () { state.monthOffset++; renderDate(); });
    on('reload', function () { delete state.slots[ym(base)]; renderDate(); });
    app.querySelectorAll('[data-day]').forEach(function (el) {
      el.addEventListener('click', function () { state.day = parseDate(el.dataset.day); state.period = null; state.notice = null; renderDate(); });
    });
    app.querySelectorAll('[data-period]').forEach(function (el) {
      el.addEventListener('click', function () { state.period = el.dataset.period; state.notice = null; renderDate(); });
    });

    footer.innerHTML = '<div class="row"><button class="btn" style="width:200px" id="back">ย้อนกลับ</button>' +
      '<button class="btn primary" id="next"' + (state.day && state.period ? '' : ' disabled') + '>ถัดไป: ยืนยันนัด</button></div>';
    on('back', function () { state.notice = null; go(2); });
    on('next', function () { go(4); });
  }

  function selectedItems() {
    const free = state.data.free.filter(function (r) { return state.free.has(r.rule_id); })
      .map(function (r) { return { name: r.item_name, free: true, need_fasting: r.need_fasting, prep_note: r.prep_note }; });
    const extra = cfg.extras.filter(function (x) { return state.extras.has(x.item_code); })
      .map(function (x) { return { name: x.item_name, free: false, price: x.price, need_fasting: 0, prep_note: null }; });
    return free.concat(extra);
  }

  function prepList(items) {
    const out = [];
    items.forEach(function (x) { if (x.prep_note && out.indexOf(x.prep_note) < 0) out.push(x.prep_note); });
    out.push('นำบัตรประชาชนมาด้วย');
    if (items.some(function (x) { return !x.free; })) out.push('รายการเสริมชำระเงินที่การเงินในวันนัด');
    return out;
  }

  function renderConfirm() {
    const p = state.data.patient, items = selectedItems();
    app.className = 'content';
    let html = (state.notice ? '<div class="errbox" role="alert">' + esc(state.notice) + '</div>' : '') +
      '<h1 style="font-size:32px">ตรวจสอบนัดก่อนยืนยัน</h1><div class="card">' +
      '<div class="slip-top"><div><div class="s">ใบนัดตรวจสุขภาพ</div><div class="name">' + esc(p.name) + '</div>' +
      '<div style="font-size:17px">HN ' + esc(p.hn) + ' · ' + esc(p.right_name) + '</div></div></div>' +
      '<div class="big">' + fmtFull.format(state.day) + '</div>' +
      '<div style="font-size:20px">เวลา ' + period(state.period) + ' น.</div>' +
      '<div style="font-size:19px">' + esc(cfg.location) + '</div>' +
      '<div class="s" style="margin-top:8px;font-weight:600">รายการตรวจ</div>';
    items.forEach(function (it) {
      html += '<div class="slip-line"><span>' + esc(it.name) + '</span><b style="color:' + (it.free ? '#0A4F49' : '#10201E') + '">' + (it.free ? 'ฟรี' : esc(price(it.price))) + '</b></div>';
    });
    html += '</div><div class="warn" style="flex-direction:column;font-size:18px"><b>เตรียมตัวก่อนมาตรวจ</b>';
    prepList(items).forEach(function (t) { html += '<span>• ' + esc(t) + '</span>'; });
    html += '</div>';
    app.innerHTML = html;

    footer.innerHTML = '<button class="btn primary" id="ok"' + (busy ? ' disabled' : '') + '>' + (busy ? 'กำลังบันทึกนัด…' : 'ยืนยันนัดและพิมพ์ใบนัด') + '</button>' +
      '<div class="row"><button class="btn small" style="flex:1" id="change">เปลี่ยนวันนัด</button><button class="btn small" style="flex:1" id="cancel">ยกเลิก</button></div>';
    on('ok', book);
    on('change', function () { state.notice = null; go(3); });
    on('cancel', reset);
  }

  async function book() {
    if (busy) return;
    busy = true;
    const mine = state;
    state.notice = null;
    renderConfirm();
    try {
      const slip = await Api.post('kiosk/book', {
        ruleIds: Array.from(state.free), extraCodes: Array.from(state.extras),
        date: iso(state.day), period: state.period
      });
      if (state !== mine) return;
      state.slip = slip;
      busy = false;
      go(5);
      printSlip(slip);
    } catch (e) {
      if (state !== mine) return;
      busy = false;
      if (e.code === 'SLOT_FULL') {
        state.slots = {};
        state.period = null;
        state.notice = e.message;
        go(3);
      } else if (e.code === 'ITEM_NOT_ELIGIBLE') {
        state.notice = e.message + ' กรุณาเปลี่ยนวันนัด หรือย้อนกลับไปนำรายการนั้นออก';
        renderConfirm();
      } else {
        showError(e);
      }
    }
  }

  function renderDone() {
    app.className = 'content center';
    app.innerHTML = '<div class="done-mark"><svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></div>' +
      '<h1>บันทึกนัดเรียบร้อย</h1><p class="lead">กรุณารับใบนัดที่ช่องด้านล่างตู้<br>' + fmtFull.format(state.day) + ' เวลา ' + period(state.period) + ' น.</p>' +
      '<p class="lead">เลขที่นัด ' + esc(state.slip.booking_id) + '</p>' +
      '<p class="lead" id="countdown"></p>';
    footer.innerHTML = '<button class="btn primary" id="finish">เสร็จสิ้น</button>' +
      '<div class="row"><button class="btn small" style="flex:1" id="reprint">พิมพ์ใบนัดอีกครั้ง</button></div>';
    on('finish', reset);
    on('reprint', function () { printSlip(state.slip); });
    let n = 15;
    const mine = state;
    const tick = function () {
      if (state !== mine || state.step !== 5) return;
      const el = document.getElementById('countdown');
      if (el) el.textContent = 'กลับหน้าแรกอัตโนมัติใน ' + n + ' วินาที';
      if (n-- <= 0) reset(); else setTimeout(tick, 1000);
    };
    tick();
  }

  // ---------- ใบนัด (พิมพ์ 80mm) ----------
  function printSlip(s) {
    const el = document.getElementById('slip');
    let html = '<div class="sl-h">' + esc(s.hospital_name) + '</div><div class="sl-t">ใบนัดตรวจสุขภาพ</div>' +
      '<div class="sl-no">เลขที่นัด ' + esc(s.booking_id) + '</div><hr>' +
      '<div><b>' + esc(s.name) + '</b></div><div>HN ' + esc(s.hn) + ' · ' + esc(s.right_name) + '</div><hr>' +
      '<div class="sl-date">' + fmtFull.format(parseDate(s.date)) + '</div><div class="sl-date">เวลา ' + period(s.period) + ' น.</div>' +
      '<div>' + esc(s.location) + '</div><hr><div><b>รายการตรวจ</b></div>';
    s.items.forEach(function (it) {
      html += '<div class="sl-line"><span>' + esc(it.item_name) + '</span><span>' + (it.free ? 'ฟรี' : esc(price(it.price))) + '</span></div>';
    });
    html += '<hr><div><b>เตรียมตัวก่อนมาตรวจ</b></div>';
    s.prep.forEach(function (t) { html += '<div>• ' + esc(t) + '</div>'; });
    el.innerHTML = html;
    setTimeout(function () { window.print(); }, 200);
  }

  // ---------- idle / clock / demo ----------
  function bumpIdle() {
    clearTimeout(idleTimer);
    idleTimer = setTimeout(function () { if (state && (state.step > 1 || state.view !== 'card')) reset(); }, IDLE_MS);
  }
  ['click', 'touchstart', 'keydown'].forEach(function (ev) { document.addEventListener(ev, bumpIdle, true); });

  document.addEventListener('keydown', function (e) {
    if (!state || state.view !== 'keypad') return;
    if (/^\d$/.test(e.key)) keypadInput(e.key);
    else if (e.key === 'Backspace') keypadInput('back');
    else if (e.key === 'Enter' && state.cid.length === 13) lookup(state.cid);
  });

  function tickClock() {
    const now = new Date();
    document.getElementById('clock').textContent = (today ? fmtShort.format(today) : '') + ' · ' +
      String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0');
  }

  function demoPanel() {
    if (!cfg.demo || /[?&]kiosk\b/.test(location.search) || document.querySelector('.demo')) return;
    const demo = document.createElement('details');
    demo.className = 'demo';
    demo.innerHTML = '<summary>โหมดสาธิต · จำลองเสียบบัตร</summary>' + cfg.demo.patients.map(function (p) {
      return '<button data-cid="' + esc(p.cid) + '">' + esc(p.label) + '</button>';
    }).join('');
    document.body.appendChild(demo);
    demo.querySelectorAll('[data-cid]').forEach(function (b) {
      b.addEventListener('click', function () { demo.open = false; lookup(b.dataset.cid); });
    });
  }

  async function start() {
    state = fresh();
    state.view = 'loading';
    render();
    try {
      cfg = await Api.get('kiosk/config');
    } catch (e) {
      state.view = 'error';
      state.error = { code: e.code, message: e.message, title: 'ตู้ยังไม่พร้อมใช้งาน', retryConfig: true };
      render();
      return;
    }
    today = parseDate(cfg.today);
    document.getElementById('hosp').textContent = cfg.hospital_name;
    tickClock();
    demoPanel();
    CardReader.start(cfg.card_reader_url, function (cid) {
      if (state.step === 1 && (state.view === 'card' || state.view === 'keypad')) lookup(cid);
    });
    reset();
  }

  setInterval(tickClock, 30000);
  tickClock();
  bumpIdle();
  start();
})();
