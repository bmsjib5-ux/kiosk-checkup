// หน้าจอเจ้าหน้าที่: ตั้งค่า Package / Slot นัด / ตรวจเคลม / การเชื่อมต่อ (เรียก api/staff/*)
(function () {
  const main = document.getElementById('main');
  const dlg = document.getElementById('dlg');
  const fmtDate = new Intl.DateTimeFormat('th-TH-u-ca-buddhist', { day: 'numeric', month: 'short', year: 'numeric' });
  const fmtMonth = new Intl.DateTimeFormat('th-TH-u-ca-buddhist', { month: 'long', year: 'numeric' });
  const fmtDay = new Intl.DateTimeFormat('th-TH-u-ca-buddhist', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
  const DOW = ['อา', 'จ', 'อ', 'พ', 'พฤ', 'ศ', 'ส'];
  const SEX = { '': 'ทุกเพศ', '1': 'ชาย', '2': 'หญิง' };
  // ช่องเงื่อนไขแบบตารางกฎสิทธิ์ของ HOSxP (ckup_entitle_rule) · วิธีนับรอบ M เดือน / F ปีงบประมาณ / O ครั้งเดียว
  const FUND = { NHSO: 'สปสช.', SSO: 'สปส.' };
  const KIND = { M: 'ทุก N เดือน (นับจากวันตรวจครั้งก่อน)', F: 'ทุก N ปีงบประมาณ (เริ่ม 1 ต.ค.)', O: 'ตรวจได้ครั้งเดียว' };
  function intervalText(r) {
    if (r.interval_kind === 'O') return 'ครั้งเดียว';
    if (r.interval_kind === 'F') return 'ทุก ' + Math.round(r.interval_month / 12) + ' ปีงบประมาณ';
    return 'ทุก ' + r.interval_month + ' เดือน';
  }
  function ageText(r) {
    return r.age_min + (r.age_max == null ? '+' : '–' + r.age_max) + ' ปี' + (r.born_before_be ? '<br><span class="small">เกิดก่อน พ.ศ. ' + r.born_before_be + '</span>' : '');
  }
  function moneyText(v) { return v == null ? '–' : Number(v).toLocaleString('th-TH', { maximumFractionDigits: 2 }) + ' บาท'; }
  function claimFacts(r) {
    return '<div><dt>กองทุนผู้จ่าย</dt><dd>' + esc(r.payer_fund ? (FUND[r.payer_fund] || r.payer_fund) : '–') + '</dd></div>' +
      '<div><dt>ช่องทางเคลม</dt><dd>' + esc(r.claim_system || '–') + '</dd></div><div><dt>อัตราจ่าย</dt><dd>' + moneyText(r.rate) + '</dd></div>' +
      (r.source_note ? '<div class="wide"><dt>อ้างอิงประกาศ</dt><dd>' + esc(r.source_note) + '</dd></div>' : '');
  }
  /** ช่องเกิดก่อน พ.ศ. + วิธีนับรอบ + จำนวน (ใช้ทั้งฟอร์มกฎรายการและกฎทั้ง Package) */
  function condIntervalFields(v) {
    const kind = v.interval_kind || 'M';
    const n = kind === 'F' ? Math.round(v.interval_month / 12) : kind === 'O' ? '' : v.interval_month;
    return '<label class="f">เกิดก่อน พ.ศ. (ว่าง = ไม่จำกัด)<input type="number" name="born_before_be" min="2400" max="2700" placeholder="เช่น 2535" value="' + esc(v.born_before_be == null ? '' : v.born_before_be) + '"></label>' +
      '<label class="f">วิธีนับรอบตรวจ<select name="interval_kind" data-kind>' + Object.keys(KIND).map(function (k) { return '<option value="' + k + '"' + (k === kind ? ' selected' : '') + '>' + esc(KIND[k]) + '</option>'; }).join('') + '</select></label>' +
      '<label class="f"><span data-kind-label>' + (kind === 'F' ? 'ทุกกี่ปีงบประมาณ' : 'ทุกกี่เดือน') + '</span><input type="number" name="interval_value" min="1" max="600" value="' + esc(n) + '"' + (kind === 'O' ? ' disabled' : ' required') + '></label>';
  }
  function condClaimFields(v) {
    const fund = v.payer_fund || '';
    const funds = Object.assign({}, FUND);
    if (fund && !funds[fund]) funds[fund] = fund;
    return '<label class="f">กองทุนผู้จ่าย<select name="payer_fund"><option value="">— ไม่ระบุ —</option>' + Object.keys(funds).map(function (k) { return '<option value="' + esc(k) + '"' + (k === fund ? ' selected' : '') + '>' + esc(funds[k] + (funds[k] === k ? '' : ' (' + k + ')')) + '</option>'; }).join('') + '</select></label>' +
      '<label class="f">ช่องทางส่งเคลม<input type="text" name="claim_system" maxlength="20" list="claimSystems" placeholder="เช่น KTB" value="' + esc(v.claim_system || '') + '"><datalist id="claimSystems"><option value="KTB"><option value="e-Claim"><option value="NHSO Seamless"></datalist></label>' +
      '<label class="f">อัตราจ่าย (บาท/ครั้ง)<input type="number" name="rate" min="0" step="0.01" value="' + esc(v.rate == null ? '' : v.rate) + '"></label>';
  }
  /** ตัวเลือกกลุ่มสิทธิ์ สปสช. (class_id) จากตาราง checkup_nhso_class (แท็บ Map รหัส สปสช.) */
  function classLabel(id) {
    if (!id) return 'ทุกกลุ่ม';
    const c = (st.nhsoClasses || []).find(function (x) { return x.class_id === id; });
    return id + (c ? ' · ' + c.class_name : '');
  }
  function condClassField(v) {
    const cur = v.nhso_class_id || '';
    const list = (st.nhsoClasses || []).filter(function (c) { return c.active || c.class_id === cur; });
    return '<label class="f">กลุ่มสิทธิ์ สปสช. (class_id)<select name="nhso_class_id"><option value="">— ทุกกลุ่ม (ไม่จำกัด) —</option>' +
      list.map(function (c) { return '<option value="' + esc(c.class_id) + '"' + (c.class_id === cur ? ' selected' : '') + '>' + esc(c.class_id + ' · ' + c.class_name + (c.active ? '' : ' (ปิดใช้)')) + '</option>'; }).join('') +
      '</select></label>';
  }
  /** สลับป้าย/ปิดช่องจำนวนตามวิธีนับรอบ */
  function wireCond(f) {
    let prev = f.interval_kind.value;
    f.interval_kind.addEventListener('change', function () {
      const k = f.interval_kind.value, inp = f.interval_value, n = Number(inp.value) || 0;
      $('[data-kind-label]', f).textContent = k === 'F' ? 'ทุกกี่ปีงบประมาณ' : 'ทุกกี่เดือน';
      inp.disabled = k === 'O'; inp.required = k !== 'O';
      inp.max = k === 'F' ? 50 : 600;
      // แปลงหน่วยเมื่อสลับ เดือน <-> ปีงบ (12 เดือน = 1 ปีงบ)
      if (k === 'O') inp.value = '';
      else if (k === 'F') inp.value = prev === 'M' && n ? Math.max(1, Math.round(n / 12)) : (n || 1);
      else inp.value = prev === 'F' && n ? n * 12 : (n || 12);
      prev = k;
    });
  }
  /** แปลงค่าจากฟอร์มเป็นช่องที่ API รับ (interval_month / interval_years) */
  function condData(f, data) {
    const k = f.interval_kind.value, n = f.interval_value.value;
    delete data.interval_value;
    data.interval_kind = k;
    if (k === 'F') data.interval_years = n; else if (k === 'M') data.interval_month = n;
    return data;
  }

  let me = null, tab = 'dash'; // แท็บแรก = ภาพรวมการจองผ่านตู้ (ผู้ใช้ขอ 21/12/2569) ถัดไปคือนัดตรวจสุขภาพ
  // ตัวกรองหน้า Package จำไว้ในเบราว์เซอร์ (ผู้ใช้ขอ 18/12/2569): กลุ่มสิทธิ์ · เฉพาะที่ตั้งกฎแล้ว · แสดงที่ปิดใช้ · แสดงเงื่อนไขที่สิ้นสุด
  const PKG_FILTERS = 'checkup.pkgFilters';
  const savedPf = (function () { try { return JSON.parse(localStorage.getItem(PKG_FILTERS) || '{}') || {}; } catch (e) { return {}; } })();
  function savePkgFilters() {
    try { localStorage.setItem(PKG_FILTERS, JSON.stringify({ right: st.right, onlyRuled: st.onlyRuled, showOff: st.showOff, showEnded: st.showEnded })); } catch (e) { /* ไม่มีที่เก็บ ใช้ค่าในหน้าแทน */ }
  }
  const st = { rules: null, pkg: null, pkgSrc: '', pkgQ: '', pkgSel: null, pkgView: localStorage.getItem('checkup.pkgView') === 'list' ? 'list' : 'card', showOff: savedPf.showOff === true, onlyRuled: savedPf.onlyRuled === true, openPkg: {}, pkgMsg: null, groups: {}, showEnded: savedPf.showEnded === true, right: typeof savedPf.right === 'string' ? savedPf.right : '', month: null, slots: null, holidays: [], day: null, bookings: null,
               claims: null, claimFrom: null, claimTo: null, onlyFail: false };

  // ---------- utils ----------
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function pd(s) { const p = s.split('-').map(Number); return new Date(p[0], p[1] - 1, p[2]); }
  function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  function td(s) { return s ? fmtDate.format(pd(s)) : '–'; }
  function $(sel, root) { return (root || document).querySelector(sel); }
  function $$(sel, root) { return Array.from((root || document).querySelectorAll(sel)); }

  // เลขหน้าที่เปิดอยู่ เปลี่ยนเมื่อสลับแท็บ/กลับหน้าล็อกอิน · คำตอบของหน้าที่ออกไปแล้วต้องไม่วาดทับหน้าใหม่
  let view = 0;
  /** คำขอของหน้าที่ออกไปแล้ว: ไม่ส่งผลกลับ (โค้ดที่รออยู่หยุดตรงนั้น) */
  function gone() { return new Promise(function () {}); }

  // ---------- ผลอ่านล่าสุดของแท็บที่อ่าน HOSxP (หน่วยความจำของหน้านี้เท่านั้น ปิด/รีเฟรช/ออกจากระบบ = หาย) ----------
  // เปิดแท็บเดิมซ้ำ: แสดงของเดิมทันที แล้วอ่านใหม่เบื้องหลัง · บันทึกอะไรก็ตามที่กระทบ HOSxP = ล้างทั้งหมด ไม่มีทางเห็นของก่อนบันทึก
  const KEEP = /^staff\/(slots\?month=|registry\?|nhso-phr$|packages\/edit-info$)/;
  const OURS = /^staff\/(rules|pkg-rules|nhso-services|nhso-classes|history-check)(\/|$)/; // บันทึกในตารางของระบบนี้ ไม่กระทบข้อมูลที่อ่านจาก HOSxP
  const FRESH_MS = 30000; // เพิ่งอ่านไปไม่ถึงนี้ = ไม่อ่านซ้ำ (กดแท็บที่เปิดอยู่ซ้ำ = อ่านใหม่เสมอ)
  const kept = new Map(), inflight = new Map();
  let keptGen = 0, force = false, dirty = false;
  function keepAt(key, data, gen) {
    if (gen !== keptGen) return; // มีการบันทึกระหว่างอ่าน ผลนี้อาจเก่ากว่า
    kept.delete(key);
    kept.set(key, { json: JSON.stringify(data), at: Date.now() });
    if (kept.size > 24) kept.delete(kept.keys().next().value);
  }
  function forget(path) {
    if (path === 'staff/nhso-phr/check') return;
    keptGen++;
    if (path && OURS.test(path)) kept.delete('staff/nhso-phr'); else kept.clear();
  }
  function freshNote(html, onclick) {
    const box = $('#fresh');
    box.hidden = !html;
    box.innerHTML = html || '';
    const b = box.querySelector('button');
    if (b) b.addEventListener('click', onclick);
  }
  main.addEventListener('input', function () { dirty = true; });
  /** กำลังกรอก/เลือกอะไรค้างอยู่: ห้ามวาดหน้าทับ */
  function working() { return dirty || dlg.open || main.contains(document.activeElement) && /^(INPUT|SELECT|TEXTAREA)$/.test(document.activeElement.tagName); }

  /**
   * แสดงข้อมูลของ keys: มีผลอ่านล่าสุดครบ = เรียก draw ทันทีแล้วค่อยอ่านใหม่ · ไม่มี = ขึ้น waiting แล้วรออ่าน
   * get() คืนข้อมูลใหม่ (เก็บใน kept เองแล้ว) · draw(data) วาดหน้า · โยนข้อผิดพลาดเฉพาะเมื่อยังไม่มีอะไรให้ดู
   */
  async function reread(keys, get, draw, waiting) {
    const from = view, forced = force;
    force = false;
    const old = keys.map(function (k) { return kept.get(k); });
    const has = old.every(Boolean);
    const paint = async function (d) { await draw(d); dirty = false; };
    if (!has) main.innerHTML = '<p class="muted">' + (waiting || 'กำลังโหลด…') + '</p>';
    else {
      await paint(old.map(function (o) { return JSON.parse(o.json); }));
      if (from !== view) return;
      if (!forced && old.every(function (o) { return Date.now() - o.at < FRESH_MS; })) return;
      freshNote('กำลังอ่านข้อมูลล่าสุดจาก HOSxP…');
    }
    let d;
    try { d = await get(); } catch (e) {
      if (from !== view) return gone();
      if (!has || !me || e.code === 'BMS_SESSION_EXPIRED' || e.code === 'UNAUTHORIZED') { freshNote(); throw e; }
      const t = new Date(Math.min.apply(null, old.map(function (o) { return o.at; })));
      freshNote('อ่านข้อมูลใหม่ไม่ได้ กำลังแสดงข้อมูลเมื่อ ' + String(t.getHours()).padStart(2, '0') + ':' + String(t.getMinutes()).padStart(2, '0') + ' น. (' + esc(e.message) + ')');
      return;
    }
    if (from !== view) return;
    if (has && d.every(function (x, i) { return JSON.stringify(x) === old[i].json; })) { freshNote(); return; }
    const redraw = async function () {
      const y = window.scrollY;
      freshNote();
      await paint(d);
      if (has) window.scrollTo(0, y);
    };
    if (has && working()) freshNote('มีข้อมูลใหม่จาก HOSxP <button type="button" class="btn sm">แสดงข้อมูลใหม่</button>', redraw);
    else await redraw();
  }
  /** reread ของเส้น API เส้นเดียว */
  function rereadPath(path, draw, waiting) {
    return reread([path], async function () { return [await api('GET', path)]; }, function (d) { return draw(d[0]); }, waiting);
  }
  /** อ่านแท็บถัดไปไว้ก่อนตอนหน้าแรกเสร็จแล้ว ทีละแท็บ · ไม่สำเร็จ = เงียบ ไปอ่านตอนเปิดแท็บจริง */
  async function readAhead(paths) {
    for (const p of paths) {
      if (!me || kept.has(p) || inflight.has(p)) continue;
      const gen = keptGen;
      try { const j = await send('GET', p); if (j.ok) keepAt(p, j.data, gen); } catch (e) { return; }
    }
  }

  /** ยิง API · คำขอ GET เส้นเดียวกันที่ยังไม่ตอบใช้คำตอบร่วมกัน */
  function send(method, path, body) {
    if (method === 'GET' && inflight.has(path)) return inflight.get(path);
    const p = sendNow(method, path, body);
    if (method === 'GET' && KEEP.test(path)) {
      inflight.set(path, p);
      const done = function () { if (inflight.get(path) === p) inflight.delete(path); };
      p.then(done, done);
    }
    return p;
  }
  async function sendNow(method, path, body) {
    const res = await fetch('../api/' + path, {
      method: method, credentials: 'same-origin',
      headers: Object.assign({ 'X-Requested-With': 'fetch' }, body ? { 'Content-Type': 'application/json' } : {}),
      body: body ? JSON.stringify(body) : undefined
    });
    return res.json();
  }

  async function api(method, path, body) {
    const from = view, gen = keptGen;
    let json;
    try {
      json = await send(method, path, body);
      if (method === 'GET' && json.ok && KEEP.test(path)) keepAt(path, json.data, gen);
    } catch (e) {
      if (from !== view && method === 'GET') return gone();
      json = { ok: false, error: { code: 'NETWORK', message: 'เชื่อมต่อระบบไม่ได้ กรุณาลองใหม่' } };
    }
    if (method !== 'GET') { inflight.clear(); forget(path); }
    if (from !== view && path !== 'staff/logout') {
      // บันทึกที่กดไว้ก่อนสลับแท็บแล้วไม่สำเร็จ ต้องบอก เพราะข้อความในหน้าเดิมไม่มีใครเห็นแล้ว
      if (method !== 'GET' && path !== 'staff/nhso-phr/check' && !json.ok && me && !dlg.open) openDialog('บันทึกไม่สำเร็จ', '<p>' + esc(json.error.message) + '</p>');
      return gone();
    }
    if (!json.ok) {
      if (json.error.code === 'UNAUTHORIZED' && path !== 'staff/me') { me = null; renderLogin(); }
      if (json.error.code === 'BMS_SESSION_EXPIRED') { me = null; renderLogin(json.error.message); }
      if (from !== view && path !== 'staff/me') return gone(); // กลับหน้าล็อกอินแล้ว ห้ามเขียนข้อผิดพลาดทับฟอร์ม
      throw Object.assign(new Error(json.error.message), { code: json.error.code, extra: json.error });
    }
    return json.data;
  }

  /** อ่าน HOSxP จากเบราว์เซอร์ได้ไหม (ล็อกอินด้วย BMS Session และไม่ได้เลือกแหล่ง "ฐานตรงทดสอบ") */
  function browserReads() { return HosxpClient.active() && !st.pkgSrc; }
  /** ข้อผิดพลาดจาก HosxpClient: session หมดอายุ -> กลับหน้าล็อกอิน */
  function hxError(e) {
    if (e && e.code === 'BMS_SESSION_EXPIRED') { me = null; renderLogin(e.message); }
    return e;
  }

  function flash(el, msg, ok) {
    if (!el) return;
    el.innerHTML = msg ? '<div class="' + (ok ? 'okbox' : 'errbox') + '" role="' + (ok ? 'status' : 'alert') + '">' + esc(msg) + '</div>' : '';
  }

  function openDialog(title, body, foot) {
    dlg.innerHTML = '<div class="dlg-h"><h2>' + esc(title) + '</h2><button class="btn sm" data-close>ปิด</button></div>' +
      '<div class="dlg-b">' + body + '<div id="dlgMsg"></div></div><div class="dlg-f">' + (foot || '') + '</div>';
    $$('[data-close]', dlg).forEach(function (b) { b.addEventListener('click', function () { dlg.close(); }); });
    dlg.showModal();
  }

  // ---------- login / shell ----------
  function renderLogin(msg) {
    view++;
    forget(); inflight.clear(); freshNote();
    HosxpClient.setConnection(null);
    $('#tabs').hidden = true;
    $('#user').innerHTML = '';
    $('#warnings').innerHTML = '';
    main.innerHTML = '<div class="login"><h2>เข้าสู่ระบบเจ้าหน้าที่</h2><div id="loginMsg"></div>' +
      '<form class="card" id="bmsForm"><h3>เข้าด้วย BMS Session (HOSxP)</h3>' +
      '<p class="small muted">เปิดหน้านี้จากเมนูใน HOSxP ระบบจะเข้าให้เอง หรือวาง bms-session-id / ลิงก์ที่มี ?bms-session-id= แล้วกดเชื่อมต่อ ' +
      'หน้าเจ้าหน้าที่จะอ่านข้อมูล HOSxP ผ่าน BMS Session (อ่านอย่างเดียว)</p>' +
      '<label class="f">bms-session-id หรือลิงก์<input type="text" name="sid" autocomplete="off" spellcheck="false" required></label>' +
      '<button class="btn primary">เชื่อมต่อด้วย BMS Session</button></form>' +
      '<form class="card" id="loginForm"><h3>ชื่อผู้ใช้ระบบตู้</h3>' +
      '<p class="small muted" id="pwHint">อ่านข้อมูล HOSxP ฐานตรงแบบเดียวกับตู้</p>' +
      '<label class="f">ชื่อผู้ใช้<input type="text" name="username" autocomplete="username" required></label>' +
      '<label class="f">รหัสผ่าน<input type="password" name="password" autocomplete="current-password" required></label>' +
      '<button class="btn">เข้าสู่ระบบ</button></form></div>';
    if (msg) flash($('#loginMsg'), msg);
    // ข้อความผิดพลาดอยู่บนสุด ฟอร์มรหัสผ่านอยู่ล่าง: เลื่อนกลับให้เห็นสาเหตุ (เช่น ต่อฐานไม่ได้ / ยังไม่สร้างตาราง)
    function loginFail(err) { const box = $('#loginMsg'); flash(box, err.message); box.scrollIntoView({ block: 'center', behavior: 'smooth' }); }
    renderSetup();
    $('#bmsForm').addEventListener('submit', async function (e) {
      e.preventDefault();
      const btn = e.target.querySelector('button');
      btn.disabled = true;
      try {
        await api('POST', 'staff/login-bms', { session_id: e.target.sid.value });
        start();
      } catch (err) { loginFail(err); btn.disabled = false; }
    });
    $('#loginForm').addEventListener('submit', async function (e) {
      e.preventDefault();
      const f = e.target;
      try {
        await api('POST', 'staff/login', { username: f.username.value, password: f.password.value });
        start();
      } catch (err) { loginFail(err); }
    });
  }

  // ตั้งค่าครั้งแรก: ฐานยังไม่มีตาราง checkup_ / ยังไม่มีบัญชีเจ้าหน้าที่ (Setup.php) ทำได้จากเครื่องเซิร์ฟเวอร์เท่านั้น
  async function renderSetup(showDb) {
    let st;
    try { st = await api('GET', 'staff/setup'); } catch (e) { return; }
    if (st.session_only && $('#pwHint')) $('#pwHint').textContent = 'สำหรับผู้ดูแลระบบ ใช้เมนูตั้งค่าได้ ส่วนหน้าที่อ่าน HOSxP ต้องเชื่อมต่อ BMS Session';
    if (!st.needed || !$('#loginMsg')) return;
    let box = $('#setupCard');
    if (!box) {
      box = document.createElement('div');
      box.id = 'setupCard';
      $('#loginMsg').after(box);
    }
    const db = esc(st.driver) + ' · ฐาน <b>' + esc(st.db) + '</b>';
    if (showDb !== undefined) setTimeout(function () { box.scrollIntoView({ block: 'start', behavior: 'smooth' }); }, 0); // เปลี่ยนขั้นแล้วเลื่อนกลับมาที่การ์ด
    if (!st.local) {
      box.innerHTML = '<div class="card setup"><h3>ระบบยังไม่ได้ตั้งค่าครั้งแรก</h3><p>' +
        (st.step === 'DB' ? 'ยังต่อฐานข้อมูลของระบบไม่ได้' : db + ' ยังไม่มี' + (st.step === 'TABLES' ? 'ตารางของระบบ' : 'บัญชีเจ้าหน้าที่')) + '</p>' +
        '<p>ตั้งค่าครั้งแรกได้จากเครื่องเซิร์ฟเวอร์ที่ลงโปรแกรมเท่านั้น: เปิด <b>http://localhost:' + esc(location.port || '80') + '/</b> ที่เครื่องนั้น</p></div>';
      return;
    }
    const changeDb = '<button type="button" class="btn sm" id="setupChangeDb">เปลี่ยนฐานข้อมูล</button>';
    const bindChange = function () { const c = $('#setupChangeDb'); if (c) c.addEventListener('click', function () { renderSetup(true); }); };
    if (st.step === 'DB' || showDb) {
      let f;
      try { f = await api('GET', 'staff/setup/db'); } catch (err) { box.innerHTML = '<div class="card setup"><div class="errbox">' + esc(err.message) + '</div></div>'; return; }
      const opt = function (v, t) { return '<option value="' + v + '"' + (f.driver === v ? ' selected' : '') + '>' + t + '</option>'; };
      box.innerHTML = '<form class="card setup" id="setupDb" autocomplete="off"><h3>ตั้งค่าครั้งแรก · 1/3 ฐานข้อมูลของระบบ</h3>' +
        (st.step === 'DB' && st.error ? '<div class="errbox" role="alert">' + esc(st.error) + '</div>' : '') +
        '<p class="small muted">ฐานที่เก็บตาราง checkup_ ของระบบตู้ (ใช้ฐาน HOSxP เดียวกันได้ เช่น ฐาน HOSxP ของโรงพยาบาล) · ระบบลองต่อก่อนบันทึก' +
        ' · เก็บแบบเข้ารหัสใน api\\keys\\checkup_db.json ใช้แทนค่า db ใน api\\config.php</p>' +
        '<div class="setup-grid">' +
        '<label class="f">ชนิดฐาน<select name="driver">' + opt('mysql', 'MySQL / MariaDB') + opt('pgsql', 'PostgreSQL') + '</select></label>' +
        '<label class="f">เครื่อง (IP / ชื่อเครื่อง)<input type="text" name="host" required value="' + esc(f.host) + '" spellcheck="false"></label>' +
        '<label class="f">พอร์ต<input type="text" name="port" inputmode="numeric" value="' + esc(f.port) + '" placeholder="' + (f.driver === 'pgsql' ? '5432' : '3306') + '"></label>' +
        '<label class="f">ชื่อฐาน<input type="text" name="name" required value="' + esc(f.name) + '" spellcheck="false"></label>' +
        '<label class="f">ผู้ใช้ฐาน<input type="text" name="user" required value="' + esc(f.user) + '" spellcheck="false"></label>' +
        '<label class="f">รหัสผ่านฐาน<input type="password" name="pass" autocomplete="new-password"' + (f.has_pass ? ' placeholder="เว้นว่าง = ใช้รหัสเดิม (เครื่อง/พอร์ตเดิม)"' : '') + '></label>' +
        '</div><div id="setupMsg"></div><div class="setup-actions"><button class="btn primary">ทดสอบการเชื่อมต่อและบันทึก</button>' +
        (st.step !== 'DB' ? '<button type="button" class="btn" id="setupDbCancel">ใช้ฐานเดิม</button>' : '') + '</div></form>';
      const form = $('#setupDb');
      form.driver.addEventListener('change', function () { form.port.placeholder = form.driver.value === 'pgsql' ? '5432' : '3306'; });
      if ($('#setupDbCancel')) $('#setupDbCancel').addEventListener('click', function () { renderSetup(false); });
      form.addEventListener('submit', async function (e) {
        e.preventDefault();
        const b = form.querySelector('button.primary');
        b.disabled = true;
        b.textContent = 'กำลังลองต่อ…';
        try {
          const ns = await api('POST', 'staff/setup/db', { driver: form.driver.value, host: form.host.value, port: form.port.value, name: form.name.value, user: form.user.value, pass: form.pass.value });
          flash($('#loginMsg'), 'ต่อฐาน ' + ns.db + ' ได้แล้ว และบันทึกค่าแล้ว', true);
          renderSetup(false);
        } catch (err) { flash($('#setupMsg'), err.message); b.disabled = false; b.textContent = 'ทดสอบการเชื่อมต่อและบันทึก'; }
      });
      return;
    }
    if (st.step === 'TABLES') {
      box.innerHTML = '<div class="card setup"><h3>ตั้งค่าครั้งแรก · 2/3 สร้างตารางของระบบ</h3><p>' + db + ' ยังไม่มีตารางของระบบตู้ ' + changeDb + '</p>' +
        '<p class="small muted">สร้างเฉพาะตารางที่ขึ้นต้นด้วย checkup_ ไม่แก้ตาราง HOSxP</p>' +
        '<div id="setupMsg"></div><button class="btn primary" id="setupTables">สร้างตาราง checkup_ ในฐาน ' + esc(st.db) + '</button></div>';
      bindChange();
      $('#setupTables').addEventListener('click', async function () {
        const b = this;
        b.disabled = true;
        b.textContent = 'กำลังสร้างตาราง…';
        try {
          const r = await api('POST', 'staff/setup/tables', {});
          flash($('#loginMsg'), 'สร้างตารางแล้ว ' + r.result.created_tables.length + ' ตาราง', true);
          renderSetup(false);
        } catch (err) { flash($('#setupMsg'), err.message); b.disabled = false; b.textContent = 'ลองสร้างตารางอีกครั้ง'; }
      });
      return;
    }
    box.innerHTML = '<form class="card setup" id="setupStaff"><h3>ตั้งค่าครั้งแรก · 3/3 สร้างบัญชีเจ้าหน้าที่คนแรก</h3><p>' + db + ' · มีตารางแล้ว ยังไม่มีบัญชีเจ้าหน้าที่ ' + changeDb + '</p>' +
      '<label class="f">ชื่อผู้ใช้ (A-Z a-z 0-9 . _ -)<input type="text" name="username" autocomplete="username" required minlength="3" maxlength="50" pattern="[A-Za-z0-9._\\-]{3,50}"></label>' +
      '<label class="f">ชื่อที่แสดง<input type="text" name="display_name" maxlength="100" placeholder="เช่น ผู้ดูแลระบบ"></label>' +
      '<label class="f">รหัสผ่าน (อย่างน้อย 8 ตัว)<input type="password" name="password" autocomplete="new-password" required minlength="8"></label>' +
      '<label class="f">พิมพ์รหัสผ่านอีกครั้ง<input type="password" name="password_confirm" autocomplete="new-password" required minlength="8"></label>' +
      '<div id="setupMsg"></div><button class="btn primary">สร้างบัญชีและเข้าสู่ระบบ</button></form>';
    bindChange();
    $('#setupStaff').addEventListener('submit', async function (e) {
      e.preventDefault();
      const f = e.target, b = f.querySelector('button.primary');
      b.disabled = true;
      try {
        await api('POST', 'staff/setup/staff', { username: f.username.value, display_name: f.display_name.value, password: f.password.value, password_confirm: f.password_confirm.value });
        tab = 'conn'; // ต่อไปตั้งค่าฐาน HOSxP / ค่าอื่นในแท็บการเชื่อมต่อ
        start();
      } catch (err) { flash($('#setupMsg'), err.message); b.disabled = false; }
    });
  }

  async function start() {
    try { me = await api('GET', 'staff/me'); } catch (e) { return renderLogin(e.code === 'UNAUTHORIZED' ? '' : e.message); }
    // ล็อกอินด้วย BMS Session -> หน้านี้อ่าน HOSxP เองจากเบราว์เซอร์ (staff/hosxp.js) บันทึกยังผ่าน API ของระบบตู้
    HosxpClient.setConnection(me.bms_api || null);
    // config hosxp_read = direct: ทุกแท็บอ่านฐานตรง (แท็บ Package แก้ได้ถ้าฐานอยู่ใน write_test_databases)
    st.pkgSrc = me.hosxp_source === 'direct' ? 'direct' : '';
    $('#hosp').textContent = me.hospital_name;
    const src = me.hosxp_source === 'none' ? 'ยังไม่ได้เชื่อมต่อ HOSxP' : me.hosxp_source === 'bms' ? 'HOSxP ผ่าน BMS Session' + (me.bms && me.bms.db_name ? ' · ' + me.bms.db_name : '')
      : 'HOSxP ฐานตรง' + (me.hosxp_db ? ' · ' + me.hosxp_db : '');
    $('#user').innerHTML = '<span class="src">' + esc(src) + '</span><span>' + esc(me.user.display_name) + '</span><button class="btn sm" id="logout">ออกจากระบบ</button>';
    $('#logout').addEventListener('click', async function () { await api('POST', 'staff/logout').catch(function () {}); me = null; renderLogin(); });
    $('#warnings').innerHTML = me.warnings.map(function (w) { return '<div class="note">' + esc(w) + '</div>'; }).join('');
    // ส่วนที่ปิดใช้งาน (settings_only ใน config.php) ไม่แสดงแท็บ
    const off = me.closed_tabs || [];
    $$('#tabs button').forEach(function (b) { b.hidden = off.indexOf(b.dataset.tab) >= 0; });
    if (off.indexOf(tab) >= 0) tab = tab === 'conn' ? 'base' : 'pkg'; // ตั้งค่าครั้งแรกเสร็จแล้วแต่ปิดเมนูการเชื่อมต่อไว้ = ไปเมนูตั้งค่า
    $('#tabs').hidden = false;
    const t = pd(me.today);
    st.month = st.month || new Date(t.getFullYear(), t.getMonth(), 1);
    st.claimFrom = st.claimFrom || iso(new Date(t.getFullYear(), t.getMonth(), 1));
    st.claimTo = st.claimTo || me.today;
    show(tab);
    if (me.bms) setTimeout(warm, 600);
  }
  /** รอหน้าแรกอ่านเสร็จก่อน แล้วอ่าน Slot นัดกับทะเบียนนัดไว้ให้ */
  function warm() {
    if (!me) return;
    if (tab === 'pkg' && !kept.has('hosxp:packages') || inflight.size) return void setTimeout(warm, 600);
    checkSession();
    if (me.hosxp_source === 'bms') readAhead([slotsPath(), RegistryTab.path(me, pd, iso)]);
  }
  /** BMS Session ที่เป็นคนละฐานกับเครื่องนี้: บอกที่แถบบนว่าดูได้อย่างเดียว (เซิร์ฟเวอร์เป็นตัวกันตอนบันทึก) */
  async function checkSession() {
    const who = me;
    const r = await send('GET', 'staff/session-check').catch(function () { return null; });
    if (!r || !r.ok || r.data.can_save || me !== who) return;
    const el = document.createElement('span');
    el.className = 'src view-only';
    el.textContent = 'ดูอย่างเดียว · คนละฐานกับเครื่องนี้';
    el.title = r.data.note;
    $('#user').prepend(el);
  }

  $$('#tabs button').forEach(function (b) { b.addEventListener('click', function () { show(b.dataset.tab); }); });
  function show(name) {
    force = tab === name;
    tab = name;
    view++;
    dirty = false;
    freshNote();
    main.innerHTML = '<p class="muted">กำลังโหลด…</p>'; // ห้ามค้างเนื้อหาของแท็บก่อนหน้า
    $$('#tabs button').forEach(function (b) { b.classList.toggle('on', b.dataset.tab === name); });
    // แท็บนัดตรวจสุขภาพ: ตารางสูงพอดีจอ (ทุกแท็บเต็มความกว้างจออยู่แล้ว)
    document.getElementById('main').classList.toggle('main-full', name === 'pre');
    if (me.hosxp_source === 'none' && NEED_SESSION.indexOf(name) >= 0) return renderNeedSession();
    ({ dash: loadDashboard, pkg: loadPackages, pre: loadPreVisits, slots: loadSlots, claims: renderClaims, nhso: loadNhso, phr: loadPhr, apilog: loadApiLogTab, reg: loadRegistry, base: loadBase, guide: loadGuide, conn: loadConnection })[name]();
  }

  // ====================== ตั้งค่า Package ======================
  // Package และรายการมาจาก ckup_prog / ckup_prog_detail ของ HOSxP · เงื่อนไขสิทธิ์ต่อรายการเก็บใน checkup_rule (ระบบตู้)
  const SRC_NAME = { db: 'ฐานข้อมูลที่ตู้ใช้', bms: 'BMS Session (อ่านจากเบราว์เซอร์)', direct: 'ฐานตรงทดสอบ' };
  const CODE_PREFIX = { 1: 'S', 2: 'L', 3: 'G', 4: 'X' };
  function money(n) { return n == null ? '–' : Number(n).toLocaleString('th-TH', { maximumFractionDigits: 2 }); }
  function srcQuery(sep) { return st.pkgSrc ? (sep || '?') + 'src=' + st.pkgSrc : ''; }

  async function loadPackages() {
    const from = view; // HosxpClient ไม่ผ่าน api() จึงต้องเช็กเอง
    const use = function (d) {
      st.pkg = d; st.rules = d.rules; st.pkgRules = d.pkg_rules || []; st.groups = d.right_groups; st.nhsoClasses = d.nhso_classes || [];
      renderPackages();
    };
    try {
      if (browserReads()) {
        // Package จาก HOSxP อ่านเองผ่าน BMS Session · เงื่อนไขสิทธิ์จากระบบตู้ อ่านใหม่ทุกครั้ง (0.2 วินาที) ไม่ใช้ของที่จำไว้
        const gen = keptGen;
        const rules = api('GET', 'staff/rules?names=0');
        const labs = rules.then(function (r) {
          const codes = [];
          r.rules.forEach(function (x) { x.labs.forEach(function (l) { codes.push(l.lab_items_code); }); });
          return HosxpClient.labNames(codes);
        });
        rules.catch(function () {}); labs.catch(function () {}); // ข้อผิดพลาดแสดงผ่าน reread ด้านล่าง
        await reread(['hosxp:packages', 'staff/packages/edit-info', 'hosxp:ruleLabs'], async function () {
          const all = await Promise.all([HosxpClient.packages().then(function (p) { keepAt('hosxp:packages', p, gen); return p; }),
            api('GET', 'staff/packages/edit-info'), labs.then(function (n) { keepAt('hosxp:ruleLabs', n, gen); return n; }), rules]);
          return all.slice(0, 3);
        }, async function (both) {
          const r = JSON.parse(JSON.stringify(await rules));
          if (from !== view) return;
          const names = both[2];
          r.rules.forEach(function (x) { x.labs.forEach(function (l) { l.lab_items_name = names[l.lab_items_code] != null ? names[l.lab_items_code] : '(ไม่พบใน HOSxP)'; }); });
          use({ source: 'bms', can_edit: both[1].can_edit, write_note: both[1].write_note, database: null, direct_available: r.direct_available, packages: both[0], services: both[1].services, paidst: both[1].paidst, rules: r.rules, pkg_rules: r.pkg_rules, right_groups: r.right_groups, nhso_classes: r.nhso_classes });
        });
      } else {
        main.innerHTML = '<p class="muted">กำลังโหลด…</p>';
        const d = await api('GET', 'staff/packages' + srcQuery());
        if (from === view) use(d);
      }
    } catch (e) {
      if (from !== view) return;
      hxError(e);
      if (!me) return;
      main.innerHTML = '<div class="errbox">' + esc(e.message) + '</div>' +
        (st.pkgSrc && me.hosxp_source !== 'direct' ? '<p><button class="btn" id="backSrc">กลับไปอ่าน Package จาก' + esc(SRC_NAME[me.hosxp_source] || '') + '</button></p>' : '');
      if ($('#backSrc')) $('#backSrc').addEventListener('click', function () { st.pkgSrc = ''; loadPackages(); });
    }
  }

  /** detail_id -> {p, i} ของ Package ที่โหลดมา (ผูกได้เมื่อ package_id ของกฎตรงกับ Package ด้วย) */
  function pkgIndex() {
    const idx = {};
    st.pkg.packages.forEach(function (p) { p.items.forEach(function (i) { idx[i.detail_id] = { p: p, i: i }; }); });
    return idx;
  }
  function linkOf(r, idx) {
    const k = r.prog_detail_id && idx[r.prog_detail_id];
    return k && k.p.prog_id === r.package_id ? k : null;
  }

  function ruleStatus(r) {
    const b = [];
    if (!r.active) b.push('<span class="badge">ซ่อน (ใส่ผิด)</span>');
    if (r.effective_to && r.effective_to < me.today) b.push('<span class="badge">สิ้นสุดแล้ว</span>');
    else if (r.effective_from > me.today) b.push('<span class="badge warn">เริ่ม ' + td(r.effective_from) + '</span>');
    if (!r.claim_code) b.push('<span class="badge warn">ยังไม่ผูกรหัสเคลม — ไม่แสดงที่ตู้</span>');
    if (!r.labs.length) b.push('<span class="badge warn">ยังไม่ผูก lab — ไม่แสดงที่ตู้</span>');
    if (!b.length) b.push('<span class="badge ok">ใช้งาน</span>');
    return b.join('');
  }
  function ruleEnded(r) { return !r.active || (r.effective_to && r.effective_to < me.today); }
  /** เงื่อนไขนี้ใช้กับกลุ่มสิทธิ์ที่เลือกไหม: ALL ใช้กับทุกสิทธิ์ (แบบ Eligibility::check) */
  function ruleInRight(r) { return !st.right || r.right_group === st.right || (r.right_group === 'ALL' && st.right !== 'ALL'); }
  function ruleVisible(r) { return (st.showEnded || !ruleEnded(r)) && ruleInRight(r); }

  function ruleRow(r) {
    return '<article class="rule-card' + (ruleEnded(r) ? ' dim' : '') + '"><div class="rule-card-head"><div><h4>' + esc(r.item_name) + '</h4><div class="small muted">รหัสรายการ ' + esc(r.item_code) + (r.prep_note ? ' · ' + esc(r.prep_note) : '') + '</div></div></div>' +
      '<dl class="rule-facts"><div><dt>สิทธิ์</dt><dd>' + esc(r.right_group) + '</dd></div><div><dt>กลุ่มสิทธิ์ สปสช.</dt><dd>' + esc(classLabel(r.nhso_class_id)) + '</dd></div><div><dt>เพศ</dt><dd>' + SEX[r.sex || ''] + '</dd></div>' +
      '<div><dt>อายุ</dt><dd>' + ageText(r) + '</dd></div><div><dt>รอบตรวจ</dt><dd>' + intervalText(r) + '</dd></div>' +
      '<div><dt>งดอาหาร</dt><dd>' + (r.need_fasting ? 'ใช่' : 'ไม่ต้อง') + '</dd></div><div><dt>รหัสเคลม</dt><dd>' + esc(r.claim_code || '–') + '</dd></div>' + claimFacts(r) +
      '<div class="wide"><dt>lab ใน HOSxP</dt><dd>' + (r.labs.map(function (l) { return esc(l.lab_items_code + ' ' + l.lab_items_name); }).join('<br>') || '–') + '</dd></div>' +
      '<div><dt>มีผล</dt><dd>' + td(r.effective_from) + ' – ' + (r.effective_to ? td(r.effective_to) : 'ไม่กำหนด') + '</dd></div><div><dt>สถานะ</dt><dd>' + ruleStatus(r) + '</dd></div></dl>' +
      '<div class="rule-actions"><button class="btn sm" data-edit="' + r.rule_id + '">แก้ไข</button>' +
      (!r.effective_to ? '<button class="btn sm" data-end="' + r.rule_id + '">เลิกใช้</button>' : '') +
      '<button class="btn sm' + (r.active ? ' danger' : '') + '" data-active="' + r.rule_id + '">' + (r.active ? 'ซ่อน' : 'แสดง') + '</button></div></article>';
  }
  /** เงื่อนไขทั้ง Package (checkup_pkg_rule) ใช้กับรายการ Lab / Lab Group ที่ไม่ได้ตั้งเงื่อนไขเอง */
  function pkgRuleStatus(r) {
    const b = [];
    if (!r.active) b.push('<span class="badge">ซ่อน (ใส่ผิด)</span>');
    if (r.effective_to && r.effective_to < me.today) b.push('<span class="badge">สิ้นสุดแล้ว</span>');
    else if (r.effective_from > me.today) b.push('<span class="badge warn">เริ่ม ' + td(r.effective_from) + '</span>');
    if (!r.claim_code) b.push('<span class="badge warn">ยังไม่ผูกรหัสเคลม — ไม่แสดงที่ตู้</span>');
    if (!b.length) b.push('<span class="badge ok">ใช้งาน</span>');
    return b.join('');
  }
  function pkgRuleRow(r) {
    return '<article class="rule-card package-rule' + (ruleEnded(r) ? ' dim' : '') + '"><div class="rule-card-head"><div><h4>ทุกรายการที่ไม่ได้ตั้งเงื่อนไขเอง</h4>' + (r.prep_note ? '<div class="small muted">' + esc(r.prep_note) + '</div>' : '') + '</div></div>' +
      '<dl class="rule-facts"><div><dt>สิทธิ์</dt><dd>' + esc(r.right_group) + '</dd></div><div><dt>กลุ่มสิทธิ์ สปสช.</dt><dd>' + esc(classLabel(r.nhso_class_id)) + '</dd></div><div><dt>เพศ</dt><dd>' + SEX[r.sex || ''] + '</dd></div>' +
      '<div><dt>อายุ</dt><dd>' + ageText(r) + '</dd></div><div><dt>รอบตรวจ</dt><dd>' + intervalText(r) + '</dd></div>' +
      '<div><dt>งดอาหาร</dt><dd>' + (r.need_fasting ? 'ใช่' : 'ไม่ต้อง') + '</dd></div><div><dt>รหัสเคลม</dt><dd>' + esc(r.claim_code || '–') + '</dd></div>' + claimFacts(r) +
      '<div class="wide"><dt>lab ใน HOSxP</dt><dd class="muted">ใช้ lab ของแต่ละรายการ</dd></div>' +
      '<div><dt>มีผล</dt><dd>' + td(r.effective_from) + ' – ' + (r.effective_to ? td(r.effective_to) : 'ไม่กำหนด') + '</dd></div><div><dt>สถานะ</dt><dd>' + pkgRuleStatus(r) + '</dd></div></dl>' +
      '<div class="rule-actions"><button class="btn sm" data-pkedit="' + r.pkg_rule_id + '">แก้ไข</button>' +
      (!r.effective_to ? '<button class="btn sm" data-pkend="' + r.pkg_rule_id + '">เลิกใช้</button>' : '') +
      '<button class="btn sm' + (r.active ? ' danger' : '') + '" data-pkactive="' + r.pkg_rule_id + '">' + (r.active ? 'ซ่อน' : 'แสดง') + '</button>' +
      '<button class="btn sm danger" data-pkdel="' + r.pkg_rule_id + '">ลบ</button></div></article>';
  }
  /** รายการที่ได้เงื่อนไขจาก Package (ต้องตรงกับ Rules::expandPackageRules ฝั่งเซิร์ฟเวอร์) */
  function usesPkgRule(i, ownRules, pkgActive) {
    return pkgActive && !ownRules.some(function (r) { return r.active; }) && (i.type_id === 2 || i.type_id === 3) && i.labs.length > 0;
  }

  // ---------- ค่าตั้ง Package แบบหน้าจอ HOSxP (ckup_prog) ----------
  const SEX_NAME = { 1: 'ชาย', 2: 'หญิง' };
  function discountOf(p) {
    return p.items_total > 0 && p.price != null ? (p.items_total - p.price) / p.items_total * 100 : null;
  }
  function splitOptName(v) { return v === 'SEV' ? 'แยกตามบริการตรวจ' : v ? 'แยกตามห้องตรวจ (ค่า ' + v + ')' : 'ไม่ระบุวิธีแยก'; }
  function yesNo(on, yes, no) { return '<span class="set-mark' + (on ? ' on' : '') + '">' + (on ? '✓' : '–') + '</span>' + esc(on ? yes : (no || yes)); }

  /** กล่องค่าตั้ง 3 ส่วนแบบหน้าจอข้อมูล Package ของ HOSxP + จำนวน visit ที่ใช้แล้ว */
  function settingsPanel(p) {
    const s = p.settings || {}, disc = discountOf(p);
    const row = function (k, v) { return '<div class="set-row"><span class="set-k">' + k + '</span><span class="set-v">' + v + '</span></div>'; };
    return '<section class="pkg-settings"><div class="section-head"><div class="sh-line"><span class="sec-no">1</span><h3>ข้อมูล Package</h3><span class="small muted">ค่าตั้งใน HOSxP (ckup_prog)</span></div>' +
      '<div class="set-chips"><span class="badge ' + (p.active ? 'ok' : '') + '">' + (p.active ? 'ใช้งานอยู่' : 'ยกเลิกการใช้') + '</span>' +
      '<span class="badge' + (p.visits ? ' warn' : '') + '">ใช้แล้ว ' + (p.visits || 0) + ' visit</span></div></div>' +
      '<div class="set-cols">' +
      '<div class="set-box"><h4>ราคา</h4>' +
        row('ราคา Package', money(p.price) + ' บาท') +
        row('ราคารายการรวม', money(p.items_total) + ' บาท' + (p.items_unassigned ? ' <span class="small muted">(ไม่นับ ' + p.items_unassigned + ' รายการที่ไม่มีจุดบริการ)</span>' : '')) +
        row('ส่วนลด', disc == null ? '–' : disc.toFixed(2) + ' %') +
        row('รหัสค่าใช้จ่าย', s.icode ? esc(s.icode) + (s.icode_name ? ' <span class="small muted">' + esc(s.icode_name) + '</span>' : '') : '–') + '</div>' +
      '<div class="set-box"><h4>การคิดเงิน</h4>' +
        row('แยกรายการค่าใช้จ่าย', s.split_detail ? yesNo(true, 'แยก · ' + (s.receive_charge ? 'คิดเงินเมื่อรับ Lab/X-Ray' : 'คิดเงินเมื่อสั่ง Lab/X-Ray')) : yesNo(false, 'ไม่แยก')) +
        row('ประเภทการชำระเงิน', s.use_paidst ? yesNo(true, (s.paidst || '') + (s.paidst_name ? ' ' + s.paidst_name : '')) : yesNo(false, 'ตามสิทธิของผู้รับบริการ')) +
        row('ปีงบ', esc(p.year || '–')) + '</div>' +
      '<div class="set-box"><h4>การสั่ง Lab</h4>' +
        row('แยกใบ Lab (เมื่อมี Lab)', s.split_lab_form ? yesNo(true, splitOptName(s.split_lab_option)) : yesNo(false, 'ไม่แยก')) +
        row('ตรวจสอบ Order ก่อนสั่ง', yesNo(s.check_order, 'ตรวจสอบ', 'ไม่ตรวจสอบ')) +
        row('ตรวจสอบเพศก่อนสั่ง', s.use_sex ? yesNo(true, 'สั่งได้เฉพาะ' + (SEX_NAME[s.sex_id] || ' (ไม่ระบุเพศ)')) : yesNo(false, 'ไม่ตรวจสอบ')) + '</div>' +
      '</div>' + (p.visits ? '<p class="small muted set-foot">Package นี้ใช้กับผู้รับบริการแล้ว ' + p.visits + ' visit — แก้ราคาหรือรายการตรวจให้ตรวจสอบก่อนบันทึก</p>' : '') + '</section>';
  }

  /** หัวกลุ่มจุดบริการ: ชื่อ ห้องตรวจ ส่ง HL7 */
  function serviceHead(sv) {
    const rooms = sv.rooms.map(function (r) { return esc(r.name || r.depcode); }).join(', ');
    return '<div class="svc-head"><div><span class="badge type-badge">จุดบริการ</span><h4>' + esc(sv.name) + '</h4>' +
      '<div class="small muted">ห้องตรวจ: ' + (rooms || 'ยังไม่กำหนดห้อง') + '</div></div><div>' +
      (sv.linked ? '' : '<span class="badge warn">ยังไม่ผูกจุดบริการกับ Package</span>') +
      (sv.linked ? '<span class="badge' + (sv.hl7 ? ' ok' : '') + '">' + (sv.hl7 ? 'ส่ง HL7' : 'ไม่ส่ง HL7') + '</span>' : '') +
      (sv.active ? '' : '<span class="badge">จุดบริการปิดใช้</span>') + '</div></div>';
  }

  function renderPackages() {
    const d = st.pkg, idx = pkgIndex(), byDetail = {};
    const orphan = [];
    st.rules.forEach(function (r) {
      const k = linkOf(r, idx);
      if (k) (byDetail[k.i.detail_id] = byDetail[k.i.detail_id] || []).push(r); else orphan.push(r);
    });
    st.openPkg = st.openPkg || {};
    if (st.right && !Object.prototype.hasOwnProperty.call(st.groups || {}, st.right)) { st.right = ''; savePkgFilters(); }
    const groupOpts = Object.keys(st.groups).map(function (k) { return '<option value="' + esc(k) + '"' + (st.right === k ? ' selected' : '') + '>' + esc(k + ' · ' + st.groups[k]) + '</option>'; }).join('');
    const srcSel = d.direct_available && me.hosxp_source !== 'direct' ? '<label class="f inline">แหล่ง Package<select id="fSrc">' +
      '<option value="">' + esc(SRC_NAME[me.hosxp_source] || 'HOSxP') + ' (อ่านอย่างเดียว)</option>' +
      '<option value="direct"' + (st.pkgSrc === 'direct' ? ' selected' : '') + '>ฐานตรงทดสอบ (แก้ Package ได้)</option></select></label>' : '';

    // หน้าแรก = ภาพรวม Package (การ์ด/รายการ) · คลิก Package = รายละเอียดและเงื่อนไขของ Package นั้น
    if (st.pkgSel !== null && st.pkgSel !== 'orphan' && !d.packages.some(function (p) { return p.prog_id === st.pkgSel; })) st.pkgSel = null;
    const sel = st.pkgSel, selPkg = typeof sel === 'number' ? d.packages.find(function (p) { return p.prog_id === sel; }) : null;
    const selTitle = sel === 'orphan' ? 'เงื่อนไขที่ยังไม่ผูกกับรายการใน Package' : selPkg ? selPkg.name : '';
    let html = sel === null
      // หัวข้อ · ตัวกรอง · ปุ่ม อยู่แถวเดียว (ผู้ใช้ขอ 18/12/2569) จอแคบค่อยขึ้นบรรทัดใหม่
      ? '<div class="bar filters pkg-filters pkg-head"><div class="pkg-title"><h2>ค้นหา Package</h2><span class="muted small" id="pkgCount"></span></div>' +
        '<input type="search" id="pkgQ" placeholder="ค้นหา Package / รายการ" title="ค้นหาชื่อ Package หรือรายการตรวจ" value="' + esc(st.pkgQ || '') + '" aria-label="ค้นหา Package">' +
        '<div class="view-toggle" role="group" aria-label="รูปแบบการแสดง">' +
        '<button type="button" class="btn' + (st.pkgView === 'card' ? ' on' : '') + '" data-view="card" aria-pressed="' + (st.pkgView === 'card') + '" aria-label="แสดงเป็นการ์ด" title="แสดงเป็นการ์ด">▦</button>' +
        '<button type="button" class="btn' + (st.pkgView === 'list' ? ' on' : '') + '" data-view="list" aria-pressed="' + (st.pkgView === 'list') + '" aria-label="แสดงเป็นรายการ" title="แสดงเป็นรายการ">☰</button></div>' +
        '<select id="fRight" aria-label="กลุ่มสิทธิ์"><option value="">ทุกกลุ่มสิทธิ์</option>' + groupOpts + '</select>' +
        '<label class="chk"><input type="checkbox" id="onlyRuled"' + (st.onlyRuled ? ' checked' : '') + '> เฉพาะที่ตั้งกฎแล้ว</label>' +
        '<label class="chk"><input type="checkbox" id="showOff"' + (st.showOff ? ' checked' : '') + '> แสดงที่ปิดใช้</label>' +
        '<span class="pkg-actions">' + srcSel + (d.write_note ? '<span class="badge warn" title="' + esc(d.write_note) + '">Package อ่านอย่างเดียว</span>' : '') + '<button class="btn" id="histBtn" title="เช็กประวัติตรวจใน HOSxP ก่อนให้ตรวจฟรี">เช็กประวัติ</button><button class="btn" id="preview">ทดลองกับผู้ป่วย</button>' +
        (d.can_edit ? '<button class="btn primary" id="addPkg">+ Package ใหม่</button>' : '') + '</span></div>'
      // หน้ารายละเอียด: กลับ · ชื่อ Package (ข้อมูล+ป้ายใต้ชื่อ) · ตัวกรอง · ปุ่ม แถวเดียว (ผู้ใช้ขอ 18/12/2569)
      : '<div class="bar filters pkg-head pkg-dhead"><button class="btn" id="pkgBack" title="กลับไปหน้ารวม Package">‹ ทั้งหมด</button>' +
        '<div class="pkg-title grow"><h2>' + esc(selTitle) + '</h2>' +
        (selPkg ? '<div class="pkg-sub"><span class="small muted">' + meta(selPkg) + '</span>' + badges(selPkg, stats(selPkg)) + '</div>' : '') + '</div>' +
        '<select id="fRight" aria-label="กลุ่มสิทธิ์"><option value="">ทุกกลุ่มสิทธิ์</option>' + groupOpts + '</select>' +
        '<label class="chk" title="แสดงเงื่อนไขที่สิ้นสุด/ซ่อนแล้ว"><input type="checkbox" id="showEnded"' + (st.showEnded ? ' checked' : '') + '> แสดงที่สิ้นสุดแล้ว</label>' +
        '<span class="pkg-actions">' +
        (selPkg && d.can_edit ? '<button class="btn" data-pedit="' + selPkg.prog_id + '">แก้ไขข้อมูล</button><button class="btn" data-padd="' + selPkg.prog_id + '">+ เลือกรายการ</button>' : '') +
        '<button class="btn" id="preview">ทดลองกับผู้ป่วย</button></span></div>';
    html +=
      '<div class="note">Package และรายการในแต่ละ Package อ่านจากทะเบียนตรวจสุขภาพของ HOSxP (ckup_prog) · ตั้งเงื่อนไขสิทธิ์ (กลุ่มสิทธิ์ เพศ อายุ รอบตรวจ รหัสเคลม) ต่อรายการ ' +
      'ตู้แสดงเฉพาะรายการที่มีเงื่อนไขใช้งานอยู่ ผูก lab และรหัสเคลมแล้ว · ตู้และรายงานเคลมใช้เงื่อนไขชุดเดียวกัน เมื่อประกาศเปลี่ยนให้กด "เลิกใช้" แล้วเพิ่มเงื่อนไขใหม่</div>';
    // ผู้ใช้ขอไม่แสดงกล่อง "กำลังดู Package ในฐาน ..." และกล่องเตือน "ดูได้อย่างเดียว" (18/12/2569) · ชื่อฐานอยู่ที่หัวหน้าแล้ว
    html += '<div id="pkgMsg"></div>';

    /** สรุปเงื่อนไขของ Package (ใช้ทั้งหน้าภาพรวมและหน้ารายละเอียด) */
    // เลือกกลุ่มสิทธิ์แล้ว นับเฉพาะเงื่อนไขของกลุ่มนั้น · live = เงื่อนไขที่ยังใช้อยู่ (Package + รายการ) ใช้กรอง "เฉพาะที่ตั้งกฎแล้ว"
    function stats(p) {
      const prs = st.pkgRules.filter(function (r) { return r.package_id === p.prog_id && ruleInRight(r); });
      const pkgActive = p.active && prs.some(function (r) { return !ruleEnded(r); });
      let nRules = 0, nNoRule = 0, nByPkg = 0, live = prs.filter(function (r) { return !ruleEnded(r); }).length;
      p.items.forEach(function (i) {
        const rs = (byDetail[i.detail_id] || []).filter(ruleInRight); nRules += rs.length;
        live += rs.filter(function (r) { return !ruleEnded(r); }).length;
        if (usesPkgRule(i, rs, pkgActive)) nByPkg++;
        else if (!rs.some(function (r) { return !ruleEnded(r); })) nNoRule++;
      });
      return { prs: prs, pkgActive: pkgActive, nRules: nRules, nNoRule: nNoRule, nByPkg: nByPkg, live: live };
    }
    /** ป้ายบนการ์ด/แบบรายการ: เงื่อนไขทั้ง Package พร้อมสิทธิ์ กลุ่มสิทธิ์ เพศ อายุ · เงื่อนไขของแต่ละรายการดูในหน้ารายละเอียด (ผู้ใช้ขอ 23/12/2569) */
    function condSummary(p) {
      const s = stats(p), seen = {};
      const rows = s.prs.filter(function (r) { return !ruleEnded(r); }).map(function (r) {
        return '<tr><td title="' + esc(st.groups[r.right_group] || '') + '">' + esc(r.right_group === 'ALL' ? 'ทุกสิทธิ์' : r.right_group) + '</td>' +
          '<td>' + esc(classLabel(r.nhso_class_id)) + '</td><td>' + SEX[r.sex || ''] + '</td><td>' + ageText(r) + '</td></tr>';
      }).filter(function (x) { return seen[x] ? false : (seen[x] = true); }).join('');
      return (p.active ? '' : '<span class="badge">ปิดใช้ใน HOSxP</span>') +
        (s.pkgActive ? '<span class="badge ok">เงื่อนไข Package ' + s.nByPkg + ' รายการ</span><table class="cond-sum">' +
          '<tr><th scope="col">สิทธิ์</th><th scope="col">กลุ่มสิทธิ์</th><th scope="col">เพศ</th><th scope="col">อายุ</th></tr>' + rows + '</table>' : '') +
        (p.items.length && s.nNoRule ? '<span class="badge warn">' + s.nNoRule + ' รายการยังไม่ตั้งเงื่อนไข</span>' : '');
    }
    function badges(p, s) {
      return (p.active ? '' : '<span class="badge">ปิดใช้ใน HOSxP</span>') +
        (s.pkgActive ? '<span class="badge ok">เงื่อนไข Package ' + s.nByPkg + ' รายการ</span>' : '') +
        (s.nRules ? '<span class="badge ok">' + s.nRules + ' เงื่อนไขรายการ</span>' : '') +
        (p.items.length && s.nNoRule ? '<span class="badge warn">' + s.nNoRule + ' รายการยังไม่ตั้งเงื่อนไข</span>' : '');
    }
    function meta(p) {
      return 'Package ' + p.prog_id + (p.year ? ' · ปีงบ ' + esc(p.year) : '') + ' · ' + money(p.price) + ' บาท · ' + p.items.length + ' รายการ' +
        (p.visits ? ' · ใช้แล้ว ' + p.visits + ' visit' : '');
    }
    function priceOf(i) { return i.price != null ? money(i.price) + ' บาท' : '–'; }
    function searchText(p) { return (p.name + ' ' + p.items.map(function (i) { return i.name; }).join(' ')).toLowerCase(); }

    const pkgsOn = d.packages.filter(function (p) { return st.showOff || p.active; });
    const pkgs = pkgsOn.filter(function (p) { return !st.onlyRuled || stats(p).live > 0; });
    const orphanVis = orphan.filter(ruleVisible);
    if (sel === null) {
      if (!d.packages.length) html += '<p class="muted">ไม่พบ Package ใน ckup_prog ของ HOSxP</p>';
      else if (!pkgsOn.length) html += '<p class="muted">ไม่มี Package ที่เปิดใช้ (ติ๊ก "แสดง Package ที่ปิดใช้")</p>';
      else if (!pkgs.length) html += '<p class="muted">ไม่มี Package ที่ตั้งกฎ' + (st.right ? 'ของกลุ่มสิทธิ์ ' + esc(st.right) : '') + 'ไว้</p>';
      if (st.pkgView === 'list') {
        html += '<div class="tbl pkg-list"><table><thead><tr><th>Package</th><th>ปีงบ</th><th class="num">ราคา</th><th>รายการตรวจ (ราคา)</th><th>เงื่อนไข</th></tr></thead><tbody>';
        pkgs.forEach(function (p) {
          html += '<tr class="pkg-pick" tabindex="0" data-open="' + p.prog_id + '" data-prog="' + p.prog_id + '" data-name="' + esc(searchText(p)) + '">' +
            '<td><b class="pk-link">' + esc(p.name) + '</b><div class="small muted">Package ' + p.prog_id + ' · ' + p.items.length + ' รายการ</div></td>' +
            '<td>' + esc(p.year || '–') + '</td><td class="num">' + money(p.price) + '</td>' +
            '<td>' + (p.items.map(function (i) { return '<span class="pl-item">' + esc(i.name) + ' <span class="muted">' + priceOf(i) + '</span></span>'; }).join('') || '<span class="muted">ไม่มีรายการ</span>') + '</td>' +
            '<td>' + condSummary(p) + '</td></tr>';
        });
        html += '</tbody></table></div>';
      } else {
        html += '<div class="pkg-grid">';
        pkgs.forEach(function (p) {
          html += '<article class="pkg-card pkg-pick" tabindex="0" data-open="' + p.prog_id + '" data-prog="' + p.prog_id + '" data-name="' + esc(searchText(p)) + '">' +
            '<h3 class="pk-link">' + esc(p.name) + '</h3><div class="small muted">' + meta(p) + '</div><div class="pc-badges">' + condSummary(p) + '</div>' +
            '<ul class="pc-items">' + (p.items.map(function (i) { return '<li><span title="' + esc(i.name) + '">' + esc(i.name) + '</span><b>' + priceOf(i) + '</b></li>'; }).join('') || '<li class="muted">ยังไม่มีรายการ</li>') + '</ul>' +
            '<div class="pc-foot">ดูรายละเอียด / ตั้งเงื่อนไข ›</div></article>';
        });
        html += '</div>';
      }
      if (orphanVis.length) {
        html += '<button type="button" class="btn orphan-open" data-open="orphan">เงื่อนไขที่ยังไม่ผูกกับรายการใน Package (' + orphanVis.length + ') ›</button>';
      }
    }
    d.packages.filter(function (p) { return p.prog_id === sel; }).forEach(function (p) {
      const s0 = stats(p), prs = s0.prs, pkgActive = s0.pkgActive;
      html += '<div class="pkgc-flat" data-prog="' + p.prog_id + '"><div class="pkgb">';
      html += settingsPanel(p);
      const prVis = prs.filter(ruleVisible);
      html += '<section class="pkg-rule-panel"><div class="section-head"><div class="sh-line"><span class="sec-no">2</span><h3>เงื่อนไขทั้ง Package</h3><span class="small muted">ใช้กับ Lab / Lab Group ที่ยังไม่ตั้งเงื่อนไขเอง</span></div>' +
        '<button class="btn sm primary" data-pradd="' + p.prog_id + '">+ เงื่อนไข Package</button></div><div class="rule-grid">';
      prVis.forEach(function (r) { html += pkgRuleRow(r); });
      if (!prs.length) html += '<p class="empty-state dim">ยังไม่ตั้ง — แต่ละรายการต้องตั้งเงื่อนไขเอง</p>';
      else if (!prVis.length) html += '<p class="empty-state dim">มีเงื่อนไข Package ' + prs.length + ' รายการที่ถูกตัวกรองซ่อนไว้</p>';
      html += '</div></section><section class="package-items"><div class="section-head"><div class="sh-line"><span class="sec-no">3</span><h3>รายการใน Package</h3>' +
        '<span class="small muted">' + (p.services.length ? p.services.length + ' จุดบริการ · ' : '') + p.items.length + ' รายการ</span></div></div>';
      if (!p.items.length && !p.services.length) {
        html += '<p class="empty-state muted">ยังไม่มีรายการใน Package นี้' + (d.can_edit ? '' : ' (เพิ่มรายการได้ที่ HOSxP)') + '</p>';
      }
      // กลุ่มตามจุดบริการ (ckup_prog_service) แล้วตามด้วยรายการที่ไม่ระบุจุดบริการ
      const groups = p.services.map(function (sv) { return { sv: sv, items: p.items.filter(function (i) { return i.service_id === sv.service_id; }) }; });
      const noSvc = p.items.filter(function (i) { return i.service_id == null; });
      if (noSvc.length) groups.push({ sv: null, items: noSvc });
      groups.forEach(function (g) {
        html += '<div class="svc-group' + (g.sv ? '' : ' none') + '">' + (g.sv ? serviceHead(g.sv)
          : '<div class="svc-head"><div><span class="badge warn">ไม่ระบุจุดบริการ</span><div class="small muted">HOSxP ไม่นับรายการกลุ่มนี้ในราคารายการรวม' + (p.services.length ? '' : ' (ฐานนี้ไม่มีจุดบริการ)') + '</div></div></div>');
        if (!g.items.length) html += '<p class="item-state dim">ยังไม่มีรายการในจุดบริการนี้</p>';
        g.items.forEach(function (i) {
          const rs = byDetail[i.detail_id] || [], vis = rs.filter(ruleVisible);
          html += '<article class="item-card"><div class="item-card-head"><div><span class="badge type-badge">' + esc(i.type_name) + '</span><h3' + (i.name_found ? '' : ' class="warnt"') + '>' + esc(i.name) + '</h3>' +
            '<div class="small muted">รหัส ' + esc(i.items_code == null ? '–' : i.items_code) + (i.price != null ? ' · ' + money(i.price) + ' บาท' : '') +
            (i.nondrug_icode ? ' · รหัสค่าใช้จ่าย ' + esc(i.nondrug_icode) : '') + (i.link_code ? ' · รหัสเชื่อมโยง ' + esc(i.link_code) : '') +
            (i.type_id === 3 ? ' · lab ในกลุ่ม: ' + (i.labs.map(function (l) { return esc(l.lab_items_name); }).join(', ') || 'ไม่พบ') : '') + '</div></div>' +
            '<div class="item-actions"><button class="btn sm primary" data-radd="' + i.detail_id + '">+ เงื่อนไข</button>' +
            (d.can_edit ? '<button class="btn sm danger" data-idel="' + p.prog_id + ':' + i.detail_id + '">ลบรายการ</button>' : '') + '</div></div><div class="rule-grid">';
          vis.forEach(function (r) { html += ruleRow(r); });
          // กล่องอธิบายสถานะเงื่อนไขของรายการ (ใช้เงื่อนไข Package / ยังไม่ตั้ง / ถูกกรองซ่อน) ซ่อนตามที่ผู้ใช้ขอ 18/12/2569
          html += '</div></article>';
        });
        html += '</div>';
      });
      html += '</section></div></div>';
    });

    if (sel === 'orphan' && !orphanVis.length) html += '<p class="muted">ไม่มีเงื่อนไขที่ยังไม่ผูก (หรือถูกตัวกรองซ่อนไว้)</p>';
    if (sel === 'orphan' && orphanVis.length) {
      html += '<h3 class="sect">เงื่อนไขที่ยังไม่ผูกกับรายการใน Package ของ HOSxP</h3>' +
        '<div class="note">ตู้ยังใช้เงื่อนไขเหล่านี้ตามเดิม กด "แก้ไข" แล้วเลือกรายการใน Package เพื่อผูก' +
        (st.pkgSrc === 'direct' ? ' (ตอนนี้ดู Package จากฐานตรงทดสอบ เงื่อนไขที่ผูกกับ Package ของฐานอื่นจึงมาอยู่ตรงนี้)' : '') + '</div>' +
        '<div class="orphan-groups">';
      let last = null;
      orphanVis.forEach(function (r) {
        if (r.package_id + r.package_name !== last) {
          if (last !== null) html += '</div></section>';
          last = r.package_id + r.package_name;
          html += '<section class="orphan-group"><h3>' + esc(r.package_name) + ' <span class="small muted">(Package ' + r.package_id + ')</span></h3><div class="rule-grid">';
        }
        html += ruleRow(r);
      });
      if (last !== null) html += '</div></section>';
      html += '</div>';
    }
    main.innerHTML = html;
    if (st.pkgMsg) { flash($('#pkgMsg'), st.pkgMsg, true); st.pkgMsg = null; }
    filterPkgs();

    if ($('#fSrc')) $('#fSrc').addEventListener('change', function (e) { st.pkgSrc = e.target.value; st.pkgSel = null; loadPackages(); });
    if ($('#pkgQ')) $('#pkgQ').addEventListener('input', function (e) { st.pkgQ = e.target.value; filterPkgs(); });
    if ($('#showEnded')) $('#showEnded').addEventListener('change', function (e) { st.showEnded = e.target.checked; savePkgFilters(); renderPackages(); });
    if ($('#showOff')) $('#showOff').addEventListener('change', function (e) { st.showOff = e.target.checked; savePkgFilters(); renderPackages(); });
    if ($('#onlyRuled')) $('#onlyRuled').addEventListener('change', function (e) { st.onlyRuled = e.target.checked; savePkgFilters(); renderPackages(); });
    if ($('#fRight')) $('#fRight').addEventListener('change', function (e) { st.right = e.target.value; savePkgFilters(); renderPackages(); });
    if ($('#pkgBack')) $('#pkgBack').addEventListener('click', function () { st.pkgSel = null; renderPackages(); window.scrollTo(0, 0); });
    $$('[data-view]').forEach(function (b) {
      b.addEventListener('click', function () { st.pkgView = b.dataset.view; localStorage.setItem('checkup.pkgView', st.pkgView); renderPackages(); });
    });
    $$('[data-open]').forEach(function (el) {
      function open() { st.pkgSel = el.dataset.open === 'orphan' ? 'orphan' : Number(el.dataset.open); renderPackages(); window.scrollTo(0, 0); }
      el.addEventListener('click', open);
      el.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(); } });
    });
    $('#preview').addEventListener('click', previewForm);
    if ($('#histBtn')) $('#histBtn').addEventListener('click', historyForm);
    if ($('#addPkg')) $('#addPkg').addEventListener('click', function () { packageForm(null); });
    $$('details.pkgc').forEach(function (el) { el.addEventListener('toggle', function () { st.openPkg[el.dataset.prog] = el.open; }); });
    function pkgById(id) { return d.packages.find(function (p) { return p.prog_id === Number(id); }); }
    $$('[data-pedit]').forEach(function (b) { b.addEventListener('click', function () { packageForm(pkgById(b.dataset.pedit)); }); });
    $$('[data-padd]').forEach(function (b) { b.addEventListener('click', function () { itemForm(pkgById(b.dataset.padd)); }); });
    $$('[data-idel]').forEach(function (b) {
      b.addEventListener('click', async function () {
        const ids = b.dataset.idel.split(':'), k = idx[Number(ids[1])];
        const n = (byDetail[k.i.detail_id] || []).length;
        if (!confirm('ลบ "' + k.i.name + '" ออกจาก ' + k.p.name + '\nในฐาน ' + d.database + ' (ckup_prog_detail_id ' + k.i.detail_id + ')?' +
          (n ? '\n\nเงื่อนไขสิทธิ์ที่ผูกไว้ ' + n + ' รายการจะย้ายไปส่วน "ยังไม่ผูก" (ตู้ยังใช้ตามเดิม)' : '') + '\n\nระบบจดแถวเดิมไว้ใน checkup_hosxp_pkg_write')) return;
        try {
          await api('POST', 'staff/direct/packages/' + ids[0] + '/items/' + ids[1] + '/delete');
          st.pkgMsg = 'ลบ "' + k.i.name + '" ออกจาก Package แล้ว';
          loadPackages();
        } catch (e) { alert(e.message); }
      });
    });
    function prById(id) { return st.pkgRules.find(function (r) { return r.pkg_rule_id === Number(id); }); }
    $$('[data-pradd]').forEach(function (b) { b.addEventListener('click', function () { pkgRuleForm(null, pkgById(b.dataset.pradd)); }); });
    $$('[data-pkedit]').forEach(function (b) { b.addEventListener('click', function () { const r = prById(b.dataset.pkedit); pkgRuleForm(r, pkgById(r.package_id)); }); });
    $$('[data-pkend]').forEach(function (b) { b.addEventListener('click', function () { const r = prById(b.dataset.pkend); endForm(r, 'staff/pkg-rules/' + r.pkg_rule_id + '/end', 'เลิกใช้เงื่อนไข Package: ' + r.package_name + ' (' + r.right_group + ')'); }); });
    $$('[data-pkactive]').forEach(function (b) {
      b.addEventListener('click', async function () {
        const r = prById(b.dataset.pkactive);
        if (r.active && !confirm('ซ่อนเงื่อนไข Package "' + r.package_name + '" (' + r.right_group + ')?\nรายการที่ใช้เงื่อนไขนี้จะหายจากทั้งตู้และรายงานเคลม ใช้เฉพาะที่ใส่ผิด\nถ้าประกาศเปลี่ยน ให้ใช้ "เลิกใช้" แทน')) return;
        try { await api('POST', 'staff/pkg-rules/' + r.pkg_rule_id + '/active', { active: !r.active }); loadPackages(); } catch (e) { alert(e.message); }
      });
    });
    $$('[data-pkdel]').forEach(function (b) {
      b.addEventListener('click', async function () {
        const r = prById(b.dataset.pkdel);
        if (!confirm('ลบเงื่อนไข Package "' + r.package_name + '" (' + r.right_group + ') ทิ้งถาวร?\nรายการที่ใช้เงื่อนไขนี้จะหายจากตู้ และรายงานเคลมย้อนหลังจะไม่นับเงื่อนไขนี้ ใบนัดที่จองไปแล้วไม่เปลี่ยน\nถ้าเคยใช้จริงแล้วและแค่ประกาศเปลี่ยน ให้ใช้ "เลิกใช้" แทน')) return;
        try { await api('DELETE', 'staff/pkg-rules/' + r.pkg_rule_id); st.pkgMsg = 'ลบเงื่อนไข Package #' + r.pkg_rule_id + ' แล้ว'; loadPackages(); } catch (e) { alert(e.message); }
      });
    });
    $$('[data-radd]').forEach(function (b) { b.addEventListener('click', function () { const k = idx[Number(b.dataset.radd)]; ruleForm(null, k); }); });
    $$('[data-edit]').forEach(function (b) { b.addEventListener('click', function () { ruleForm(st.rules.find(function (r) { return r.rule_id === Number(b.dataset.edit); })); }); });
    $$('[data-end]').forEach(function (b) { b.addEventListener('click', function () { endForm(st.rules.find(function (r) { return r.rule_id === Number(b.dataset.end); })); }); });
    $$('[data-active]').forEach(function (b) {
      b.addEventListener('click', async function () {
        const r = st.rules.find(function (x) { return x.rule_id === Number(b.dataset.active); });
        if (r.active && !confirm('ซ่อนเงื่อนไข "' + r.item_name + '" (' + r.right_group + ')?\nเงื่อนไขจะหายจากทั้งตู้และรายงานเคลม ใช้เฉพาะที่ใส่ผิด\nถ้าประกาศเปลี่ยน ให้ใช้ "เลิกใช้" แทน')) return;
        try { await api('POST', 'staff/rules/' + r.rule_id + '/active', { active: !r.active }); loadPackages(); } catch (e) { alert(e.message); }
      });
    });
  }

  function filterPkgs() {
    const q = (st.pkgQ || '').trim().toLowerCase();
    let shown = 0, all = 0;
    $$('.pkg-pick').forEach(function (el) { el.hidden = !!q && el.dataset.name.indexOf(q) < 0 && el.dataset.prog !== q; all++; if (!el.hidden) shown++; });
    if ($('#pkgCount')) $('#pkgCount').textContent = all ? 'แสดง ' + shown + ' Package' : '';
  }

  /** รหัสรายการตรวจที่แนะนำ: ใช้ของกฎที่ผูกรายการเดียวกัน (ชนิด+รหัส) ใน Package อื่นก่อน */
  function suggestItemCode(i) {
    const idx = pkgIndex();
    const same = st.rules.find(function (r) { const k = linkOf(r, idx); return k && k.i.type_id === i.type_id && k.i.items_code === i.items_code; });
    return same ? same.item_code : ((CODE_PREFIX[i.type_id] || 'I') + (i.items_code == null ? i.detail_id : i.items_code));
  }

  function ruleForm(r, preset) {
    const idx = pkgIndex();
    const link = r ? linkOf(r, idx) : preset;
    const v = r || { package_id: preset ? preset.p.prog_id : '', package_name: preset ? preset.p.name : '', item_code: preset ? suggestItemCode(preset.i) : '',
      item_name: preset ? preset.i.name : '', right_group: 'UC', sex: null, age_min: '', age_max: null,
      interval_kind: 'M', interval_month: 12, born_before_be: null, need_fasting: 0, prep_note: '', claim_code: '', payer_fund: '', claim_system: '', rate: null, source_note: '', effective_from: me.today, effective_to: null,
      labs: preset ? preset.i.labs : [] };
    let labs = v.labs.map(function (l) { return { code: l.lab_items_code, name: l.lab_items_name }; });
    const groups = Object.keys(st.groups).map(function (k) { return '<option value="' + esc(k) + '"' + (v.right_group === k ? ' selected' : '') + '>' + esc(k + ' · ' + st.groups[k]) + '</option>'; }).join('');
    const itemOpts = '<option value="">' + (r && !link && r.package_id ? '— ยังไม่ผูก (เดิม: Package ' + esc(r.package_id) + ' ' + esc(r.package_name) + ') —' : '— เลือกรายการใน Package —') + '</option>' +
      st.pkg.packages.filter(function (p) { return p.items.length; }).map(function (p) {
        return '<optgroup label="' + esc(p.name + ' (Package ' + p.prog_id + ')') + '">' + p.items.map(function (i) {
          return '<option value="' + i.detail_id + '"' + (link && link.i.detail_id === i.detail_id ? ' selected' : '') + '>' + esc(i.type_name + ' · ' + i.name) + '</option>';
        }).join('') + '</optgroup>';
      }).join('');
    const body = '<form id="ruleF" class="grid">' +
      '<label class="f span4">รายการใน Package ของ HOSxP<select name="prog_detail_id" id="rfItem"' + (r && r.package_id ? '' : ' required') + '>' + itemOpts + '</select></label>' +
      '<input type="hidden" name="package_id" value="' + esc(v.package_id) + '"><input type="hidden" name="package_name" value="' + esc(v.package_name) + '">' +
      '<label class="f">รหัสรายการตรวจ<input type="text" name="item_code" maxlength="20" value="' + esc(v.item_code) + '" required pattern="[A-Z0-9_]+" title="A–Z 0–9 _"></label>' +
      '<label class="f span2">ชื่อรายการ (แสดงที่ตู้)<input type="text" name="item_name" maxlength="200" value="' + esc(v.item_name) + '" required></label>' +
      '<label class="f">กลุ่มสิทธิ์<select name="right_group">' + groups + '</select></label>' + condClassField(v) +
      '<label class="f">เพศ<select name="sex"><option value="">ทุกเพศ</option><option value="1"' + (v.sex === '1' ? ' selected' : '') + '>ชาย</option><option value="2"' + (v.sex === '2' ? ' selected' : '') + '>หญิง</option></select></label>' +
      '<label class="f">อายุต่ำสุด (ปี)<input type="number" name="age_min" min="0" max="120" value="' + esc(v.age_min) + '" required></label>' +
      '<label class="f">อายุสูงสุด (ว่าง = ไม่จำกัด)<input type="number" name="age_max" min="0" max="120" value="' + esc(v.age_max == null ? '' : v.age_max) + '"></label>' +
      condIntervalFields(v) +
      '<label class="f">รหัสเคลม (ว่าง = ไม่แสดงที่ตู้)<input type="text" name="claim_code" maxlength="30" value="' + esc(v.claim_code || '') + '"></label>' +
      condClaimFields(v) +
      '<label class="chk" style="align-self:end;min-height:40px"><input type="checkbox" name="need_fasting"' + (v.need_fasting ? ' checked' : '') + '> ต้องงดน้ำงดอาหาร</label>' +
      '<label class="f span2">คำแนะนำเตรียมตัว (แสดงที่ตู้/ใบนัด)<input type="text" name="prep_note" maxlength="200" value="' + esc(v.prep_note || '') + '"></label>' +
      '<label class="f">เริ่มใช้<input type="date" name="effective_from" value="' + esc(v.effective_from) + '" required></label>' +
      '<label class="f">สิ้นสุด (ว่าง = ไม่กำหนด)<input type="date" name="effective_to" value="' + esc(v.effective_to || '') + '"></label>' +
      '<label class="f span4">อ้างอิงประกาศ / หมายเหตุ<input type="text" name="source_note" maxlength="250" placeholder="เช่น ประกาศ สปสช. ปีงบ 2569 ลำดับที่ 8" value="' + esc(v.source_note || '') + '"></label>' +
      '<div class="span4" style="display:flex;flex-direction:column;gap:6px"><b>lab ใน HOSxP ที่ใช้ดูรอบตรวจ</b>' +
      '<span class="small muted">เลือกรายการ Lab / Lab Group ใน Package แล้วระบบใส่ lab ให้ · ใช้ร่วมกันทุกเงื่อนไขที่มีรหัสรายการตรวจเดียวกัน · ใช้หาประวัติรอบตรวจและผล lab ในรายงานเคลม</span>' +
      '<div class="chips" id="labChips"></div><input type="text" id="labQ" placeholder="ค้นหาชื่อหรือรหัส lab แล้วคลิกเพื่อเพิ่ม"><div class="results" id="labRes" hidden></div></div>' +
      '</form>';
    const title = r ? 'แก้ไขเงื่อนไข #' + r.rule_id : 'เพิ่มเงื่อนไขสิทธิ์' + (preset ? ': ' + preset.i.name : '');
    openDialog(title, body, '<button class="btn" data-close>ยกเลิก</button><button class="btn primary" id="saveRule">บันทึก</button>');
    $$('[data-close]', dlg).forEach(function (b) { b.addEventListener('click', function () { dlg.close(); }); });
    const f = $('#ruleF');
    wireCond(f);

    function drawLabs() {
      $('#labChips').innerHTML = labs.map(function (l, i) { return '<span class="chip">' + esc(l.code + ' ' + l.name) + '<button type="button" data-rm="' + i + '" aria-label="นำออก">×</button></span>'; }).join('') || '<span class="small muted">ยังไม่ผูก</span>';
      $$('[data-rm]', dlg).forEach(function (b) { b.addEventListener('click', function () { labs.splice(Number(b.dataset.rm), 1); drawLabs(); }); });
    }
    drawLabs();
    $('#rfItem').addEventListener('change', function (e) {
      const k = idx[Number(e.target.value)];
      if (!k) return;
      f.package_id.value = k.p.prog_id;
      f.package_name.value = k.p.name.slice(0, 200);
      if (!r) { // เงื่อนไขใหม่: เติมจากรายการที่เลือก
        f.item_name.value = k.i.name.slice(0, 200);
        f.item_code.value = suggestItemCode(k.i);
        labs = k.i.labs.map(function (l) { return { code: l.lab_items_code, name: l.lab_items_name }; });
        drawLabs();
      } else if (!labs.length && k.i.labs.length) {
        labs = k.i.labs.map(function (l) { return { code: l.lab_items_code, name: l.lab_items_name }; });
        drawLabs();
      }
    });
    f.item_code.addEventListener('input', function (e) { e.target.value = e.target.value.toUpperCase(); });
    let qTimer;
    $('#labQ').addEventListener('input', function (e) {
      clearTimeout(qTimer);
      qTimer = setTimeout(async function () {
        const q = e.target.value.trim(), box = $('#labRes');
        if (!q) { box.hidden = true; return; }
        const list = await (browserReads() ? HosxpClient.searchLabs(q) : api('GET', 'staff/labs?q=' + encodeURIComponent(q) + srcQuery('&')))
          .catch(function (err) { hxError(err); return []; });
        box.hidden = false;
        box.innerHTML = list.map(function (l) { return '<button type="button" data-code="' + l.lab_items_code + '" data-name="' + esc(l.lab_items_name) + '">' + esc(l.lab_items_code + ' · ' + l.lab_items_name) + '</button>'; }).join('') || '<div class="small muted" style="padding:8px">ไม่พบ</div>';
        $$('[data-code]', box).forEach(function (b) {
          b.addEventListener('click', function () {
            const code = Number(b.dataset.code);
            if (!labs.some(function (l) { return l.code === code; })) labs.push({ code: code, name: b.dataset.name });
            drawLabs(); box.hidden = true; $('#labQ').value = '';
          });
        });
      }, 250);
    });

    $('#saveRule').addEventListener('click', async function () {
      if (!f.reportValidity()) return;
      const data = Object.fromEntries(new FormData(f).entries());
      if (!data.package_id) { flash($('#dlgMsg'), 'กรุณาเลือกรายการใน Package'); return; }
      data.need_fasting = f.need_fasting.checked ? 1 : 0;
      condData(f, data);
      data.item_code = data.item_code.trim().toUpperCase();
      data.prog_detail_id = data.prog_detail_id || null;
      data.lab_codes = labs.map(function (l) { return l.code; }); // บันทึกพร้อมเงื่อนไขในคำขอเดียว
      if (st.pkgSrc) data.src = st.pkgSrc;
      try {
        if (r) await api('PUT', 'staff/rules/' + r.rule_id, data); else await api('POST', 'staff/rules', data);
        dlg.close();
        if (data.package_id) st.openPkg[data.package_id] = true;
        st.pkgMsg = 'บันทึกเงื่อนไข "' + data.item_name + '" (' + data.right_group + ') แล้ว';
        loadPackages();
      } catch (e) { flash($('#dlgMsg'), e.message); }
    });
  }

  function pkgRuleForm(r, p) {
    const v = r || { right_group: 'UC', sex: null, age_min: '', age_max: null, interval_kind: 'M', interval_month: 12, born_before_be: null, need_fasting: 0, prep_note: '', claim_code: '', payer_fund: '', claim_system: '', rate: null, source_note: '', effective_from: me.today, effective_to: null };
    const groups = Object.keys(st.groups).map(function (k) { return '<option value="' + esc(k) + '"' + (v.right_group === k ? ' selected' : '') + '>' + esc(k + ' · ' + st.groups[k]) + '</option>'; }).join('');
    const body = '<form id="pkrF" class="grid">' +
      '<div class="span4 small muted">ใช้กับรายการ Lab / Lab Group ใน ' + esc(p ? p.name : 'Package ' + v.package_id) + ' ที่ยังไม่ได้ตั้งเงื่อนไขเอง · ' +
      'ประวัติรอบตรวจนับจาก lab ของแต่ละรายการ · รายการ X-Ray / ค่าบริการใช้เงื่อนไขนี้ไม่ได้ ต้องตั้งเอง</div>' +
      '<label class="f">กลุ่มสิทธิ์<select name="right_group">' + groups + '</select></label>' + condClassField(v) +
      '<label class="f">เพศ<select name="sex"><option value="">ทุกเพศ</option><option value="1"' + (v.sex === '1' ? ' selected' : '') + '>ชาย</option><option value="2"' + (v.sex === '2' ? ' selected' : '') + '>หญิง</option></select></label>' +
      '<label class="f">อายุต่ำสุด (ปี)<input type="number" name="age_min" min="0" max="120" value="' + esc(v.age_min) + '" required></label>' +
      '<label class="f">อายุสูงสุด (ว่าง = ไม่จำกัด)<input type="number" name="age_max" min="0" max="120" value="' + esc(v.age_max == null ? '' : v.age_max) + '"></label>' +
      condIntervalFields(v) +
      '<label class="f">รหัสเคลม (ว่าง = ไม่แสดงที่ตู้)<input type="text" name="claim_code" maxlength="30" value="' + esc(v.claim_code || '') + '"></label>' +
      condClaimFields(v) +
      '<label class="chk" style="align-self:end;min-height:40px"><input type="checkbox" name="need_fasting"' + (v.need_fasting ? ' checked' : '') + '> ต้องงดน้ำงดอาหาร</label>' +
      '<label class="f span2">คำแนะนำเตรียมตัว (แสดงที่ตู้/ใบนัด)<input type="text" name="prep_note" maxlength="200" value="' + esc(v.prep_note || '') + '"></label>' +
      '<label class="f">เริ่มใช้<input type="date" name="effective_from" value="' + esc(v.effective_from) + '" required></label>' +
      '<label class="f">สิ้นสุด (ว่าง = ไม่กำหนด)<input type="date" name="effective_to" value="' + esc(v.effective_to || '') + '"></label>' +
      '<label class="f span4">อ้างอิงประกาศ / หมายเหตุ<input type="text" name="source_note" maxlength="250" placeholder="เช่น ประกาศ สปสช. ปีงบ 2569 ลำดับที่ 8" value="' + esc(v.source_note || '') + '"></label>' +
      '</form>';
    openDialog(r ? 'แก้ไขเงื่อนไข Package #' + r.pkg_rule_id : 'เพิ่มเงื่อนไขทั้ง Package: ' + (p ? p.name : ''), body,
      '<button class="btn" data-close>ยกเลิก</button><button class="btn primary" id="savePkr">บันทึก</button>');
    $$('[data-close]', dlg).forEach(function (b) { b.addEventListener('click', function () { dlg.close(); }); });
    const f = $('#pkrF');
    wireCond(f);
    $('#savePkr').addEventListener('click', async function () {
      if (!f.reportValidity()) return;
      const data = Object.fromEntries(new FormData(f).entries());
      data.need_fasting = f.need_fasting.checked ? 1 : 0;
      condData(f, data);
      data.package_id = r ? r.package_id : p.prog_id;
      data.package_name = (p ? p.name : r.package_name).slice(0, 200);
      try {
        if (r) await api('PUT', 'staff/pkg-rules/' + r.pkg_rule_id, data); else await api('POST', 'staff/pkg-rules', data);
        dlg.close();
        st.openPkg[data.package_id] = true;
        st.pkgMsg = 'บันทึกเงื่อนไขทั้ง Package "' + data.package_name + '" (' + data.right_group + ') แล้ว';
        loadPackages();
      } catch (e) { flash($('#dlgMsg'), e.message); }
    });
  }

  // ---------- แก้ Package ในฐานตรงทดสอบ (ckup_prog / ckup_prog_detail) ----------
  function packageForm(p) {
    const v = p || { name: '', price: 0, year: '', active: true, items_total: 0, settings: {} };
    const s0 = v.settings || {}, total = v.items_total || 0;
    const ck = function (name, on, label) { return '<label class="chk"><input type="checkbox" name="' + name + '"' + (on ? ' checked' : '') + '> ' + label + '</label>'; };
    const opt = function (val, label, cur) { return '<option value="' + esc(val) + '"' + (String(cur == null ? '' : cur) === val ? ' selected' : '') + '>' + esc(label) + '</option>'; };
    // แยกใบ Lab: รู้ความหมายแน่นอนแค่ SEV (แยกตามบริการตรวจ) ค่าอื่นที่มีอยู่แล้วแสดงไว้แต่ไม่เขียนทับ
    const splitCur = s0.split_lab_option || '';
    const splitOpts = opt('SEV', 'แยกตามบริการตรวจ', splitCur) + opt('', 'ไม่ระบุวิธีแยก', splitCur) +
      (splitCur && splitCur !== 'SEV' ? opt(splitCur, 'ค่าเดิมใน HOSxP (' + splitCur + ') — แก้ที่ HOSxP', splitCur) : '');
    const paid = (st.pkg.paidst || []).map(function (x) { return opt(x.code, x.code + ' ' + x.name, s0.paidst); }).join('');
    openDialog(p ? 'แก้ไขข้อมูล Package ' + p.prog_id : 'เพิ่ม Package ใหม่',
      '<div class="note">บันทึกลงตาราง ckup_prog ของฐาน <b>' + esc(st.pkg.database) + '</b> (ฐานทดสอบ) · ชื่อใช้ได้เฉพาะอักษรไทย/อังกฤษ ตัวเลข และเครื่องหมายทั่วไป</div>' +
      (p && p.visits ? '<div class="errbox">Package นี้ใช้กับผู้รับบริการแล้ว ' + p.visits + ' visit — ตรวจราคาและรายการตรวจให้ถูกต้องก่อนบันทึก</div>' : '') +
      '<form id="pkgF" class="pkg-form">' +
      '<fieldset><legend>ข้อมูล Package</legend><div class="grid">' +
      '<label class="f span4">ชื่อ Package<input type="text" name="name" maxlength="200" value="' + esc(v.name) + '" required></label>' +
      '<label class="f">ปี (พ.ศ.)<input type="text" name="year" maxlength="4" pattern="25[0-9]{2}" placeholder="2570" value="' + esc(v.year || '') + '"></label>' +
      '<div class="span2 chk-col">' + ck('cancel', !v.active, 'ยกเลิกการใช้') + ck('check_order', s0.check_order, 'ตรวจสอบ Order ก่อนสั่ง') + '</div>' +
      '</div></fieldset>' +
      '<fieldset><legend>ใบ Lab และเพศ</legend><div class="grid">' +
      '<div class="span2 chk-col">' + ck('split_lab_form', s0.split_lab_form, 'แยกใบ Lab เมื่อในรายการตรวจมี Lab เท่านั้น') +
      '<label class="f">วิธีแยก<select name="split_lab_option">' + splitOpts + '</select></label></div>' +
      '<div class="span2 chk-col">' + ck('use_sex', s0.use_sex, 'ตรวจสอบเพศผู้รับบริการก่อนสั่งตรวจสุขภาพ') +
      '<label class="f">เพศที่สั่งได้<select name="sex_id">' + opt('', '– เลือก –', s0.sex_id) + opt('1', 'ชาย', s0.sex_id) + opt('2', 'หญิง', s0.sex_id) + '</select></label></div>' +
      '</div></fieldset>' +
      '<fieldset><legend>ราคาและการคิดเงิน</legend><div class="grid">' +
      '<label class="f">ราคา Package (บาท)<input type="number" name="price" min="0" step="0.01" value="' + esc(v.price == null ? 0 : v.price) + '"></label>' +
      '<label class="f">ส่วนลด<input type="text" id="pkgDisc" readonly tabindex="-1"></label>' +
      '<label class="f">ราคารายการรวม<input type="text" value="' + esc(money(total)) + '" readonly tabindex="-1"></label>' +
      '<label class="f">รหัสค่าใช้จ่าย<input type="text" name="icode" maxlength="7" pattern="[0-9A-Za-z]{1,7}" value="' + esc(s0.icode || '') + '" placeholder="เช่น 3001196"></label>' +
      '<div class="span2 chk-col">' + ck('split_detail', s0.split_detail, 'แยกรายการค่าใช้จ่าย') +
      '<div class="radio-row"><label class="chk"><input type="radio" name="receive_charge" value="N"' + (s0.receive_charge ? '' : ' checked') + '> คิดเงินเมื่อสั่ง Lab/X-Ray</label>' +
      '<label class="chk"><input type="radio" name="receive_charge" value="Y"' + (s0.receive_charge ? ' checked' : '') + '> คิดเงินเมื่อรับ Lab/X-Ray</label></div></div>' +
      '<div class="span2 chk-col">' + ck('use_paidst', s0.use_paidst, 'กำหนดประเภทการชำระเงิน') +
      '<label class="f">ประเภทการชำระเงิน<select name="paidst">' + opt('', '– ตามสิทธิของผู้รับบริการ –', s0.paidst) + paid + '</select></label></div>' +
      '</div></fieldset>' +
      '</form>',
      '<button class="btn" data-close>ยกเลิก</button><button class="btn primary" id="savePkg">บันทึก</button>');
    $$('[data-close]', dlg).forEach(function (b) { b.addEventListener('click', function () { dlg.close(); }); });
    const f = $('#pkgF');
    function sync() {
      const price = Number(f.price.value || 0);
      $('#pkgDisc').value = total > 0 ? ((total - price) / total * 100).toFixed(2) + ' %' : '–';
      f.split_lab_option.disabled = !f.split_lab_form.checked;
      f.sex_id.disabled = !f.use_sex.checked;
      f.paidst.disabled = !f.use_paidst.checked;
      $$('[name=receive_charge]', f).forEach(function (r) { r.disabled = !f.split_detail.checked; });
    }
    f.addEventListener('input', sync); f.addEventListener('change', sync); sync();
    $('#savePkg').addEventListener('click', async function () {
      if (!f.reportValidity()) return;
      const settings = {
        check_order: f.check_order.checked, split_lab_form: f.split_lab_form.checked, use_sex: f.use_sex.checked,
        sex_id: f.use_sex.checked ? f.sex_id.value : '', split_detail: f.split_detail.checked,
        receive_charge: f.split_detail.checked && f.querySelector('[name=receive_charge]:checked').value === 'Y',
        use_paidst: f.use_paidst.checked, paidst: f.use_paidst.checked ? f.paidst.value : '', icode: f.icode.value.trim()
      };
      // ค่าวิธีแยกที่ไม่รู้ความหมาย (ไม่ใช่ SEV) ไม่เขียนทับ
      const so = f.split_lab_form.checked ? f.split_lab_option.value : '';
      if (so === '' || so === 'SEV') settings.split_lab_option = so;
      const data = { name: f.name.value, price: f.price.value, year: f.year.value.trim(), active: !f.cancel.checked, settings: settings };
      try {
        const res = await api(p ? 'PUT' : 'POST', 'staff/direct/packages' + (p ? '/' + p.prog_id : ''), data);
        dlg.close();
        st.openPkg[res.prog_id] = true;
        st.pkgMsg = p ? 'แก้ไข Package ' + res.prog_id + ' แล้ว' : 'เพิ่ม Package ' + res.prog_id + ' แล้ว (เลขจาก ' + res.id_method + ')';
        loadPackages();
      } catch (e) { flash($('#dlgMsg'), e.message); }
    });
  }

  /**
   * เพิ่มรายการแบบหน้าจอ HOSxP "เลือกรายการ": เลือกจุดบริการ แล้วติ๊กรายการจากแคตตาล็อกของจุดบริการนั้น (ckup_service_detail)
   * ติ๊กได้หลายรายการและข้ามจุดบริการได้ บันทึกครั้งเดียวใน transaction เดียว (staff/direct/packages/{id}/items/bulk)
   */
  function itemForm(p) {
    const svcs = (st.pkg.services || []).filter(function (x) { return x.active || p.services.some(function (y) { return y.service_id === x.service_id; }); });
    if (!svcs.length) return itemSearchForm(p);
    const have = {};
    p.items.forEach(function (i) { have[i.type_id + ':' + i.items_code] = true; });
    const chosen = {}; // type:code -> {service_id, service_name, type_id, type_name, code, name, price}
    const inPkg = function (sid) { return p.services.some(function (y) { return y.service_id === sid && y.linked; }); };
    openDialog('เลือกรายการเข้า ' + p.name,
      '<div class="note">บันทึกลงตาราง ckup_prog_detail ของฐาน <b>' + esc(st.pkg.database) + '</b> (ฐานทดสอบ) พร้อมจุดบริการ · ราคาเว้นว่าง = ใช้ราคาของรายการใน HOSxP</div>' +
      '<form id="itemF" class="grid" onsubmit="return false">' +
      '<label class="f span2">จุดบริการ<select name="service_id">' + svcs.map(function (x) {
        return '<option value="' + x.service_id + '">' + esc(x.name + (inPkg(x.service_id) ? ' (อยู่ใน Package แล้ว)' : '') + ' · ' + x.items.length + ' รายการ') + '</option>';
      }).join('') + '</select></label>' +
      '<label class="f span2">ค้นหาในจุดบริการ<input type="search" id="catQ" placeholder="พิมพ์ชื่อหรือรหัส" autocomplete="off"></label>' +
      '<div class="span4"><label class="chk cat-all"><input type="checkbox" id="catAll"> เลือกทั้งหมดที่แสดง</label>' +
      '<div class="results cat-list" id="catRes" role="group" aria-label="รายการในจุดบริการ"></div></div>' +
      '<div class="span4" id="catSel"></div>' +
      '</form>',
      '<button class="btn" data-close>ยกเลิก</button><button class="btn primary" id="saveItem" disabled>เพิ่มรายการ</button>');
    $$('[data-close]', dlg).forEach(function (b) { b.addEventListener('click', function () { dlg.close(); }); });
    const f = $('#itemF');
    function svc() { return svcs.find(function (x) { return x.service_id === Number(f.service_id.value); }); }
    function keyOf(x) { return x.type_id + ':' + x.code; }
    function visible() {
      const q = $('#catQ').value.trim().toLowerCase();
      return svc().items.filter(function (x) { return !q || (x.code + ' ' + x.name).toLowerCase().indexOf(q) >= 0; });
    }
    function pickable(x, sv) { const c = chosen[keyOf(x)]; return !have[keyOf(x)] && (!c || c.service_id === sv.service_id); }
    function toggle(x, sv, on) {
      if (on) chosen[keyOf(x)] = { service_id: sv.service_id, service_name: sv.name, type_id: x.type_id, type_name: x.type_name, code: x.code, name: x.name, price: '' };
      else delete chosen[keyOf(x)];
    }
    function drawList() {
      const sv = svc(), list = visible(), box = $('#catRes');
      box.innerHTML = list.map(function (x) {
        const k = keyOf(x), c = chosen[k], dup = have[k], other = c && c.service_id !== sv.service_id;
        return '<label class="cat-row' + (dup || other ? ' off' : '') + (c && !other ? ' on' : '') + '">' +
          '<input type="checkbox" data-k="' + k + '"' + (c && !other ? ' checked' : '') + (dup || other ? ' disabled' : '') + '>' +
          '<span class="badge type-badge">' + esc(x.type_name) + '</span><span class="cat-name">' + esc(x.code + ' · ' + x.name) + '</span>' +
          (dup ? '<span class="small muted">มีใน Package แล้ว</span>' : other ? '<span class="small muted">เลือกจาก ' + esc(c.service_name) + ' แล้ว</span>' : '') + '</label>';
      }).join('') || '<div class="small muted" style="padding:8px">' + (sv.items.length ? 'ไม่พบ' : 'จุดบริการนี้ยังไม่มีรายการ (เพิ่มที่หน้าจอจุดบริการของ HOSxP)') + '</div>';
      $$('[data-k]', box).forEach(function (cb) {
        cb.addEventListener('change', function () {
          const x = sv.items.find(function (y) { return keyOf(y) === cb.dataset.k; });
          toggle(x, sv, cb.checked);
          cb.closest('.cat-row').classList.toggle('on', cb.checked);
          syncAll(); drawSel();
        });
      });
      syncAll();
    }
    function syncAll() {
      const sv = svc(), ok = visible().filter(function (x) { return pickable(x, sv); });
      const n = ok.filter(function (x) { return chosen[keyOf(x)]; }).length;
      const all = $('#catAll');
      all.disabled = !ok.length;
      all.checked = ok.length > 0 && n === ok.length;
      all.indeterminate = n > 0 && n < ok.length;
    }
    function drawSel() {
      const keys = Object.keys(chosen), box = $('#catSel'), btn = $('#saveItem');
      $('#dlgMsg').innerHTML = ''; // เปลี่ยนรายการที่เลือกแล้ว ข้อความผิดพลาดเดิมไม่ตรงอีกต่อไป
      btn.disabled = !keys.length;
      btn.textContent = keys.length ? 'เพิ่ม ' + keys.length + ' รายการ' : 'เพิ่มรายการ';
      if (!keys.length) { box.innerHTML = '<p class="small muted">ยังไม่ได้เลือกรายการ — ติ๊กรายการด้านบน เลือกได้หลายรายการและหลายจุดบริการ</p>'; return; }
      const newSvc = [];
      keys.forEach(function (k) { const c = chosen[k]; if (!inPkg(c.service_id) && newSvc.indexOf(c.service_name) < 0) newSvc.push(c.service_name); });
      const hl7Was = $('#hl7') ? $('#hl7').checked : true;
      box.innerHTML = '<div class="tbl sel-table"><table><thead><tr><th>เลือกแล้ว ' + keys.length + ' รายการ</th><th>จุดบริการ</th><th>ราคา (บาท)</th><th></th></tr></thead><tbody>' +
        keys.map(function (k) {
          const c = chosen[k];
          return '<tr><td><span class="badge type-badge">' + esc(c.type_name) + '</span> ' + esc(c.code + ' · ' + c.name) + '</td><td>' + esc(c.service_name) + '</td>' +
            '<td><input type="number" min="0" step="0.01" placeholder="ตาม HOSxP" data-price="' + k + '" value="' + esc(c.price) + '" aria-label="ราคา ' + esc(c.name) + '"></td>' +
            '<td><button type="button" class="btn sm" data-unpick="' + k + '" aria-label="เอา ' + esc(c.name) + ' ออก">เอาออก</button></td></tr>';
        }).join('') + '</tbody></table></div>' +
        (newSvc.length ? '<label class="chk"><input type="checkbox" id="hl7"' + (hl7Was ? ' checked' : '') + '> ผูกจุดบริการ ' + esc(newSvc.join(', ')) + ' กับ Package นี้ และส่ง HL7</label>' : '');
      $$('[data-price]', box).forEach(function (inp) { inp.addEventListener('input', function () { chosen[inp.dataset.price].price = inp.value; }); });
      $$('[data-unpick]', box).forEach(function (b) { b.addEventListener('click', function () { delete chosen[b.dataset.unpick]; drawList(); drawSel(); }); });
    }
    $('#catAll').addEventListener('change', function (e) {
      const sv = svc();
      visible().filter(function (x) { return pickable(x, sv); }).forEach(function (x) { toggle(x, sv, e.target.checked); });
      drawList(); drawSel();
    });
    f.service_id.addEventListener('change', drawList);
    $('#catQ').addEventListener('input', drawList);
    drawList(); drawSel();
    $('#saveItem').addEventListener('click', async function () {
      const keys = Object.keys(chosen);
      if (!keys.length) { flash($('#dlgMsg'), 'กรุณาติ๊กรายการจากจุดบริการ'); return; }
      const bad = $$('[data-price]', dlg).find(function (i) { return !i.checkValidity(); });
      if (bad) { bad.reportValidity(); return; }
      const btn = $('#saveItem');
      btn.disabled = true;
      try {
        const res = await api('POST', 'staff/direct/packages/' + p.prog_id + '/items/bulk', {
          hl7: $('#hl7') ? $('#hl7').checked : true,
          items: keys.map(function (k) { const c = chosen[k]; return { service_id: c.service_id, type_id: c.type_id, items_code: c.code, price: c.price }; })
        });
        dlg.close();
        st.openPkg[p.prog_id] = true;
        st.pkgMsg = 'เพิ่ม ' + res.added + ' รายการเข้า ' + p.name + ' แล้ว (ckup_prog_detail_id ' + res.items.map(function (x) { return x.detail_id; }).join(', ') + ')' +
          (res.prog_service_ids.length ? ' และผูกจุดบริการกับ Package (ckup_prog_service_id ' + res.prog_service_ids.join(', ') + ')' : '') + ' · กด "+ เงื่อนไข" เพื่อตั้งสิทธิ์';
        loadPackages();
      } catch (e) { btn.disabled = false; flash($('#dlgMsg'), e.message); }
    });
  }

  /** ฐานที่ไม่มีตารางจุดบริการ: ค้นหารายการจาก lab_items / lab_items_sub_group / xray_items ตรง */
  function itemSearchForm(p) {
    let pick = null, qTimer;
    openDialog('เพิ่มรายการใน ' + p.name,
      '<div class="note">บันทึกลงตาราง ckup_prog_detail ของฐาน <b>' + esc(st.pkg.database) + '</b> (ฐานทดสอบ) · ราคาเว้นว่าง = ใช้ราคาของรายการใน HOSxP</div>' +
      '<form id="itemF" class="grid">' +
      '<label class="f">ชนิด<select name="type_id"><option value="2">Lab</option><option value="3">Lab Group</option><option value="4">X-Ray</option></select></label>' +
      '<label class="f span2">ค้นหารายการ<input type="text" id="itemQ" placeholder="พิมพ์ชื่อหรือรหัส" autocomplete="off"></label>' +
      '<label class="f">ราคา (บาท)<input type="number" name="price" min="0" step="0.01" placeholder="ตาม HOSxP"></label>' +
      '<div class="span4"><div class="results" id="itemRes" hidden></div><div id="itemPick" class="small muted" style="margin-top:6px">ยังไม่ได้เลือกรายการ</div></div>' +
      '</form>',
      '<button class="btn" data-close>ยกเลิก</button><button class="btn primary" id="saveItem">เพิ่มรายการ</button>');
    $$('[data-close]', dlg).forEach(function (b) { b.addEventListener('click', function () { dlg.close(); }); });
    const f = $('#itemF');
    function search() {
      clearTimeout(qTimer);
      qTimer = setTimeout(async function () {
        const q = $('#itemQ').value.trim(), box = $('#itemRes');
        if (!q) { box.hidden = true; return; }
        try {
          const list = await api('GET', 'staff/packages/search?type=' + f.type_id.value + '&q=' + encodeURIComponent(q) + srcQuery('&'));
          box.hidden = false;
          box.innerHTML = list.map(function (x) { return '<button type="button" data-code="' + x.code + '" data-name="' + esc(x.name) + '">' + esc(x.code + ' · ' + x.name) + '</button>'; }).join('') || '<div class="small muted" style="padding:8px">ไม่พบ</div>';
          $$('[data-code]', box).forEach(function (b) {
            b.addEventListener('click', function () {
              pick = { code: Number(b.dataset.code), name: b.dataset.name };
              $('#itemPick').innerHTML = 'เลือก: <b>' + esc(pick.code + ' · ' + pick.name) + '</b>';
              box.hidden = true;
            });
          });
        } catch (e) { flash($('#dlgMsg'), e.message); }
      }, 250);
    }
    $('#itemQ').addEventListener('input', search);
    f.type_id.addEventListener('change', function () { pick = null; $('#itemPick').textContent = 'ยังไม่ได้เลือกรายการ'; search(); });
    $('#saveItem').addEventListener('click', async function () {
      if (!pick) { flash($('#dlgMsg'), 'กรุณาค้นหาแล้วเลือกรายการ'); return; }
      try {
        const res = await api('POST', 'staff/direct/packages/' + p.prog_id + '/items', { type_id: Number(f.type_id.value), items_code: pick.code, price: f.price.value });
        dlg.close();
        st.openPkg[p.prog_id] = true;
        st.pkgMsg = 'เพิ่ม "' + pick.name + '" เข้า ' + p.name + ' แล้ว (ckup_prog_detail_id ' + res.detail_id + ' เลขจาก ' + res.id_method + ') · กด "+ เงื่อนไข" เพื่อตั้งสิทธิ์';
        loadPackages();
      } catch (e) { flash($('#dlgMsg'), e.message); }
    });
  }

  function endForm(r, path, title) {
    openDialog(title || 'เลิกใช้กฎ: ' + r.item_name + ' (' + r.right_group + ')',
      '<p>กฎจะมีผลถึงวันที่ที่เลือก หลังจากนั้นตู้จะไม่ใช้กฎนี้ รายงานเคลมของวันก่อนหน้ายังใช้กฎนี้ตามเดิม</p>' +
      '<label class="f">มีผลถึงวันที่<input type="date" id="endDate" value="' + esc(me.today) + '" min="' + esc(r.effective_from) + '"></label>',
      '<button class="btn" data-close>ยกเลิก</button><button class="btn primary" id="doEnd">ยืนยันเลิกใช้</button>');
    $$('[data-close]', dlg).forEach(function (b) { b.addEventListener('click', function () { dlg.close(); }); });
    $('#doEnd').addEventListener('click', async function () {
      try { await api('POST', path || 'staff/rules/' + r.rule_id + '/end', { date: $('#endDate').value }); dlg.close(); loadPackages(); }
      catch (e) { flash($('#dlgMsg'), e.message); }
    });
  }

  /** เช็กประวัติตรวจใน HOSxP: ทั่วไป = ปีงบเดียวกัน · คลินิกพิเศษ = N เดือน (ผู้ใช้อนุมัติ 22/12/2569) */
  async function historyForm() {
    let s;
    try { s = await api('GET', 'staff/history-check'); } catch (e) { flash($('#pkgMsg'), e.message); return; }
    const opts = (s.options || []).filter(function (c) { return c.active || s.clinics.indexOf(c.code) >= 0; });
    const picked = function (c) { return s.clinics.length ? s.clinics.indexOf(c.code) >= 0 : c.chronic; };
    openDialog('เช็กประวัติตรวจใน HOSxP',
      '<form id="hcF"><label class="chk"><input type="checkbox" name="on"' + (s.enabled ? ' checked' : '') + '> <b>ไม่ให้ตรวจฟรีซ้ำ ถ้า HOSxP มีผลรายการนั้นแล้ว</b></label>' +
      '<p class="small muted">นับผล Lab ที่ยืนยันแล้วจากทุกแผนก ใช้คู่กับรอบตรวจของแต่ละเงื่อนไข ต้องผ่านทั้งสองข้อ</p>' +
      '<div class="hc-rules"><div><b>ผู้ป่วยทั่วไป</b><span>ตรวจแล้วในปีงบประมาณนี้ → ฟรีอีกครั้ง 1 ต.ค.</span></div>' +
      '<div><b>เบาหวาน ความดัน คลินิกพิเศษ</b><span>ตรวจแล้วภายใน <input type="number" name="months" min="1" max="24" value="' + s.months + '" required aria-label="จำนวนเดือน"> เดือน</span></div></div>' +
      (s.options === null ? '<p class="warnt">ฐานนี้ไม่มีข้อมูลคลินิกโรคเรื้อรัง (clinic.chronic) ทุกคนจึงใช้เกณฑ์ปีงบ</p>' :
        '<fieldset class="hc-set"><legend>คลินิกพิเศษ</legend><label class="chk"><input type="radio" name="mode" value=""' + (s.clinics.length ? '' : ' checked') + '> ทุกคลินิกที่ HOSxP ตั้งเป็นโรคเรื้อรัง (' + opts.filter(function (c) { return c.chronic; }).length + ' คลินิก)</label>' +
        '<label class="chk"><input type="radio" name="mode" value="pick"' + (s.clinics.length ? ' checked' : '') + '> เลือกคลินิกเอง</label>' +
        '<div id="hcPick"' + (s.clinics.length ? '' : ' hidden') + '><input type="search" id="hcQ" placeholder="ค้นหาคลินิก" aria-label="ค้นหาคลินิก"><div class="hc-list">' + opts.map(function (c) {
          return '<label class="chk" data-t="' + esc((c.code + ' ' + c.name).toLowerCase()) + '"><input type="checkbox" name="cl" value="' + esc(c.code) + '"' + (picked(c) ? ' checked' : '') + '> ' +
            esc((c.name.indexOf(c.code) >= 0 ? '' : c.code + ' ') + c.name) + (c.chronic ? ' <span class="badge">โรคเรื้อรัง</span>' : '') + '</label>';
        }).join('') + '</div></div></fieldset>') + '</form>',
      '<button class="btn" data-close>ยกเลิก</button><button class="btn primary" id="hcSave">บันทึก</button>');
    const f = $('#hcF');
    f.addEventListener('submit', function (e) { e.preventDefault(); $('#hcSave').click(); });
    $$('[name=mode]', f).forEach(function (r) { r.addEventListener('change', function () { $('#hcPick').hidden = f.mode.value !== 'pick'; }); });
    if ($('#hcQ')) $('#hcQ').addEventListener('input', function () {
      const q = this.value.trim().toLowerCase();
      $$('[data-t]', f).forEach(function (l) { l.hidden = q !== '' && l.dataset.t.indexOf(q) < 0; });
    });
    $('#hcSave').addEventListener('click', async function () {
      const pick = f.mode && f.mode.value === 'pick';
      const clinics = pick ? $$('[name=cl]:checked', f).map(function (c) { return c.value; }) : s.options === null ? s.clinics : [];
      if (pick && !clinics.length) { flash($('#dlgMsg'), 'เลือกอย่างน้อย 1 คลินิก'); return; }
      try {
        const r = await api('PUT', 'staff/history-check', { enabled: f.on.checked, months: Number(f.months.value), clinics: clinics });
        dlg.close();
        flash($('#pkgMsg'), r.enabled ? 'บันทึกแล้ว: ทั่วไปเช็กในปีงบ · คลินิกพิเศษเช็ก ' + r.months + ' เดือน' : 'ปิดการเช็กประวัติ HOSxP แล้ว ใช้เฉพาะรอบตรวจของเงื่อนไข', true);
      } catch (e) { flash($('#dlgMsg'), e.message); }
    });
  }

  function previewForm() {
    openDialog('ทดลองกฎกับผู้ป่วย',
      '<p class="muted">ดูว่าตู้จะแสดงรายการใดให้ผู้ป่วย ณ วันที่ที่เลือก (ใช้ฟังก์ชันเดียวกับตู้และรายงานเคลม)</p>' +
      '<div class="bar"><label class="f">เลขบัตรประชาชน<input type="text" id="pvCid" inputmode="numeric" maxlength="13"></label>' +
      '<label class="f">ณ วันที่<input type="date" id="pvDate" value="' + esc(me.today) + '"></label>' +
      '<button class="btn primary" id="pvGo" style="align-self:end">ตรวจสอบ</button></div><div id="pvOut"></div>');
    $('#pvGo').addEventListener('click', async function () {
      const out = $('#pvOut');
      try {
        const d = await api('POST', 'staff/rules/preview', { cid: $('#pvCid').value, date: $('#pvDate').value });
        const p = d.patient;
        out.innerHTML = '<div class="card"><b>' + esc(p.name) + '</b> HN ' + esc(p.hn) + ' · อายุ ' + p.age + ' ปี · ' + esc(p.right_name) + ' (' + esc(p.right_group) + ')' +
          '<h3>ตรวจฟรี</h3>' + (d.free.map(function (r) { return '<div>✓ ' + esc(r.item_name) + ' <span class="small muted">' + (r.pkg_rule_id ? 'เงื่อนไข Package #' + r.pkg_rule_id : 'กฎ #' + r.rule_id) + ' · ' + esc(r.package_name) + '</span></div>'; }).join('') || '<div class="muted">ไม่มี</div>') +
          '<h3>ยังไม่ครบรอบ</h3>' + (d.notDue.map(function (r) { return '<div>• ' + esc(r.item_name) + ' <span class="small muted">' + esc(r.reason_text) + ' · ตรวจล่าสุด ' + td(r.last_date) + ' · ' + (r.next_date ? 'ได้อีก ' + td(r.next_date) : 'ตรวจได้ครั้งเดียว') + '</span></div>'; }).join('') || '<div class="muted">ไม่มี</div>') + '</div>';
      } catch (e) { flash(out, e.message); }
    });
  }

  // ====================== Slot นัด ======================
  // แท็บนัดตรวจสุขภาพอยู่ใน previsit.js (ส่งตัวช่วยของหน้านี้ไปให้)
  // หน้าแรก: Dashboard การจองผ่านตู้ (dashboard.js)
  function loadRegistry() { RegistryTab.load({ reread: rereadPath, main: main, api: api, esc: esc, me: me, pd: pd, iso: iso, active: function () { return me && tab === 'reg'; } }); }

  // config hosxp_read = bms: หน้าเหล่านี้อ่าน HOSxP ผ่าน BMS Session เท่านั้น ล็อกอินด้วยรหัสผ่านต้องเชื่อมต่อก่อน
  const NEED_SESSION = ['pkg', 'slots', 'reg'];
  function renderNeedSession() {
    main.innerHTML = '<div class="login"><form class="card" id="bmsNeed"><h3>เชื่อมต่อ HOSxP ด้วย BMS Session</h3>' +
      '<p>หน้านี้อ่านข้อมูล HOSxP ผ่าน BMS Session วาง bms-session-id หรือลิงก์จาก HOSxP แล้วกดเชื่อมต่อ</p>' +
      '<label class="f">bms-session-id หรือลิงก์<input type="text" name="sid" autocomplete="off" spellcheck="false" required></label><div id="needMsg"></div>' +
      '<button class="btn primary">เชื่อมต่อด้วย BMS Session</button></form></div>';
    $('#bmsNeed').addEventListener('submit', async function (e) {
      e.preventDefault();
      const b = e.target.querySelector('button');
      b.disabled = true;
      try { await api('POST', 'staff/login-bms', { session_id: e.target.sid.value }); start(); } catch (err) { flash($('#needMsg'), err.message); b.disabled = false; }
    });
  }
  function loadBase() { BaseTab.load({ main: main, api: api, esc: esc, dialog: openDialog, dlg: dlg }); }
  function loadGuide() {
    GuideTab.load({ main: main, esc: esc, closed: me.closed_tabs || [], active: function () { return me && tab === 'guide'; },
      gotoTab: function (name) { show(name); window.scrollTo(0, 0); } });
  }
  function loadDashboard() { DashboardTab.load({ main: main, api: api, esc: esc }); }
  function loadPhr() {
    NhsoPhrTab.load({ reread: rereadPath, cidOnly: !!(me.bms && !me.bms.unmasked), main: main, api: api, esc: esc, dialog: openDialog, dlg: dlg, today: localToday, gotoTab: function (name) { const b = document.querySelector('[data-tab="' + name + '"]'); if (b) b.click(); } });
  }

  function loadPreVisits() {
    PreVisitTab.load({ main: main, dlg: dlg, api: api, esc: esc, flash: flash, hxError: hxError, openDialog: openDialog, me: me, pd: pd, iso: iso, fmtDay: fmtDay, fmtDate: fmtDate });
  }

  // Slot นัด = ตารางคิวของ HOSxP (opd_queue_schedule / opd_qs_slot / opd_qs_slot_summary) แบบ slot-admin
  // 1 แถว = วัน + ช่วงเวลา (opd_queue_slot) · คิวแยกประเภท (Walkin / นัดหมาย / Online) ตู้จองได้ทุกประเภท
  // คลินิก(+แพทย์) ที่เลือกดู/ตั้งค่า จำไว้ในเครื่อง · ว่าง = คลินิกของตู้ (hosxp_slot)
  st.qsClinic = localStorage.getItem('ck.slotClinic') || '';
  st.qsDoctor = localStorage.getItem('ck.slotDoctor') || '';
  function qsPick(clinic, doctor) {
    st.qsClinic = clinic || ''; st.qsDoctor = doctor || '';
    localStorage.setItem('ck.slotClinic', st.qsClinic); localStorage.setItem('ck.slotDoctor', st.qsDoctor);
  }
  function qsQuery() { return (st.qsClinic ? '&clinic=' + encodeURIComponent(st.qsClinic) : '') + (st.qsDoctor ? '&doctor=' + encodeURIComponent(st.qsDoctor) : ''); }
  function qsBody(o) { return Object.assign({ clinic: st.qsClinic, doctor: st.qsDoctor }, o || {}); }

  function slotsPath() { return 'staff/slots?month=' + iso(st.month).slice(0, 7) + qsQuery(); }
  async function loadSlots() {
    const path = slotsPath();
    freshNote();
    try {
      await rereadPath(path, async function (d) {
        if (path !== slotsPath()) return; // เปลี่ยนเดือน/คลินิกไปแล้ว
        st.slots = d.slots; st.holidays = d.holidays; st.qsCat = d.catalog;
        renderSlots();
        if (st.day) await loadBookings();
      });
    } catch (e) {
      if (path !== slotsPath()) return;
      if (st.qsClinic && e.code === 'NOT_FOUND') { qsPick('', ''); return loadSlots(); } // คลินิกที่จำไว้ไม่มีในฐานนี้แล้ว
      if (e.code === 'SLOT_NOT_CONFIGURED') { // เครื่องใหม่ยังไม่ได้ตั้งคลินิกของตู้: ให้ตั้งตรงนี้ได้เลย
        try {
          const k = await api('GET', 'staff/slots/kiosk');
          main.innerHTML = '<h2>Slot นัด</h2><p>ยังไม่ได้ตั้งคลินิกของตู้ เลือกคลินิกและแผนกก่อนเริ่มใช้งาน</p>' + kioskForm(k, k.clinics) + '<div id="clinicMsg"></div>';
          bindKioskForm(k);
          return;
        } catch (e2) { main.innerHTML = '<div class="errbox">' + esc(e2.message) + '</div>'; return; }
      }
      main.innerHTML = '<div class="errbox">' + esc(e.message) + '</div>';
    }
  }

  // คลินิกที่ตู้จอง + แผนกในใบนัด: เก็บในฐานระบบ ทุกเครื่องที่ใช้ฐานเดียวกันได้ค่าเดียวกัน (ผู้ใช้ขอ 22/12/2569)
  function kioskForm(k, clinics) {
    const row = function (x, cur) { return '<option value="' + esc(x.code) + '"' + (x.code === cur ? ' selected' : '') + '>' + esc(x.code + ' · ' + x.name) + '</option>'; };
    const has = function (list, cur) { return list.some(function (x) { return x.code === cur; }); };
    const deps = k.departments || [];
    const clinicOpts = (has(clinics, k.clinic) ? '' : '<option value="" selected disabled>' + (k.clinic ? esc(k.clinic) + ' · ไม่มีใน HOSxP' : 'เลือกคลินิก') + '</option>') +
      clinics.map(function (x) { return row(x, k.clinic); }).join('');
    const depOpts = '<option value="">ไม่ระบุแผนก</option>' +
      (k.depcode && !has(deps, k.depcode) ? '<option value="' + esc(k.depcode) + '" selected>' + esc(k.depcode) + ' · ไม่มีใน HOSxP</option>' : '') +
      deps.map(function (x) { return row(x, k.depcode); }).join('');
    const src = { screen: '<span class="badge ok">ใช้ร่วมกันทุกเครื่อง</span>', config: '<span class="badge warn">ค่าของเครื่องนี้เครื่องเดียว</span>' }[k.source] || '<span class="badge err">ยังไม่ได้ตั้ง</span>';
    return '<form class="card qs-kiosk" id="kioskF"><div class="qs-kiosk-h"><b>คลินิกของตู้</b>' + src + '</div>' +
      '<label class="f">คลินิกที่ตู้จอง<select name="clinic" required>' + clinicOpts + '</select></label>' +
      '<label class="f">แผนกในใบนัด<select name="depcode">' + depOpts + '</select></label>' +
      '<button class="btn' + (k.source === 'screen' ? '' : ' primary') + '">บันทึก</button>' +
      (k.source === 'screen' ? '<button type="button" class="btn" id="kioskClr" title="ลบค่านี้ แล้วให้แต่ละเครื่องใช้ค่าใน api/config.php ของตัวเอง">ใช้ค่าของแต่ละเครื่อง</button>' : '') + '</form>';
  }
  function bindKioskForm(k) {
    const f = $('#kioskF');
    const save = async function (clinic, depcode, msg) {
      const bs = f.querySelectorAll('button');
      bs.forEach(function (b) { b.disabled = true; });
      try {
        await api('PUT', 'staff/slots/kiosk', { clinic: clinic, depcode: depcode });
        qsPick('', ''); st.day = null; await loadSlots(); // กลับมาดูคลินิกของตู้
        flash($('#clinicMsg'), msg, true);
      } catch (err) { flash($('#clinicMsg'), err.message); bs.forEach(function (b) { b.disabled = false; }); }
    };
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      const c = f.clinic.value, name = f.clinic.selectedOptions[0].textContent;
      if (!c) return;
      if (k.clinic && c !== k.clinic && !confirm('เปลี่ยนคลินิกที่ตู้จองจาก ' + k.clinic + ' เป็น ' + name + '?\n\nมีผลกับทุกเครื่องที่ใช้ฐานระบบนี้ รวมถึงใบนัดที่ยังไม่ได้ส่งเข้า HOSxP')) return;
      save(c, f.depcode.value, 'ตู้จองคลินิก ' + name + ' แล้ว');
    });
    const clr = $('#kioskClr');
    if (clr) clr.addEventListener('click', function () {
      if (confirm('ลบค่าที่ใช้ร่วมกัน แล้วให้แต่ละเครื่องใช้คลินิกใน api/config.php ของตัวเอง?')) save('', '', 'แต่ละเครื่องใช้คลินิกใน api/config.php ของตัวเองแล้ว');
    });
  }

  /** ปิด API ตู้อยู่: ไม่มีปิดรับ/ผู้จองจากตู้ */
  function kioskOff() { return (me.closed_tabs || []).indexOf('pre') >= 0; }

  function daySlots(key) { return st.slots.filter(function (s) { return s.date === key; }); }
  function qsTypeName(id) {
    const t = (st.qsCat.types || []).filter(function (x) { return String(x.id) === String(id); })[0];
    return t ? t.name.replace(/^ผู้ป่วย\s*/, '') : 'ประเภท ' + id;
  }

  function renderSlots() {
    const base = st.month, cat = st.qsCat;
    const days = new Date(base.getFullYear(), base.getMonth() + 1, 0).getDate();
    let cells = DOW.map(function (x) { return '<div class="dow">' + x + '</div>'; }).join('');
    for (let i = 0; i < base.getDay(); i++) cells += '<div></div>';
    for (let n = 1; n <= days; n++) {
      const key = iso(new Date(base.getFullYear(), base.getMonth(), n));
      const s = daySlots(key);
      const hol = st.holidays.indexOf(key) >= 0;
      let info = '';
      if (s.length) {
        const cap = s.reduce(function (a, x) { return a + x.capacity; }, 0), bk = s.reduce(function (a, x) { return a + x.booked; }, 0);
        const closed = s.every(function (x) { return x.closed; });
        const pend = s.reduce(function (a, x) { return a + x.pending; }, 0);
        info = '<span class="u">คิว ' + bk + '/' + cap + '</span><div class="meter"><i class="' + (bk >= cap ? 'full' : '') + '" style="width:' + (cap ? Math.min(100, Math.round(bk * 100 / cap)) : 0) + '%"></i></div>' +
          (closed ? '<span class="badge err">ปิดรับ' + (pend ? ' · นัดค้าง ' + pend : '') + '</span>' : '');
      } else if (hol) info = '<span class="badge warn">วันหยุด</span>';
      cells += '<button class="d' + (s.length ? '' : ' none') + (st.day === key ? ' sel' : '') + '" data-day="' + key + '"><span class="n">' + n + '</span>' + info + '</button>';
    }
    const t = pd(me.today);
    const tomorrow = iso(new Date(t.getFullYear(), t.getMonth(), t.getDate() + 1));
    const set = cat.settings;
    const cl = (cat.clinics || []).filter(function (c) { return c.code === set.clinic; })[0] || { code: set.clinic, name: '', app_qs: null, tmpl_type: null };
    // คลินิกที่ตั้งไว้ให้ตู้ไม่มีใน HOSxP ฐานนี้: แสดงให้เห็น ไม่ปล่อยให้ช่องเลือกโชว์คลินิกแรกแทน
    const noClinic = !(cat.clinics || []).some(function (c) { return c.code === set.clinic; });
    const src = '<div class="small muted">ตารางคิว HOSxP ฐาน <b>' + esc(cat.database) + '</b> · doctor_code ' + esc(set.doctor_code) + ' · เลขคิวขึ้นต้น ' + (cat.prefix ? esc(cat.prefix) : '<span class="badge warn">ยังไม่ได้ตั้ง</span>') + ' ' +
      (cat.writable ? '<span class="badge ok">เปิด/แก้ตารางได้</span>' : '<span class="badge warn">อ่านอย่างเดียว: ' + esc(cat.write_note || 'ฐานไม่อยู่ใน write_test_databases') + '</span>') +
      (set.kiosk ? (noClinic ? ' <span class="badge err" title="แก้ที่การ์ด คลินิกของตู้ ด้านล่าง">ตู้จองคลินิก ' + esc(set.clinic) + ' ซึ่งไม่มีใน HOSxP</span>' : ' <span class="badge ok">คลินิกที่ตู้จอง</span>') : ' <span class="badge">ตู้ไม่ได้จองคลินิกนี้ (ตู้จองคลินิก ' + esc(cat.kiosk_clinic) + ')</span>') + '</div>';
    const clinicOpts = (noClinic ? '<option value="' + esc(set.clinic) + '" selected>' + esc(set.clinic) + ' · ไม่มีคลินิกนี้ใน HOSxP</option>' : '') + (cat.clinics || []).map(function (c) {
      return '<option value="' + esc(c.code) + '"' + (c.code === set.clinic ? ' selected' : '') + '>' + esc(c.code + ' · ' + c.name) + (c.kiosk ? ' (ตู้)' : '') + (c.app_qs ? ' · จองคิวผ่านแอป' : '') + '</option>';
    }).join('');
    const docOpts = (cat.doctors || []).map(function (d) { return '<option value="' + esc(d.code) + '">' + esc(d.name) + '</option>'; }).join('');
    const appQs = cl.app_qs === null || cl.app_qs === undefined ? '<span class="small muted">ฐานนี้ไม่มีช่องเปิดจองคิวผ่านแอป (clinic.use_app_qs_slot)</span>' :
      '<span class="badge ' + (cl.app_qs ? 'ok' : 'warn') + '">จองคิวผ่านแอป ' + (cl.app_qs ? 'เปิด' : 'ปิด') + '</span>' +
      (cat.writable ? '<button type="button" class="btn sm' + (cl.app_qs ? ' danger' : ' primary') + '" id="appQsBtn" data-on="' + (cl.app_qs ? '0' : '1') + '">' + (cl.app_qs ? 'ปิดจองคิวผ่านแอป' : 'เปิดจองคิวผ่านแอป') + '</button>' : '');
    const pick = kioskForm(cat.kiosk, cat.clinics || []) + '<form class="card" id="clinicF"><div class="bar" style="align-items:end">' +
      '<label class="f grow" style="min-width:320px">คลินิกที่ดูตารางอยู่<select name="clinic">' + clinicOpts + '</select></label>' +
      '<label class="f">แพทย์ (คลินิกแบบ คลินิก:แพทย์)<input type="text" name="doctor" list="qsDocs" value="' + esc(st.qsDoctor) + '" placeholder="ว่าง = ทั้งคลินิก" style="width:200px"></label>' +
      '<datalist id="qsDocs">' + docOpts + '</datalist>' +
      '<button class="btn">ดูตาราง</button><div class="bar" style="align-items:center">' + appQs + '</div>' +
      (cl.tmpl_type === 3 && !st.qsDoctor ? '<div class="small muted" style="flex-basis:100%">คลินิกนี้ใน HOSxP ตั้งเป็นตารางแบบ คลินิก:แพทย์ (เช่น ' + esc(set.clinic) + ':รหัสแพทย์) ใส่รหัสแพทย์เพื่อดู/เปิดตารางของแพทย์คนนั้น</div>' : '') +
      '</div></form>' +
      // HOSxP ตั้งไว้แล้ว = ใช้ตามนั้น แก้จากหน้านี้ไม่ได้
      (cat.writable && cat.prefix_source !== 'hosxp' ? '<form class="card bar qs-prefix" id="prefixF"><label class="f">เลขคิวขึ้นต้นด้วย<input type="text" name="prefix" value="' + esc(cat.prefix || '') + '" maxlength="5" pattern="[A-Za-z]{1,5}" placeholder="เช่น HC" autocomplete="off" required></label>' +
        '<button class="btn' + (cat.prefix ? '' : ' primary') + '">บันทึก</button><span class="small muted">' + (cat.prefix ? 'คิวใบแรกของวัน = ' + esc(cat.prefix) + '001' : 'คลินิกนี้ยังไม่ได้ตั้งใน HOSxP ต้องตั้งก่อนเปิดตารางคิว') + '</span></form>' : '') +
      '<div id="clinicMsg"></div>';
    main.innerHTML = '<div class="bar"><div class="grow"><h2>Slot นัด · ' + esc(cl.code + (cl.name ? ' ' + cl.name : '')) + (st.qsDoctor ? ' · แพทย์ ' + esc(st.qsDoctor) : '') + '</h2>' + src + '</div>' +
      '<button class="btn sm" id="pm" aria-label="เดือนก่อนหน้า">‹</button><b style="min-width:140px;text-align:center">' + fmtMonth.format(base) + '</b><button class="btn sm" id="nm" aria-label="เดือนถัดไป">›</button></div>' +
      pick + '<div class="split"><div class="card">' +
      // ชื่อเดือนบนปฏิทิน (ผู้ใช้ขอ 21/12/2569)
      '<div class="cal-head"><button class="btn sm" data-mnav="-1" aria-label="เดือนก่อนหน้า">‹</button>' +
      '<h3 class="cal-month">' + fmtMonth.format(base) + '</h3><button class="btn sm" data-mnav="1" aria-label="เดือนถัดไป">›</button>' +
      (iso(base).slice(0, 7) !== me.today.slice(0, 7) ? '<button class="btn sm" data-mnav="0">เดือนนี้</button>' : '') + '</div>' +
      '<div class="cal">' + cells + '</div></div><div id="dayPanel" class="card"><p class="muted">คลิกวันที่ในปฏิทินเพื่อดูคิว เพิ่ม/ลดคิว' + (kioskOff() ? '' : ' ปิดรับ หรือดูรายชื่อผู้จอง') + '</p></div></div>' +
      (cat.writable ? genForm(tomorrow) : '');

    $('#pm').addEventListener('click', function () { st.month = new Date(base.getFullYear(), base.getMonth() - 1, 1); st.day = null; loadSlots(); });
    $('#nm').addEventListener('click', function () { st.month = new Date(base.getFullYear(), base.getMonth() + 1, 1); st.day = null; loadSlots(); });
    $$('[data-mnav]').forEach(function (b) {
      b.addEventListener('click', function () {
        const k = +b.dataset.mnav, t = pd(me.today);
        st.month = k ? new Date(base.getFullYear(), base.getMonth() + k, 1) : new Date(t.getFullYear(), t.getMonth(), 1);
        st.day = null; loadSlots();
      });
    });
    $$('[data-day]').forEach(function (b) { b.addEventListener('click', function () { st.day = b.dataset.day; renderSlots(); loadBookings(); }); });
    const cf = $('#clinicF');
    cf.clinic.addEventListener('change', function () { cf.doctor.value = ''; qsPick(cf.clinic.value, ''); st.day = null; loadSlots(); });
    cf.addEventListener('submit', function (e) { e.preventDefault(); qsPick(cf.clinic.value, cf.doctor.value.trim()); st.day = null; loadSlots(); });
    bindKioskForm(cat.kiosk);
    const pf = $('#prefixF');
    if (pf) pf.addEventListener('submit', async function (e) {
      e.preventDefault();
      try { const r = await api('PUT', 'staff/slots/prefix', qsBody({ prefix: pf.prefix.value })); await loadSlots(); flash($('#clinicMsg'), 'เลขคิวของคลินิก ' + cl.code + ' ขึ้นต้นด้วย ' + r.prefix + ' แล้ว', true); }
      catch (err) { flash($('#clinicMsg'), err.message); }
    });
    const wb = $('#appQsBtn');
    if (wb) wb.addEventListener('click', async function () {
      const on = wb.dataset.on === '1';
      if (!confirm((on ? 'เปิด' : 'ปิด') + 'จองคิวผ่านแอปของคลินิก ' + cl.code + ' ' + cl.name + '\n(แก้ clinic.use_app_qs_slot เป็น ' + (on ? 'Y' : 'N') + ' ในฐาน ' + cat.database + ')?')) return;
      wb.disabled = true;
      try { await api('PUT', 'staff/slots/clinics/' + encodeURIComponent(cl.code) + '/app-qs', { app_qs: on }); await loadSlots(); flash($('#clinicMsg'), (on ? 'เปิด' : 'ปิด') + 'จองคิวผ่านแอปของคลินิก ' + cl.code + ' แล้ว', true); }
      catch (err) { flash($('#clinicMsg'), err.message); wb.disabled = false; }
    });
    if (cat.writable) bindGenForm();
  }

  // ฟอร์มเปิดตารางคิวเป็นช่วงวัน: เลือกช่วงเวลา (opd_queue_slot) + จำนวนคิวต่อประเภท
  function genForm(tomorrow) {
    const cat = st.qsCat;
    const head = '<tr><th>ใช้</th><th>ช่วงเวลา (HOSxP)</th>' + cat.types.map(function (t) { return '<th>' + esc(qsTypeName(t.id)) + '</th>'; }).join('') + '<th>รวม</th></tr>';
    const rows = cat.periods.map(function (p) {
      return '<tr data-line="' + p.id + '"><td><label class="chk"><input type="checkbox" name="use" aria-label="ใช้ช่วง ' + esc(p.name) + '"></label></td><td>' + esc(p.name) +
        '<div class="small muted">' + esc(p.period.replace('-', '–')) + '</div></td>' + cat.types.map(function (t) {
          return '<td><input type="number" min="0" max="300" value="0" data-type="' + t.id + '" style="width:84px" aria-label="' + esc(qsTypeName(t.id)) + '"></td>';
        }).join('') + '<td data-sum>0</td></tr>';
    }).join('');
    return '<form class="card" id="genF"><h3>เปิดตารางคิวตามช่วงวันที่</h3>' +
      '<div class="bar"><label class="f">ตั้งแต่<input type="date" name="from" min="' + tomorrow + '" required></label><label class="f">ถึง<input type="date" name="to" min="' + tomorrow + '" required></label>' +
      '<div class="f"><span>วันในสัปดาห์</span><div class="bar">' + [1, 2, 3, 4, 5, 6, 7].map(function (d) {
        return '<label class="chk"><input type="checkbox" name="wd" value="' + d + '"' + (d <= 5 ? ' checked' : '') + '>' + DOW[d % 7] + '</label>';
      }).join('') + '</div></div></div>' +
      '<div class="tbl" style="max-height:none"><table><thead>' + head + '</thead><tbody>' + rows + '</tbody></table></div>' +
      '<div class="bar"><span class="small muted grow">สร้างครบ 3 ชั้นแบบ HOSxP (ใบเปิดตรวจ · คิวรายใบ · สรุปรายวัน) · ข้ามวันหยุดในตาราง holiday และวัน+ช่วงที่มีตารางอยู่แล้ว (ไม่เขียนทับ) · เวลาต่อคิว = ช่วงเวลา ÷ จำนวนคิว</span>' +
      '<button class="btn primary">เปิดตารางคิว</button></div><div id="genMsg"></div></form>';
  }

  function bindGenForm() {
    const f = $('#genF');
    $$('[data-line]', f).forEach(function (tr) {
      const sum = function () {
        const n = $$('[data-type]', tr).reduce(function (a, i) { return a + (Number(i.value) || 0); }, 0);
        tr.querySelector('[data-sum]').textContent = n;
        if (n > 0) tr.querySelector('[name=use]').checked = true;
      };
      $$('[data-type]', tr).forEach(function (i) { i.addEventListener('input', sum); });
    });
    f.addEventListener('submit', async function (e) {
      e.preventDefault();
      const lines = $$('[data-line]', f).filter(function (tr) { return tr.querySelector('[name=use]').checked; }).map(function (tr) {
        const limits = {};
        $$('[data-type]', tr).forEach(function (i) { if (Number(i.value) > 0) limits[i.dataset.type] = Number(i.value); });
        return { slot_id: Number(tr.dataset.line), limits: limits };
      });
      const weekdays = $$('[name=wd]:checked', f).map(function (c) { return Number(c.value); });
      const btn = f.querySelector('button.primary');
      btn.disabled = true;
      try {
        const r = await api('POST', 'staff/slots/generate', qsBody({ from: f.from.value, to: f.to.value, weekdays: weekdays, lines: lines }));
        await loadSlots();
        let msg = r.schedules ? 'เปิดตาราง ' + r.schedules + ' ช่วง · คิว ' + r.queues + ' ใบ (ขึ้นต้น ' + r.prefix + ') ลงฐาน ' + r.database : 'ไม่มีตารางใหม่ให้สร้าง';
        if (r.skipped_holidays.length) msg += ' · ข้ามวันหยุด ' + r.skipped_holidays.map(td).join(', ');
        if (r.skipped_existing.length) msg += ' · ข้ามที่มีตารางแล้ว ' + r.skipped_existing.length + ' ช่วง';
        flash($('#genMsg'), msg, true);
      } catch (err) { flash($('#genMsg'), err.message); btn.disabled = false; }
    });
  }

  async function loadBookings() {
    const panel = $('#dayPanel'), key = st.day;
    const s = daySlots(key), cat = st.qsCat, tomorrow = key > me.today;
    panel.innerHTML = '<p class="muted">กำลังโหลด…</p>';
    const kiosk = !!cat.settings.kiosk && !kioskOff(); // ปิดรับ/ผู้จองจากตู้ = เฉพาะคลินิกที่ตู้จอง
    let list = [];
    if (kiosk) { try { list = await api('GET', 'staff/bookings?date=' + key); } catch (e) { flash(panel, e.message); return; } }
    if (st.day !== key) return;
    const booked = list.filter(function (b) { return b.status === 'BOOKED'; });
    const closed = s.length && s.every(function (x) { return x.closed; });
    const typeOpts = cat.types.map(function (t) { return '<option value="' + t.id + '">' + esc(qsTypeName(t.id)) + '</option>'; }).join('');
    let html = '<div class="bar"><h3 class="grow">' + fmtDay.format(pd(key)) + '</h3>' +
      (s.length && kiosk ? '<button class="btn sm' + (closed ? '' : ' danger') + '" id="closeDay">' + (closed ? 'เปิดรับจากตู้ทั้งวัน' : 'ปิดรับจากตู้ทั้งวัน') + '</button>' : '') + '</div>';
    if (!s.length) html += '<p class="muted">ยังไม่มีตารางคิวของคลินิกนี้ใน HOSxP วันนี้' + (cat.writable ? ' ใช้ฟอร์ม "เปิดตารางคิว" ด้านล่าง' : '') + '</p>';
    s.forEach(function (x) {
      const types = Object.keys(x.types).map(function (id) {
        const t = x.types[id];
        return '<span class="badge">' + esc(qsTypeName(id)) + ' ' + t.used + '/' + t.total + '</span>';
      }).join('');
      html += '<div class="card" style="margin:10px 0;padding:14px" data-sched="' + x.schedule_id + '">' +
        '<div class="bar"><b class="grow">' + esc(x.name) + ' <span class="muted">(' + esc(x.period.replace('-', '–')) + ')</span></b>' +
        '<span class="badge' + (x.left ? ' ok' : ' err') + '">ว่าง ' + x.left + ' / ' + x.capacity + '</span></div>' +
        '<div>' + types + (x.kiosk ? '<span class="badge ok">จองจากตู้ ' + x.kiosk + '</span>' : '') + (x.ours ? '' : '<span class="badge warn">สร้างใน HOSxP</span>') + '</div>' +
        (kiosk ? '<div class="bar"><label class="chk"><input type="checkbox" data-closed="' + esc(x.period) + '"' + (x.closed ? ' checked' : '') + '> ปิดรับจากตู้ช่วงนี้</label></div>' : '') +
        (cat.writable && tomorrow ? '<div class="bar">' +
          '<label class="f">ประเภทคิว<select data-qtype>' + typeOpts + '</select></label>' +
          '<label class="f">จำนวน<input type="number" min="1" max="100" value="1" data-qn style="width:84px"></label>' +
          '<button class="btn sm" data-add style="align-self:end">+ เพิ่มคิว</button>' +
          '<button class="btn sm" data-rm style="align-self:end"' + (x.removable ? '' : ' disabled title="ลดได้เฉพาะคิวว่างที่สร้างจากหน้านี้"') + '>− ลดคิว (ลดได้ ' + x.removable + ')</button>' +
          (x.ours ? '<button class="btn sm danger" data-del style="align-self:end"' + (x.booked ? ' disabled title="มีคิวที่ถูกจองแล้ว"' : '') + '>ลบตารางนี้</button>' : '') +
          '</div>' : '') + '</div>';
    });
    html += '<div id="dayMsg"></div>' + (kiosk ? '<h3>ผู้จองจากตู้ (' + booked.length + ' คน)</h3>' : '');
    if (kiosk) html += list.length ? '<div class="tbl" style="max-height:340px"><table><thead><tr><th>เวลา</th><th>ผู้ป่วย</th><th>รายการ</th><th>สถานะ</th><th></th></tr></thead><tbody>' + list.map(function (b) {
      const active = b.status === 'BOOKED';
      return '<tr' + (active ? '' : ' class="dim"') + '><td>' + esc(b.slot_period.replace('-', '–')) + '</td><td>' + esc(b.name) + '<div class="small muted">HN ' + esc(b.hn) + ' · เลขที่นัด ' + b.booking_id + '</div></td>' +
        '<td class="small">' + esc(b.items.join(', ')) + '</td>' +
        '<td>' + (active ? (b.oapp_id ? '<span class="badge ok">บันทึกลง HOSxP แล้ว</span>' : '<span class="badge warn">ยังไม่บันทึกลง HOSxP</span>') : '<span class="badge">ยกเลิกแล้ว</span>') + '</td>' +
        '<td>' + (active ? '<button class="btn sm danger" data-cancel="' + b.booking_id + '">ยกเลิกนัด</button>' : '') + '</td></tr>';
    }).join('') + '</tbody></table></div>' : '<p class="muted">ยังไม่มีผู้จอง</p>';
    panel.innerHTML = html;

    const reload = async function (msg) { await loadSlots(); if (msg) flash($('#dayMsg'), msg, true); };
    const fail = function (e) { flash($('#dayMsg'), e.message); };
    $$('[data-closed]', panel).forEach(function (c) {
      c.addEventListener('change', async function () {
        try { await api('PUT', 'staff/slots/' + key + '/' + c.dataset.closed, { closed: c.checked }); reload((c.checked ? 'ปิดรับ' : 'เปิดรับ') + 'ช่วง ' + c.dataset.closed + ' แล้ว'); } catch (e) { fail(e); }
      });
    });
    $$('[data-sched]', panel).forEach(function (box) {
      const sid = box.dataset.sched;
      const add = box.querySelector('[data-add]'), rm = box.querySelector('[data-rm]'), del = box.querySelector('[data-del]');
      const n = function () { return Number(box.querySelector('[data-qn]').value) || 0; };
      const type = function () { return Number(box.querySelector('[data-qtype]').value); };
      if (add) add.addEventListener('click', async function () {
        try { const r = await api('POST', 'staff/slots/schedules/' + sid + '/queues', qsBody({ type_id: type(), add: n() })); reload('เพิ่มคิว ' + r.added + ' ใบแล้ว'); } catch (e) { fail(e); }
      });
      if (rm) rm.addEventListener('click', async function () {
        if (!confirm('ลดคิวว่างประเภท "' + qsTypeName(type()) + '" ' + n() + ' ใบ (ลบแถวใน HOSxP ด้วยเลขคิว)?')) return;
        try { const r = await api('POST', 'staff/slots/schedules/' + sid + '/queues', qsBody({ type_id: type(), remove: n() })); reload('ลดคิว ' + r.removed + ' ใบแล้ว'); } catch (e) { fail(e); }
      });
      if (del) del.addEventListener('click', async function () {
        if (!confirm('ลบตารางคิวช่วงนี้ทั้งหมดออกจาก HOSxP?')) return;
        try { const r = await api('DELETE', 'staff/slots/schedules/' + sid + '?x=1' + qsQuery()); reload('ลบตารางแล้ว (คิว ' + r.removed + ' ใบ)'); } catch (e) { fail(e); }
      });
    });
    const cd = $('#closeDay', panel);
    if (cd) cd.addEventListener('click', async function () {
      if (!closed && booked.length && !confirm('วันนี้มีผู้จองค้าง ' + booked.length + ' คน\nการปิดรับจะหยุดรับจองใหม่จากตู้เท่านั้น นัดเดิมยังอยู่ (ผู้ป่วยถือใบนัดแล้ว)\nกรุณาโทรแจ้งหรือยกเลิกนัดทีละคนถ้าจำเป็น\n\nปิดรับวันนี้?')) return;
      try { const r = await api('POST', 'staff/slots/' + key + '/close', { closed: !closed }); reload(closed ? 'เปิดรับแล้ว' : 'ปิดรับแล้ว · มีนัดค้าง ' + r.pending + ' คน'); }
      catch (e) { fail(e); }
    });
    $$('[data-cancel]', panel).forEach(function (b) {
      b.addEventListener('click', async function () {
        if (!confirm('ยกเลิกนัดเลขที่ ' + b.dataset.cancel + '? ระบบจะคืนคิวใน HOSxP ให้ช่วงเวลานั้น')) return;
        try { await api('POST', 'staff/bookings/' + b.dataset.cancel + '/cancel'); reload('ยกเลิกนัดแล้ว'); } catch (e) { fail(e); }
      });
    });
  }

  // ====================== ตรวจเคลม ======================
  function renderClaims() {
    const t = pd(me.today);
    const fyStart = iso(new Date(t.getMonth() >= 9 ? t.getFullYear() : t.getFullYear() - 1, 9, 1)); // ปีงบเริ่ม 1 ต.ค.
    main.innerHTML = '<div class="bar"><h2 class="grow">ตรวจเงื่อนไขเคลม lab ตรวจสุขภาพ (6 จุด)</h2></div>' +
      '<div class="card"><div class="bar">' +
      '<label class="f">ตั้งแต่<input type="date" id="cFrom" value="' + st.claimFrom + '"></label><label class="f">ถึง<input type="date" id="cTo" value="' + st.claimTo + '"></label>' +
      '<button class="btn sm" id="cMonth" style="align-self:end">เดือนนี้</button><button class="btn sm" id="cFy" style="align-self:end">ปีงบนี้ (ตั้งแต่ 1 ต.ค.)</button>' +
      '<label class="chk" style="align-self:end;min-height:40px"><input type="checkbox" id="cFail"' + (st.onlyFail ? ' checked' : '') + '> เฉพาะไม่ผ่าน</label>' +
      '<span class="grow"></span><button class="btn primary" id="cGo" style="align-self:end">ตรวจสอบ</button><a class="btn" id="cCsv" style="align-self:end;text-decoration:none">ส่งออก CSV</a></div>' +
      '<div class="small muted">นับเฉพาะ lab ที่สั่งใน visit ตรวจสุขภาพ (แผนกตามค่าตั้ง checkup_departments) · ใช้กฎชุดเดียวกับตู้</div></div><div id="cOut"></div>';
    function sync() {
      st.claimFrom = $('#cFrom').value; st.claimTo = $('#cTo').value; st.onlyFail = $('#cFail').checked;
      $('#cCsv').href = '../api/staff/claims.csv?from=' + st.claimFrom + '&to=' + st.claimTo + (st.onlyFail ? '&onlyFail=1' : '');
    }
    sync();
    ['cFrom', 'cTo', 'cFail'].forEach(function (id) { $('#' + id).addEventListener('change', sync); });
    $('#cMonth').addEventListener('click', function () { $('#cFrom').value = iso(new Date(t.getFullYear(), t.getMonth(), 1)); $('#cTo').value = me.today; sync(); runClaims(); });
    $('#cFy').addEventListener('click', function () { $('#cFrom').value = fyStart; $('#cTo').value = me.today; sync(); runClaims(); });
    $('#cGo').addEventListener('click', runClaims);
    if (st.claims) drawClaims();
  }

  async function runClaims() {
    const out = $('#cOut');
    out.innerHTML = '<p class="muted">กำลังตรวจ…</p>';
    try {
      st.claims = await api('GET', 'staff/claims?from=' + st.claimFrom + '&to=' + st.claimTo + (st.onlyFail ? '&onlyFail=1' : ''));
      drawClaims();
    } catch (e) { flash(out, e.message); }
  }

  function drawClaims() {
    const rows = st.claims, pass = rows.filter(function (r) { return r.pass; }).length;
    const yn = function (b) { return b ? '<span class="yes" title="ผ่าน">✓</span>' : '<span class="no" title="ไม่ผ่าน">✗</span>'; };
    $('#cOut').innerHTML = '<div class="bar"><span class="badge">ทั้งหมด ' + rows.length + '</span><span class="badge ok">ส่งเคลมได้ ' + pass + '</span><span class="badge err">ต้องแก้ไข ' + (rows.length - pass) + '</span></div>' +
      (rows.length ? '<div class="tbl"><table><thead><tr><th>วันรับบริการ</th><th>ผู้ป่วย</th><th>รายการ</th><th class="c">อายุ</th><th class="c">เพศ</th><th class="c">สิทธิ์</th><th class="c">รอบ</th><th class="c">รหัสเคลม</th><th class="c">ผล lab</th><th>ตรวจครั้งก่อน</th><th>สรุป</th></tr></thead><tbody>' +
      rows.map(function (r) {
        return '<tr><td>' + td(r.service_date) + '<div class="small muted">VN ' + esc(r.vn) + '</div></td><td>' + esc(r.patient_name) + '<div class="small muted">HN ' + esc(r.hn) + ' · ' + esc(r.right_group) + ' · ' + (r.age == null ? 'ไม่มีวันเกิดในระบบ' : r.age + ' ปี') + '</div></td>' +
          '<td>' + esc(r.item_name) + '<div class="small muted">' + esc(r.package_name) + '</div></td>' +
          '<td class="c">' + yn(r.ok_age) + '</td><td class="c">' + yn(r.ok_sex) + '</td><td class="c">' + yn(r.ok_right) + '</td><td class="c">' + yn(r.ok_interval) + '</td>' +
          '<td class="c">' + yn(r.ok_claim_code) + '</td><td class="c">' + yn(r.ok_result) + '</td><td>' + td(r.last_claimed) + (r.reason_text ? '<div class="small muted">' + esc(r.reason_text) + '</div>' : '') + '</td>' +
          '<td>' + (r.pass ? '<span class="badge ok">ส่งเคลมได้</span>' : '<span class="badge err">ต้องแก้ไข</span>') + '</td></tr>';
      }).join('') + '</tbody></table></div>' : '<p class="muted">ไม่พบรายการในช่วงวันที่นี้</p>');
  }

  // ====================== Map รหัสบริการ สปสช. -> ค่าบริการ / Lab / Lab Group / X-Ray ของ HOSxP ======================
  // รหัส (service_id) นำเข้าจาก JSON ผลเช็กสิทธิ์ที่เจ้าหน้าที่วาง/อัปโหลด เซิร์ฟเวอร์เก็บเฉพาะ service_list
  const NHSO_FILTERS = { all: 'ทั้งหมด', todo: 'ยังไม่จับคู่', done: 'จับคู่แล้ว', ignored: 'ไม่เกี่ยวกับตู้' };

  async function loadNhso() {
    main.innerHTML = '<p class="muted">กำลังโหลด…</p>';
    try {
      const d = await api('GET', 'staff/nhso-services');
      st.nhso = d.services;
      st.nhsoTypes = d.item_types;
      st.nhsoClasses = d.class_list || [];
      st.nhsoSearchSrc = d.search_src;   // 'direct' = ค้นรายการจากฐานตรงเสมอ
      st.nhsoSearchDb = d.search_db;
      st.nhsoFilter = st.nhsoFilter || 'all';
      st.nhsoQ = st.nhsoQ || '';
      renderNhso();
    } catch (e) { main.innerHTML = '<div class="errbox">' + esc(e.message) + '</div>'; }
  }

  function nhsoState(s) { return s.ignored ? 'ignored' : (s.items.length ? 'done' : 'todo'); }
  /** กลุ่มสิทธิ์ของรหัสบริการ (class_id + class_name จาก สปสช.) */
  function nhsoClassKey(s) { return (s.class_id || '').toUpperCase(); }
  function nhsoClassLabel(s) {
    const c = (st.nhsoClasses || []).find(function (x) { return x.class_id === nhsoClassKey(s); });
    return [s.class_id, c ? c.class_name : s.class_name].filter(Boolean).join(' · ') || 'ไม่ระบุกลุ่ม';
  }

  /** กลุ่มบริการตามไฟล์ สปสช. (PCHECK_PHR_BENEFIT) กลุ่มชื่อเดียวกันที่ไฟล์แยกเลขไว้ (เช่น 15 กับ 33_KTB) นับเป็นกลุ่มเดียว */
  function nhsoGroupKey(g) { return g.main + '|' + g.name; }
  function nhsoGroupLabel(g) { return (g.name || 'ไม่มีชื่อกลุ่ม') + (g.name.slice(-g.main.length - 2) === '(' + g.main + ')' ? '' : ' (' + g.main + ')'); }

  function renderNhso() {
    const all = st.nhso, n = { all: all.length, todo: 0, done: 0, ignored: 0 };
    all.forEach(function (s) { n[nhsoState(s)]++; });
    const classes = {};
    (st.nhsoClasses || []).forEach(function (c) { classes[c.class_id] = { label: c.class_id + ' · ' + c.class_name, n: 0, todo: 0 }; });
    all.forEach(function (s) {
      (s.class_ids && s.class_ids.length ? s.class_ids : [nhsoClassKey(s)]).forEach(function (k) {
        classes[k] = classes[k] || { label: k || 'ไม่ระบุกลุ่ม', n: 0, todo: 0 }; classes[k].n++; if (nhsoState(s) === 'todo') classes[k].todo++;
      });
    });
    if (st.nhsoClass && !classes[st.nhsoClass]) st.nhsoClass = '';
    const groups = {};
    all.forEach(function (s) {
      const seen = {};
      (s.groups || []).forEach(function (g) {
        const k = nhsoGroupKey(g);
        if (seen[k]) return;
        seen[k] = true;
        groups[k] = groups[k] || { label: nhsoGroupLabel(g), sort: g.sort, n: 0, todo: 0 };
        groups[k].sort = Math.min(groups[k].sort, g.sort);
        groups[k].n++;
        if (nhsoState(s) === 'todo') groups[k].todo++;
      });
    });
    if (st.nhsoGroup && !groups[st.nhsoGroup]) st.nhsoGroup = '';
    st.nhsoGroupInfo = groups;
    main.innerHTML =
      '<div id="nhMsg"></div><section class="card" id="nhImportBox" hidden><h3>นำเข้ารหัสบริการจากผลเช็กสิทธิ์ สปสช.</h3>' + // ซ่อนไว้ (ผู้ใช้ขอ 23/12/2569) เอา hidden ออก = กลับมาใช้
      '<p class="small muted">วางคำตอบ JSON ของบริการเช็กสิทธิ์ (ที่มี service_list) หรือเลือกไฟล์ ระบบเก็บเฉพาะรหัสและชื่อบริการ ไม่เก็บเลขบัตร ชื่อ หรือวันเกิด · นำเข้าซ้ำหลายคนได้ รหัสเดิมจะอัปเดตชื่อ</p>' +
      '<label class="f">JSON<textarea id="nhText" rows="5" spellcheck="false" placeholder="{&quot;status&quot;:&quot;200&quot;, &quot;JsonContent&quot;:{ … &quot;service_list&quot;:[ … ]}}"></textarea></label>' +
      '<div class="bar"><label class="btn">เลือกไฟล์ JSON / TXT<input type="file" id="nhFile" accept=".json,.txt,application/json,text/plain" hidden></label>' +
      '<button class="btn primary" id="nhImport">นำเข้า</button><span class="small muted" id="nhFileName"></span></div></section>' +
      nhsoClassCard() +
      '<section class="card"><div class="bar"><h3 class="grow">รหัสบริการ ' + n.all + ' รายการ</h3>' +
      '<button type="button" class="btn primary" id="nhAuto">จับคู่อัตโนมัติ</button>' +
      (Object.keys(groups).length ? '<label class="f">กลุ่มบริการ<select id="nhGroup"><option value="">ทุกกลุ่มบริการ</option>' +
      Object.keys(groups).sort(function (a, b) { return groups[a].sort - groups[b].sort; }).map(function (k) {
        return '<option value="' + esc(k) + '"' + (st.nhsoGroup === k ? ' selected' : '') + '>' + esc(groups[k].label) + ' · ' + groups[k].n + (groups[k].todo ? ' · ยังไม่จับคู่ ' + groups[k].todo : '') + '</option>';
      }).join('') + '</select></label>' : '') +
      '<label class="f">กลุ่มสิทธิ์ (class_name)<select id="nhClass"><option value="">ทุกกลุ่มสิทธิ์ (' + all.length + ')</option>' +
      Object.keys(classes).sort(function (a, b) { return classes[a].label.localeCompare(classes[b].label, 'th'); }).map(function (k) {
        return '<option value="' + esc(k) + '"' + (st.nhsoClass === k ? ' selected' : '') + '>' + esc(classes[k].label) + ' (' + classes[k].n + (classes[k].todo ? ' · ยังไม่จับคู่ ' + classes[k].todo : '') + ')</option>';
      }).join('') + '</select></label>' +
      '<label class="f">ค้นหา<input type="text" id="nhQ" value="' + esc(st.nhsoQ) + '" placeholder="รหัส ชื่อบริการ หรือชื่อ Lab" autocomplete="off"></label></div>' +
      '<div class="bar" role="group" aria-label="กรอง">' + Object.keys(NHSO_FILTERS).map(function (k) {
        return '<button class="btn sm' + (st.nhsoFilter === k ? ' primary' : '') + '" data-nf="' + k + '" aria-pressed="' + (st.nhsoFilter === k) + '">' + NHSO_FILTERS[k] + ' (' + n[k] + ')</button>';
      }).join('') + '</div><div id="nhList"></div></section>';

    $('#nhFile').addEventListener('change', function (e) {
      const f = e.target.files[0];
      if (!f) return;
      const r = new FileReader();
      r.onload = function () { $('#nhText').value = r.result; $('#nhFileName').textContent = f.name; };
      r.readAsText(f, 'utf-8');
    });
    $('#nhAuto').addEventListener('click', function (e) { nhsoAutoMap(e.currentTarget); });
    $('#nhImport').addEventListener('click', async function (e) {
      const text = $('#nhText').value;
      if (!text.trim()) { flash($('#nhMsg'), 'วาง JSON หรือเลือกไฟล์ก่อน'); return; }
      e.target.disabled = true;
      try {
        const r = await api('POST', 'staff/nhso-services/import', { text: text });
        $('#nhText').value = ''; // มีข้อมูลรายบุคคล ไม่เก็บไว้บนจอ
        st.nhsoMsg = 'นำเข้า ' + r.total + ' รหัส: ใหม่ ' + r.new + ' · มีอยู่แล้ว ' + r.existing + (r.new ? ' (' + r.new_ids.join(', ') + ')' : '');
        if (r.new) st.nhsoFilter = 'todo';
        await loadNhso();
      } catch (err) { flash($('#nhMsg'), err.message); e.target.disabled = false; }
    });
    if (st.nhsoMsg) { flash($('#nhMsg'), st.nhsoMsg, true); st.nhsoMsg = ''; }
    $$('[data-nf]').forEach(function (b) { b.addEventListener('click', function () { st.nhsoFilter = b.dataset.nf; renderNhso(); }); });
    $$('[data-ncls]').forEach(function (b) { b.addEventListener('click', function () { nhsoClassForm((st.nhsoClasses || []).find(function (c) { return c.class_id === b.dataset.ncls; })); }); });
    $('#nhClsAdd').addEventListener('click', function () { nhsoClassForm(null); });
    $('#nhQ').addEventListener('input', function (e) { st.nhsoQ = e.target.value; renderNhsoList(); });
    if ($('#nhGroup')) $('#nhGroup').addEventListener('change', function (e) { st.nhsoGroup = e.target.value; renderNhsoList(); });
    $('#nhClass').addEventListener('change', function (e) { st.nhsoClass = e.target.value; renderNhsoList(); });
    renderNhsoList();
  }

  /** ตารางกลุ่มสิทธิ์ สปสช. (class_id) ที่ใช้เป็นตัวเลือกเงื่อนไขสิทธิ์ใน Package */
  function nhsoClassCard() {
    const list = st.nhsoClasses || [];
    return '<section class="card"><div class="bar"><h3 class="grow">กลุ่มสิทธิ์ สปสช. (class_id) ' + list.length + ' กลุ่ม</h3>' +
      '<button class="btn" id="nhClsAdd">+ เพิ่มกลุ่มสิทธิ์</button></div>' +
      '<p class="small muted">ตัวเลือก "กลุ่มสิทธิ์ สปสช." ในเงื่อนไขของ Package · เพิ่ม/แก้ชื่อเองได้ (ชื่อที่แก้เองจะไม่ถูกไฟล์ทับ) · ตู้ใช้เงื่อนไขนี้เมื่อเช็ก สปสช. ได้ ถ้าเช็กไม่ได้จะใช้กฎ HOSxP</p>' +
      (list.length ? '<div class="tbl"><table><thead><tr><th>class_id</th><th>ชื่อกลุ่ม</th><th>รหัสบริการ</th><th>ที่มา</th><th></th></tr></thead><tbody>' +
        list.map(function (c) {
          return '<tr' + (c.active ? '' : ' class="muted"') + '><td><b>' + esc(c.class_id) + '</b></td><td>' + esc(c.class_name) + (c.note ? '<div class="small muted">' + esc(c.note) + '</div>' : '') + '</td>' +
            '<td>' + c.count + '</td><td>' + (c.source === 'manual' ? '<span class="badge">ตั้งเอง</span>' : '<span class="badge ok">จากไฟล์</span>') + (c.active ? '' : ' <span class="badge">ปิดใช้</span>') + '</td>' +
            '<td><button class="btn sm" data-ncls="' + esc(c.class_id) + '">แก้ไข</button></td></tr>';
        }).join('') + '</tbody></table></div>' : '<p class="muted">ยังไม่มีกลุ่มสิทธิ์ สร้างข้อมูลตัวเลือกที่เมนูตั้งค่า หรือกด "+ เพิ่มกลุ่มสิทธิ์"</p>') + '</section>';
  }

  function nhsoClassForm(c) {
    const v = c || { class_id: '', class_name: '', note: '', active: true };
    openDialog(c ? 'แก้กลุ่มสิทธิ์ ' + c.class_id : 'เพิ่มกลุ่มสิทธิ์ สปสช.',
      '<form id="ncF" class="grid">' +
      '<label class="f">รหัสกลุ่ม (class_id)<input type="text" name="class_id" maxlength="10" pattern="[A-Za-z0-9_\\-]+" value="' + esc(v.class_id) + '"' + (c ? ' readonly' : ' required') + ' placeholder="เช่น RDA" style="text-transform:uppercase"></label>' +
      '<label class="f span3">ชื่อกลุ่ม (class_name)<input type="text" name="class_name" maxlength="200" value="' + esc(v.class_name) + '" required></label>' +
      '<label class="f span4">หมายเหตุ<input type="text" name="note" maxlength="250" value="' + esc(v.note || '') + '"></label>' +
      '<label class="chk span4"><input type="checkbox" name="active"' + (v.active ? ' checked' : '') + '> เปิดใช้ (แสดงเป็นตัวเลือกในเงื่อนไข Package)</label></form>',
      '<button class="btn" data-close>ยกเลิก</button><button class="btn primary" id="ncSave">บันทึก</button>');
    $('#ncSave').addEventListener('click', async function (e) {
      const f = $('#ncF');
      if (!f.reportValidity()) return;
      e.target.disabled = true;
      try {
        await api('POST', 'staff/nhso-classes', { class_id: f.class_id.value.trim().toUpperCase(), class_name: f.class_name.value.trim(), note: f.note.value.trim(), active: f.active.checked });
        dlg.close();
        st.nhsoMsg = 'บันทึกกลุ่มสิทธิ์ ' + f.class_id.value.trim().toUpperCase() + ' แล้ว';
        loadNhso();
      } catch (err) { flash($('#dlgMsg'), err.message); e.target.disabled = false; }
    });
  }

  function renderNhsoList() {
    const q = st.nhsoQ.trim().toLowerCase();
    const rows = st.nhso.filter(function (s) {
      if (st.nhsoFilter !== 'all' && nhsoState(s) !== st.nhsoFilter) return false;
      if (st.nhsoClass && (s.class_ids || [nhsoClassKey(s)]).indexOf(st.nhsoClass) < 0) return false;
      if (st.nhsoGroup && !(s.groups || []).some(function (g) { return nhsoGroupKey(g) === st.nhsoGroup; })) return false;
      if (!q) return true;
      return (s.service_id + ' ' + s.service_name + ' ' + (s.class_name || '') + ' ' + (s.groups || []).map(function (g) { return g.main + ' ' + g.name; }).join(' ') + ' ' + s.items.map(function (i) { return i.name; }).join(' ')).toLowerCase().indexOf(q) >= 0;
    });
    const box = $('#nhList');
    if (!st.nhso.length) { box.innerHTML = '<p class="muted">ยังไม่มีรหัสบริการ สร้างข้อมูลตัวเลือกได้ที่เมนูตั้งค่า</p>'; return; }
    if (!rows.length) { box.innerHTML = '<p class="muted">ไม่พบรายการ</p>'; return; }
    // ไม่ได้กรองกลุ่มสิทธิ์ = เรียงและคั่นตามกลุ่มบริการของไฟล์ สปสช. (รหัสที่ไม่อยู่ในไฟล์ไว้ท้าย ตามกลุ่มสิทธิ์)
    const own = function (s) { return st.nhsoGroup ? s.groups.find(function (g) { return nhsoGroupKey(g) === st.nhsoGroup; }) : (s.groups || [])[0]; };
    const pos = function (s) { const g = own(s); return g ? st.nhsoGroupInfo[nhsoGroupKey(g)].sort : 999; };
    if (!st.nhsoClass) rows.sort(function (a, b) { return pos(a) - pos(b); });
    let lastClass = null;
    box.innerHTML = '<div class="tbl"><table><thead><tr><th>รหัส</th><th>บริการ สปสช.</th><th>รายการ HOSxP</th><th></th></tr></thead><tbody>' +
      rows.map(function (s) {
        const g = st.nhsoClass ? null : own(s), k = g ? 'g:' + nhsoGroupKey(g) : st.nhsoClass || nhsoClassKey(s);
        const head = k !== lastClass ? '<tr><th colspan="4" style="background:var(--blue-soft,#EAF2FC);color:#174A8B;text-align:left">' + (g ? 'กลุ่มบริการ: ' + esc(nhsoGroupLabel(g)) : 'กลุ่มสิทธิ์: ' + esc(classLabel(k)) + (st.nhsoClass ? '' : ' (ไม่อยู่ในไฟล์กลุ่มบริการ)')) + '</th></tr>' : '';
        lastClass = k;
        const items = s.ignored ? '<span class="badge">ไม่เกี่ยวกับตู้</span>'
          : s.items.length ? s.items.map(function (i) { return '<span class="badge ok">' + esc(i.type_name + ' ' + i.code + ' · ' + i.name) + '</span>'; }).join(' ')
          : '<span class="badge warn">ยังไม่จับคู่</span>';
        return head + '<tr><td><b>' + esc(s.service_id) + '</b></td><td>' + esc(s.service_name) +
          '<div class="small muted">' + esc([st.nhsoClass ? '' : (s.class_ids || []).length === 1 ? 'สิทธิ์ ' + classLabel(s.class_ids[0]) : '', s.target_group, s.package_type].filter(Boolean).join(' · ')) +
          ((s.class_ids || []).length > 1 ? ' · อยู่ในกลุ่ม ' + esc(s.class_ids.join(', ')) : '') + '</div></td>' +
          '<td>' + items + '</td><td><button class="btn sm" data-nmap="' + esc(s.service_id) + '">จับคู่</button></td></tr>';
      }).join('') + '</tbody></table></div>';
    $$('[data-nmap]', box).forEach(function (b) {
      b.addEventListener('click', function () { nhsoMapForm(st.nhso.find(function (s) { return s.service_id === b.dataset.nmap; })); });
    });
  }

  /** จับคู่อัตโนมัติ: เซิร์ฟเวอร์เสนอคู่จากชื่อรายการ (NhsoAutoMap) เจ้าหน้าที่ตรวจ/ติ๊ก แล้วกดบันทึก · เฉพาะรหัสที่ยังไม่จับคู่ */
  async function nhsoAutoMap(btn) {
    btn.disabled = true;
    btn.textContent = 'กำลังหาคู่…';
    let d;
    try { d = await api('GET', 'staff/nhso-services/auto-map' + (st.nhsoSearchSrc === 'direct' ? '?src=direct' : '')); } catch (e) { flash($('#nhMsg'), e.message); return; }
    finally { btn.disabled = false; btn.textContent = 'จับคู่อัตโนมัติ'; }
    const total = d.sure.length + d.near.length + d.none.length;
    const block = function (title, note, list, on) {
      if (!list.length) return '';
      return '<h3>' + title + ' (' + list.length + ' รหัส)</h3><p class="small muted">' + note + '</p><div class="am-list">' + list.map(function (s) {
        return '<fieldset class="am-row" data-sid="' + esc(s.service_id) + '"><legend><b>' + esc(s.service_id) + '</b> ' + esc(s.service_name) + '</legend>' + s.items.map(function (i) {
          return '<label class="chk"><input type="checkbox" data-type="' + i.type + '" data-code="' + i.code + '" data-name="' + esc(i.name) + '"' + (on ? ' checked' : '') + '> <span>' + esc(i.name) +
            ' <span class="small muted">' + esc(i.type_name + ' ' + i.code) + (i.in_package ? ' · ใช้ใน Package' : '') + '</span></span></label>';
        }).join('') + '</fieldset>';
      }).join('') + '</div>';
    };
    openDialog('จับคู่อัตโนมัติ', !total ? '<p>ทุกรหัสจับคู่แล้ว หรือตั้งเป็นไม่เกี่ยวกับตู้แล้ว ไม่มีอะไรต้องจับคู่เพิ่ม</p>'
      : '<p>หาเฉพาะรหัสที่ยังไม่จับคู่ ' + total + ' รหัส จากชื่อรายการใน HOSxP · ของเดิมไม่ถูกแก้ · ยังไม่บันทึกจนกว่าจะกดปุ่มด้านล่าง</p>' +
        block('ชื่อตรงกัน', 'ติ๊กไว้ให้แล้ว เอาติ๊กออกได้ถ้าไม่ใช่', d.sure, true) +
        block('ชื่อใกล้เคียง', 'ติ๊กเฉพาะรายการที่ใช่', d.near, false) +
        (d.none.length ? '<h3>ไม่พบรายการใน HOSxP (' + d.none.length + ' รหัส)</h3><p class="small muted">จับคู่เองได้ที่ปุ่ม "จับคู่" ของแต่ละรหัส</p><ul class="am-none">' +
          d.none.map(function (s) { return '<li><b>' + esc(s.service_id) + '</b> ' + esc(s.service_name) + '</li>'; }).join('') + '</ul>' : ''),
      '<button class="btn" data-close>' + (total ? 'ยกเลิก' : 'ปิด') + '</button>' + (d.sure.length + d.near.length ? '<button class="btn primary" id="amSave"></button>' : ''));
    dlg.classList.add('wide');
    dlg.addEventListener('close', function () { dlg.classList.remove('wide'); }, { once: true });
    const save = $('#amSave');
    if (!save) return;
    const picked = function () {
      return $$('.am-row', dlg).map(function (r) {
        return { service_id: r.dataset.sid, items: $$('input:checked', r).map(function (x) { return { type: Number(x.dataset.type), code: Number(x.dataset.code), name: x.dataset.name }; }) };
      }).filter(function (m) { return m.items.length; });
    };
    const count = function () { const k = picked().length; save.textContent = 'บันทึก ' + k + ' รหัส'; save.disabled = !k; };
    $$('.am-row input', dlg).forEach(function (x) { x.addEventListener('change', count); });
    count();
    save.addEventListener('click', async function () {
      save.disabled = true;
      try {
        const r = await api('POST', 'staff/nhso-services/auto-map', { maps: picked() });
        st.nhsoMsg = 'จับคู่แล้ว ' + r.saved.length + ' รหัส' + (r.skipped.length ? ' · ข้าม ' + r.skipped.join(', ') + ' (มีคนจับคู่ไปก่อนแล้ว)' : '');
        dlg.close();
        loadNhso();
      } catch (e) { flash($('#dlgMsg'), e.message); save.disabled = false; }
    });
  }

  function nhsoMapForm(s) {
    let picked = s.items.map(function (i) { return { type: i.type, code: i.code, name: i.name }; });
    let qTimer = null;
    const typeName = function (t) { return st.nhsoTypes[t] || ('ชนิด ' + t); };
    openDialog('จับคู่ ' + s.service_id,
      '<p><b>' + esc(s.service_name) + '</b><br><span class="small muted">' + esc([s.class_name, s.target_group, s.package_type].filter(Boolean).join(' · ')) + '</span></p>' +
      '<h3>รายการ HOSxP ที่ตรงกับบริการนี้</h3><div class="chips" id="nmPicked"></div>' +
      '<form id="nmF" class="grid" style="margin-top:12px">' +
      '<label class="f">ชนิด<select name="type">' + Object.keys(st.nhsoTypes).map(function (t) { return '<option value="' + t + '"' + (t === '2' ? ' selected' : '') + '>' + esc(st.nhsoTypes[t]) + '</option>'; }).join('') + '</select></label>' +
      '<label class="f span3">ค้นหารายการใน HOSxP <span class="small muted">(' + esc(st.nhsoSearchSrc === 'direct' ? 'ฐานตรง · ' + (st.nhsoSearchDb || 'ต่อไม่ได้') : 'HOSxP ที่หน้านี้อ่านอยู่') + ')</span>' +
      '<input type="text" id="nmQ" placeholder="พิมพ์ชื่อหรือรหัส" autocomplete="off"></label>' +
      '<div class="span4"><div class="results" id="nmRes" hidden></div></div></form>' +
      '<label class="f" style="flex-direction:row;align-items:center;gap:10px;margin-top:12px"><input type="checkbox" id="nmIgnore"' + (s.ignored ? ' checked' : '') + ' style="width:24px;height:24px"> ไม่เกี่ยวกับตู้ (เช่น วัคซีน เยี่ยมบ้าน) ไม่ต้องจับคู่</label>',
      '<button class="btn" data-close>ยกเลิก</button><button class="btn primary" id="nmSave">บันทึก</button>');
    const f = $('#nmF');
    function drawPicked() {
      $('#nmPicked').innerHTML = picked.length ? picked.map(function (p, i) {
        return '<span class="chip">' + esc(typeName(p.type) + ' ' + p.code + ' · ' + p.name) + '<button type="button" data-rm="' + i + '" aria-label="เอาออก">×</button></span>';
      }).join('') : '<span class="small muted">ยังไม่มี</span>';
      $$('[data-rm]', $('#nmPicked')).forEach(function (b) { b.addEventListener('click', function () { picked.splice(Number(b.dataset.rm), 1); drawPicked(); }); });
    }
    function search() {
      clearTimeout(qTimer);
      qTimer = setTimeout(async function () {
        const q = $('#nmQ').value.trim(), box = $('#nmRes'), type = Number(f.type.value);
        if (!q) { box.hidden = true; return; }
        try {
          const list = await api('GET', 'staff/packages/search?type=' + type + '&q=' + encodeURIComponent(q) + (st.nhsoSearchSrc === 'direct' ? '&src=direct' : ''));
          box.hidden = false;
          box.innerHTML = list.map(function (x) { return '<button type="button" data-code="' + x.code + '" data-name="' + esc(x.name) + '">' + esc(x.code + ' · ' + x.name) + '</button>'; }).join('') || '<div class="small muted" style="padding:8px">ไม่พบ</div>';
          $$('[data-code]', box).forEach(function (b) {
            b.addEventListener('click', function () {
              const code = Number(b.dataset.code);
              if (!picked.some(function (p) { return p.type === type && p.code === code; })) picked.push({ type: type, code: code, name: b.dataset.name });
              $('#nmIgnore').checked = false;
              drawPicked();
            });
          });
        } catch (e) { flash($('#dlgMsg'), e.message); }
      }, 250);
    }
    f.addEventListener('submit', function (e) { e.preventDefault(); });
    $('#nmQ').addEventListener('input', search);
    f.type.addEventListener('change', search);
    $('#nmSave').addEventListener('click', async function (e) {
      const ignored = $('#nmIgnore').checked;
      if (ignored && picked.length && !confirm('ตั้งเป็น "ไม่เกี่ยวกับตู้" จะเอารายการ HOSxP ' + picked.length + ' รายการออก ยืนยัน?')) return;
      e.target.disabled = true;
      try {
        const saved = await api('PUT', 'staff/nhso-services/' + encodeURIComponent(s.service_id), { items: ignored ? [] : picked, ignored: ignored });
        const i = st.nhso.findIndex(function (x) { return x.service_id === s.service_id; });
        if (i >= 0) st.nhso[i] = saved;
        dlg.close();
        renderNhso();
      } catch (err) { flash($('#dlgMsg'), err.message); e.target.disabled = false; }
    });
    drawPicked();
  }

  // ====================== การเชื่อมต่อ ======================
  /** ที่อยู่ที่ตู้ใช้ต่อเข้าเครื่องนี้: IP ของเซิร์ฟเวอร์ + ที่อยู่ที่เปิดหน้านี้อยู่ (ถ้าไม่ใช่ localhost) */
  function apiHosts(k) {
    const here = location.hostname, local = /^(localhost|127\.|\[?::1\]?$)/.test(here);
    const list = k.addresses.map(function (a) { return { host: a.ip, label: a.ip + (a.name ? ' · ' + a.name : '') + (a.virtual ? ' (การ์ดเสมือน/VPN)' : '') }; });
    if (!local && !list.some(function (x) { return x.host === here; })) list.unshift({ host: here, label: here + ' · ที่เปิดหน้านี้อยู่' });
    if (!list.length) list.push({ host: here, label: here });
    return { list: list, current: local ? list[0].host : here };
  }
  function apiRoot(host) {
    return location.protocol + '//' + host + (location.port ? ':' + location.port : '') + location.pathname.replace(/\/staff(\/.*)?$/, '');
  }

  /** คัดลอก: เปิดหน้าผ่าน http://IP เบราว์เซอร์ไม่ให้ใช้ navigator.clipboard ต้องมีทางสำรอง */
  async function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) {
      try { await navigator.clipboard.writeText(text); return true; } catch (e) { /* ใช้ทางสำรอง */ }
    }
    const back = document.activeElement, t = document.createElement('textarea');
    t.value = text; t.readOnly = true; t.style.cssText = 'position:fixed;top:0;left:-9999px';
    document.body.appendChild(t); t.select();
    let ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    t.parentNode.removeChild(t);
    if (back && back.focus) back.focus({ preventScroll: true });
    return ok;
  }

  function kioskApiCard(k) {
    const h = apiHosts(k);
    const row = function (label, id) {
      return '<dt>' + label + '</dt><dd class="api-url"><code id="' + id + '"></code><button class="btn sm" data-api-copy="' + id + '" aria-label="คัดลอก ' + label + '">คัดลอก</button></dd>';
    };
    const clients = k.clients.length ? k.clients.map(function (c) {
      return '<span class="badge">' + esc(c.name) + '</span><span class="small muted">' + (c.ips.length ? esc(c.ips.join(', ')) : 'ทุก IP') + '</span>';
    }).join(' ') : '<span class="badge err">ยังไม่มี</span> <span class="small muted">ตั้ง rest_api.clients ใน api/config.php ก่อน ตู้ถึงจะเรียก API ได้</span>';
    return '<section class="card"><div class="bar"><h3 class="grow">URL และเส้น API <span class="small muted">รุ่น ' + esc(k.version) + '</span></h3>' +
      '<button class="btn" id="apiCopyAll">คัดลอกทั้งหมด</button></div>' +
      '<dl class="kv"><dt><label for="apiHost">IP เครื่องนี้</label></dt><dd>' +
        (h.list.length > 1
          ? '<select id="apiHost">' + h.list.map(function (x) { return '<option value="' + esc(x.host) + '"' + (x.host === h.current ? ' selected' : '') + '>' + esc(x.label) + '</option>'; }).join('') + '</select>'
          : '<b>' + esc(h.list[0].label) + '</b>') + '</dd>' +
        row('URL ของ API', 'apiBase') + row('หน้าจอตู้', 'apiKiosk') +
        '<dt>เครื่องอื่นต่อได้</dt><dd>' + (k.lan_open === false
          ? '<span class="badge err">ไม่ได้</span> <span class="small muted">เซิร์ฟเวอร์เปิดรับเฉพาะเครื่องนี้ ปิดแล้วเปิดใหม่ด้วย start.bat ' + esc(location.port || '8082') + ' lan</span>'
          : (k.lan_open ? '<span class="badge ok">เปิดรับจากเครือข่าย</span> ' : '') + '<span class="small muted">ถ้าตู้ต่อไม่ได้ ให้ตรวจ Firewall ของเครื่องนี้</span>') + '</dd>' +
        '<dt>เครื่องที่มี key</dt><dd>' + clients + '</dd>' +
        '<dt>IP ที่เปิดหน้าจอตู้ได้</dt><dd>' + esc(k.kiosk_allow_ips.join(', ') || 'ทุก IP') + '</dd></dl>' +
      '<p class="small muted">ทุกเส้นต้องส่ง header <code>X-API-Key</code> ยกเว้นเส้นที่ระบุว่าไม่ต้องใช้ key · เส้น POST ใช้ <code>Content-Type: application/json</code></p>' +
      '<div class="tbl api-tbl"><table><thead><tr><th>วิธี</th><th>URL</th><th>ใช้ทำอะไร</th><th></th></tr></thead><tbody>' +
      k.endpoints.map(function (e, i) {
        return '<tr><td><span class="badge' + (e.method === 'GET' ? ' ok' : e.method === 'DELETE' ? ' err' : ' api-post') + '">' + esc(e.method) + '</span></td>' +
          '<td><code id="apiU' + i + '" data-path="' + esc(e.path) + '"></code></td>' +
          '<td>' + esc(e.summary.replace(/\s*\(ไม่ต้องมี key\)/, '')) + (e.key ? '' : ' <span class="badge">ไม่ต้องใช้ key</span>') + '</td>' +
          '<td><button class="btn sm" data-api-copy="apiU' + i + '" aria-label="คัดลอก URL ' + esc(e.method + ' ' + e.path) + '">คัดลอก</button></td></tr>';
      }).join('') + '</tbody></table></div></section>';
  }

  function bindKioskApi(k) {
    const sel = $('#apiHost');
    const draw = function () {
      const root = apiRoot(sel ? sel.value : apiHosts(k).list[0].host);
      $('#apiBase').textContent = root + '/api/v1';
      $('#apiKiosk').textContent = root + '/kiosk/';
      $$('.api-tbl [data-path]').forEach(function (c) { c.textContent = root + '/api' + c.dataset.path; });
    };
    const copy = async function (b, text) {
      const was = b.dataset.label || (b.dataset.label = b.textContent);
      b.textContent = await copyText(text) ? 'คัดลอกแล้ว' : 'คัดลอกไม่ได้';
      setTimeout(function () { b.textContent = was; }, 2000);
    };
    draw();
    if (sel) sel.addEventListener('change', draw);
    $$('[data-api-copy]').forEach(function (b) {
      b.addEventListener('click', function () { copy(b, $('#' + b.dataset.apiCopy).textContent); });
    });
    $('#apiCopyAll').addEventListener('click', function (e) {
      copy(e.currentTarget, 'URL ของ API: ' + $('#apiBase').textContent + '\nHeader: X-API-Key: <key ของเครื่องตู้>\n\n' + k.endpoints.map(function (x, i) {
        return x.method + ' ' + $('#apiU' + i).textContent + '\n    ' + x.summary;
      }).join('\n'));
    });
  }

  async function loadConnection() {
    main.innerHTML = '<p class="muted">กำลังตรวจการเชื่อมต่อ…</p>';
    let c;
    try { c = await api('GET', 'staff/connection'); } catch (e) { main.innerHTML = '<div class="errbox">' + esc(e.message) + '</div>'; return; }
    const dl = function (pairs) {
      return '<dl class="kv">' + pairs.map(function (p) { return '<dt>' + esc(p[0]) + '</dt><dd>' + p[1] + '</dd>'; }).join('') + '</dl>';
    };
    const b = c.bms, d = c.direct, df = c.direct_form || {};
    const readCard = '<section class="card"><div class="bar"><h3 class="grow">การอ่านข้อมูล HOSxP</h3>' +
      '<button class="btn" id="cnRead">ทดสอบอ่าน</button></div>' +
      (c.source === 'bms' ? dl([
        ['ทาง', '<span class="badge ok">BMS Session</span> ' + (HosxpClient.active() ? 'เบราว์เซอร์อ่าน HOSxP เองผ่าน /api/sql (อ่านอย่างเดียว) · การบันทึกส่งเข้าระบบตู้' : 'อ่านอย่างเดียว')],
        ['โรงพยาบาล', esc(b.location) + ' (' + esc(b.hospital_code) + ')'],
        ['ฐานข้อมูล', esc(b.db_name) + ' · ' + esc(b.db_type)],
        ['API', esc(b.host)],
        ['ชื่อ/เลขบัตรผู้ป่วย', b.unmasked ? '<span class="badge ok">อ่านได้ (มี marketplace-token)</span>' : '<span class="badge warn">ถูกปิดบัง (ไม่ได้เปิดจาก HOSxP dashboard)</span>'],
        ['ใช้ได้ถึง', esc(b.until)]
      ]) : c.source === 'direct'
        ? dl([['ทาง', '<span class="badge ok">ฐานตรง</span> ' + esc(me.hosxp_db || '') + ' (hosxp_direct) · ทุกหน้าและตู้อ่านตาราง HOSxP จากฐานนี้ (hosxp_read ใน api/config.php)']])
        : dl([['ทาง', '<span class="badge">ฐานตรง</span> ตาม db ใน api/config.php (เหมือนตู้) · ล็อกอินด้วย BMS Session เพื่ออ่านผ่าน session']])) +
      '<div id="cnReadMsg"></div></section>';

    const srcRow = ['ค่ามาจาก', df.source === 'screen'
      ? '<span class="badge ok">ตั้งจากหน้าจอนี้</span> <span class="small muted">' + esc((df.updated_by || '') + (df.updated_at ? ' · ' + df.updated_at : '')) + '</span>'
      : '<span class="badge">api/config.php</span>'];
    let directBody;
    if (!d.configured) {
      directBody = '<div class="errbox">ยังไม่ได้ตั้งค่าฐาน HOSxP ตรง กดปุ่ม "ตั้งค่าฐาน" เพื่อกรอก</div>';
    } else if (!d.connected) {
      directBody = dl([srcRow, ['เซิร์ฟเวอร์', esc(d.driver + ' · ' + d.host + ' / ' + d.name)]]) + '<div class="errbox">' + esc(d.error || 'ต่อไม่ได้') + '</div>';
    } else {
      directBody = dl([
        srcRow,
        ['เซิร์ฟเวอร์', esc(d.driver + ' · ' + d.host)],
        ['ฐานที่ต่ออยู่จริง', '<b>' + esc(d.database) + '</b> <span class="small muted">' + esc(d.version) + '</span>'],
        ['เขียนลงฐานนี้', d.write_allowed ? '<span class="badge ok">อนุญาต (อยู่ใน write_test_databases)</span>' : '<span class="badge err">ไม่อนุญาต</span> <span class="small muted">อนุญาตเฉพาะ: ' + esc(d.write_test_databases.join(', ') || '–') + '</span>'],
        ['ตาราง oapp', d.has_oapp ? '<span class="badge ok">มี</span>' : '<span class="badge err">ไม่มี</span>'],
        ['เลข oapp_id', d.has_serial_function ? 'get_serialnumber (แบบ HOSxP)' : '<span class="badge warn">ไม่มี get_serialnumber ใช้ MAX+1</span>']
      ]);
    }
    const kf = c.db_form || {};
    const kioskDbCard = '<section class="card"><div class="bar"><h3 class="grow">ฐานของระบบตู้</h3>' +
      (kf.editable ? '<button class="btn primary" id="dbCfg">ตั้งค่าฐาน</button>' : '') + '</div>' +
      dl([
        ['ค่ามาจาก', kf.source === 'screen'
          ? '<span class="badge ok">ตั้งจากหน้าจอนี้</span> <span class="small muted">' + esc((kf.updated_by || '') + (kf.updated_at ? ' · ' + kf.updated_at : '')) + '</span>'
          : '<span class="badge">api/config.php</span>'],
        ['เซิร์ฟเวอร์', esc(kf.driver + ' · ' + kf.host + (kf.port ? ':' + kf.port : ''))],
        ['ฐานข้อมูล', '<b>' + esc(kf.name) + '</b> <span class="small muted">กฎสิทธิ์ การจับคู่รหัส สปสช. บันทึก Slot นัด บัญชีเจ้าหน้าที่</span>']
      ]) + '</section>';
    // แบ่งเป็นหมวด (ผู้ใช้ขอ 21/12/2569): เชื่อมต่อ HOSxP · โครงสร้างตาราง · เช็กสิทธิ์ สปสช.
    main.innerHTML = '<div class="cn">' +
      (c.kiosk_api ? '<h2 class="cn-sect">เชื่อมตู้เข้าระบบ</h2>' + kioskApiCard(c.kiosk_api) : '') +
      '<h2 class="cn-sect">การเชื่อมต่อ HOSxP</h2><div class="cn-2">' + readCard +
      '<section class="card"><div class="bar"><h3 class="grow">ฐาน HOSxP ตรง</h3>' +
        (df.editable ? '<button class="btn primary" id="cnCfg">ตั้งค่าฐาน</button>' : '') + '<button class="btn" id="cnRe">ตรวจอีกครั้ง</button></div>' + directBody + '</section></div>' +
      '<h2 class="cn-sect">ฐานข้อมูลของระบบ</h2>' + kioskDbCard +
      '<h2 class="cn-sect">โครงสร้างตาราง</h2>' +
      '<section class="card" id="scCard"><h3>ตาราง checkup_ และตาราง HOSxP</h3><p class="muted">กำลังตรวจตาราง…</p></section>' +
      (c.nhso_check ? '<h2 class="cn-sect">บริการภายนอก</h2>' + nhsoCheckCard(c.nhso_check) : '') + '</div>';

    $('#cnRe').addEventListener('click', loadConnection);
    if (c.kiosk_api) bindKioskApi(c.kiosk_api);
    if ($('#cnCfg')) $('#cnCfg').addEventListener('click', function () { openDirectConfig(df); });
    if ($('#dbCfg')) $('#dbCfg').addEventListener('click', function () { openDbConfig(kf); });
    loadSchema();
    $('#cnRead').addEventListener('click', async function (e) {
      e.target.disabled = true;
      try {
        const r = HosxpClient.active() ? Object.assign({ source: 'browser' }, await HosxpClient.ping()) : await api('POST', 'staff/connection/test-read');
        const how = { browser: 'เบราว์เซอร์ → BMS Session', bms: 'BMS Session', db: 'ฐานตรง' }[r.source] || r.source;
        flash($('#cnReadMsg'), 'อ่านได้ (' + how + ') lab_items ' + r.lab_items + ' รายการ ใช้เวลา ' + r.ms + ' ms', true);
      } catch (err) { hxError(err); flash($('#cnReadMsg'), err.message); }
      e.target.disabled = false;
    });
  }

  /** ช่องกรอกการเชื่อมต่อฐาน ใช้ร่วมกันระหว่างฐาน HOSxP ตรงและฐานของระบบตู้ (ไม่มีรหัสผ่านส่งมาจากเซิร์ฟเวอร์) */
  function connFields(id, df) {
    const v = function (k) { return esc(df[k] == null ? '' : String(df[k])); };
    return '<form id="' + id + '" class="grid" autocomplete="off">' +
      '<label class="f">ชนิดฐาน<select name="driver"><option value="mysql"' + (df.driver !== 'pgsql' ? ' selected' : '') + '>MySQL / MariaDB</option>' +
        '<option value="pgsql"' + (df.driver === 'pgsql' ? ' selected' : '') + '>PostgreSQL</option></select></label>' +
      '<label class="f">เครื่อง (Host / IP)<input type="text" name="host" required maxlength="100" value="' + v('host') + '" spellcheck="false"></label>' +
      '<label class="f">พอร์ต<input type="text" name="port" inputmode="numeric" maxlength="5" value="' + v('port') + '" placeholder="' + (df.driver === 'pgsql' ? '5432' : '3306') + '"></label>' +
      '<label class="f">ชื่อฐาน<input type="text" name="name" required maxlength="64" value="' + v('name') + '" spellcheck="false"></label>' +
      '<label class="f">ผู้ใช้ฐาน<input type="text" name="user" required maxlength="100" value="' + v('user') + '" spellcheck="false" autocomplete="off"></label>' +
      '<label class="f">รหัสผ่านฐาน<input type="password" name="pass" maxlength="200" autocomplete="new-password" placeholder="' +
        (df.has_pass ? 'เว้นว่าง = ใช้รหัสเดิม (เครื่องเดิม)' : '') + '"></label>' +
      '</form>';
  }

  function connBody(f) {
    const o = {};
    ['driver', 'host', 'port', 'name', 'user', 'pass'].forEach(function (k) { o[k] = f[k].value; });
    return o;
  }

  /**
   * ตั้งค่าฐานของระบบตู้ (ตาราง checkup_) ทดสอบก่อนบันทึก + ใส่รหัสผ่านเจ้าหน้าที่ซ้ำ
   * บัญชีเจ้าหน้าที่อยู่ในฐานนี้ เปลี่ยนแล้วจึงกลับไปหน้าล็อกอิน
   */
  function openDbConfig(df) {
    openDialog('ตั้งค่าฐานของระบบตู้',
      connFields('dbF', df) +
      '<p class="small muted">ฐานนี้เก็บกฎสิทธิ์ ใบนัดจากตู้ การจับคู่รหัส สปสช. และบัญชีเจ้าหน้าที่ · เปลี่ยนแล้วข้อมูลเหล่านี้จะมาจากฐานใหม่ (ไม่ย้ายข้อมูลให้) และต้องเข้าสู่ระบบใหม่ด้วยบัญชีของฐานใหม่</p>' +
      '<div id="dbTest"></div>' +
      '<label class="f">รหัสผ่านเจ้าหน้าที่ของคุณ (ยืนยันก่อนบันทึก)<input type="password" id="dbPw" autocomplete="current-password"></label>',
      (df.source === 'screen' ? '<button class="btn" id="dbReset">กลับไปใช้ค่าใน config.php</button>' : '') +
      '<span class="grow"></span><button class="btn" data-close>ยกเลิก</button>' +
      '<button class="btn" id="dbTry">ทดสอบเชื่อมต่อ</button><button class="btn primary" id="dbSave" disabled>บันทึก</button>');
    const f = $('#dbF');
    const why = { NO_TABLES: 'ยังไม่มีตารางของระบบ', NO_STAFF: 'ยังไม่มีบัญชีเจ้าหน้าที่' };
    const allow = function () { return !!($('#dbEmpty') && $('#dbEmpty').checked); };
    const askEmpty = function (state, name) {
      $('#dbTest').innerHTML = '<div class="errbox" role="alert">ต่อได้ แต่ฐาน <b>' + esc(name) + '</b> ' + why[state] + ' ถ้าเปลี่ยนไป ทุกเครื่องจะใช้งานไม่ได้จนกว่าจะตั้งค่าครั้งแรกที่เครื่องเซิร์ฟเวอร์</div>' +
        '<label class="f" style="flex-direction:row;align-items:center;gap:10px"><input type="checkbox" id="dbEmpty" style="width:24px;height:24px"> เข้าใจแล้ว ใช้ฐานนี้</label>';
      $('#dbEmpty').addEventListener('change', function () { $('#dbSave').disabled = !allow(); });
    };
    const fail = function (err) {
      const fields = err.extra && err.extra.fields ? ': ' + Object.values(err.extra.fields).join(', ') : '';
      flash($('#dlgMsg'), err.message + fields);
    };
    const done = function (r) {
      dlg.close();
      me = null;
      renderLogin('เปลี่ยนไปใช้ฐาน ' + r.db + ' แล้ว กรุณาเข้าสู่ระบบด้วยบัญชีของฐานนี้');
    };
    // แก้ค่าใดหลังทดสอบ = ต้องทดสอบใหม่
    f.addEventListener('input', function () { $('#dbSave').disabled = true; $('#dbTest').innerHTML = ''; });
    f.addEventListener('submit', function (e) { e.preventDefault(); $('#dbTry').click(); });
    $('#dbTry').addEventListener('click', async function (e) {
      e.target.disabled = true; $('#dbSave').disabled = true; flash($('#dlgMsg'), '');
      $('#dbTest').innerHTML = '<p class="muted">กำลังทดสอบเชื่อมต่อ…</p>';
      try {
        const r = await api('POST', 'staff/db/config/test', connBody(f));
        if (!r.connected) {
          $('#dbTest').innerHTML = '<div class="errbox" role="alert">ต่อไม่ได้: ' + esc(r.error || '') + '</div>';
        } else if (r.state !== 'READY') {
          askEmpty(r.state, r.name);
        } else {
          $('#dbTest').innerHTML = '<div class="okbox" role="status">ต่อฐาน <b>' + esc(r.name) + '</b> ได้ มีตารางและบัญชีเจ้าหน้าที่แล้ว</div>';
          $('#dbSave').disabled = false;
        }
      } catch (err) { $('#dbTest').innerHTML = ''; fail(err); }
      e.target.disabled = false;
    });
    $('#dbSave').addEventListener('click', async function (e) {
      e.target.disabled = true;
      try {
        done(await api('POST', 'staff/db/config', Object.assign(connBody(f), { staff_password: $('#dbPw').value, allow_empty: allow() })));
      } catch (err) { fail(err); e.target.disabled = false; }
    });
    if ($('#dbReset')) $('#dbReset').addEventListener('click', async function (e) {
      e.target.disabled = true;
      try {
        done(await api('POST', 'staff/db/config/reset', { staff_password: $('#dbPw').value }));
      } catch (err) { fail(err); e.target.disabled = false; }
    });
  }

  /**
   * ตั้งค่าฐาน HOSxP ตรงจากหน้าจอ: ทดสอบก่อน บันทึกได้เมื่อต่อสำเร็จ (เซิร์ฟเวอร์ตรวจซ้ำ) ต้องใส่รหัสผ่านเจ้าหน้าที่ซ้ำ
   * ไม่มีรหัสผ่านฐานส่งมาจากเซิร์ฟเวอร์ · write_test_databases แสดงอย่างเดียว (แก้ใน api/config.php)
   */
  function openDirectConfig(df) {
    const wl = (df.write_test_databases || []);
    openDialog('ตั้งค่าฐาน HOSxP ตรง',
      connFields('dcF', df) +
      '<p class="small muted">ฐานที่อนุญาตให้เขียน (ส่งนัด/ยืนยันนัด/เปิด visit/ตารางคิว): <b>' + esc(wl.join(', ') || '–') +
        '</b> · แก้ได้ใน api/config.php เท่านั้น ฐานอื่นอ่านได้อย่างเดียว</p>' +
      '<div id="dcTest"></div>' +
      '<label class="f">รหัสผ่านเจ้าหน้าที่ของคุณ (ยืนยันก่อนบันทึก)<input type="password" id="dcPw" autocomplete="current-password"></label>',
      (df.source === 'screen' ? '<button class="btn" id="dcReset">กลับไปใช้ค่าใน config.php</button>' : '') +
      '<span class="grow"></span><button class="btn" data-close>ยกเลิก</button>' +
      '<button class="btn" id="dcTry">ทดสอบเชื่อมต่อ</button><button class="btn primary" id="dcSave" disabled>บันทึก</button>');
    const f = $('#dcF');
    const body = function () { return connBody(f); };
    const fail = function (err) {
      const fields = err.extra && err.extra.fields ? ': ' + Object.values(err.extra.fields).join(', ') : '';
      flash($('#dlgMsg'), err.message + fields);
    };
    // แก้ค่าใดหลังทดสอบ = ต้องทดสอบใหม่
    f.addEventListener('input', function () { $('#dcSave').disabled = true; $('#dcTest').innerHTML = ''; });
    $('#dcTry').addEventListener('click', async function (e) {
      e.target.disabled = true; flash($('#dlgMsg'), '');
      $('#dcTest').innerHTML = '<p class="muted">กำลังทดสอบเชื่อมต่อ…</p>';
      try {
        const r = await api('POST', 'staff/direct/config/test', body());
        if (r.connected) {
          $('#dcTest').innerHTML = '<div class="okbox" role="status">ต่อได้ ฐานจริง <b>' + esc(r.database) + '</b> · ' + esc(r.version) +
            ' · ตาราง oapp ' + (r.has_oapp ? 'มี' : 'ไม่มี') + ' · ' + (r.write_allowed ? 'อยู่ในรายชื่อที่เขียนได้' : 'อ่านอย่างเดียว (ไม่อยู่ในรายชื่อที่เขียนได้)') + '</div>';
          $('#dcSave').disabled = false;
        } else {
          $('#dcTest').innerHTML = '<div class="errbox" role="alert">ต่อไม่ได้: ' + esc(r.error || '') + '</div>';
        }
      } catch (err) { $('#dcTest').innerHTML = ''; fail(err); }
      e.target.disabled = false;
    });
    $('#dcSave').addEventListener('click', async function (e) {
      e.target.disabled = true;
      try {
        await api('POST', 'staff/direct/config', Object.assign(body(), { staff_password: $('#dcPw').value }));
        dlg.close();
        loadConnection();
      } catch (err) { fail(err); e.target.disabled = false; }
    });
    if ($('#dcReset')) $('#dcReset').addEventListener('click', async function (e) {
      e.target.disabled = true;
      try {
        await api('POST', 'staff/direct/config/reset', { staff_password: $('#dcPw').value });
        dlg.close();
        loadConnection();
      } catch (err) { fail(err); e.target.disabled = false; }
    });
  }

  // ---------- REST API v1: เครื่องที่มี key + audit log (ใครเปิดดู/จองให้ HN ใด) ----------
  function localToday() {
    const d = new Date();
    return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  }

  /** สถานะการเช็กสิทธิ์ สปสช. จากเซิร์ฟเวอร์ (ตั้งใน api/config.php: nhso_check) */
  // ---------- โครงสร้างตาราง: checkup_ สร้าง/อัปเดตได้ · HOSxP ตรวจอย่างเดียว ----------
  async function loadSchema(msg) {
    const card = $('#scCard');
    if (!card) return;
    let r;
    try { r = await api('GET', 'staff/schema'); } catch (e) {
      card.innerHTML = '<div class="bar"><h3 class="grow">ตาราง checkup_ และตาราง HOSxP</h3><button class="btn" id="scRe">ตรวจอีกครั้ง</button></div><div class="errbox">' + esc(e.message) + '</div>';
      $('#scRe').addEventListener('click', function () { loadSchema(); });
      return;
    }
    drawSchema(card, r, msg);
  }

  function schemaRows(tables) {
    const bad = tables.filter(function (t) { return t.status !== 'ok'; });
    const st = function (t) {
      return t.status === 'ok' ? '<span class="badge ok">ครบ</span>'
        : t.status === 'missing' ? '<span class="badge err">ไม่มีตาราง</span>' : '<span class="badge warn">คอลัมน์ขาด ' + t.missing.length + '</span>';
    };
    return '<div class="tbl sc-tbl"><table><thead><tr><th>ตาราง</th><th>สถานะ</th><th>คอลัมน์ที่ขาด</th></tr></thead><tbody>' +
      bad.concat(tables.filter(function (t) { return t.status === 'ok'; })).map(function (t) {
        return '<tr><td><code>' + esc(t.table) + '</code></td><td>' + st(t) + '</td><td class="small">' +
          (t.status === 'columns' ? esc(t.missing.join(', ')) : t.status === 'missing' ? 'ทั้งตาราง (' + t.columns + ' คอลัมน์)' : '<span class="muted">' + t.columns + ' คอลัมน์</span>') + '</td></tr>';
      }).join('') + '</tbody></table></div>';
  }

  function drawSchema(card, r, msg) {
    const ck = r.checkup, hx = r.hosxp;
    const count = function (p) {
      const bad = p.tables.filter(function (t) { return t.status !== 'ok'; }).length;
      return p.ok ? '<span class="badge ok">ครบ ' + p.tables.length + ' ตาราง</span>' : '<span class="badge err">ไม่ครบ ' + bad + ' จาก ' + p.tables.length + ' ตาราง</span>';
    };
    const src = { bms: 'ผ่าน BMS Session', db: 'ฐานตรงเดียวกับระบบ', direct: 'ฐาน HOSxP ตรง' }[hx.source] || hx.source;
    card.innerHTML = '<div class="bar"><h3 class="grow">ตาราง checkup_ และตาราง HOSxP</h3><button class="btn" id="scRe">ตรวจอีกครั้ง</button></div>' +
      '<div id="scMsg"></div><div class="cn-2 cn-2-flat"><div>' +
      '<h4>ตารางของระบบตู้ (checkup_) ' + count(ck) + '</h4>' +
      '<p class="small muted">ฐาน <b>' + esc(r.database) + '</b> · ' + (r.driver === 'pgsql' ? 'PostgreSQL' : 'MySQL/MariaDB') +
      ' · สร้างตารางที่ยังไม่มีและเพิ่มคอลัมน์ที่ขาดได้ ข้อมูลเดิมไม่ถูกลบ</p>' +
      (ck.ok ? '' : '<div class="bar"><button class="btn primary" id="scUp">สร้าง / อัปเดตโครงสร้าง</button></div>') +
      '<details' + (ck.ok ? '' : ' open') + '><summary>รายการตาราง checkup_</summary>' + schemaRows(ck.tables) + '</details></div><div>' +
      '<h4>ตาราง HOSxP ที่ระบบอ่าน ' + (hx.error ? '<span class="badge err">ตรวจไม่ได้</span>' : count(hx)) + '</h4>' +
      '<p class="small muted">อ่าน' + esc(src) + ' · ตรวจอย่างเดียว ระบบไม่สร้างหรือแก้ตาราง HOSxP ถ้าขาดให้แจ้งทีม HOSxP</p>' +
      (hx.error ? '<div class="errbox">' + esc(hx.error) + '</div>'
        : '<details' + (hx.ok ? '' : ' open') + '><summary>รายการตาราง HOSxP</summary>' + schemaRows(hx.tables) + '</details>') + '</div></div>';
    if (msg) flash($('#scMsg'), msg, true);
    $('#scRe').addEventListener('click', function () { loadSchema(); });
    const up = $('#scUp');
    if (up) up.addEventListener('click', function () {
      const bad = ck.tables.filter(function (t) { return t.status !== 'ok'; });
      openDialog('ยืนยันสร้าง / อัปเดตโครงสร้าง',
        '<p>จะรันสคริปต์สร้างตารางของระบบตู้กับฐาน <b>' + esc(r.database) + '</b></p>' +
        '<ul>' + bad.map(function (t) {
          return '<li><code>' + esc(t.table) + '</code> ' + (t.status === 'missing' ? 'สร้างตารางใหม่' : 'เพิ่มคอลัมน์ ' + esc(t.missing.join(', '))) + '</li>';
        }).join('') + '</ul>' +
        '<p class="small muted">แตะเฉพาะตารางที่ขึ้นต้น checkup_ · ไม่ลบข้อมูลเดิม · ผู้ใช้ฐานต้องมีสิทธิ์ CREATE/ALTER</p>',
        '<button class="btn" data-close>ยกเลิก</button><button class="btn primary" id="scOk">สร้าง / อัปเดต</button>');
      $('#scOk').addEventListener('click', async function (ev) {
        ev.target.disabled = true;
        try {
          const u = await api('POST', 'staff/schema/upgrade', {});
          dlg.close();
          const parts = [];
          if (u.created_tables.length) parts.push('สร้างตาราง ' + u.created_tables.join(', '));
          if (u.added_columns.length) parts.push('เพิ่มคอลัมน์ ' + u.added_columns.join(', '));
          drawSchema(card, u.check, (parts.length ? parts.join(' · ') : 'โครงสร้างครบแล้ว ไม่มีอะไรต้องเปลี่ยน'));
          if (u.errors.length) flash($('#scMsg'), 'บางส่วนไม่สำเร็จ: ' + u.errors.join(' · '));
        } catch (err) {
          flash($('#dlgMsg'), err.message);
          ev.target.disabled = false;
        }
      });
    });
  }

  function nhsoCheckCard(n) {
    if (!n) return '';
    const badge = !n.enabled ? '<span class="badge">ปิดอยู่</span>'
      : n.ready ? '<span class="badge ok">เปิดใช้</span>' : '<span class="badge err">ตั้งค่าไม่ครบ</span>';
    return '<section class="card"><h3>เช็กสิทธิ์ สปสช. ' + badge + '</h3>' +
      '<p class="small muted">ตอนผู้ป่วยเสียบบัตร เซิร์ฟเวอร์ระบบตู้เรียกบริการเช็กสิทธิ์เอง ถ้าเช็กไม่ได้ ตู้แสดงรายการตามกฎ HOSxP พร้อมแจ้งว่า "ยังไม่ยืนยันกับ สปสช." · รายการที่จับคู่ในแท็บ Map รหัส สปสช. แล้วแต่ สปสช. ไม่ให้สิทธิ์ จะไม่ฟรี</p>' +
      (n.enabled ? '<div class="small">' + (n.mode === 'fake' ? 'โหมดจำลอง (ฐานทดสอบ)' : esc(n.method + ' ' + (n.host || '(ไม่มี URL)'))) + ' · หมดเวลา ' + n.timeout + ' วินาที</div>'
        : '<div class="small muted">เปิดใช้ที่ api/config.php → nhso_check (enabled, url, method, headers)</div>') +
      '</section>';
  }

  // ====================== Log REST API (แยกแท็บ 21/12/2569 ผู้ใช้ขอ) ======================
  async function loadApiLogTab() {
    main.innerHTML = '<p class="muted">กำลังโหลด…</p>';
    let clients;
    try { clients = await api('GET', 'staff/api-log/clients'); } catch (e) { main.innerHTML = '<div class="errbox">' + esc(e.message) + '</div>'; return; }
    if (tab !== 'apilog') return;
    main.innerHTML = '<div class="bar"><h2 class="grow">Log REST API สำหรับโปรแกรมตู้ภายนอก</h2></div>' + apiLogCard(clients || []);
    bindApiLog();
  }

  function apiLogCard(clients) {
    const list = clients.length
      ? clients.map(function (c) { return '<span class="badge ok">' + esc(c.name) + '</span>' + (c.ips.length ? ' <span class="small muted">' + esc(c.ips.join(', ')) + '</span>' : ' <span class="small muted">ทุก IP</span>'); }).join(' · ')
      : '<span class="badge">ปิดอยู่</span> <span class="small muted">ยังไม่มี key ใน rest_api.clients (สร้างด้วย php tools/new_api_key.php)</span>';
    return '<section class="card">' +
      '<p>เครื่องที่มี key: ' + list + '</p>' +
      '<form id="alF" class="bar"><label class="f">วันที่ (เวลาจริง)<input type="date" name="date" required value="' + localToday() + '"></label>' +
      '<label class="f">HN<input type="text" name="hn" inputmode="numeric" maxlength="20" autocomplete="off" placeholder="ทั้งหมด"></label>' +
      '<button class="btn">ดูบันทึก</button></form>' +
      '<p class="small muted">บันทึกทุกครั้งที่เครื่องตู้ภายนอกเรียกข้อมูลผู้ป่วย จองนัด ส่งนัด หรือยืนยันนัด และทุกครั้งที่ key ไม่ผ่าน (ไม่เก็บเลขบัตร)</p>' +
      '<div id="alBox"></div></section>';
  }

  function bindApiLog() {
    const f = $('#alF');
    if (!f) return;
    f.addEventListener('submit', function (e) { e.preventDefault(); loadApiLog(); });
    loadApiLog();
  }

  async function loadApiLog() {
    const f = $('#alF'), box = $('#alBox');
    if (!f || !box) return;
    const q = 'date=' + encodeURIComponent(f.date.value) + (f.hn.value.trim() ? '&hn=' + encodeURIComponent(f.hn.value.trim()) : '');
    box.innerHTML = '<p class="muted">กำลังโหลด…</p>';
    let rows;
    try { rows = await api('GET', 'staff/api-log?' + q); } catch (e) { box.innerHTML = ''; flash(box, e.message); return; }
    if (!rows.length) { box.innerHTML = '<p class="muted">ไม่มีการเรียกในวันนี้</p>'; return; }
    const what = { 'v1/patients/lookup': 'เช็กสิทธิ์', 'v1/bookings': 'จองนัด', 'v1/appointments': 'ส่งนัด (JSON)', 'v1/appointments/confirm': 'ยืนยันนัด' };
    box.innerHTML = '<div class="tbl"><table><thead><tr><th>เวลา</th><th>เครื่อง</th><th>IP</th><th>คำขอ</th><th>HN</th><th>ผล</th><th></th></tr></thead><tbody>' +
      rows.map(function (r) {
        const res = r.status === 0 ? '<span class="badge warn">ไม่จบ</span>'
          : r.status < 300 ? '<span class="badge ok">' + r.status + '</span>' + (r.booking_id ? ' นัด #' + r.booking_id : '')
          : '<span class="badge ' + (r.status === 401 || r.status === 403 ? 'err' : '') + '">' + r.status + '</span> <span class="small">' + esc(r.error_code || '') + '</span>';
        return '<tr class="al-row" tabindex="0" data-id="' + r.log_id + '" title="คลิกเพื่อดู JSON"><td>' + esc(r.created_at.slice(11)) + '</td><td>' + (r.client ? esc(r.client) : '<span class="badge err">key ไม่ผ่าน</span>') + '</td>' +
          '<td>' + esc(r.ip) + '</td><td>' + esc((r.method === 'POST' || r.method === 'GET') && what[r.path] || (/^v1\/bookings\/\d+\/hosxp$/.test(r.path) ? 'ส่งเข้า HOSxP' : /^v1\/appointments\/\d+$/.test(r.path) && r.method === 'DELETE' ? 'ยกเลิกนัด' : r.method + ' ' + r.path)) + '</td><td>' + esc(r.hn || '–') + '</td><td>' + res + '</td>' +
          '<td class="al-json">' + (r.has_json ? '<span class="badge">{ } JSON</span>' : '<span class="small muted">–</span>') + '</td></tr>';
      }).join('') + '</tbody></table></div>' +
      '<p class="small muted">คลิกแถวเพื่อดู JSON ที่เครื่องตู้ส่งมาและที่ระบบตอบกลับ (เลขบัตรถูกปิดก่อนบันทึก)</p>' +
      (rows.length >= 500 ? '<p class="small muted">แสดง 500 รายการล่าสุด กรองด้วย HN เพื่อดูเฉพาะคน</p>' : '');
    $$('.al-row', box).forEach(function (tr) {
      const open = function () { showApiLogJson(+tr.dataset.id); };
      tr.addEventListener('click', open);
      tr.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(); } });
    });
  }

  async function showApiLogJson(id) {
    let l;
    try { l = await api('GET', 'staff/api-log/' + id); } catch (e) { flash($('#alBox'), e.message); return; }
    const pretty = function (v) { return v == null ? null : JSON.stringify(v, null, 2); };
    const block = function (title, key, v) {
      const txt = pretty(v);
      return '<div class="bar al-h"><h4 class="grow">' + esc(title) + '</h4>' + (txt ? '<button class="btn sm" data-copy="' + key + '">คัดลอก</button>' : '') + '</div>' +
        (txt ? '<pre class="json" id="alj-' + key + '">' + esc(txt) + '</pre>' : '<p class="small muted">ไม่มี JSON (บันทึกก่อนเปิดเก็บ JSON หรือคำขอไม่มีข้อมูล)</p>');
    };
    openDialog('บันทึก #' + l.log_id + ' · ' + l.method + ' ' + l.path,
      '<p class="small">' + esc(l.created_at) + ' · เครื่อง ' + esc(l.client || 'key ไม่ผ่าน') + ' · IP ' + esc(l.ip) + ' · ผล ' + esc(String(l.status)) +
      (l.error_code ? ' ' + esc(l.error_code) : '') + (l.hn ? ' · HN ' + esc(l.hn) : '') + (l.booking_id ? ' · นัด #' + l.booking_id : '') + '</p>' +
      block('คำขอจากเครื่องตู้', 'req', l.request) + block('คำตอบที่ส่งกลับ', 'res', l.response),
      '<button class="btn" data-close>ปิด</button>');
    dlg.classList.add('wide');
    dlg.addEventListener('close', function () { dlg.classList.remove('wide'); }, { once: true });
    $$('[data-copy]', dlg).forEach(function (b) {
      b.addEventListener('click', async function () {
        try { await navigator.clipboard.writeText($('#alj-' + b.dataset.copy).textContent); b.textContent = 'คัดลอกแล้ว'; }
        catch (e) { b.textContent = 'คัดลอกไม่ได้'; }
      });
    });
  }

  // เปิดจาก HOSxP: ?bms-session-id=...&marketplace-token=... -> เข้าระบบให้เอง แล้วลบออกจากแถบที่อยู่
  async function boot() {
    const q = new URLSearchParams(location.search);
    const sid = q.get('bms-session-id') || q.get('bms_session_id');
    if (sid) {
      const mkt = q.get('marketplace-token') || q.get('marketplace_token') || '';
      ['bms-session-id', 'bms_session_id', 'marketplace-token', 'marketplace_token'].forEach(function (k) { q.delete(k); });
      history.replaceState(null, '', location.pathname + (q.toString() ? '?' + q : '') + location.hash);
      main.innerHTML = '<p class="muted">กำลังเชื่อมต่อ BMS Session…</p>';
      try {
        await api('POST', 'staff/login-bms', { session_id: sid, marketplace_token: mkt });
      } catch (e) { return renderLogin(e.message); }
    }
    start();
  }

  boot();
})();
