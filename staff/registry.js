// แท็บ "ทะเบียนนัด": นัดตรวจสุขภาพจาก ckup_pre_visit ของ HOSxP (อ่านอย่างเดียว · GET staff/registry อ่านผ่านแหล่งเดียวกับหน้าอื่น)
(function () {
  const PAGE = 100;
  const MONTHS = ['มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'];
  const BADGE = { 1: '', 2: ' warn', 3: ' warn', 4: ' ok' };
  const OAPP = { 2: 'มารับบริการแล้ว', 3: 'ไม่มาตามนัด', 4: 'ยกเลิกแล้ว' }; // oapp_status_id ชุดเดียวกับ previsit.js
  const st = { from: null, to: null, data: null, q: '', status: '', prog: '', page: 1 };
  let c = null, seq = 0; // c = {main, api, esc, hxError, me, pd, iso}

  function be(iso) { return iso ? iso.slice(8, 10) + '/' + iso.slice(5, 7) + '/' + (Number(iso.slice(0, 4)) + 543) : '–'; }
  function num(n) { return Number(n).toLocaleString('th-TH'); }
  function monthOf(iso, add) { const d = c.pd(iso); return [c.iso(new Date(d.getFullYear(), d.getMonth() + add, 1)), c.iso(new Date(d.getFullYear(), d.getMonth() + add + 1, 0))]; }
  /** ตั้งแต่วันนี้ไปไม่เกิน 3 เดือน (เซิร์ฟเวอร์ให้ครั้งละไม่เกิน 93 วัน) */
  function next3(iso) { const d = c.pd(iso); d.setDate(d.getDate() + 90); return [iso, c.iso(d)]; }
  function progOf(r) { return r.prog_name || (r.prog_id ? 'Package ' + r.prog_id : ''); }
  function timeText(r) { return r.time_from ? r.time_from + (r.time_to && r.time_to !== r.time_from ? '–' + r.time_to : '') + ' น.' : ''; }
  function isMonth() { const m = monthOf(st.from, 0); return m[0] === st.from && m[1] === st.to; }
  function rangeText() {
    if (st.from === st.to) return be(st.from);
    if (isMonth()) { const d = c.pd(st.from); return MONTHS[d.getMonth()] + ' ' + (d.getFullYear() + 543); }
    return be(st.from) + ' ถึง ' + be(st.to);
  }
  function setRange(r) { st.from = r[0]; st.to = r[1]; st.page = 1; load(c); }
  /** ถอย/เลื่อน: ดูวันเดียว = ทีละวัน อื่น ๆ = ทีละเดือน */
  function step(n) {
    if (st.from === st.to) { const d = c.pd(st.from); d.setDate(d.getDate() + n); const x = c.iso(d); setRange([x, x]); } else setRange(monthOf(n < 0 ? st.from : st.to, n));
  }

  function path() { return 'staff/registry?from=' + st.from + '&to=' + st.to; }
  function init() { if (!st.from) { const m = monthOf(c.me.today, 0); st.from = m[0]; st.to = m[1]; } }
  /** เส้นที่แท็บนี้จะอ่าน (staff.js อ่านไว้ก่อนเปิดแท็บ) */
  function pathFor(me, pd, iso) { c = c || { me: me, pd: pd, iso: iso }; init(); return path(); }

  async function load(ctx) {
    c = ctx;
    init();
    const mine = ++seq;
    try {
      await c.reread(path(), function (d) {
        if (mine !== seq || !c.active()) return; // เปลี่ยนช่วงหรือเปลี่ยนแท็บไปแล้ว
        st.data = d;
        render();
      }, 'กำลังโหลดทะเบียนนัด…');
    } catch (e) {
      if (mine !== seq || !c.active()) return;
      st.data = { rows: [], statuses: {} };
      render(e.message);
    }
  }

  function filtered(skipStatus) {
    const q = st.q.trim().toLowerCase();
    return st.data.rows.filter(function (r) {
      return (skipStatus || !st.status || String(r.status_id) === st.status) && (!st.prog || progOf(r) === st.prog) &&
        (!q || [r.hn, r.name, r.pttype, r.pttype_name, progOf(r)].join(' ').toLowerCase().indexOf(q) >= 0);
    });
  }

  function render(error) {
    const e = c.esc, rows = st.data.rows;
    const progs = Array.from(new Set(rows.map(progOf).filter(Boolean))).sort();
    if (st.prog && progs.indexOf(st.prog) < 0) st.prog = '';
    c.main.innerHTML = '<div class="bar filters reg-head"><h2>ทะเบียนนัด</h2>' +
      '<span class="reg-nav"><button class="btn" id="rgPrev" aria-label="ช่วงก่อนหน้า">‹</button><b id="rgRange">' + e(rangeText()) + '</b><button class="btn" id="rgNext" aria-label="ช่วงถัดไป">›</button></span>' +
      '<button class="btn" data-rg="day">วันนี้</button><button class="btn" data-rg="month">เดือนนี้</button><button class="btn" data-rg="m3">3 เดือนข้างหน้า</button>' +
      '<input type="search" id="rgQ" placeholder="ค้นหา HN / ชื่อ / สิทธิ / Package" aria-label="ค้นหาในทะเบียนนัด" value="' + e(st.q) + '">' +
      '<select id="rgProg" aria-label="Package"><option value="">ทุก Package</option>' + progs.map(function (p) { return '<option' + (p === st.prog ? ' selected' : '') + '>' + e(p) + '</option>'; }).join('') + '</select></div>' +
      (error ? '<div class="errbox">' + e(error) + '</div>' : '<div id="rgBody"></div>');
    const on = function (id, ev, fn) { c.main.querySelector(id).addEventListener(ev, fn); };
    on('#rgPrev', 'click', function () { step(-1); });
    on('#rgNext', 'click', function () { step(1); });
    c.main.querySelectorAll('[data-rg]').forEach(function (b) {
      b.addEventListener('click', function () {
        const t = c.me.today;
        setRange(b.dataset.rg === 'day' ? [t, t] : b.dataset.rg === 'month' ? monthOf(t, 0) : next3(t));
      });
    });
    on('#rgQ', 'input', function (ev) { st.q = ev.target.value; st.page = 1; if (!error) body(); });
    on('#rgProg', 'change', function (ev) { st.prog = ev.target.value; st.page = 1; if (!error) body(); });
    if (!error) body();
  }

  function body() {
    const e = c.esc, box = c.main.querySelector('#rgBody'), base = filtered(true), list = filtered(false);
    const pages = Math.max(1, Math.ceil(list.length / PAGE));
    st.page = Math.min(st.page, pages);
    const from = (st.page - 1) * PAGE, part = list.slice(from, from + PAGE);
    const chip = function (id, name, n) {
      return '<button type="button" class="btn reg-chip' + (st.status === id ? ' on' : '') + '" data-status="' + id + '" aria-pressed="' + (st.status === id) + '">' + e(name) + ' <b>' + num(n) + '</b></button>';
    };
    const hidden = list.some(function (r) { return !r.name; });
    box.innerHTML = '<div class="bar reg-chips">' + chip('', 'ทั้งหมด', base.length) + Object.keys(st.data.statuses).map(function (k) {
      return chip(k, st.data.statuses[k], base.filter(function (r) { return String(r.status_id) === k; }).length);
    }).join('') + '</div>' +
      (hidden ? '<p class="small muted">ชื่อที่ว่างถูกปิดบังโดย BMS Session ต้องเปิดโปรแกรมนี้จาก HOSxP จึงจะเห็นชื่อ</p>' : '') +
      (!list.length ? '<p class="empty-state muted">ไม่มีนัดตรวจสุขภาพในช่วงนี้</p>' :
        '<div class="tbl reg-tbl"><table><thead><tr><th>วันที่ / เวลานัด</th><th>HN</th><th>ชื่อ–สกุล</th><th>Package</th><th>สิทธิการรักษา</th><th>ลงทะเบียน</th><th>ใบนัด</th><th>สถานะ</th></tr></thead><tbody>' +
        part.map(function (r) {
          return '<tr><td class="nw"><b>' + be(r.date) + '</b><div>' + e(timeText(r)) + '</div>' + (r.oapp_date ? '<div class="small muted">ใบนัดเลื่อนเป็น ' + be(r.oapp_date) + '</div>' : '') + '</td><td class="nw">' + e(r.hn) + '</td><td>' + (r.name ? e(r.name) : '<span class="muted">–</span>') + '</td>' +
            '<td>' + e(progOf(r) || '–') + (r.more_progs ? '<div class="small muted">+' + r.more_progs + ' Package</div>' : '') + '</td><td>' + e(r.pttype_name || r.pttype || '–') + '</td><td class="nw">' + be(r.reg_date) + '</td>' +
            '<td class="nw">' + (OAPP[r.oapp_status_id] ? '<span class="badge' + (r.oapp_status_id === 2 ? ' ok' : ' err') + '">' + OAPP[r.oapp_status_id] + '</span>' : r.confirmed === null ? '<span class="muted">–</span>' : r.confirmed ? '<span class="badge ok">ยืนยันแล้ว</span>' : 'ยังไม่ยืนยัน') + '</td>' +
            '<td><span class="badge' + (BADGE[r.status_id] || '') + '">' + e(r.status_name || '–') + '</span></td></tr>';
        }).join('') + '</tbody></table></div>' +
        '<div class="bar reg-foot"><span class="grow muted">แสดง ' + num(from + 1) + '–' + num(from + part.length) + ' จาก ' + num(list.length) + ' รายการ</span>' +
        (pages > 1 ? '<button class="btn" data-pg="-1"' + (st.page === 1 ? ' disabled' : '') + '>‹ ก่อนหน้า</button><span>หน้า ' + st.page + ' / ' + pages + '</span><button class="btn" data-pg="1"' + (st.page === pages ? ' disabled' : '') + '>ถัดไป ›</button>' : '') + '</div>');
    box.querySelectorAll('[data-status]').forEach(function (b) { b.addEventListener('click', function () { st.status = b.dataset.status; st.page = 1; body(); }); });
    box.querySelectorAll('[data-pg]').forEach(function (b) { b.addEventListener('click', function () { st.page += Number(b.dataset.pg); body(); }); });
  }

  window.RegistryTab = { load: load, path: pathFor };
})();
