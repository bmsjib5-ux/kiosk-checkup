// แท็บ "ทดสอบ Package" (ผู้ใช้ขอ 23/12/2569 เปิดหน้า "เช็ก Package กับ สปสช." เดิมกลับมา): ตัวเลือกมีเฉพาะ Package ของ HOSxP ที่จับคู่รหัส สปสช. แล้ว
// เลือกแล้วเห็นคู่ รายการ ↔ รหัส ก่อนยิง · หลังเช็กดูคำขอ/คำตอบของทุกเส้น API ได้ (โหมดตั้งค่าอย่างเดียวไม่เก็บ log)
// ที่มา (ผู้ใช้ขอ 21/12/2569): ใส่เลขบัตร/ยิงบาร์โค้ด HN + เลือก Package (ว่าง = ตามนัด)
// ไม่ใช้ Package ก็ได้ (st.prog = 'nhso' หรือผู้ป่วยไม่มีนัด): แสดงทุกบริการที่ สปสช. ให้สิทธิ์ + โควตา + ประวัติ (ผู้ใช้ขอ 22/12/2569)
// เซิร์ฟเวอร์ยิง API กรมธรรม์รายบุคคล PHR ของ สปสช. (benefit + quotaPP + servicePP) แล้วตอบผลต่อรายการ
// ไม่ส่งเลขบัตรกลับมาที่หน้านี้ · ทุกครั้งที่เช็กลง log 1 แถว คลิกแถวดู JSON (ผู้ใช้ขอ 22/12/2569) · ล้างช่องค้นหลังเช็ก (ยิงบาร์โค้ดคนถัดไปได้ทันที)
window.NhsoPhrTab = (function () {
  'use strict';
  let c = null; // {main, api, esc, gotoTab, dialog, dlg, today}
  const st = { info: null, result: null, error: null, calls: null, busy: false, prog: '', date: '', log: null, logErr: null, logDate: '', logHn: '' };
  const TH_M = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
  const BADGE = { OK: 'ok', WAIT: 'warn', UNKNOWN: 'warn', NOT_ENTITLED: 'err', UNMAPPED: '' };
  const ICON = { OK: '✔', WAIT: '⏳', UNKNOWN: '?', NOT_ENTITLED: '✖', UNMAPPED: '–' };

  function be(iso) {
    if (!iso) return '–';
    const t = iso.length > 10 ? ' ' + iso.slice(11, 16) + ' น.' : '';
    return Number(iso.slice(8, 10)) + ' ' + TH_M[Number(iso.slice(5, 7))] + ' ' + (Number(iso.slice(0, 4)) + 543) + t;
  }

  async function load() {
    st.busy = false; // สลับแท็บไประหว่างเช็ก = คำตอบรอบนั้นถูกทิ้ง ต้องกดเช็กใหม่ได้
    try {
      await c.reread('staff/nhso-phr', function (d) {
        st.info = d;
        if (st.prog && st.prog !== 'nhso' && !mapped().some(function (p) { return String(p.prog_id) === st.prog; })) st.prog = '';
        render();
        loadLog();
      });
    } catch (err) {
      c.main.innerHTML = '<div class="errbox">' + c.esc(err.message) + '</div>';
    }
  }

  /** ตัวเลือก = Package ที่ตั้งเงื่อนไขทั้ง Package แล้ว (ผู้ใช้ขอ 23/12/2569) และจับคู่รหัส สปสช. แล้วอย่างน้อย 1 รายการ */
  function mapped() { return st.info.packages.filter(function (p) { return p.has_pkg_rule && p.mapped > 0; }); }

  /** ก่อนเช็ก: เลือก Package แล้ว = รายการ ↔ รหัส สปสช. · ยังไม่เลือก = Package ที่พร้อมทดสอบ */
  function preview() {
    const e = c.esc, list = mapped();
    if (st.prog === 'nhso') return '<p class="muted">จะแสดงทุกบริการที่ สปสช. ให้สิทธิ์ผู้ป่วยคนนี้ โดยไม่เทียบกับ Package</p>';
    const p = list.filter(function (x) { return String(x.prog_id) === st.prog; })[0];
    if (p) {
      return '<div class="bar"><h3 class="grow">' + e(p.name) + ' · จับคู่แล้ว ' + p.mapped + ' จาก ' + p.items.length + ' รายการ</h3>' +
          '<button type="button" class="btn sm" data-prog="">ดู Package ทั้งหมด</button>' +
          (p.mapped < p.items.length ? '<button type="button" class="btn sm" data-goto="nhso">ไปจับคู่ที่ Map รหัส สปสช.</button>' : '') + '</div>' +
        '<div class="tbl"><table class="phr-tbl"><thead><tr><th scope="col">รายการใน Package</th><th scope="col">รหัส สปสช. ที่จะเช็ก</th></tr></thead><tbody>' +
        p.items.map(function (it) {
          return '<tr class="phr-' + (it.services.length ? 'ok' : 'unmapped') + '"><td class="phr-item"><b>' + e(it.name) + '</b><div class="muted small">' + e(it.type_name) + (it.items_code != null ? ' ' + e(it.items_code) : '') + '</div></td><td>' +
            (it.services.map(function (s) { return '<div><b>' + e(s.service_id) + '</b> ' + e(s.name || '') + '</div>'; }).join('') || '<span class="muted">ยังไม่ได้จับคู่ จะไม่ถูกเช็ก</span>') + '</td></tr>';
        }).join('') + '</tbody></table></div>';
    }
    const none = st.info.packages.length - list.length;
    if (!list.length) {
      return st.info.packages.some(function (p) { return p.has_pkg_rule; })
        ? '<p>Package ที่ตั้งเงื่อนไขทั้ง Package ยังไม่ได้จับคู่รหัส สปสช. <button type="button" class="btn sm" data-goto="nhso">ไปจับคู่ที่ Map รหัส สปสช.</button></p>'
        : '<p>ยังไม่มี Package ที่ตั้งเงื่อนไขทั้ง Package <button type="button" class="btn sm" data-goto="pkg">ไปตั้งที่ ตั้งค่า Package</button></p>';
    }
    return '<h3>Package ที่ตั้งเงื่อนไขทั้ง Package แล้ว (' + list.length + ')</h3>' +
      '<div class="tbl"><table class="phr-tbl"><thead><tr><th scope="col">Package</th><th scope="col">จับคู่แล้ว</th><th scope="col">รหัส สปสช.</th><th scope="col"></th></tr></thead><tbody>' +
      list.map(function (x) {
        const ids = {};
        x.items.forEach(function (it) { it.services.forEach(function (s) { ids[s.service_id] = true; }); });
        return '<tr><td class="phr-item"><b>' + e(x.name) + '</b>' + (x.active ? '' : '<div class="muted small">ปิดใช้</div>') + '</td><td class="phr-nw">' + x.mapped + ' จาก ' + x.items.length + ' รายการ</td>' +
          '<td>' + e(Object.keys(ids).sort().join(', ')) + '</td><td><button type="button" class="btn" data-prog="' + x.prog_id + '" aria-label="ทดสอบ ' + e(x.name) + '">ทดสอบ</button></td></tr>';
      }).join('') + '</tbody></table></div>' +
      (none ? '<p class="small muted">อีก ' + none + ' Package ไม่แสดง เพราะยังไม่ได้ตั้งเงื่อนไขทั้ง Package หรือยังไม่จับคู่รหัส สปสช.</p>' : '');
  }

  function render() {
    const e = c.esc, s = st.info.status;
    // BMS Session ที่ปิดบังเลขบัตรค้นนัดของผู้ป่วยไม่ได้ จึงไม่มีตัวเลือก "ตามนัด" ต้องเลือก Package เอง
    const opts = '<option value="">' + (c.cidOnly ? '– เลือก Package –' : 'ตามนัดตรวจสุขภาพของผู้ป่วย') + '</option>' +
      '<option value="nhso"' + (st.prog === 'nhso' ? ' selected' : '') + '>ไม่ใช้ Package (เช็กกับ สปสช. อย่างเดียว)</option>' + mapped().map(function (p) {
      return '<option value="' + p.prog_id + '"' + (String(p.prog_id) === st.prog ? ' selected' : '') + '>' + e(p.name) + (p.active ? '' : ' (ปิดใช้)') + '</option>';
    }).join('');
    const mode = s.mode === 'fake'
      ? '<span class="badge warn">โหมดจำลอง ไม่ได้ยิง สปสช. จริง</span>'
      : (s.host ? '<span class="badge ok">' + e(s.host) + '</span>' : '');
    let html = '<div class="bar filters pkg-head">' +
      '<div class="pkg-title"><h2>ทดสอบ Package กับ สปสช.</h2><span class="muted small">API กรมธรรม์รายบุคคล (PHR) · ' + mode + '</span></div>' +
      '<form id="phrForm" class="bar phr-form" autocomplete="off">' +
        '<input id="phrQ" type="search" inputmode="numeric" placeholder="' + (c.cidOnly ? 'เลขบัตรประชาชน 13 หลัก' : 'เลขบัตรประชาชน 13 หลัก หรือยิงบาร์โค้ด HN') + '" aria-label="' + (c.cidOnly ? 'เลขบัตรประชาชน' : 'เลขบัตรประชาชนหรือ HN') + '"' + (s.ready ? '' : ' disabled') + '>' +
        '<label class="pv-in">Package<select id="phrProg">' + opts + '</select></label>' +
        '<label class="pv-in" title="' + (c.cidOnly ? 'ว่าง = วันนี้' : 'ว่าง = วันนัด หรือวันนี้') + '">วันที่รับบริการ<input id="phrDate" type="date" value="' + e(st.date) + '"></label>' +
        '<button class="btn primary" type="submit"' + (s.ready && !st.busy ? '' : ' disabled') + '>' + (st.busy ? 'กำลังเช็ก…' : 'เช็กกับ สปสช.') + '</button>' +
      '</form></div>';
    if (!s.ready) {
      html += '<div class="errbox" role="alert">ยังเช็กกับ สปสช. ไม่ได้: ' + e(s.message || '') + '</div>';
    }
    if (st.busy) {
      html += '<p class="muted" role="status">กำลังถาม สปสช. ปกติไม่กี่วินาที ถ้าเซิร์ฟเวอร์ สปสช. ช้าอาจรอประมาณ 1 นาที</p>';
    }
    if (st.error) {
      html += '<div class="errbox" role="alert">' + e(st.error) + '</div>';
    }
    if (st.result) html += result(st.result);
    else html += preview();
    html += callsCard();
    c.main.innerHTML = '<div class="phr">' + html + (st.info.log ? logCard() : '') + '</div>';
    bind();
    renderLog();
  }

  /** รับล่าสุดเมื่อไร ที่ไหน (จากประวัติรหัสเดียวกัน) */
  function lastCell(s) {
    const e = c.esc;
    if (s.history_error) return '<span class="small" title="' + e(s.history_error) + '">เช็กไม่ได้</span>';
    if (!s.last) return '<span class="muted">ไม่พบประวัติ</span>';
    return '<span class="phr-nw"><b>' + e(be(s.last.date)) + '</b></span>' + (s.last.hname || s.last.hcode ? '<div class="muted small">' + e(s.last.hname || s.last.hcode) + '</div>' : '') +
      (s.times > 1 ? '<div class="muted small">รวม ' + s.times + ' ครั้ง</div>' : '');
  }

  /** ประวัติทั้งหมดจาก สปสช. · codes = รหัสที่จับคู่กับ Package (ไม่ส่ง = ไม่แสดงคอลัมน์) */
  function historyTable(r, codes) {
    const e = c.esc;
    const body = r.history_error ? '<div class="errbox" role="alert">เช็กประวัติไม่ได้: ' + e(r.history_error) + '</div>'
      : !r.history.length ? '<p class="muted">สปสช. ไม่มีประวัติรับบริการ</p>'
      : '<div class="tbl"><table class="phr-tbl"><thead><tr><th scope="col">วันที่</th><th scope="col">รหัส สปสช.</th><th scope="col">บริการ</th><th scope="col">หน่วยบริการ</th>' + (codes ? '<th scope="col">ใน Package</th>' : '') + '</tr></thead><tbody>' +
        r.history.map(function (h) {
          return '<tr><td class="phr-nw">' + e(be(h.date)) + '</td><td><b>' + e(h.code || '–') + '</b></td><td>' + e(h.item || '–') + '</td><td>' + e(h.hname || h.hcode || '–') + '</td>' +
            (codes ? '<td class="phr-nw">' + (codes[h.code] ? '<span class="badge ok">มี</span>' : '<span class="muted small">ไม่ได้จับคู่</span>') + '</td>' : '') + '</tr>';
        }).join('') + '</tbody></table></div>';
    return '<h3>ประวัติรับบริการสร้างเสริมสุขภาพ (P&amp;P)' + (r.history.length ? ' (' + r.history.length + ')' : '') + '</h3>' + body;
  }

  function result(r) {
    const e = c.esc, p = r.patient, rt = r.right, sm = r.summary;
    const tile = function (label, n, sub, cls) {
      return '<div class="db-tile' + (cls ? ' ' + cls : '') + '"><span class="db-tile-l">' + label + '</span><b>' + n + '</b>' + (sub ? '<span class="db-tile-s">' + sub + '</span>' : '') + '</div>';
    };
    const who = '<div class="card phr-who">' +
      '<div class="phr-who-row"><div><span class="muted small">ผู้ป่วย</span><b>' + (p ? e(p.name) + ' · HN ' + e(p.hn) : (r.patient_skipped ? 'ตามเลขบัตรที่ใส่' : 'ไม่พบใน HOSxP')) + '</b>' +
        (!p && r.patient_skipped ? '<span class="small">ไม่แสดง HN เพราะ BMS Session ไม่ให้ค้นด้วยเลขบัตร</span>' : '') + '</div>' +
      '<div><span class="muted small">สิทธิ์ตาม สปสช.</span><b>' + e([rt.maininscl, rt.maininscl_name].filter(Boolean).join(' ') || '–') + '</b>' +
        (rt.subinscl_name ? '<span class="small">' + e(rt.subinscl_name) + '</span>' : '') + '</div>' +
      '<div><span class="muted small">หน่วยบริการหลัก</span><b>' + e(rt.hmain_name || rt.hmain || '–') + '</b>' + (rt.hsub_name ? '<span class="small">ประจำ ' + e(rt.hsub_name) + '</span>' : '') + '</div>' +
      '<div><span class="muted small">Package</span><b>' + (r.package ? e(r.package.name) : 'ไม่ใช้ Package') + '</b><span class="small">' +
        (r.package ? (r.package.from === 'appointment' ? 'ตามนัดตรวจสุขภาพ' : 'เลือกเอง') : (r.no_appointment ? 'ไม่มีนัดตรวจสุขภาพ' : 'เช็กกับ สปสช. อย่างเดียว')) + ' · รับบริการ ' + e(be(r.date)) + '</span></div></div></div>';
    if (!r.package) return who + nhsoOnly(r, tile);
    const tiles = '<div class="db-tiles">' +
      tile('✔ เบิกได้', sm.OK, 'รายการ', 'ok') +
      tile('⏳ ยังไม่ถึงรอบ / โควตาหมด', sm.WAIT, 'รายการ', 'phr-warn') +
      tile('✖ ไม่มีสิทธิ์ตาม สปสช.', sm.NOT_ENTITLED, 'รายการ', 'phr-err') +
      (sm.UNKNOWN ? tile('? เช็กโควตาไม่ได้', sm.UNKNOWN, 'รายการ', 'phr-warn') : '') +
      tile('– ยังไม่ได้จับคู่รหัส', sm.UNMAPPED, sm.UNMAPPED ? '<button type="button" class="btn sm" data-goto="nhso">ไปจับคู่ที่ Map รหัส สปสช.</button>' : 'รายการ', 'muted-tile') +
      '</div>';
    const svCells = function (s) {
      const quota = s.quota_error ? '<span class="small" title="' + e(s.quota_error) + '">เช็กไม่ได้</span>'
        : (!s.quota ? '<span class="muted small">ไม่มีข้อมูล</span>'
          : 'ใช้ ' + (s.quota.used == null ? '–' : s.quota.used) + ' · เหลือ <b>' + (s.quota.balance == null ? '–' : s.quota.balance) + '</b>');
      return '<td><b>' + e(s.service_id) + '</b>' + (s.name ? '<div class="muted small phr-name" title="' + e(s.name) + '">' + e(s.name) + '</div>' : '') + '</td>' +
        '<td>' + (s.entitled ? '<span class="badge ok">มีสิทธิ์</span>' : '<span class="badge err">ไม่มี</span>') + '</td>' +
        '<td class="phr-nw">' + quota + '</td>' +
        '<td class="phr-nw">' + (s.quota && s.quota.next_date ? e(be(s.quota.next_date)) : '<span class="muted">–</span>') + '</td>' +
        '<td>' + lastCell(s) + '</td>';
    };
    const rows = r.items.map(function (it) {
      const n = Math.max(1, it.services.length), span = n > 1 ? ' rowspan="' + n + '"' : '';
      const head = '<td' + span + ' class="phr-item"><b>' + e(it.name) + '</b><div class="muted small">' + e(it.type_name) + (it.items_code != null ? ' ' + e(it.items_code) : '') + '</div></td>';
      const res = '<td' + span + '><span class="badge ' + BADGE[it.status] + '">' + ICON[it.status] + ' ' + e(it.status_name) + '</span></td>';
      if (!it.services.length) {
        return '<tr class="phr-' + it.status.toLowerCase() + '">' + head + res + '<td colspan="5" class="muted">ยังไม่ได้จับคู่กับรหัสบริการ สปสช.</td></tr>';
      }
      return it.services.map(function (sv, i) {
        return '<tr class="phr-' + it.status.toLowerCase() + (i ? ' phr-cont' : '') + '">' + (i ? '' : head + res) + svCells(sv) + '</tr>';
      }).join('');
    }).join('');
    const appts = r.appointments && r.appointments.length > 1
      ? '<p class="small muted">มีนัดตรวจสุขภาพ ' + r.appointments.length + ' นัด: ' + r.appointments.map(function (a) { return e(be(a.date) + ' ' + (a.prog_name || '')); }).join(' · ') + '</p>' : '';
    const codes = {};
    r.items.forEach(function (it) { it.services.forEach(function (sv) { codes[sv.service_id] = true; }); });
    return who + tiles + appts +
      '<div class="tbl"><table class="phr-tbl"><caption class="sr-only">ผลเช็กรายการใน Package กับ สปสช.</caption><thead><tr>' +
      '<th scope="col">รายการใน Package</th><th scope="col">ผล</th><th scope="col">รหัส สปสช.</th><th scope="col">สิทธิ์</th><th scope="col">โควตา</th>' +
      '<th scope="col">รับได้อีกตั้งแต่</th><th scope="col">รับล่าสุด</th></tr></thead><tbody>' + rows + '</tbody></table></div>' +
      '<p class="small muted">ผลนี้อ่านจาก สปสช. ตอนกดเช็ก · รายการที่จับคู่หลายรหัส ผลใช้รหัสที่ดีที่สุด</p>' + historyTable(r, codes);
  }

  // ไม่ใช้ Package: บริการที่ สปสช. ให้สิทธิ์ (โควตาต่อรหัส) + ประวัติรับบริการ
  function nhsoOnly(r, tile) {
    const e = c.esc, sm = r.summary, none = '<span class="muted">–</span>';
    const rank = { OK: 0, WAIT: 1, UNKNOWN: 2 };
    const rows = r.services.slice().sort(function (a, b) { return rank[a.status] - rank[b.status]; }).map(function (s) {
      return '<tr class="phr-' + s.status.toLowerCase() + '"><td class="phr-item"><b>' + e(s.service_id) + '</b></td>' +
        '<td>' + e(s.name || '–') + (s.class_name ? '<div class="muted small">' + e(s.class_name) + '</div>' : '') + '</td>' +
        '<td class="phr-nw">' + (s.quota_error ? '<span class="small" title="' + e(s.quota_error) + '">เช็กไม่ได้</span>'
          : s.quota ? 'ใช้ ' + (s.quota.used == null ? '–' : s.quota.used) + ' · เหลือ <b>' + (s.quota.balance == null ? '–' : s.quota.balance) + '</b>' : '<span class="muted small">ไม่มีข้อมูล</span>') + '</td>' +
        '<td class="phr-nw">' + (s.quota && s.quota.next_date ? e(be(s.quota.next_date)) : none) + '</td><td>' + lastCell(s) + '</td>' +
        '<td><span class="badge ' + BADGE[s.status] + '">' + ICON[s.status] + ' ' + e(s.status_name) + '</span></td></tr>';
    }).join('');
    return '<div class="db-tiles">' + tile('✔ เบิกได้', sm.OK, 'บริการ', 'ok') + tile('⏳ ยังไม่ถึงรอบ / โควตาหมด', sm.WAIT, 'บริการ', 'phr-warn') +
        (sm.UNKNOWN ? tile('? เช็กโควตาไม่ได้', sm.UNKNOWN, 'บริการ', 'phr-warn') : '') + '</div>' +
      '<h3>บริการที่ สปสช. ให้สิทธิ์ (' + r.services.length + ')</h3>' +
      (rows ? '<div class="tbl"><table class="phr-tbl"><thead><tr><th scope="col">รหัส สปสช.</th><th scope="col">บริการ</th><th scope="col">โควตา</th><th scope="col">รับได้อีกตั้งแต่</th><th scope="col">รับล่าสุด</th><th scope="col">ผล</th></tr></thead><tbody>' + rows + '</tbody></table></div>'
        : '<p class="muted">สปสช. ไม่มีบริการที่ให้สิทธิ์ในวันรับบริการนี้</p>') +
      historyTable(r);
  }

  function bind() {
    const f = document.getElementById('phrForm');
    const q = document.getElementById('phrQ');
    if (q && !st.busy) q.focus();
    f.addEventListener('submit', function (ev) { ev.preventDefault(); check(); });
    document.getElementById('phrProg').addEventListener('change', function (ev) { pick(ev.target.value); });
    document.getElementById('phrDate').addEventListener('change', function (ev) { st.date = ev.target.value; });
    c.main.querySelectorAll('[data-prog]').forEach(function (b) {
      b.addEventListener('click', function () { pick(b.dataset.prog); });
    });
    bindCopy(c.main, callJson);
    if (st.info.log) document.getElementById('phrLogF').addEventListener('submit', function (ev) {
      ev.preventDefault();
      st.logDate = ev.target.date.value; st.logHn = ev.target.hn.value.trim();
      st.log = null; st.logErr = null;
      renderLog();
      loadLog();
    });
    c.main.querySelectorAll('[data-goto]').forEach(function (b) {
      b.addEventListener('click', function () { c.gotoTab(b.dataset.goto); });
    });
  }

  /** เปลี่ยน Package = ผลเดิมไม่ตรงแล้ว กลับไปแสดงคู่ รายการ ↔ รหัส · เลขบัตรที่พิมพ์ค้างไว้ยังอยู่ */
  function pick(prog) {
    const q = document.getElementById('phrQ').value;
    st.prog = prog; st.result = null; st.error = null; st.calls = null;
    render();
    document.getElementById('phrQ').value = q;
  }

  async function check() {
    const q = document.getElementById('phrQ').value.trim();
    if (!q) return;
    if (c.cidOnly && !st.prog) {
      st.error = 'เลือก Package ที่จะทดสอบ หรือเลือก "ไม่ใช้ Package" ก่อน'; st.result = null; st.calls = null;
      render();
      document.getElementById('phrQ').value = q;
      document.getElementById('phrProg').focus();
      return;
    }
    st.busy = true; st.error = null; st.result = null; st.calls = null;
    render();
    try {
      st.result = await c.api('POST', 'staff/nhso-phr/check', { q: q, prog_id: Number(st.prog) || null, nhso_only: st.prog === 'nhso', date: st.date || null });
      st.calls = st.result.calls;
    } catch (err) {
      st.error = err.message;
      st.calls = (err.extra && err.extra.calls) || null;
    }
    st.busy = false;
    st.logDate = c.today(); st.logHn = ''; // ให้เห็นแถวที่เพิ่งเช็ก
    render();
    loadLog();
  }

  // ---------- คำขอ/คำตอบของทุกเส้นที่ยิง สปสช. (เซิร์ฟเวอร์ตัดเลขบัตร ชื่อ วันเกิดออกแล้ว) ----------
  let callJson = {};
  function callRows(calls, json) {
    const e = c.esc;
    return calls.map(function (k, i) {
      const ok = k.http >= 200 && k.http < 300;
      json['c' + i] = JSON.stringify(k, null, 2);
      return '<details class="phr-call"><summary><span class="badge ' + (ok ? 'ok' : 'err') + '">' + (k.http || 'ไม่ตอบ') + '</span> <b>' + e(k.path) + '</b>' +
        (k.request && k.request.sid ? ' ' + e(k.request.sid) : '') + (k.ms != null ? ' <span class="small muted">' + k.ms + ' ms</span>' : '') +
        (k.tries > 1 ? ' <span class="small muted">ลอง ' + k.tries + ' ครั้ง</span>' : '') +
        (k.error ? ' <span class="small">' + e(k.error) + '</span>' : '') + '</summary>' +
        '<div class="bar al-h"><span class="grow"></span><button class="btn sm" data-copy="c' + i + '">คัดลอก</button></div><pre class="json">' + e(json['c' + i]) + '</pre></details>';
    }).join('');
  }

  function callsCard() {
    callJson = {};
    if (!st.calls || !st.calls.length) return '';
    return '<h3>เส้น API ของ สปสช. ที่ยิง (' + st.calls.length + ')</h3>' + callRows(st.calls, callJson);
  }

  function bindCopy(box, json) {
    box.querySelectorAll('[data-copy]').forEach(function (b) {
      b.addEventListener('click', async function () {
        try { await navigator.clipboard.writeText(json[b.dataset.copy]); b.textContent = 'คัดลอกแล้ว'; }
        catch (err) { b.textContent = 'คัดลอกไม่ได้'; }
      });
    });
  }

  // ---------- log การเช็ก: 1 ครั้ง = 1 แถว คลิกดู JSON ----------
  function logCard() {
    return '<section class="card"><div class="bar"><h3 class="grow">บันทึกการเช็ก (JSON)</h3>' +
      '<form id="phrLogF" class="bar"><label class="pv-in">วันที่เช็ก<input type="date" name="date" required value="' + c.esc(st.logDate) + '"></label>' +
      '<label class="pv-in">HN<input type="text" name="hn" inputmode="numeric" maxlength="20" autocomplete="off" placeholder="ทั้งหมด" value="' + c.esc(st.logHn) + '"></label>' +
      '<button class="btn">ดูบันทึก</button></form></div><div id="phrLog"></div></section>';
  }

  async function loadLog() {
    if (!st.info.log) return;
    const date = st.logDate, hn = st.logHn;
    try {
      const rows = await c.api('GET', 'staff/nhso-phr/log?date=' + encodeURIComponent(date) + (hn ? '&hn=' + encodeURIComponent(hn) : ''));
      if (date !== st.logDate || hn !== st.logHn) return; // เปลี่ยนตัวกรองไปแล้ว
      st.log = rows; st.logErr = null;
    } catch (err) {
      st.log = []; st.logErr = err.message;
    }
    renderLog();
  }

  function renderLog() {
    const box = document.getElementById('phrLog'), e = c.esc;
    if (!box) return;
    if (st.logErr) { box.innerHTML = '<div class="errbox" role="alert">' + e(st.logErr) + '</div>'; return; }
    if (!st.log) { box.innerHTML = '<p class="muted">กำลังโหลด…</p>'; return; }
    if (!st.log.length) { box.innerHTML = '<p class="muted">ไม่มีการเช็กในวันนี้</p>'; return; }
    box.innerHTML = '<div class="tbl"><table><thead><tr><th>เวลา</th><th>ผู้เช็ก</th><th>HN</th><th>Package</th><th>ผล</th><th>ยิง สปสช.</th><th></th></tr></thead><tbody>' +
      st.log.map(function (r) {
        const i = r.info || {}, s = i.summary;
        const res = r.status === 200
          ? '<span class="badge ok">' + r.status + '</span>' + (s ? ' <span class="small">เบิกได้ ' + s.OK + ' · รอรอบ ' + s.WAIT + (i.scope === 'nhso' ? '' : ' · ไม่มีสิทธิ์ ' + s.NOT_ENTITLED) +
              (s.UNKNOWN ? ' · เช็กไม่ได้ ' + s.UNKNOWN : '') + (s.UNMAPPED ? ' · ยังไม่จับคู่ ' + s.UNMAPPED : '') + '</span>' : '')
          : '<span class="badge err">' + r.status + '</span> <span class="small">' + e(r.error_code || '') + '</span>';
        return '<tr class="al-row" tabindex="0" data-id="' + r.log_id + '" title="คลิกเพื่อดู JSON"><td>' + e(r.created_at.slice(11)) + '</td><td>' + e(r.user || '–') + '</td><td>' + e(r.hn || '–') + '</td>' +
          '<td>' + e(i.package || (i.scope === 'nhso' ? 'สปสช. อย่างเดียว' : '–')) + '</td><td>' + res + '</td><td class="phr-nw">' + (i.calls ? i.calls + ' คำขอ · ' + (i.ms / 1000).toFixed(1) + ' วิ' : '–') + '</td>' +
          '<td class="al-json"><span class="badge">{ } JSON</span></td></tr>';
      }).join('') + '</tbody></table></div>' + (st.log.length >= 200 ? '<p class="small muted">แสดง 200 รายการล่าสุด กรองด้วย HN เพื่อดูเฉพาะคน</p>' : '');
    box.querySelectorAll('.al-row').forEach(function (tr) {
      const open = function () { showLog(Number(tr.dataset.id)); };
      tr.addEventListener('click', open);
      tr.addEventListener('keydown', function (ev) { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); open(); } });
    });
  }

  async function showLog(id) {
    const e = c.esc;
    let l;
    try { l = await c.api('GET', 'staff/nhso-phr/log/' + id); } catch (err) { st.logErr = err.message; renderLog(); return; }
    const json = {};
    const pre = function (key, v) {
      json[key] = JSON.stringify(v, null, 2);
      return '<pre class="json">' + e(json[key]) + '</pre>';
    };
    const block = function (title, key, v) {
      return '<div class="bar al-h"><h4 class="grow">' + title + '</h4><button class="btn sm" data-copy="' + key + '">คัดลอก</button></div>' + pre(key, v);
    };
    const calls = callRows(l.calls, json);
    c.dialog('เช็กกับ สปสช. #' + l.log_id,
      '<p class="small">' + e(be(l.created_at)) + ' · ผู้เช็ก ' + e(l.user || '–') + ' · IP ' + e(l.ip) + (l.hn ? ' · HN ' + e(l.hn) : '') +
        ' · ผล ' + l.status + (l.error_code ? ' ' + e(l.error_code) : '') + '</p>' +
      block('คำขอจากหน้าจอ', 'req', l.request) + block('ผลที่แสดงบนหน้าจอ', 'res', l.response) +
      '<h4>คำขอที่ยิง สปสช. (' + l.calls.length + ')</h4>' + (calls || '<p class="small muted">ยังไม่ได้ยิง สปสช.</p>'),
      '<button class="btn" data-close>ปิด</button>');
    c.dlg.classList.add('wide');
    c.dlg.addEventListener('close', function () { c.dlg.classList.remove('wide'); }, { once: true });
    bindCopy(c.dlg, json);
  }

  return {
    load: function (ctx) { c = ctx; if (!st.logDate) st.logDate = c.today(); load(); }
  };
})();
