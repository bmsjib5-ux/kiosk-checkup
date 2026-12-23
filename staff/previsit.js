// แท็บ "นัดตรวจสุขภาพ": ดูนัดรายวันจาก ckup_pre_visit ของ HOSxP (ทุกที่มา) + จองนัดให้ผู้ป่วยแล้วส่งเข้า HOSxP
// อ่าน: BMS Session -> HosxpClient.preVisits (เบราว์เซอร์ยิง /api/sql เอง) · อื่น ๆ -> GET staff/pre-visits (PHP อ่าน SQL ชุดเดียวกัน)
// เขียน: POST staff/pre-visits/* เท่านั้น (เฉพาะฐานใน write_test_databases) · spec docs/superpowers/specs/2026-12-18-checkup-pre-visit-booking-screen-design.md
window.PreVisitTab = (function () {
  'use strict';
  let c = null; // {main, dlg, api, esc, flash, hxError, openDialog, me, pd, iso, fmtDay, fmtDate}
  // last = ผลยืนยัน/ยกเลิกครั้งล่าสุด (แสดงค้างหลังโหลดใหม่ + ปุ่มเลิกทำ) · scanFocus = โฟกัสช่องยิงบาร์โค้ดหลังโหลดใหม่ (ยิงต่อได้เลย)
  // onlyPending = แสดงเฉพาะนัดที่ยังไม่ยืนยัน (จำไว้หลังรีเฟรช ผู้ใช้ขอ 18/12/2569)
  const PV_ONLY_PENDING = 'checkup.pvOnlyPending';
  // by = กรองช่วงวันที่ตามวันนัด (appt) หรือวันที่ลงทะเบียน ckup_pre_visit_add_date (reg) จำไว้หลังรีเฟรช (ผู้ใช้ขอ 21/12/2569)
  const PV_BY = 'checkup.pvBy';
  // openNow = ยืนยันนัดแล้วเปิด visit ทันที (นัดวันนี้ที่ส่งจากระบบตู้) จำไว้หลังรีเฟรช (ผู้ใช้ขอ 21/12/2569) · canOpen = ฐานนี้เปิด visit ได้
  const PV_OPEN_NOW = 'checkup.pvOpenNow';
  const st = { from: null, to: null, src: '', data: null, last: null, scanFocus: false, page: 1, by: localStorage.getItem(PV_BY) === 'reg' ? 'reg' : 'appt', onlyPending: localStorage.getItem(PV_ONLY_PENDING) === '1',
    openNow: localStorage.getItem(PV_OPEN_NOW) === '1', canOpen: false };
  // รีเฟรชอัตโนมัติ (ผู้ใช้ขอ 21/12/2569): วินาที 0 = ปิด จำไว้หลังรีเฟรช · ข้ามรอบเมื่อแท็บถูกซ่อน/เปิดหน้าต่างอยู่/ติ๊กเลือกไว้/กำลังพิมพ์
  const PV_AUTO = 'checkup.pvAutoRefresh';
  const AUTO_CHOICES = [[0, 'ปิด'], [30, '30 วินาที'], [60, '1 นาที'], [300, '5 นาที']];
  const autoSaved = Number(localStorage.getItem(PV_AUTO));
  st.auto = AUTO_CHOICES.some(function (x) { return x[0] === autoSaved; }) && localStorage.getItem(PV_AUTO) !== null ? autoSaved : 60;
  st.loadedAt = null;
  st.autoFail = '';
  let autoTimer = null;
  const MAX_DAYS = 92; // เท่ากับที่ api ยอม (preVisitRange)
  const PAGE_SIZE = 100; // ตารางแสดงหน้าละไม่เกิน 100 นัด + footer จำนวนรายการ/หน้า (ผู้ใช้ขอ 21/12/2569)
  const DOW = ['อา.', 'จ.', 'อ.', 'พ.', 'พฤ.', 'ศ.', 'ส.'];

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $$(sel, root) { return Array.from((root || document).querySelectorAll(sel)); }
  function money(n) { return Number(n || 0).toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function browserReads() { return HosxpClient.active() && st.src !== 'direct'; }
  function srcQ(sep) { return st.src ? (sep || '?') + 'src=' + st.src : ''; }
  /** วันที่แบบ วว/ดด/ปปปป พ.ศ. (ผู้ใช้ขอ 18/12/2569) */
  function be(iso) { return iso ? iso.slice(8, 10) + '/' + iso.slice(5, 7) + '/' + (Number(iso.slice(0, 4)) + 543) : '–'; }
  function beDow(iso) { return iso ? DOW[c.pd(iso).getDay()] + ' ' + be(iso) : '–'; }
  /** อ่านวันที่ที่พิมพ์ วว/ดด/ปปปป (พ.ศ. หรือ ค.ศ.) -> Y-m-d · ผิด = null */
  function parseBe(text) {
    const m = String(text || '').trim().match(/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})$/);
    if (!m) return null;
    const y = Number(m[3]) > 2400 ? Number(m[3]) - 543 : Number(m[3]);
    const d = new Date(y, Number(m[2]) - 1, Number(m[1]));
    return d.getFullYear() === y && d.getMonth() === Number(m[2]) - 1 && d.getDate() === Number(m[1]) ? c.iso(d) : null;
  }
  function addDays(iso, n) { const d = c.pd(iso); d.setDate(d.getDate() + n); return c.iso(d); }
  function spanDays(a, b) { return Math.round((c.pd(b) - c.pd(a)) / 86400000) + 1; }
  function setRange(from, to) { st.from = from; st.to = to; st.page = 1; load(); }
  /** เลื่อนทั้งช่วงไปก่อน/หลังเท่าความยาวช่วง */
  function shift(dir) { const n = spanDays(st.from, st.to) * dir; setRange(addDays(st.from, n), addDays(st.to, n)); }
  function timeText(r) { return r.time_from ? r.time_from + (r.time_to ? '–' + r.time_to : '') : '–'; }
  /** ยืนยันนัดได้ไหม (เงื่อนไขเดียวกับ HosxpDirect::confirmPreVisits) · null = ได้ · ข้อความ = เหตุผลที่ไม่ได้ */
  function cannotConfirm(r) {
    if (r.confirmed === true) return 'ยืนยันแล้ว';
    if (r.confirmed === null) return r.oapp_id ? 'ฐานนี้ไม่มีช่องยืนยันนัด' : 'ไม่มีใบนัด oapp ใน HOSxP';
    if (r.oapp_status_id === 4) return 'นัดถูกยกเลิกแล้ว';
    if (r.oapp_status_id === 2) return 'มารับบริการแล้ว';
    if (r.oapp_status_id === 3) return 'ไม่มาตามนัด';
    if ((r.status_id || 1) > 1 || r.ovst_id) return 'HOSxP เริ่มตรวจแล้ว';
    return null;
  }

  async function load(silent) {
    const e = c.esc;
    if (!silent) c.main.innerHTML = '<p class="muted">กำลังโหลดนัดตรวจสุขภาพ…</p>';
    try {
      if (browserReads()) {
        const res = await Promise.all([HosxpClient.preVisits(st.from, st.to, st.by), HosxpClient.databaseName()]);
        const ids = st.by === 'reg' ? '&ids=' + res[0].map(function (r) { return r.pre_visit_id; }).join(',') : '';
        const k = await c.api('GET', 'staff/pre-visits/kiosk?from=' + st.from + '&to=' + st.to + '&by=' + st.by + (res[1] ? '&db=' + encodeURIComponent(res[1]) : '') + ids);
        st.data = Object.assign({ source: 'bms', database: res[1], rows: res[0] }, k);
      } else {
        st.data = await c.api('GET', 'staff/pre-visits?from=' + st.from + '&to=' + st.to + '&by=' + st.by + srcQ('&'));
      }
      st.loadedAt = new Date();
      st.autoFail = '';
      if (silent) { if (!autoBlocked()) renderKeep(); else scheduleAuto(); return; }
      render();
    } catch (err) {
      if (silent) { st.autoFail = err.message || 'อ่านข้อมูลไม่สำเร็จ'; autoStatus(); scheduleAuto(); return; }
      c.hxError(err);
      c.main.innerHTML = '<div class="errbox">' + e(err.message) + '</div>' +
        (st.src ? '<p><button class="btn" id="pvBack">กลับไปอ่านจากแหล่งเดิม</button></p>' : '');
      if (st.src) $('#pvBack').addEventListener('click', function () { st.src = ''; load(); });
    }
  }

  function render() {
    const e = c.esc, d = st.data, rows = d.rows;
    const count = function (f) { return rows.filter(f).length; };
    // เลือกแหล่งอ่านได้เมื่อมีฐานตรง (ฐานที่ระบบตู้เขียนนัด) ให้สลับมาดูนัดที่เพิ่งจองได้
    const forced = c.me && c.me.hosxp_source === 'direct'; // config hosxp_read = direct: อ่านฐานตรงอยู่แล้ว ไม่ต้องเลือก
    const srcPick = !forced && (d.write_db || st.src === 'direct')
      ? '<label class="f pv-src">อ่านจาก<select id="pvSrc"><option value="">' + (HosxpClient.active() ? 'BMS Session' : 'ฐานข้อมูลที่ตู้ใช้') + '</option>' +
        '<option value="direct"' + (st.src === 'direct' ? ' selected' : '') + '>ฐานตรง (' + e(d.write_db || '') + ')</option></select></label>'
      : '';
    const bookBtn = '<button type="button" class="btn primary" id="pvBook"' + (d.can_write ? '' : ' disabled title="ฐานนี้ยังไม่อนุมัติให้ระบบตู้บันทึกนัด"') + '>+ จองนัดให้ผู้ป่วย</button>';
    let notes = '';
    if (!d.can_write) {
      notes += '<div class="pv-note">จองนัดจากหน้านี้ยังไม่ได้: ' + (d.write_db ? 'ฐาน ' + e(d.write_db) + ' ยังไม่อนุมัติให้ระบบตู้บันทึกนัด' : 'ยังไม่ได้ตั้งค่าฐานตรง (hosxp_direct)') + ' · ดูรายการนัดได้ตามปกติ</div>';
    }
    if (d.write_db && !d.same_db) {
      notes += '<div class="pv-note">รายการนี้อ่านจากฐาน <b>' + e(d.database || 'ที่ระบุไม่ได้') + '</b> แต่ระบบตู้บันทึกนัดลงฐาน <b>' + e(d.write_db) + '</b> จึงไม่แสดงว่านัดไหนมาจากตู้และยกเลิกจากหน้านี้ไม่ได้' +
        (st.src !== 'direct' ? ' <button class="btn sm" id="pvDirect">อ่านจากฐานตรง</button>' : '') + '</div>';
    }
    // ยาวเกิน 3 ใบพับไว้ (ไม่บังตารางนัด) กดหัวข้อเพื่อดู
    const unsent = d.unsent.length ? '<details class="card pv-unsent"' + (d.unsent.length <= 3 ? ' open' : '') + '><summary><h3>ใบนัดที่ยังไม่ได้ส่งเข้า HOSxP (' + d.unsent.length + ')</h3></summary>' +
      d.unsent.map(function (u) {
        return '<div class="bar"><span class="grow">ใบนัด #' + u.booking_id + ' · ' + e(beDow(u.slot_date)) + ' ' + e(u.slot_period) + ' · HN ' + e(u.hn) + ' · ' + u.items_count + ' รายการ</span>' +
          '<button class="btn sm" data-send="' + u.booking_id + '"' + (d.can_write ? '' : ' disabled') + '>ส่งอีกครั้ง</button></div>';
      }).join('') + '<div id="pvSendMsg"></div></details>' : '';
    // ยืนยันนัดได้เมื่อฐานที่อ่านคือฐานที่เขียน และฐานนั้นอนุญาตให้เขียน (ช่องยืนยันของ oapp)
    const canConfirm = d.can_write && d.same_db;
    st.canOpen = !!(canConfirm && d.open_visit && d.open_visit.can_run);
    const withOpen = st.canOpen && st.openNow;
    // ตัวกรองมีผลกับตารางเท่านั้น ตัวเลขในแถบสรุปนับทุกนัดในช่วงวันที่
    const shown = st.onlyPending ? rows.filter(function (r) { return r.confirmed !== true; }) : rows;
    const confirmable = shown.filter(function (r) { return !cannotConfirm(r); }).length;
    // แบ่งหน้า: โหลดใหม่หลังยืนยันนัดยังอยู่หน้าเดิม (ถ้าหน้านั้นยังมี) · ติ๊กเลือกทั้งหมด = เฉพาะหน้านี้
    const pages = Math.max(1, Math.ceil(shown.length / PAGE_SIZE));
    st.page = Math.min(Math.max(1, st.page || 1), pages);
    const first = (st.page - 1) * PAGE_SIZE, pageRows = shown.slice(first, first + PAGE_SIZE);
    const pageConfirmable = pageRows.filter(function (r) { return !cannotConfirm(r); }).length;
    const num = function (n) { return n.toLocaleString('th-TH'); };
    const pgBtn = function (label, to, aria) {
      return '<button type="button" class="btn sm" data-pg="' + to + '" aria-label="' + aria + '"' + (to < 1 || to > pages || to === st.page ? ' disabled' : '') + '>' + label + '</button>';
    };
    const foot = !shown.length ? '' : '<div class="bar pv-foot" role="navigation" aria-label="เลื่อนหน้าตารางนัด"><span class="grow">ทั้งหมด <b>' + num(shown.length) + '</b> รายการ' +
      ' · แสดง ' + num(first + 1) + '–' + num(first + pageRows.length) + ' · หน้า <b>' + st.page + '</b> / ' + pages + ' <span class="muted">(หน้าละไม่เกิน ' + PAGE_SIZE + ')</span></span>' +
      (pages > 1 ? pgBtn('«', 1, 'หน้าแรก') + pgBtn('‹ ก่อนหน้า', st.page - 1, 'หน้าก่อนหน้า') +
        '<label class="pv-pg">หน้า<select id="pvPage" aria-label="เลือกหน้า">' + Array.from({ length: pages }, function (_, i) { return '<option value="' + (i + 1) + '"' + (i + 1 === st.page ? ' selected' : '') + '>' + (i + 1) + '</option>'; }).join('') + '</select></label>' +
        pgBtn('ถัดไป ›', st.page + 1, 'หน้าถัดไป') + pgBtn('»', pages, 'หน้าสุดท้าย') : '') + '</div>';
    const last = st.last;
    const lastBox = !last ? '' : '<div class="pv-cf-msg ' + (last.kind === 'err' ? 'errbox' : last.kind === 'info' ? 'pv-note' : 'okbox') + '" role="status"><span class="grow">' + e(last.text) + '</span>' +
      (last.logIds && last.logIds.length ? '<button type="button" class="btn sm" id="pvUndo">ยกเลิกการยืนยันนี้</button>' : '') + '</div>';
    const confirmBar = !canConfirm ? '' : '<div class="bar pv-confirm">' +
      '<label class="pv-scan"><span aria-hidden="true">▥</span> ยิงบาร์โค้ด HN<input id="pvScan" inputmode="numeric" autocomplete="off" placeholder="ยิงหรือพิมพ์ HN แล้วกด Enter" aria-label="ยิงบาร์โค้ด HN เพื่อยืนยันนัด"></label>' +
      '<button type="button" class="btn primary" id="pvConfirmSel" disabled>' + confirmLabel(0) + '</button>' +
      (st.canOpen ? '<label class="pv-open-now" title="ยืนยันแล้วเปิด visit + ใบ Lab ทันที ไม่รอถึงเวลานัด (เฉพาะนัดวันนี้ที่ส่งจากระบบตู้ นัดวันอื่นยืนยันอย่างเดียว)">' +
        '<input type="checkbox" id="pvOpenNow"' + (st.openNow ? ' checked' : '') + '> เปิด visit ทันที (นัดวันนี้)</label>' : '') +
      '<span class="small muted">ยืนยันได้ ' + confirmable + ' นัด</span></div>' + lastBox;
    const card = function (label, n, cls) { return '<div class="pv-sum-c ' + (cls || '') + '"><b>' + n + '</b><span>' + label + '</span></div>'; };
    const table = shown.length
      ? '<div class="tbl"><table class="pv-tbl"><thead><tr>' +
        (canConfirm ? '<th class="pv-ck"><label title="เลือกทุกนัดที่ยืนยันได้' + (pages > 1 ? 'ในหน้านี้' : '') + '"><input type="checkbox" id="pvCkAll" aria-label="เลือกทุกนัดที่ยืนยันได้' + (pages > 1 ? 'ในหน้านี้' : '') + '"' + (pageConfirmable ? '' : ' disabled') + '></label></th>' : '') +
        '<th>วันที่ / เวลานัด</th><th>ลงทะเบียน</th><th>HN / ชื่อ</th><th>Package</th><th>สิทธิ์</th><th>ใบ Lab</th><th class="num">ยอด (บาท)</th><th>ที่มา</th><th>สถานะ</th>' + (canConfirm ? '<th>ยืนยันนัด</th>' : '') + '</tr></thead><tbody>' +
        pageRows.map(function (r) {
          const mine = d.kiosk_pre_visits[r.pre_visit_id];
          const stCls = r.status_id === 1 ? 'warn' : r.status_id >= 3 ? 'ok' : '';
          const why = cannotConfirm(r);
          const ck = !canConfirm ? '' : '<td class="pv-ck pv-stop">' + (why ? '' : '<label><input type="checkbox" data-ck="' + r.pre_visit_id + '" aria-label="เลือก HN ' + e(r.hn) + '"></label>') + '</td>';
          const cf = !canConfirm ? '' : '<td class="pv-stop pv-nowrap">' + (r.confirmed ? '<span class="badge ok">ยืนยันแล้ว</span>' + (r.confirmed_at ? '<div class="small muted">' + e(be(r.confirmed_at.slice(0, 10)) + ' ' + r.confirmed_at.slice(11, 16)) + '</div>' : '')
            : why ? '<span class="muted small" title="' + e(why) + '">' + e(why) + '</span>'
            : '<button type="button" class="btn sm" data-cf="' + r.pre_visit_id + '">' + (withOpen ? 'ยืนยัน + เปิด visit' : 'ยืนยัน') + '</button>') + '</td>';
          return '<tr class="pv-row' + (r.confirmed ? ' pv-done' : '') + '" tabindex="0" data-id="' + r.pre_visit_id + '">' + ck + '<td class="pv-nowrap"><b>' + e(beDow(r.appt_date)) + '</b> <span class="pv-time">' + e(timeText(r)) + '</span></td>' +
            '<td class="pv-nowrap' + (st.by === 'reg' ? ' pv-by' : ' muted') + '">' + e(be(r.reg_date)) + '</td>' +
            '<td class="pv-hn"><b>' + e(r.hn) + '</b>' + (r.name ? ' <span class="small">' + e(r.name) + '</span>' : '') + '</td>' +
            '<td class="pv-pkg" title="' + e(r.prog_name || '') + '">' + e(r.prog_name || (r.prog_id ? 'Package ' + r.prog_id : '–')) + (r.prog_list.length > 1 ? '<div class="small muted">+' + (r.prog_list.length - 1) + ' Package</div>' : '') + '</td>' +
            '<td class="pv-right" title="' + e(r.pttype_name || '') + '">' + (r.pttype_name ? e(r.pttype_name) + ' <span class="small muted">(' + e(r.pttype) + ')</span>' : e(r.pttype || '–')) + '</td><td>' + r.sheets.length + '</td><td class="num">' + money(r.total) + '</td>' +
            '<td>' + (mine && mine.source === 'REST_DIRECT' ? '<span class="badge ok">ตู้ภายนอก ' + e(mine.client) + '</span>' : mine ? (mine.cancelled ? '<span class="badge err">ตู้ #' + mine.booking_id + ' ยกเลิกแล้ว</span>' : '<span class="badge ok">ตู้ #' + mine.booking_id + '</span>') : d.same_db ? '<span class="badge">HOSxP</span>' : '<span class="muted">–</span>') + '</td>' +
            '<td><span class="badge ' + stCls + '">' + e(r.status_name || '–') + '</span>' + openLine(r) + '</td>' + cf + '</tr>';
        }).join('') + '</tbody></table></div>' + foot
      : '<div class="card"><p class="muted">' + (rows.length ? 'ยืนยันนัดครบทุกนัดในช่วงวันที่นี้แล้ว (ยกเลิกติ๊ก "เฉพาะที่ยังไม่ยืนยัน" เพื่อดูทั้งหมด)' : (st.by === 'reg' ? 'ไม่มีนัดตรวจสุขภาพที่ลงทะเบียนในช่วงวันที่นี้' : 'ไม่มีนัดตรวจสุขภาพในวันนี้')) + '</p></div>';

    const dayName = (st.by === 'reg' ? 'ลงทะเบียน ' : '') + (st.from === st.to ? c.fmtDay.format(c.pd(st.from)) + ' (' + be(st.from) + ')' : beDow(st.from) + ' – ' + beDow(st.to) + ' (' + spanDays(st.from, st.to) + ' วัน)');
    c.main.innerHTML = '<form class="bar filters pkg-head pv-head pv-date" id="pvRange">' +
      '<div class="pkg-title"><h2>นัดตรวจสุขภาพ</h2><span class="pv-dayname">' + e(dayName) + '</span></div>' +
      '<label class="pv-in pv-bysel">กรองตาม<select id="pvBy" aria-label="กรองช่วงวันที่ตาม"><option value="appt"' + (st.by === 'appt' ? ' selected' : '') + '>วันนัด</option>' +
        '<option value="reg"' + (st.by === 'reg' ? ' selected' : '') + '>วันที่ลงทะเบียน</option></select></label>' +
      '<span class="pv-dates"><button type="button" class="btn sm" id="pvPrev" aria-label="ช่วงก่อนหน้า">‹</button>' +
      '<label class="pv-in">ตั้งแต่<input id="pvFrom" value="' + be(st.from) + '" placeholder="วว/ดด/ปปปป" inputmode="numeric" autocomplete="off" aria-label="ตั้งแต่วันที่ (วว/ดด/ปปปป พ.ศ.)"></label>' +
      '<label class="pv-in">ถึง<input id="pvTo" value="' + be(st.to) + '" placeholder="วว/ดด/ปปปป" inputmode="numeric" autocomplete="off" aria-label="ถึงวันที่ (วว/ดด/ปปปป พ.ศ.)"></label>' +
      '<button type="button" class="btn sm pv-cal-open" id="pvCalOpen" aria-haspopup="dialog" aria-label="เลือกช่วงจากปฏิทิน" title="เลือกช่วงจากปฏิทิน">📅</button>' +
      '<button class="btn sm primary">แสดง</button><button type="button" class="btn sm" id="pvNext" aria-label="ช่วงถัดไป">›</button></span>' +
      '<span class="pv-quick"><button type="button" class="btn sm" data-q="today">วันนี้</button><button type="button" class="btn sm" data-q="week">7 วัน</button><button type="button" class="btn sm" data-q="month">เดือนนี้</button></span>' +
      '<span class="pkg-actions">' + srcPick + bookBtn + '</span></form><div id="pvRangeMsg"></div>' +
      notes + unsent +
      '<div class="pv-sum">' + card('นัดทั้งหมด', rows.length) + card('รอส่งตรวจ', count(function (r) { return r.status_id === 1; }), 'warn') +
      card('ยืนยันนัดแล้ว', count(function (r) { return r.confirmed === true; }), 'ok') +
      card('กำลังตรวจ', count(function (r) { return r.status_id === 2; })) + card('รอผล / รายงานผล', count(function (r) { return r.status_id >= 3; })) +
      '<label class="chk pv-only"><input type="checkbox" id="pvOnlyPending"' + (st.onlyPending ? ' checked' : '') + '> เฉพาะที่ยังไม่ยืนยัน' +
        (st.onlyPending ? ' <span class="small muted">(แสดง ' + shown.length + ' จาก ' + rows.length + ')</span>' : '') + '</label>' +
      '<label class="pv-auto small">รีเฟรชอัตโนมัติ<select id="pvAuto" aria-label="รีเฟรชอัตโนมัติ">' +
        AUTO_CHOICES.map(function (x) { return '<option value="' + x[0] + '"' + (x[0] === st.auto ? ' selected' : '') + '>' + x[1] + '</option>'; }).join('') +
        '</select><span id="pvAutoAt" class="muted" aria-live="polite"></span></label>' +
      '<span class="pv-from small muted">อ่านจาก ' + e(d.source === 'bms' ? 'BMS Session' : d.source === 'direct' ? 'ฐานตรง' : 'ฐานข้อมูล') + (d.database ? ' · ' + e(d.database) : '') + '</span></div>' +
      autoLine() + confirmBar + table;

    $('#pvCalOpen').addEventListener('click', function () { openCal(this); });
    $('#pvAuto').addEventListener('change', function (ev) {
      st.auto = Number(ev.target.value);
      try { localStorage.setItem(PV_AUTO, String(st.auto)); } catch (x) { /* โหมดส่วนตัว: ไม่จำก็ได้ */ }
      autoStatus();
      scheduleAuto();
    });
    autoStatus();
    scheduleAuto();
    $('#pvBy').addEventListener('change', function (ev) {
      st.by = ev.target.value === 'reg' ? 'reg' : 'appt';
      st.page = 1;
      try { localStorage.setItem(PV_BY, st.by); } catch (x) { /* โหมดส่วนตัว: ไม่จำก็ได้ */ }
      load();
    });
    $('#pvPrev').addEventListener('click', function () { shift(-1); });
    $('#pvNext').addEventListener('click', function () { shift(1); });
    $('#pvRange').addEventListener('submit', function (ev) {
      ev.preventDefault();
      const f = parseBe($('#pvFrom').value), t = parseBe($('#pvTo').value || $('#pvFrom').value);
      if (!f || !t) { c.flash($('#pvRangeMsg'), 'กรอกวันที่แบบ วว/ดด/ปปปป เช่น ' + be(c.me.today)); return; }
      if (t < f) { c.flash($('#pvRangeMsg'), 'วันที่ "ถึง" ต้องไม่ก่อนวันที่ "ตั้งแต่"'); return; }
      if (spanDays(f, t) > MAX_DAYS + 1) { c.flash($('#pvRangeMsg'), 'เลือกช่วงวันที่ได้ไม่เกิน 3 เดือน'); return; }
      setRange(f, t);
    });
    $$('[data-q]').forEach(function (b) {
      b.addEventListener('click', function () {
        const t = c.me.today;
        if (b.dataset.q === 'today') setRange(t, t);
        else if (b.dataset.q === 'week') setRange(t, addDays(t, 6));
        else { const d = c.pd(t); setRange(c.iso(new Date(d.getFullYear(), d.getMonth(), 1)), c.iso(new Date(d.getFullYear(), d.getMonth() + 1, 0))); }
      });
    });
    if ($('#pvSrc')) $('#pvSrc').addEventListener('change', function (ev) { st.src = ev.target.value; load(); });
    if ($('#pvDirect')) $('#pvDirect').addEventListener('click', function () { st.src = 'direct'; load(); });
    $('#pvBook').addEventListener('click', openBooking);
    $$('[data-send]').forEach(function (b) {
      b.addEventListener('click', async function () {
        b.disabled = true;
        try {
          const r = await c.api('POST', 'staff/pre-visits/bookings/' + b.dataset.send + '/send');
          await load();
          alertOk('ส่งใบนัด #' + r.booking_id + ' เข้า HOSxP แล้ว: นัด oapp ' + r.oapp_id + ' · ใบเตรียมตรวจ ' + r.ckup_pre_visit_id);
        } catch (err) { b.disabled = false; c.flash($('#pvSendMsg'), err.message); }
      });
    });
    $('#pvOnlyPending').addEventListener('change', function (ev) {
      st.onlyPending = ev.target.checked;
      st.page = 1;
      try { localStorage.setItem(PV_ONLY_PENDING, st.onlyPending ? '1' : '0'); } catch (x) { /* โหมดส่วนตัว: ไม่จำก็ได้ */ }
      render();
    });
    if (canConfirm) bindConfirm();
    $$('[data-pg]').forEach(function (b) { b.addEventListener('click', function () { goPage(Number(b.dataset.pg)); }); });
    if ($('#pvPage')) $('#pvPage').addEventListener('change', function (ev) { goPage(Number(ev.target.value)); });
    if ($('#pvRunOpen')) $('#pvRunOpen').addEventListener('click', function () { runOpenVisits(this); });
    $$('.pv-row').forEach(function (tr) {
      const open = function () { openDetail(Number(tr.dataset.id)); };
      tr.addEventListener('click', open);
      tr.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') open(); });
    });
  }

  /** เปลี่ยนหน้าตาราง แล้วกลับไปหัวตาราง */
  // ---------- รีเฟรชอัตโนมัติ ----------
  function hhmmss(d) { return d.toLocaleTimeString('th-TH', { hour: '2-digit', minute: '2-digit', second: '2-digit' }); }
  function autoStatus() {
    const el = $('#pvAutoAt');
    if (!el) return;
    el.textContent = st.autoFail ? ' รีเฟรชไม่สำเร็จ จะลองใหม่' : st.loadedAt ? ' อัปเดต ' + hhmmss(st.loadedAt) : '';
    el.classList.toggle('pv-auto-err', !!st.autoFail);
    if (st.autoFail) el.title = st.autoFail; else el.removeAttribute('title');
  }
  function scheduleAuto() {
    clearTimeout(autoTimer);
    autoTimer = null;
    if (st.auto > 0) autoTimer = setTimeout(autoTick, st.auto * 1000);
  }
  function popoverOpen() {
    try { return !!document.querySelector('[popover]:popover-open'); } catch (x) { return false; }
  }
  // ไม่โหลดทับตอนผู้ใช้กำลังทำอะไรอยู่: ติ๊กเลือกไว้ / พิมพ์ในช่อง / เปิดหน้าต่าง / ปฏิทิน
  function autoBlocked() {
    if (document.hidden || popoverOpen() || document.querySelector('dialog[open]')) return true;
    if ($$('[data-ck]').some(function (b) { return b.checked; })) return true;
    const a = document.activeElement;
    return !!(a && c.main.contains(a) && /^(INPUT|SELECT|TEXTAREA)$/.test(a.tagName) && a.type !== 'checkbox');
  }
  function autoTick() {
    autoTimer = null;
    if (!document.getElementById('pvRange')) return; // ออกจากแท็บนี้แล้ว: หยุด (กลับมาที่แท็บจะโหลดและตั้งเวลาใหม่)
    if (autoBlocked()) { scheduleAuto(); return; }
    load(true);
  }
  // วาดใหม่โดยคงตำแหน่งเลื่อนของหน้าและตาราง
  function renderKeep() {
    const tbl = c.main.querySelector('.tbl');
    const top = tbl ? tbl.scrollTop : 0, left = tbl ? tbl.scrollLeft : 0, y = window.scrollY;
    render();
    const t2 = c.main.querySelector('.tbl');
    if (t2) { t2.scrollTop = top; t2.scrollLeft = left; }
    window.scrollTo(0, y);
  }
  document.addEventListener('visibilitychange', function () {
    // กลับมาที่แท็บเบราว์เซอร์หลังหายไปนานกว่ารอบที่ตั้ง: รีเฟรชทันที
    if (!document.hidden && st.auto > 0 && st.loadedAt && document.getElementById('pvRange') && Date.now() - st.loadedAt >= st.auto * 1000) autoTick();
  });

  function goPage(p) {
    st.page = p;
    render();
    const t = $('.pv-tbl');
    if (t) { t.closest('.tbl').scrollTop = 0; t.closest('.tbl').scrollIntoView({ block: 'nearest' }); }
  }

  // ---------- เปิด visit อัตโนมัติ (ขั้นที่ 1): สถานะต่อแถว · บรรทัดรอบล่าสุด · ปุ่มเปิดตอนนี้ ----------
  function visitOpenOf(id) { return (st.data.visit_open || {})[id] || null; }

  // ข้อความจาก tx() ขึ้นต้นด้วย "เปิด visit ไม่สำเร็จ:" ซ้ำกับหัวข้อที่แสดงอยู่แล้ว
  function failWhy(s) { return String(s || '–').replace(/^เปิด visit ไม่สำเร็จ:\s*/, ''); }

  function openLine(r) {
    const e = c.esc, v = visitOpenOf(r.pre_visit_id);
    if (v && v.status === 'OPENED') return '<div class="small muted">เปิด visit แล้ว' + (v.vn ? ' · VN ' + e(v.vn) : '') + '</div>' +
      (v.reason ? '<div class="small pv-open-err">' + e(v.reason) + '</div>' : '');
    if (v && v.status === 'FAILED') {
      const why = failWhy(v.reason);
      return '<div class="small pv-open-err" title="' + e(v.reason || '') + '">เปิดไม่สำเร็จ: ' + e(why) + '</div>';
    }
    if (v && v.status === 'SKIPPED' && /HOSxP/.test(v.reason || '')) return '<div class="small muted">HOSxP เปิดไว้แล้ว</div>';
    if (v && v.status === 'UNDONE') return '<div class="small muted">ยกเลิก visit แล้ว</div>';
    if (v && v.status === 'NO_SHOW') return '<div class="small muted">ไม่มาตามนัด</div>';
    return r.ovst_id ? '<div class="small muted">เปิด visit แล้ว</div>' : '';
  }

  function autoLine() {
    const e = c.esc, o = st.data.open_visit;
    if (!o) return '';
    const at = o.last_run_at ? new Date(o.last_run_at.replace(' ', 'T')) : null;
    // เปิดอยู่แต่งานตั้งเวลาไม่ได้รันเกิน 15 นาที (หรือยังไม่เคยรัน) = สีแดง
    const late = o.enabled && (!at || isNaN(at) || Date.now() - at.getTime() > 15 * 60 * 1000);
    const when = !o.last_run_at ? 'ยังไม่เคยรัน'
      : (o.last_run_at.slice(0, 10) === c.iso(new Date()) ? '' : be(o.last_run_at.slice(0, 10)) + ' ') + o.last_run_at.slice(11, 16);
    return '<div class="bar pv-auto' + (late ? ' late' : '') + '"><span class="grow">เปิด visit อัตโนมัติ: <b>' + (o.enabled ? 'เปิดอยู่' : 'ปิดอยู่') + '</b> · รอบล่าสุด ' + e(when) +
      (o.enabled ? ' · ยกเลิกคนไม่มาหลัง ' + e(o.close_day_at) + ' น.' : '') + '</span>' +
      (o.can_run ? '<button type="button" class="btn sm" id="pvRunOpen">เปิด visit ที่ถึงเวลาแล้วตอนนี้</button>' : '') + '</div>';
  }

  async function runOpenVisits(btn) {
    btn.disabled = true;
    try {
      const r = await c.api('POST', 'staff/pre-visits/open-visits/run', {});
      if (r.busy) {
        st.last = { kind: 'info', text: 'อีกรอบกำลังเปิด visit อยู่ ลองใหม่อีกครั้งในอีกสักครู่' };
      } else {
        const parts = [];
        if (r.opened.length) parts.push('เปิด visit แล้ว ' + r.opened.length + ' นัด' + (r.opened.length <= 3 ? ' (HN ' + r.opened.map(function (x) { return x.hn; }).join(', ') + ')' : ''));
        if (r.skipped.length) parts.push('ข้าม ' + r.skipped.length + ' นัด: ' + r.skipped.slice(0, 3).map(function (x) { return 'HN ' + x.hn + ' ' + x.reason; }).join(', '));
        if (r.failed.length) parts.push('ไม่สำเร็จ ' + r.failed.length + ' นัด: ' + r.failed.slice(0, 3).map(function (x) { return 'HN ' + x.hn + ' ' + failWhy(x.reason); }).join(', ') + (r.failed.length > 3 ? ' …' : ''));
        if (r.no_show.length) parts.push('ยกเลิก visit คนไม่มา ' + r.no_show.length + ' นัด');
        st.last = { kind: r.failed.length ? 'err' : parts.length ? 'ok' : 'info', text: parts.length ? parts.join(' · ') : 'ยังไม่มีนัดที่ถึงเวลาเปิด visit' };
      }
    } catch (err) {
      st.last = { kind: 'err', text: err.message };
    }
    await load();
  }

  const VO_TEXT = { OPENED: 'เปิด visit แล้ว', FAILED: 'เปิดไม่สำเร็จ', SKIPPED: 'ข้าม', UNDONE: 'ยกเลิก visit แล้ว', NO_SHOW: 'ไม่มาตามนัด (ยกเลิก visit แล้ว)' };
  const UNDO_REASON = {
    VISIT_STARTED: 'visit นี้เริ่มตรวจแล้ว (มีค่าใช้จ่าย วินิจฉัย ซักประวัติ ผล Lab หรือย้ายแผนก) ยกเลิกจากหน้านี้ไม่ได้ ให้แก้ใน HOSxP',
    NOT_FOUND: 'ไม่พบ visit นี้ หรือยกเลิกไปแล้ว',
    WRITE_NOT_ALLOWED: 'ฐานนี้ไม่อนุญาตให้ระบบตู้แก้ไข',
  };

  // ---------- ยืนยันนัด: เลือกหลายคน / ทีละคน / ยิงบาร์โค้ด HN (เขียนช่องยืนยันของ oapp ผ่าน api เท่านั้น) ----------
  function bindConfirm() {
    const boxes = $$('[data-ck]'), all = $('#pvCkAll'), btn = $('#pvConfirmSel');
    const sync = function () {
      const n = boxes.filter(function (b) { return b.checked; }).length;
      btn.textContent = confirmLabel(n);
      btn.disabled = n === 0;
      if (all) { all.checked = n > 0 && n === boxes.length; all.indeterminate = n > 0 && n < boxes.length; }
    };
    boxes.forEach(function (b) { b.addEventListener('change', sync); });
    if (all) all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); sync(); });
    // คลิกช่องเลือก/ปุ่มยืนยันในแถว ไม่เปิดรายละเอียดนัด
    $$('.pv-stop').forEach(function (td) {
      td.addEventListener('click', function (ev) { ev.stopPropagation(); });
      td.addEventListener('keydown', function (ev) { ev.stopPropagation(); });
    });
    btn.addEventListener('click', function () {
      confirmIds(boxes.filter(function (b) { return b.checked; }).map(function (b) { return Number(b.dataset.ck); }), btn);
    });
    $$('[data-cf]').forEach(function (b) { b.addEventListener('click', function () { confirmIds([Number(b.dataset.cf)], b); }); });
    const scan = $('#pvScan');
    scan.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter') return;
      ev.preventDefault();
      const hn = scan.value.trim();
      if (hn) confirmScan(hn, scan);
    });
    if (st.scanFocus) { st.scanFocus = false; scan.focus(); }
    if ($('#pvUndo')) $('#pvUndo').addEventListener('click', function () { undoLast(this); });
    const on = $('#pvOpenNow');
    if (on) on.addEventListener('change', function () {
      st.openNow = on.checked;
      try { localStorage.setItem(PV_OPEN_NOW, st.openNow ? '1' : '0'); } catch (x) { /* โหมดส่วนตัว: ไม่จำก็ได้ */ }
      sync();
      $$('[data-cf]').forEach(function (b) { b.textContent = st.openNow ? 'ยืนยัน + เปิด visit' : 'ยืนยัน'; });
    });
  }

  function openNowOn() { return st.canOpen && st.openNow; }
  function confirmLabel(n) { return (openNowOn() ? 'ยืนยัน + เปิด visit' : 'ยืนยันนัดที่เลือก') + ' (' + n + ')'; }

  /** ผลเปิด visit หลังยืนยัน (PreVisit::openAfter) */
  function visitText(v) {
    if (!v) return '';
    const parts = [];
    if (v.opened.length) parts.push('เปิด visit แล้ว ' + v.opened.length + ' นัด' + (v.opened.length <= 3 ? ' (VN ' + v.opened.map(function (x) { return x.vn; }).join(', ') + ')' : ''));
    const charges = v.opened.reduce(function (t, x) { return t + (x.charges || 0); }, 0);
    if (charges) parts.push('ลงค่าใช้จ่าย ' + charges + ' รายการ (ลูกหนี้สิทธิ)');
    v.opened.filter(function (x) { return x.charge_note; }).slice(0, 3).forEach(function (x) { parts.push('HN ' + x.hn + ' ' + x.charge_note); });
    if (v.skipped.length) parts.push('ไม่ได้เปิด visit ' + v.skipped.length + ' นัด: ' + v.skipped.slice(0, 3).map(function (x) { return (x.hn ? 'HN ' + x.hn + ' ' : '') + x.message; }).join(', ') + (v.skipped.length > 3 ? ' …' : ''));
    if (v.failed.length) parts.push('เปิด visit ไม่สำเร็จ ' + v.failed.length + ' นัด: ' + v.failed.slice(0, 3).map(function (x) { return 'HN ' + x.hn + ' ' + failWhy(x.message); }).join(', ') + (v.failed.length > 3 ? ' …' : ''));
    if (v.error) parts.push('เปิด visit ไม่ได้: ' + v.error.message);
    return parts.length ? ' · ' + parts.join(' · ') : '';
  }
  function visitBad(v) { return !!(v && (v.error || v.failed.length)); }

  function skippedText(sk) {
    if (!sk || !sk.length) return '';
    return ' · ข้าม ' + sk.length + ' นัด: ' + sk.slice(0, 5).map(function (s) { return (s.hn ? 'HN ' + s.hn + ' ' : '') + s.message; }).join(', ') + (sk.length > 5 ? ' …' : '');
  }

  async function confirmIds(ids, btn) {
    if (!ids.length) return;
    btn.disabled = true;
    try {
      const r = await c.api('POST', 'staff/pre-visits/confirm', { ids: ids, open_visit: openNowOn() });
      const n = r.confirmed.length;
      // เปิด visit ไปแล้ว: ไม่มีปุ่มยกเลิกการยืนยัน (ยกเลิก visit ทีละนัดในรายละเอียดนัด)
      const opened = r.visit && r.visit.opened.length;
      st.last = { kind: visitBad(r.visit) ? 'err' : n || opened ? 'ok' : 'info', logIds: opened ? [] : r.confirmed.map(function (x) { return x.log_id; }),
        text: (n ? 'ยืนยันนัดแล้ว ' + n + ' นัด' + (n <= 3 ? ' (HN ' + r.confirmed.map(function (x) { return x.hn; }).join(', ') + ')' : '') : 'ไม่มีนัดที่ยืนยันเพิ่ม') +
          skippedText(r.visit ? r.skipped.filter(function (x) { return x.reason !== 'ALREADY'; }) : r.skipped) + visitText(r.visit) };
    } catch (err) {
      st.last = { kind: 'err', text: err.message };
    }
    await load();
  }

  async function confirmScan(hn, input) {
    input.disabled = true;
    st.scanFocus = true;
    try {
      const r = await c.api('POST', 'staff/pre-visits/confirm-scan', { hn: hn, from: st.from, to: st.to, by: st.by, open_visit: openNowOn() });
      const p = r.patient || r.already;
      const who = 'HN ' + p.hn + (p.name ? ' ' + p.name : '') + ' · ' + beDow(p.appt_date) + ' ' + timeText(p);
      const vt = visitText(r.visit), opened = r.visit && r.visit.opened.length;
      const kind = function (k) { return visitBad(r.visit) ? 'err' : opened ? 'ok' : k; };
      if (r.already) st.last = { kind: kind('info'), text: who + ' ยืนยันไว้แล้ว' + (p.confirmed_at ? ' (' + be(p.confirmed_at.slice(0, 10)) + ' ' + p.confirmed_at.slice(11, 16) + ')' : '') + vt };
      else if (r.confirmed.length) st.last = { kind: kind('ok'), text: 'ยืนยันนัดแล้ว: ' + who + vt, logIds: opened ? [] : r.confirmed.map(function (x) { return x.log_id; }) };
      else st.last = { kind: kind('info'), text: who + skippedText(r.skipped) + vt };
    } catch (err) {
      st.last = { kind: 'err', text: 'HN ' + hn + ': ' + err.message };
    }
    await load();
  }

  async function undoLast(btn) {
    btn.disabled = true;
    try {
      const r = await c.api('POST', 'staff/pre-visits/confirm/undo', { log_ids: st.last.logIds });
      st.last = { kind: r.undone.length ? 'ok' : 'info', text: (r.undone.length ? 'ยกเลิกการยืนยันแล้ว ' + r.undone.length + ' นัด' : 'ไม่มีนัดที่ยกเลิกการยืนยัน') + skippedText(r.skipped) };
    } catch (err) {
      st.last = { kind: 'err', text: err.message };
    }
    await load();
  }

  function alertOk(msg) {
    const box = document.createElement('div');
    box.innerHTML = '<div class="okbox" role="status">' + c.esc(msg) + '</div>';
    c.main.insertBefore(box, c.main.children[2] || null);
  }

  // ---------- ปฏิทินเลือกช่วงวันที่ ----------
  // <dialog popover="auto"> แบบไม่บังทั้งหน้า (คลิกนอกกล่อง/Esc ปิด) · เบราว์เซอร์ที่ไม่มี popover ใช้ dialog.show() + Esc เอง
  // คลิกวันแรก = วันเริ่ม คลิกวันที่สอง = วันสิ้นสุด (ก่อนวันเริ่มก็สลับให้) คลิกวันเดิมซ้ำ = วันเดียว · แสดง 2 เดือนติดกัน ปี พ.ศ.
  const TH_MONTH = ['มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'];
  const cal = { el: null, month: null, start: null, hover: null, msg: '' };

  function calEl() {
    if (cal.el) return cal.el;
    const d = document.createElement('dialog');
    d.id = 'pvCal';
    d.className = 'pv-cal';
    d.setAttribute('aria-labelledby', 'pvCalTitle');
    if (Object.prototype.hasOwnProperty.call(HTMLElement.prototype, 'popover')) d.setAttribute('popover', 'auto');
    document.body.appendChild(d);
    d.addEventListener('click', onCalClick);
    d.addEventListener('mouseover', function (ev) {
      const b = ev.target.closest('[data-d]');
      if (cal.start && b && b.dataset.d !== cal.hover) { cal.hover = b.dataset.d; paintCal(); }
    });
    // ปิดแล้วให้โฟกัสกลับปุ่มปฏิทิน (คีย์บอร์ดไม่หลง) เว้นผู้ใช้คลิกไปที่อื่นแล้ว
    const back = function () {
      const b = document.getElementById('pvCalOpen'), a = document.activeElement;
      if (b && (!a || a === document.body || d.contains(a))) b.focus();
    };
    d.addEventListener('toggle', function (ev) { if (ev.newState === 'closed') back(); });
    d.addEventListener('close', back);
    d.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && !d.hasAttribute('popover')) { ev.preventDefault(); closeCal(); }
    });
    cal.el = d;
    return d;
  }

  function calOpen() { return !!cal.el && (cal.el.hasAttribute('popover') ? cal.el.matches(':popover-open') : cal.el.open); }
  function closeCal() {
    if (!calOpen()) return;
    if (cal.el.hasAttribute('popover')) cal.el.hidePopover(); else cal.el.close();
  }

  function openCal(btn) {
    const d = calEl();
    cal.start = null; cal.hover = null; cal.msg = '';
    cal.month = c.pd(st.from.slice(0, 8) + '01');
    drawCal();
    if (d.hasAttribute('popover')) d.showPopover(); else d.show();
    // วางใต้ปุ่ม (ล้นจอล่างวางเหนือปุ่ม ล้นขวาชิดขอบ)
    const r = btn.getBoundingClientRect(), w = d.offsetWidth, h = d.offsetHeight;
    d.style.left = Math.max(8, Math.min(r.left, window.innerWidth - w - 8)) + 'px';
    d.style.top = Math.max(8, r.bottom + 6 + h > window.innerHeight && r.top - 6 - h > 0 ? r.top - 6 - h : Math.min(r.bottom + 6, window.innerHeight - h - 8)) + 'px';
    focusDay(st.from);
  }

  function focusDay(iso) {
    const b = cal.el.querySelector('[data-d="' + iso + '"]') || cal.el.querySelector('[data-d]');
    if (b) b.focus();
  }

  function monthGrid(first) {
    const y = first.getFullYear(), m = first.getMonth(), days = new Date(y, m + 1, 0).getDate();
    let h = '<div class="pv-cal-m"><div class="pv-cal-mt">' + TH_MONTH[m] + ' ' + (y + 543) + '</div><div class="pv-cal-g" role="group" aria-label="' + TH_MONTH[m] + ' ' + (y + 543) + '">' +
      DOW.map(function (x) { return '<span class="pv-cal-dow" aria-hidden="true">' + x.replace('.', '') + '</span>'; }).join('');
    for (let i = 0; i < first.getDay(); i++) h += '<span></span>';
    for (let n = 1; n <= days; n++) {
      const iso = c.iso(new Date(y, m, n));
      h += '<button type="button" class="pv-cal-d" data-d="' + iso + '" aria-label="' + c.esc(c.fmtDay.format(new Date(y, m, n))) + '">' + n + '</button>';
    }
    return h + '</div></div>';
  }

  function drawCal() {
    const next = new Date(cal.month.getFullYear(), cal.month.getMonth() + 1, 1);
    cal.el.innerHTML = '<div class="pv-cal-h"><h2 id="pvCalTitle">เลือกช่วงวันที่</h2><button type="button" class="btn sm" data-cal="close">ปิด</button></div>' +
      '<div class="pv-cal-nav"><button type="button" class="btn sm" data-cal="prev" aria-label="เดือนก่อนหน้า">‹ เดือนก่อน</button>' +
      '<button type="button" class="btn sm" data-cal="today">วันนี้</button>' +
      '<button type="button" class="btn sm" data-cal="next" aria-label="เดือนถัดไป">เดือนถัดไป ›</button></div>' +
      '<div class="pv-cal-ms">' + monthGrid(cal.month) + monthGrid(next) + '</div>' +
      '<p class="pv-cal-hint" id="pvCalHint" aria-live="polite"></p>';
    paintCal();
  }

  /** ระบายช่วงที่เลือก (ระหว่างเลือก: วันเริ่มถึงวันที่ชี้อยู่) วันนี้ และข้อความบอกขั้นตอน */
  function paintCal() {
    let a = st.from, b = st.to;
    if (cal.start) {
      const o = cal.hover || cal.start;
      a = o < cal.start ? o : cal.start;
      b = o < cal.start ? cal.start : o;
    }
    cal.el.querySelectorAll('[data-d]').forEach(function (btn) {
      const d = btn.dataset.d, end = d === a || d === b;
      btn.classList.toggle('end', end);
      btn.classList.toggle('in', d > a && d < b);
      btn.classList.toggle('today', d === c.me.today);
      btn.setAttribute('aria-pressed', end ? 'true' : 'false');
    });
    const hint = cal.el.querySelector('#pvCalHint');
    hint.classList.toggle('err', !!cal.msg);
    hint.textContent = cal.msg || (cal.start
      ? 'วันเริ่ม ' + beDow(cal.start) + ' · คลิกวันสิ้นสุด (คลิกวันเดิมอีกครั้ง = ดูวันเดียว)'
      : 'ตอนนี้ ' + (st.from === st.to ? beDow(st.from) : beDow(st.from) + ' – ' + beDow(st.to)) + ' · คลิกวันเริ่มต้น');
  }

  function onCalClick(ev) {
    const t = ev.target.closest('[data-cal],[data-d]');
    if (!t) return;
    if (t.dataset.cal === 'close') { closeCal(); return; }
    if (t.dataset.cal) {
      const m = cal.month;
      cal.month = t.dataset.cal === 'today' ? c.pd(c.me.today.slice(0, 8) + '01') : new Date(m.getFullYear(), m.getMonth() + (t.dataset.cal === 'next' ? 1 : -1), 1);
      drawCal();
      cal.el.querySelector('[data-cal="' + t.dataset.cal + '"]').focus();
      return;
    }
    const d = t.dataset.d;
    if (!cal.start) { cal.start = d; cal.hover = d; cal.msg = ''; paintCal(); return; }
    const f = d < cal.start ? d : cal.start, to = d < cal.start ? cal.start : d;
    if (spanDays(f, to) > MAX_DAYS + 1) {
      cal.msg = 'เลือกช่วงวันที่ได้ไม่เกิน 3 เดือน · คลิกวันสิ้นสุดใหม่';
      paintCal();
      return;
    }
    closeCal();
    setRange(f, to);
  }

  // ---------- รายละเอียดนัด ----------
  async function openDetail(id) {
    const e = c.esc, d = st.data;
    let r;
    try {
      r = browserReads() ? await HosxpClient.preVisitDetail(id) : await c.api('GET', 'staff/pre-visits/' + id + srcQ());
    } catch (err) { c.hxError(err); alert(err.message); return; }
    if (!r) { alert('ไม่พบนัดนี้ใน HOSxP'); return; }
    const mine = d.kiosk_pre_visits[id];
    const vo = visitOpenOf(id);
    const o = r.oapp;
    const facts = function (pairs) { return '<dl class="pv-facts">' + pairs.map(function (p) { return '<div><dt>' + p[0] + '</dt><dd>' + p[1] + '</dd></div>'; }).join('') + '</dl>'; };
    const sheets = r.sheets.map(function (s) {
      return '<div class="pv-sheet"><div class="bar"><h4 class="grow">' + e(s.form_name || 'ใบ Lab') + '</h4><span class="small muted">เลขใบ ' + s.number + (s.vn ? ' · VN ' + e(s.vn) : '') + '</span></div>' +
        '<table><tbody>' + s.items.map(function (i) {
          return '<tr><td>' + e(i.name) + (i.type === 'PROFILE' ? ' <span class="badge">ชุดตรวจ</span>' : '') + '</td><td class="num">' + money(i.price) + '</td></tr>';
        }).join('') + '<tr class="pv-subtotal"><td>รวมใบนี้</td><td class="num">' + money(s.total) + '</td></tr></tbody></table></div>';
    }).join('');
    c.openDialog('นัดตรวจสุขภาพ · HN ' + r.hn,
      facts([['วันที่นัด', e(beDow(r.appt_date))], ['ช่วงเวลานัด', e(timeText(r))], ['ผู้ป่วย', e(r.hn) + (r.name ? ' ' + e(r.name) : '')],
        ['Package', e(r.prog_name || '–')], ['สิทธิ์', r.pttype_name ? e(r.pttype_name) + ' <span class="small muted">(รหัส ' + e(r.pttype) + ')</span>' : e(r.pttype || '–')], ['สถานะ', e(r.status_name || '–') + (r.ovst_id ? ' · เปิด visit แล้ว' : '')],
        ['ใบนัด oapp', o ? e(String(o.oapp_id)) + ' · ' + e((o.nexttime || '').slice(0, 5)) + (o.nexttime_end ? '–' + e(o.nexttime_end.slice(0, 5)) : '') + ' · คลินิก ' + e(o.clinic || '–') + ' · ห้อง ' + e(o.depcode || '–') : 'ไม่พบ'],
        ['เปิด visit อัตโนมัติ', vo ? e(VO_TEXT[vo.status] || vo.status) + (vo.vn ? ' · VN ' + e(vo.vn) : '') + (vo.reason ? ' · ' + e(vo.reason) : '') : '–'],
        ['ที่มา', mine && mine.source === 'REST_DIRECT' ? 'ตู้ภายนอก ' + e(mine.client) + (mine.ref ? ' (อ้างอิง ' + e(mine.ref) + ')' : '') + ' ยกเลิกได้ทาง API ของตู้เครื่องนั้น' : mine ? 'ตู้ (ใบนัด #' + mine.booking_id + (mine.cancelled ? ' ยกเลิกในระบบตู้แล้ว แต่ยังอยู่ใน HOSxP' : '') + ')' : d.same_db ? 'หน้าจอ HOSxP' : 'ไม่ทราบ (คนละฐานกับที่ระบบตู้เขียน)']]) +
      (o && o.note ? '<p class="small muted">' + e(o.note) + '</p>' : '') + sheets +
      '<div class="bar pv-total"><b class="grow">ยอดรวมทุกใบ</b><b>' + money(r.total) + ' บาท</b></div>',
      (vo && vo.status === 'OPENED' && d.open_visit && d.open_visit.can_run ? '<button class="btn danger" id="pvUndoVisit">ยกเลิก visit นี้</button>' : '') +
      (mine && mine.source !== 'REST_DIRECT' && d.can_write ? '<button class="btn danger" id="pvCancel">' + (mine.cancelled ? 'ลบออกจาก HOSxP' : 'ยกเลิกนัดนี้') + '</button>' : '') + '<button class="btn" data-close>ปิด</button>');
    if ($('#pvUndoVisit')) {
      $('#pvUndoVisit').addEventListener('click', async function () {
        if (!confirm('ยกเลิก visit VN ' + vo.vn + ' ?\nระบบจะลบ visit ใบ Lab และค่าใช้จ่ายที่ระบบลงไว้')) return;
        this.disabled = true;
        try {
          const u = await c.api('POST', 'staff/pre-visits/open-visits/undo', { log_id: vo.log_id });
          if (!u.undone) { this.disabled = false; c.flash($('#dlgMsg'), UNDO_REASON[u.reason] || u.reason); return; }
          c.dlg.close();
          await load();
          alertOk('ยกเลิก visit VN ' + vo.vn + ' แล้ว');
        } catch (err) { this.disabled = false; c.flash($('#dlgMsg'), err.message); }
      });
    }
    if ($('#pvCancel')) {
      $('#pvCancel').addEventListener('click', async function () {
        if (!confirm((mine.cancelled ? 'ลบใบนัด #' + mine.booking_id + ' ออกจาก HOSxP' : 'ยกเลิกใบนัด #' + mine.booking_id) +
          '\nระบบจะลบนัด oapp และใบเตรียมตรวจ/ใบ Lab ที่ระบบตู้สร้างในฐาน ' + d.write_db + ' (กู้คืนไม่ได้)' +
          (mine.cancelled ? '' : '\nแล้วยกเลิกใบนัดในระบบตู้') + '\n\nยืนยัน?')) return;
        this.disabled = true;
        try {
          await c.api('POST', 'staff/pre-visits/bookings/' + mine.booking_id + '/cancel');
          c.dlg.close();
          await load();
          alertOk((mine.cancelled ? 'ลบใบนัด #' + mine.booking_id + ' ออกจาก HOSxP แล้ว' : 'ยกเลิกใบนัด #' + mine.booking_id + ' แล้ว'));
        } catch (err) { this.disabled = false; c.flash($('#dlgMsg'), err.message); }
      });
    }
  }

  // ---------- จองนัดให้ผู้ป่วย ----------
  function openBooking() {
    c.openDialog('จองนัดตรวจสุขภาพให้ผู้ป่วย',
      '<form id="pvFind" class="bar"><label class="f grow">เลขบัตรประชาชน หรือ HN<input name="q" inputmode="numeric" autocomplete="off" required></label>' +
      '<button class="btn primary">ตรวจสิทธิ์</button></form><div id="pvFound"></div>', '<button class="btn" data-close>ปิด</button>');
    c.dlg.classList.add('wide');
    c.dlg.addEventListener('close', function () { c.dlg.classList.remove('wide'); }, { once: true });
    $('#pvFind input').focus();
    $('#pvFind').addEventListener('submit', async function (ev) {
      ev.preventDefault();
      const q = this.q.value.replace(/[\s-]/g, '');
      const body = /^\d{13}$/.test(q) ? { cid: q } : { hn: q };
      $('#pvFound').innerHTML = '<p class="muted">กำลังตรวจสิทธิ์…</p>';
      try { showLookup(body, await c.api('POST', 'staff/pre-visits/lookup', body)); }
      catch (err) { c.flash($('#pvFound'), err.message); }
    });
  }

  async function showLookup(who, l) {
    const e = c.esc, p = l.patient, box = $('#pvFound');
    const nh = p.nhso || {};
    const byPkg = {};
    l.free.forEach(function (i) { const k = i.package_name || 'รายการอื่น'; (byPkg[k] = byPkg[k] || []).push(i); });
    const groups = Object.keys(byPkg).map(function (k, gi) {
      return '<fieldset class="pv-grp"><legend><label class="chk"><input type="checkbox" data-grp="' + gi + '" checked> ' + e(k) + '</label></legend>' +
        byPkg[k].map(function (i) {
          return '<label class="chk"><input type="checkbox" name="rule" value="' + i.rule_id + '" data-g="' + gi + '" checked> ' + e(i.item_name) +
            (i.need_fasting ? ' <span class="badge warn">งดอาหาร</span>' : '') + '</label>';
        }).join('') + '</fieldset>';
    }).join('');
    const notDue = l.notDue.length ? '<div class="pv-notdue"><b>ยังไม่ครบรอบ</b>' + l.notDue.map(function (i) {
      return '<div class="small">' + e(i.item_name) + ' · ' + e(i.reason_text) + ' · ' + (i.next_date ? 'ตรวจได้อีก ' + e(be(i.next_date)) : 'ตรวจได้ครั้งเดียว') + '</div>';
    }).join('') + '</div>' : '';
    const warn = (l.existing ? '<div class="pv-note">มีใบนัดในระบบตู้อยู่แล้ว วันที่ ' + e(beDow(l.existing.date)) + ' ' + e(l.existing.period) + ' (ใบนัด #' + l.existing.booking_id + ') จองเพิ่มไม่ได้จนกว่าจะยกเลิก</div>' : '') +
      (l.future_pre_visits.length ? '<div class="pv-note">มีนัดตรวจสุขภาพใน HOSxP แล้ว: ' + l.future_pre_visits.map(function (f) { return e(beDow(f.date)) + (f.prog_name ? ' (' + e(f.prog_name) + ')' : ''); }).join(', ') + ' ตรวจสอบก่อนจองซ้ำ</div>' : '');
    box.innerHTML = '<div class="card pv-pt"><div class="bar"><b class="grow">HN ' + e(p.hn) + ' · ' + e(p.name) + '</b><span>อายุ ' + p.age + ' ปี · ' + e(p.right_name || p.right_group) + '</span></div>' +
      '<div class="small muted">' + (nh.checked ? 'เช็กสิทธิ์ สปสช. แล้ว' : 'ไม่ได้เช็กสิทธิ์ สปสช. (ใช้สิทธิ์ใน HOSxP)') + '</div></div>' + warn +
      (l.free.length ? '<h3>รายการตรวจฟรีตามสิทธิ์</h3>' + groups : '<p class="muted">ไม่มีรายการตรวจฟรีตามสิทธิ์ในวันนี้</p>') + notDue +
      (l.free.length && !l.existing ? '<h3>วันและช่วงเวลา</h3><div id="pvSlots"><p class="muted">กำลังโหลด Slot…</p></div>' +
        '<div class="bar"><span class="grow small muted">จองแล้วระบบส่งเข้า HOSxP ทันที (นัด oapp + ใบเตรียมตรวจ + ใบ Lab ตาม Package)</span><button class="btn primary" id="pvGo" disabled>จองและส่งเข้า HOSxP</button></div>' : '') +
      '<div id="pvRes"></div>';
    $$('[data-grp]', box).forEach(function (g) {
      g.addEventListener('change', function () { $$('[data-g="' + g.dataset.grp + '"]', box).forEach(function (x) { x.checked = g.checked; }); });
    });
    if (!$('#pvSlots')) return;
    const slot = await pickSlots(l.window);
    $('#pvGo').addEventListener('click', async function () {
      const ruleIds = $$('input[name=rule]:checked', box).map(function (x) { return Number(x.value); });
      const s = slot();
      if (!ruleIds.length) { c.flash($('#pvRes'), 'กรุณาเลือกรายการตรวจอย่างน้อย 1 รายการ'); return; }
      if (!s) { c.flash($('#pvRes'), 'กรุณาเลือกวันและช่วงเวลา'); return; }
      this.disabled = true;
      try {
        const r = await c.api('POST', 'staff/pre-visits/book', Object.assign({}, who, { date: s.date, period: s.period, ruleIds: ruleIds }));
        showBooked(r);
      } catch (err) { this.disabled = false; c.flash($('#pvRes'), err.message); }
    });
  }

  /** ปฏิทิน Slot (เฉพาะวันในช่วงที่จองได้และยังว่าง) คืนฟังก์ชันอ่าน Slot ที่เลือก */
  async function pickSlots(win) {
    const e = c.esc, box = $('#pvSlots');
    // ทุกเดือนในช่วงที่จองได้ (booking_months อาจมากกว่า 2 เดือน)
    const months = [];
    for (let m = c.pd(win[0].slice(0, 8) + '01'); c.iso(m).slice(0, 7) <= win[1].slice(0, 7); m.setMonth(m.getMonth() + 1)) months.push(c.iso(m).slice(0, 7));
    let slots = [];
    try {
      for (const m of months) slots = slots.concat((await c.api('GET', 'staff/slots?month=' + m)).slots);
    } catch (err) { c.flash(box, err.message); return function () { return null; }; }
    const open = slots.filter(function (s) { return s.date >= win[0] && s.date <= win[1] && !s.closed && s.booked < s.capacity; });
    if (!open.length) { box.innerHTML = '<p class="muted">ไม่มี Slot ว่างในช่วงที่จองได้ (' + e(be(win[0])) + ' – ' + e(be(win[1])) + ')</p>'; return function () { return null; }; }
    const days = [];
    open.forEach(function (s) { if (days.indexOf(s.date) < 0) days.push(s.date); });
    box.innerHTML = '<div class="bar"><label class="f">วันที่<select id="pvDay">' + days.map(function (d) { return '<option value="' + d + '">' + e(beDow(d)) + '</option>'; }).join('') + '</select></label></div><div class="pv-periods" id="pvPer"></div>';
    let chosen = null;
    const drawPeriods = function () {
      const day = $('#pvDay').value;
      chosen = null;
      $('#pvGo').disabled = true;
      $('#pvPer').innerHTML = open.filter(function (s) { return s.date === day; }).map(function (s) {
        return '<button type="button" class="btn sm" data-per="' + e(s.period) + '">' + e(s.period) + ' <span class="small muted">ว่าง ' + (s.capacity - s.booked) + '</span></button>';
      }).join('');
      $$('[data-per]', box).forEach(function (b) {
        b.addEventListener('click', function () {
          $$('[data-per]', box).forEach(function (x) { x.classList.remove('primary'); });
          b.classList.add('primary');
          chosen = { date: day, period: b.dataset.per };
          $('#pvGo').disabled = false;
        });
      });
    };
    $('#pvDay').addEventListener('change', drawPeriods);
    drawPeriods();
    return function () { return chosen; };
  }

  function showBooked(r) {
    const e = c.esc, s = r.slip, h = r.hosxp;
    const where = '<p>ใบนัด #' + s.booking_id + ' · HN ' + e(s.hn) + ' · ' + e(beDow(s.date)) + ' ' + e(s.period) + '</p>';
    $('#pvFound').innerHTML = h
      ? '<div class="okbox" role="status"><b>จองและส่งเข้า HOSxP แล้ว</b>' + where +
        '<p>นัด oapp ' + h.oapp_id + ' · ใบเตรียมตรวจ ' + h.ckup_pre_visit_id + ' · ใบ Lab ' + h.lab_orders.map(function (x) { return x.ckup_pre_lab_order_number + ' (' + e(x.form_name) + ')'; }).join(', ') + '</p>' +
        (h.skipped.length ? '<p class="small">ไม่อยู่ในใบ Lab: ' + h.skipped.map(function (x) { return e(x.item_name) + ' – ' + e(x.reason); }).join(' · ') + '</p>' : '') + '</div>'
      : '<div class="errbox" role="alert"><b>จองแล้ว แต่ส่งเข้า HOSxP ไม่สำเร็จ</b>' + where + '<p>' + e(r.hosxp_error.message) + '</p></div>' +
        '<p><button class="btn primary" id="pvRetry">ส่งเข้า HOSxP อีกครั้ง</button></p><div id="pvRetryMsg"></div>';
    if ($('#pvRetry')) {
      $('#pvRetry').addEventListener('click', async function () {
        this.disabled = true;
        try { showBooked({ slip: s, hosxp: await c.api('POST', 'staff/pre-visits/bookings/' + s.booking_id + '/send'), hosxp_error: null }); }
        catch (err) { this.disabled = false; c.flash($('#pvRetryMsg'), err.message); }
      });
    }
    // กลับไปที่วันนัดนั้น อ่านจากฐานที่เพิ่งเขียน ให้เห็นนัดที่เพิ่งจอง
    st.from = s.date; st.to = s.date;
    st.src = 'direct';
    c.dlg.addEventListener('close', load, { once: true });
  }

  return {
    load: function (ctx) {
      c = ctx;
      if (!st.from) { st.from = c.me.today; st.to = c.me.today; }
      load();
    }
  };
})();
