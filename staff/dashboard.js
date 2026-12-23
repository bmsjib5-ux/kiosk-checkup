// หน้าแรกเจ้าหน้าที่: Dashboard การจองนัดตรวจสุขภาพผ่านตู้ (ผู้ใช้ขอ 21/12/2569) อ่าน GET staff/dashboard (ตาราง checkup_ ของระบบนี้)
// ช่วง: เดือนนี้ / 3 เดือน / 6 เดือน / 1 ปี (เดือนปฏิทินย้อนหลังรวมเดือนนี้) · นับตามวันที่จองหรือวันนัด · จำตัวเลือกไว้หลังรีเฟรช
// กราฟเป็น HTML ล้วน: แท่งซ้อน 2 ช่องทาง (ฟ้า = ตู้ของ รพ. · ส้ม = ตู้ภายนอก API) ตรวจสีด้วย dataviz validate_palette แล้ว + ตารางข้อมูลให้เปิดดู
window.DashboardTab = (function () {
  'use strict';
  let c = null; // {main, api, esc}
  const DB_RANGE = 'checkup.dashRange', DB_BY = 'checkup.dashBy';
  const RANGES = [['month', 'เดือนนี้'], ['3m', '3 เดือน'], ['6m', '6 เดือน'], ['1y', '1 ปี']];
  const st = {
    range: RANGES.some(function (r) { return r[0] === localStorage.getItem(DB_RANGE); }) ? localStorage.getItem(DB_RANGE) : 'month',
    by: localStorage.getItem(DB_BY) === 'appt' ? 'appt' : 'booked',
    data: null
  };
  const TH_M = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
  function be(iso) { return Number(iso.slice(8, 10)) + ' ' + TH_M[Number(iso.slice(5, 7))] + ' ' + (Number(iso.slice(0, 4)) + 543); }
  function num(n) { return Number(n || 0).toLocaleString('th-TH'); }
  function pct(n, of) { return of ? (Math.round(n * 1000 / of) / 10).toLocaleString('th-TH') + '%' : '–'; }
  function remember(k, v) { try { localStorage.setItem(k, v); } catch (x) { /* โหมดส่วนตัว: ไม่จำก็ได้ */ } }

  async function load() {
    const e = c.esc;
    if (!st.data) c.main.innerHTML = '<p class="muted">กำลังโหลดภาพรวม…</p>';
    try {
      st.data = await c.api('GET', 'staff/dashboard?range=' + st.range + '&by=' + st.by);
      render();
    } catch (err) {
      c.main.innerHTML = '<div class="errbox">' + e(err.message) + '</div>';
    }
  }

  function render() {
    const e = c.esc, d = st.data, t = d.totals;
    const chips = RANGES.map(function (r) {
      return '<button type="button" class="btn sm' + (r[0] === st.range ? ' primary' : '') + '" data-range="' + r[0] + '" aria-pressed="' + (r[0] === st.range) + '">' + r[1] + '</button>';
    }).join('');
    const head = '<div class="bar filters pkg-head db-head">' +
      '<div class="pkg-title"><h2>ภาพรวมการจองนัดผ่านตู้</h2><span class="pv-dayname">' + e(be(d.from) + ' – ' + be(d.to)) + '</span></div>' +
      '<span class="db-chips" role="group" aria-label="ช่วงเวลา">' + chips + '</span>' +
      '<label class="pv-in">นับตาม<select id="dbBy" aria-label="นับตามวันที่"><option value="booked"' + (st.by === 'booked' ? ' selected' : '') + '>วันที่จอง</option>' +
        '<option value="appt"' + (st.by === 'appt' ? ' selected' : '') + '>วันนัด</option></select></label>' +
      '<button type="button" class="btn sm" id="dbReload">รีเฟรช</button></div>';

    const tile = function (label, value, sub, cls) {
      return '<div class="db-tile ' + (cls || '') + '"><span class="db-tile-l">' + label + '</span><b>' + value + '</b>' + (sub ? '<span class="db-tile-s">' + sub + '</span>' : '') + '</div>';
    };
    const tiles = '<div class="db-tiles">' +
      tile('จองทั้งหมด', num(t.all), 'ยังใช้งาน ' + num(t.active) + ' · ผู้ป่วย ' + num(t.patients) + ' คน') +
      tile('ส่งเข้า HOSxP แล้ว', num(t.sent), pct(t.sent, t.active) + ' ของที่ยังใช้งาน') +
      tile('ยืนยันนัดแล้ว', num(t.confirmed), pct(t.confirmed, t.active) + ' ของที่ยังใช้งาน') +
      tile('มาตรวจแล้ว', num(t.visited), d.hosxp.checked ? 'มี visit ตรวจสุขภาพใน HOSxP' : 'ตามบันทึกเปิด visit ของระบบนี้', 'ok') +
      tile('อัตรามาตามนัด', t.show_rate === null ? '–' : t.show_rate.toLocaleString('th-TH') + '%', 'มา ' + num(t.visited) + ' · ไม่มา ' + num(t.no_show) + ' (นัดที่ถึงวันแล้ว)') +
      tile('ยกเลิก', num(t.cancelled), pct(t.cancelled, t.all) + ' ของที่จองทั้งหมด', 'muted-tile') +
      '</div>';

    // ที่มาของ "มาตรวจแล้ว": visit จริงใน HOSxP (ckup_pre_visit ผูก visit / ckup_ovst วันนัด) หรือบันทึกของระบบนี้เมื่ออ่าน HOSxP ไม่ได้
    const hx = d.hosxp;
    const hxNote = '<div class="db-src small' + (hx.checked ? '' : ' db-src-warn') + '" role="status">' + (hx.checked
      ? '✔ เช็ก visit จริงจาก HOSxP ฐาน <b>' + e(hx.database) + '</b> (ckup_ovst วันนัด / ใบนัดที่ผูก visit แล้ว)' +
        (hx.found ? ' · พบมาตรวจที่เปิด visit ใน HOSxP เอง ' + num(hx.found) + ' ราย' : '') +
        (hx.missing ? ' · ระบบนี้เคยเปิด visit แต่ใน HOSxP ไม่มีแล้ว ' + num(hx.missing) + ' ราย (นับเป็นไม่มา)' : '')
      : '⚠ อ่าน HOSxP ไม่ได้ ใช้บันทึกการเปิด visit ของระบบนี้แทน' + (hx.error ? ' <span class="muted">(' + e(hx.error) + ')</span>' : '')) + '</div>';
    const body = t.all === 0
      ? '<div class="card"><p class="muted">ยังไม่มีการจองผ่านตู้ในช่วงนี้ (' + e(be(d.from) + ' – ' + be(d.to)) + ')</p></div>'
      : '<div class="db-grid">' +
        '<section class="card db-wide"><h3>จำนวนการจอง' + (d.bucket === 'day' ? 'รายวัน' : d.bucket === 'week' ? 'รายสัปดาห์' : 'รายเดือน') +
          ' <span class="small muted">(ตาม' + (st.by === 'appt' ? 'วันนัด' : 'วันที่จอง') + ' ไม่รวมที่ยกเลิก)</span></h3>' + trendChart(d) + '</section>' +
        barCard('ผลของการจอง', d.outcomes.map(function (o) { return { label: o.label, n: o.n }; }), t.all, 'ทุกการจองในช่วงนี้') +
        barCard('ช่องทางที่จอง', d.channels, t.active) +
        barCard('Package', d.packages, t.active, 'ใบนัดหนึ่งใบมีได้หลาย Package') +
        barCard('สิทธิ์การรักษา', d.rights, t.active) +
        barCard('ช่วงเวลานัด (ชั่วโมงที่เริ่ม)', d.periods, t.active) +
        barCard('วันในสัปดาห์ที่นัด', d.weekdays, t.active) +
        '</div>';
    c.main.innerHTML = '<div class="db">' + head + tiles + hxNote + body + '</div><div class="db-tip" id="dbTip" role="tooltip" hidden></div>';

    c.main.querySelectorAll('[data-range]').forEach(function (b) {
      b.addEventListener('click', function () { st.range = b.dataset.range; remember(DB_RANGE, st.range); load(); });
    });
    c.main.querySelector('#dbBy').addEventListener('change', function (ev) { st.by = ev.target.value; remember(DB_BY, st.by); load(); });
    c.main.querySelector('#dbReload').addEventListener('click', load);
    bindTips();
  }

  // ---------- แท่งแนวนอน (นับต่อกลุ่ม สีเดียว ตัวเลขกำกับทุกแถว) ----------
  function barCard(title, rows, total, note) {
    const e = c.esc;
    const max = Math.max.apply(null, rows.map(function (r) { return r.n; }).concat([1]));
    const list = rows.length ? rows.map(function (r) {
      const w = r.n ? Math.max(1.5, r.n * 100 / max) : 0;
      return '<li class="db-hrow" tabindex="0" data-tip="' + e(r.label + ' · ' + num(r.n) + ' (' + pct(r.n, total) + ')') + '">' +
        '<span class="db-hl" title="' + e(r.label) + '">' + e(r.label) + '</span>' +
        '<span class="db-htrack"><i style="width:' + w + '%"></i></span>' +
        '<span class="db-hv"><b>' + num(r.n) + '</b> <span class="muted">' + pct(r.n, total) + '</span></span></li>';
    }).join('') : '<li class="muted">ไม่มีข้อมูล</li>';
    return '<section class="card"><h3>' + e(title) + (note ? ' <span class="small muted">(' + e(note) + ')</span>' : '') + '</h3><ul class="db-hbars">' + list + '</ul></section>';
  }

  // ---------- แท่งซ้อนตามช่วงเวลา (2 ช่องทาง) + ตารางข้อมูล ----------
  function niceMax(v) {
    if (v <= 4) return 4;
    const p = Math.pow(10, Math.floor(Math.log10(v))), f = v / p;
    return (f <= 2 ? 2 : f <= 5 ? 5 : 10) * p;
  }
  function trendChart(d) {
    const e = c.esc, rows = d.trend;
    const top = niceMax(Math.max.apply(null, rows.map(function (r) { return r.kiosk + r.api; }).concat([0])));
    const every = rows.length > 16 ? Math.ceil(rows.length / 10) : 1; // ป้ายแกนไม่ชนกัน
    const grid = [1, 0.5, 0].map(function (f) {
      return '<div class="db-gl" style="bottom:' + (f * 100) + '%"><span>' + num(Math.round(top * f)) + '</span></div>';
    }).join('');
    const cols = rows.map(function (r, i) {
      const tot = r.kiosk + r.api;
      const tip = r.label + ' · รวม ' + num(tot) + ' (ตู้ รพ. ' + num(r.kiosk) + ' · ตู้ภายนอก ' + num(r.api) + ')' + (r.cancelled ? ' · ยกเลิก ' + num(r.cancelled) : '');
      return '<div class="db-col" tabindex="0" data-tip="' + e(tip) + '">' +
        '<div class="db-stack" style="height:' + (tot * 100 / top) + '%">' +
          (r.api ? '<i class="s2" style="flex-grow:' + r.api + '"></i>' : '') + (r.kiosk ? '<i class="s1" style="flex-grow:' + r.kiosk + '"></i>' : '') +
        '</div><span class="db-xl">' + (i % every === 0 ? e(r.label) : '') + '</span></div>';
    }).join('');
    const legend = '<div class="db-legend"><span><i class="s1"></i>ตู้ Kiosk ของโรงพยาบาล</span><span><i class="s2"></i>ตู้ภายนอก (API)</span></div>';
    const table = '<details class="db-table"><summary>ดูเป็นตาราง</summary><div class="tbl"><table><thead><tr><th>ช่วง</th><th class="num">ตู้ รพ.</th><th class="num">ตู้ภายนอก</th><th class="num">รวม</th><th class="num">ยกเลิก</th></tr></thead><tbody>' +
      rows.map(function (r) {
        return '<tr><td>' + e(r.label) + '</td><td class="num">' + num(r.kiosk) + '</td><td class="num">' + num(r.api) + '</td><td class="num"><b>' + num(r.kiosk + r.api) + '</b></td><td class="num">' + num(r.cancelled) + '</td></tr>';
      }).join('') + '</tbody></table></div></details>';
    return legend + '<div class="db-chart"><div class="db-plot">' + grid + '<div class="db-cols">' + cols + '</div></div></div>' + table;
  }

  // ---------- tooltip เดียวใช้ร่วม (เมาส์ชี้ / โฟกัสด้วยคีย์บอร์ด) ----------
  function bindTips() {
    const tip = c.main.querySelector('#dbTip');
    const show = function (el) {
      tip.textContent = el.dataset.tip;
      tip.hidden = false;
      const r = el.getBoundingClientRect(), w = tip.offsetWidth;
      tip.style.left = Math.max(8, Math.min(window.innerWidth - w - 8, r.left + r.width / 2 - w / 2)) + 'px';
      tip.style.top = Math.max(8, r.top - tip.offsetHeight - 8) + 'px';
    };
    const hide = function () { tip.hidden = true; };
    c.main.querySelectorAll('[data-tip]').forEach(function (el) {
      el.addEventListener('mouseenter', function () { show(el); });
      el.addEventListener('focus', function () { show(el); });
      el.addEventListener('mouseleave', hide);
      el.addEventListener('blur', hide);
    });
    window.addEventListener('scroll', hide, { passive: true, once: true });
  }

  return {
    load: function (ctx) { c = ctx; load(); }
  };
})();
