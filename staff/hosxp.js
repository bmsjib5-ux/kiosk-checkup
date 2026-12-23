// อ่าน HOSxP จากเบราว์เซอร์ผ่าน BMS Session (/api/sql) — ใช้เมื่อเจ้าหน้าที่ล็อกอินด้วย BMS Session
// ไม่ผ่าน PHP: เบราว์เซอร์ยิง {bms_url}/api/sql ด้วย Bearer ของ session เอง (หน้าเว็บต้องเปิดผ่าน http ไม่ใช่ file://)
// /api/sql อ่านอย่างเดียว: การบันทึก (เงื่อนไขสิทธิ์ Slot ฯลฯ) ยังส่งเข้า API ของระบบตู้ตามเดิม
// SQL ในไฟล์นี้ต้องใช้ได้ทั้ง MySQL และ PostgreSQL และห้าม DISTINCT (ข้อจำกัดของ /api/sql) — ตรงกับ api/lib/Hosxp.php
window.HosxpClient = (function () {
  'use strict';
  const MASKED = '[MASKED]';
  const ITEM_TYPES = { 1: 'ค่าบริการ', 2: 'Lab', 3: 'Lab Group', 4: 'X-Ray' };
  let conn = null;

  function fail(code, message) { return Object.assign(new Error(message), { code: code }); }
  function trim(v) { return v == null ? v : String(v).trim(); } // PostgreSQL char(n) เติมช่องว่างท้าย
  function num(v) { return v == null || v === '' ? null : Number(v); }
  function marks(n) { return new Array(n).fill('?').join(','); }

  /** {url, token, marketplace_token, until (วินาที), app} จาก staff/me; null = ไม่ได้ล็อกอินด้วย BMS Session */
  function setConnection(c) { conn = c && c.url && c.token ? c : null; }
  function active() { return !!conn; }

  function valueType(v) {
    if (typeof v === 'number') return Number.isInteger(v) ? 'integer' : 'float';
    return typeof v === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(v) ? 'date' : 'string';
  }

  /** แปลง ? เป็น :p0 :p1 ... แบบเดียวกับ BmsSession::namedParams */
  function named(sql, params) {
    let i = 0;
    const out = sql.replace(/\?/g, function () { return ':p' + i++; });
    if (i !== params.length) throw new Error('จำนวนพารามิเตอร์ไม่ตรงกับ ? ใน SQL');
    const bind = {};
    params.forEach(function (v, k) { bind['p' + k] = { value: v == null ? null : (typeof v === 'number' ? v : String(v)), value_type: valueType(v) }; });
    return [out, bind];
  }

  /**
   * /api/sql ทำงานทีละคำสั่ง (ราว 0.3-0.5 วินาทีต่อคำสั่ง): คำสั่งที่ขอในจังหวะเดียวกันและอ่านเฉพาะตารางตั้งค่า (conn.bundle)
   * รวมเป็นคำสั่งเดียว แบบเดียวกับ BmsSession::parallel ใน api/lib/BmsSession.php · รวมไม่ได้ = ถามทีละคำสั่งเหมือนเดิม
   */
  let asks = [];
  function bundleable(sql) {
    if (!conn || !conn.bundle || !conn.bundle.length || !/^\s*SELECT\b/i.test(sql) ||
      /;|--|\/\*|\bUNION\b|\bFROM\s+[\w.]+(\s+(AS\s+)?\w+)?\s*,/i.test(sql)) return false;
    const names = (sql.match(/\b(?:FROM|JOIN)\s+[\w.]+/gi) || []).map(function (x) { return x.split(/\s+/)[1].toLowerCase(); });
    return names.length === (sql.match(/\b(?:FROM|JOIN)\b/gi) || []).length && names.every(function (n) { return conn.bundle.indexOf(n) >= 0; });
  }
  function query(sql, params) {
    if (!bundleable(sql)) return ask(sql, params);
    return new Promise(function (ok, bad) {
      asks.push({ sql: sql, params: params || [], ok: ok, bad: bad });
      if (asks.length === 1) setTimeout(flush, 0);
    });
  }
  async function flush() {
    const list = asks;
    asks = [];
    let out = null;
    if (list.length > 1) {
      try {
        const rows = await ask(list.map(function (a, i) {
          return 'SELECT ' + i + ' AS q, CAST((SELECT json_agg(bundle_row) FROM (' + a.sql + ') bundle_row) AS text) AS j';
        }).join(' UNION ALL '), [].concat.apply([], list.map(function (a) { return a.params; })));
        out = [];
        rows.forEach(function (r) { out[Number(r.q)] = r.j == null ? [] : JSON.parse(r.j); });
        if (rows.length !== list.length || out.some(function (x) { return !Array.isArray(x) || x.length && (!x[0] || typeof x[0] !== 'object'); })) out = null;
      } catch (e) {
        if (e.code === 'BMS_SESSION_EXPIRED' || e.code === 'BMS_NOT_CONNECTED') { list.forEach(function (a) { a.bad(e); }); return; }
        out = null; // เช่น ฐานนี้ไม่มีบางตาราง หรือคำตอบยาวจนถูกตัด
      }
    }
    list.forEach(function (a, i) { if (out) a.ok(out[i]); else ask(a.sql, a.params).then(a.ok, a.bad); });
  }

  async function ask(sql, params) {
    if (!conn) throw fail('BMS_NOT_CONNECTED', 'ยังไม่ได้เชื่อมต่อ BMS Session');
    if (conn.until && conn.until * 1000 < Date.now()) throw fail('BMS_SESSION_EXPIRED', 'BMS Session หมดเวลาแล้ว กรุณาเปิดหน้านี้ใหม่จาก HOSxP');
    const nb = named(sql, params || []);
    const body = { sql: nb[0], app: conn.app || 'Kiosk-CheckUP' };
    if (Object.keys(nb[1]).length) body.params = nb[1];
    if (conn.marketplace_token) body['marketplace-token'] = conn.marketplace_token;
    let res, j;
    try {
      res = await fetch(conn.url.replace(/\/+$/, '') + '/api/sql', {
        method: 'POST',
        headers: { Authorization: 'Bearer ' + conn.token, 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(body)
      });
    } catch (e) {
      throw fail('BMS_UNREACHABLE', 'เบราว์เซอร์ต่อ HOSxP ผ่าน BMS Session ไม่ได้ (เครือข่ายหรือ CORS) ลองเปิดหน้านี้ใหม่จาก HOSxP');
    }
    try { j = await res.json(); } catch (e) { j = null; }
    if (res.status === 401 || (j && Number(j.MessageCode) === 401)) throw fail('BMS_SESSION_EXPIRED', 'BMS Session หมดอายุ กรุณาเปิดหน้านี้ใหม่จาก HOSxP');
    if (!j) throw fail('BMS_UNREACHABLE', 'ระบบ HOSxP ของโรงพยาบาลไม่ตอบ (HTTP ' + res.status + ')');
    if (Number(j.MessageCode) !== 200) {
      throw fail('HOSXP_QUERY', 'อ่านข้อมูล HOSxP ผ่าน BMS Session ไม่สำเร็จ (' + (j.MessageCode || res.status) + '): ' + String(j.Message || '').slice(0, 200));
    }
    const rows = Array.isArray(j.data) ? j.data : [];
    rows.forEach(function (r) { Object.keys(r).forEach(function (k) { if (r[k] === MASKED) r[k] = ''; }); });
    return rows;
  }

  function uniqInts(a) { return Array.from(new Set(a.filter(function (v) { return v !== null && v !== '' && !isNaN(v); }).map(Number))); }

  /** {code: name} ของ lab_items */
  async function labNames(codes) {
    codes = uniqInts(codes);
    const out = {};
    if (!codes.length) return out;
    (await query('SELECT lab_items_code, lab_items_name FROM lab_items WHERE lab_items_code IN (' + marks(codes.length) + ')', codes))
      .forEach(function (r) { out[Number(r.lab_items_code)] = trim(r.lab_items_name); });
    return out;
  }

  /** {code: {name, labs: [{lab_items_code, lab_items_name}]}} ของกลุ่ม Lab */
  async function labGroups(codes) {
    codes = uniqInts(codes);
    const out = {};
    if (!codes.length) return out;
    // สมาชิก Profile ใน lab_items_sub_group_list (lab ที่กลุ่มหลักเป็นกลุ่มอื่น) · บางฐานไม่มีตารางนี้ = ข้าม
    const res = await Promise.all([
      query('SELECT lab_items_sub_group_code, lab_items_sub_group_name FROM lab_items_sub_group WHERE lab_items_sub_group_code IN (' + marks(codes.length) + ')', codes),
      query('SELECT lab_items_code, lab_items_name, lab_items_sub_group_code FROM lab_items WHERE lab_items_sub_group_code IN (' + marks(codes.length) + ') ORDER BY lab_items_code', codes),
      tryQuery('SELECT s.lab_items_sub_group_code, l.lab_items_code, l.lab_items_name FROM lab_items_sub_group_list s' +
        ' JOIN lab_items l ON l.lab_items_code = s.lab_items_code WHERE s.lab_items_sub_group_code IN (' + marks(codes.length) + ')', codes)
    ]);
    const rows = res[1], listed = res[2];
    res[0].forEach(function (r) { out[Number(r.lab_items_sub_group_code)] = { name: trim(r.lab_items_sub_group_name), labs: [] }; });
    const seen = {};
    rows.concat(listed || []).forEach(function (r) {
      const code = Number(r.lab_items_sub_group_code), lab = Number(r.lab_items_code);
      const g = out[code];
      if (!g || seen[code + ':' + lab]) return;
      seen[code + ':' + lab] = true;
      g.labs.push({ lab_items_code: lab, lab_items_name: trim(r.lab_items_name) });
    });
    Object.keys(out).forEach(function (k) { out[k].labs.sort(function (a, b) { return a.lab_items_code - b.lab_items_code; }); });
    return out;
  }

  async function namesByCode(table, codeCol, nameCol, codes, numeric) {
    codes = numeric ? uniqInts(codes) : Array.from(new Set(codes.map(String)));
    const out = {};
    if (!codes.length) return out;
    try {
      (await query('SELECT ' + codeCol + ' AS c, ' + nameCol + ' AS n FROM ' + table + ' WHERE ' + codeCol + ' IN (' + marks(codes.length) + ')', codes))
        .forEach(function (r) { out[numeric ? Number(r.c) : trim(r.c)] = trim(r.n); });
    } catch (e) {
      if (e.code === 'BMS_SESSION_EXPIRED') throw e; // ตารางเสริม (nondrugitems) อาจไม่มีในบางฐาน: แสดงรหัสแทนชื่อ
    }
    return out;
  }

  /** ตาราง/คอลัมน์ที่บางฐานอาจไม่มี: ไม่มี = null (session หมดอายุ/ต่อไม่ได้ ยังโยนต่อ) */
  async function tryQuery(sql, params) {
    try { return await query(sql, params); } catch (e) { if (e.code === 'HOSXP_QUERY') return null; throw e; }
  }
  function yn(v) { return String(trim(v) || '').toUpperCase() === 'Y'; }
  function sv(p, k) { const v = trim(p[k]); return v == null || v === '' ? null : String(v); }

  /** ค่าตั้ง Package ในหน้าจอ HOSxP (ตรงกับ Hosxp::PROG_SETTINGS) */
  const PROG_SETTINGS = ['ckup_prog_icode', 'ckup_prog_income', 'ckup_split_lab_form', 'ckup_split_detail', 'ckup_check_order',
    'ckup_split_lab_option', 'ckup_receive_charge', 'ckup_prog_use_sex', 'ckup_prog_sex_id', 'paidst', 'ckup_prog_use_paidst'];

  /** {service_id: {service_id, name, active, rooms:[{depcode, name}]}} */
  async function services() {
    const res = await Promise.all([
      tryQuery('SELECT ckup_service_id, ckup_service_name, ckup_service_active FROM ckup_service ORDER BY ckup_service_id'),
      tryQuery('SELECT ckup_service_id, depcode FROM ckup_room_service ORDER BY ckup_room_service_id'),
      tryQuery('SELECT depcode, department FROM kskdepartment WHERE depcode IN (SELECT depcode FROM ckup_room_service)')
    ]);
    const rows = res[0] || [], rooms = res[1] || [], deps = {};
    (res[2] || []).forEach(function (r) { deps[trim(r.depcode)] = trim(r.department); });
    const out = {};
    rows.forEach(function (r) { const id = Number(r.ckup_service_id); out[id] = { service_id: id, name: trim(r.ckup_service_name) || '', active: yn(r.ckup_service_active), rooms: [] }; });
    rooms.forEach(function (r) {
      const s = out[Number(r.ckup_service_id)], dep = trim(r.depcode);
      if (s && dep) s.rooms.push({ depcode: dep, name: deps[dep] != null ? deps[dep] : null });
    });
    return out;
  }

  /** Package ตรวจสุขภาพจาก ckup_prog + ckup_prog_detail + ค่าตั้ง/จุดบริการ/จำนวน visit (รูปแบบเดียวกับ Hosxp::packages) */
  async function packages() {
    const base = 'ckup_prog_id, ckup_prog_name, ckup_prog_price, ckup_prog_year, ckup_prog_active';
    const dcols = 'ckup_prog_detail_id, ckup_prog_id, ckup_prog_detail_type_id, ckup_prog_detail_items_code, ckup_prog_detail_qty, ckup_prog_detail_price, nondrug_icode';
    const lists = await Promise.all([
      tryQuery('SELECT ' + base + ', ' + PROG_SETTINGS.join(', ') + ' FROM ckup_prog ORDER BY ckup_prog_id')
        .then(function (r) { return r || query('SELECT ' + base + ' FROM ckup_prog ORDER BY ckup_prog_id'); }),
      tryQuery('SELECT ' + dcols + ', ckup_service_id, item_link_code FROM ckup_prog_detail ORDER BY ckup_prog_id, ckup_prog_detail_id')
        .then(function (r) { return r || query('SELECT ' + dcols + ' FROM ckup_prog_detail ORDER BY ckup_prog_id, ckup_prog_detail_id'); })
    ]);
    const progs = lists[0], details = lists[1];
    if (!progs.length) return [];
    const byType = {};
    details.forEach(function (d) { (byType[Number(d.ckup_prog_detail_type_id)] = byType[Number(d.ckup_prog_detail_type_id)] || []).push(d.ckup_prog_detail_items_code); });
    const icodes = details.map(function (d) { return trim(d.nondrug_icode); }).concat(progs.map(function (p) { return trim(p.ckup_prog_icode); })).filter(function (v) { return v; });
    const paidCodes = progs.map(function (p) { return trim(p.paidst); }).filter(function (v) { return v; });
    const res = await Promise.all([
      labNames(byType[2] || []), labGroups(byType[3] || []),
      namesByCode('xray_items', 'xray_items_code', 'xray_items_name', byType[4] || [], true),
      namesByCode('nondrugitems', 'icode', 'name', icodes, false),
      services(),
      tryQuery('SELECT ckup_prog_service_id, ckup_service_id, ckup_prog_id, ckup_mobile_link FROM ckup_prog_service ORDER BY ckup_prog_service_id'),
      tryQuery('SELECT ckup_prog_id, COUNT(*) AS n FROM ckup_ovst GROUP BY ckup_prog_id'),
      namesByCode('paidst', 'paidst', 'name', paidCodes, false)
    ]);
    const labs = res[0], groups = res[1], xray = res[2], nondrug = res[3], svc = res[4], paidst = res[7];
    const hasSvc = Object.keys(svc).length > 0;
    const links = {}, visits = {};
    (res[5] || []).forEach(function (r) { (links[Number(r.ckup_prog_id)] = links[Number(r.ckup_prog_id)] || {})[Number(r.ckup_service_id)] = yn(r.ckup_mobile_link); });
    (res[6] || []).forEach(function (r) { visits[Number(r.ckup_prog_id)] = Number(r.n); });
    const items = {};
    details.forEach(function (d) {
      const type = Number(d.ckup_prog_detail_type_id), code = num(d.ckup_prog_detail_items_code);
      let name = null, itemLabs = [];
      if (type === 2 && code != null) {
        name = labs[code] != null ? labs[code] : null;
        if (name != null) itemLabs = [{ lab_items_code: code, lab_items_name: name }];
      } else if (type === 3 && code != null && groups[code]) {
        name = groups[code].name; itemLabs = groups[code].labs;
      } else if (type === 4 && code != null) {
        name = xray[code] != null ? xray[code] : null;
      }
      const ic = trim(d.nondrug_icode);
      if (name == null && ic) name = nondrug[ic] != null ? nondrug[ic] : null;
      const sid = num(d.ckup_service_id), link = trim(d.item_link_code);
      (items[Number(d.ckup_prog_id)] = items[Number(d.ckup_prog_id)] || []).push({
        detail_id: Number(d.ckup_prog_detail_id), type_id: type, type_name: ITEM_TYPES[type] || ('ชนิด ' + type), items_code: code,
        name: name != null ? name : '(ไม่พบชื่อรายการ รหัส ' + (code != null ? code : (ic || '-')) + ')', name_found: name != null,
        qty: num(d.ckup_prog_detail_qty), price: num(d.ckup_prog_detail_price), labs: itemLabs,
        service_id: sid, service_name: sid != null ? (svc[sid] ? svc[sid].name : '(ไม่พบจุดบริการ ' + sid + ')') : null,
        nondrug_icode: ic || null, link_code: link || null
      });
    });
    return progs.map(function (p) {
      const id = Number(p.ckup_prog_id), its = items[id] || [];
      const sids = Object.keys(links[id] || {}).map(Number);
      its.forEach(function (i) { if (i.service_id != null && sids.indexOf(i.service_id) < 0) sids.push(i.service_id); });
      let total = 0, unassigned = 0;
      its.forEach(function (i) {
        if (hasSvc && i.service_id == null) { unassigned++; return; } // ราคารายการรวมแบบหน้าจอ HOSxP
        total += (i.price || 0) * (i.qty == null ? 1 : i.qty);
      });
      const paid = sv(p, 'paidst'), icode = sv(p, 'ckup_prog_icode');
      return {
        prog_id: id, name: trim(p.ckup_prog_name) || '', price: num(p.ckup_prog_price), year: trim(p.ckup_prog_year) || '',
        active: yn(p.ckup_prog_active), items: its, items_total: Math.round(total * 100) / 100, items_unassigned: unassigned, visits: visits[id] || 0,
        services: sids.map(function (sid) {
          const s = svc[sid] || { service_id: sid, name: '(ไม่พบจุดบริการ ' + sid + ')', active: false, rooms: [] };
          return Object.assign({}, s, { linked: !!(links[id] && sid in links[id]), hl7: !!(links[id] && links[id][sid]) });
        }),
        settings: {
          check_order: yn(p.ckup_check_order), split_lab_form: yn(p.ckup_split_lab_form), split_lab_option: sv(p, 'ckup_split_lab_option'),
          use_sex: yn(p.ckup_prog_use_sex), sex_id: sv(p, 'ckup_prog_sex_id'), split_detail: yn(p.ckup_split_detail),
          receive_charge: yn(p.ckup_receive_charge), use_paidst: yn(p.ckup_prog_use_paidst), paidst: paid,
          paidst_name: paid != null && paidst[paid] != null ? paidst[paid] : null,
          icode: icode, icode_name: icode != null && nondrug[icode] != null ? nondrug[icode] : null, income: sv(p, 'ckup_prog_income')
        }
      };
    });
  }

  async function searchLabs(q) {
    q = String(q || '').trim();
    if (!q) return [];
    const params = ['%' + q.toLowerCase() + '%'];
    let sql = 'SELECT lab_items_code, lab_items_name FROM lab_items WHERE LOWER(lab_items_name) LIKE ?';
    if (/^\d+$/.test(q)) { sql += ' OR lab_items_code = ?'; params.push(Number(q)); }
    return (await query(sql + ' ORDER BY lab_items_name LIMIT 30', params)).map(function (r) {
      return { lab_items_code: Number(r.lab_items_code), lab_items_name: trim(r.lab_items_name) };
    });
  }

  // ---------- นัดตรวจสุขภาพจาก ckup_pre_* · SQL ชุดเดียวกับ Hosxp::preVisits* ใน api/lib/Hosxp.php (แก้คู่กัน) ----------
  const STATUS_NAMES = { 1: 'รอส่งตรวจ', 2: 'กำลังตรวจ', 3: 'รอผล', 4: 'รายงานผล' };
  const PRE_VISIT_COLS = 'ckup_pre_visit_id, patient_hn, ckup_pre_visit_vstdate, ckup_pre_visit_vsttime, ckup_pre_visit_prog_id, ' +
    'ckup_pre_visit_prog_list, pttype, ckup_visit_status_type_id, ckup_ovst_id, ckup_pre_lab_order_number, ckup_pre_lab_order_num_list, ckup_pre_visit_note, ' +
    'ckup_pre_visit_add_date';

  /** วันที่เป็น Y-m-d (ผ่าน BMS Session อาจได้ ISO เช่น 2026-01-11T17:00:00.000Z = 12 ม.ค. เวลาไทย) ตรงกับ Hosxp::dateOnly */
  function dateOnly(v) {
    if (v == null || v === '') return null;
    v = String(v);
    if (/^\d{4}-\d{2}-\d{2}$/.test(v)) return v;
    if (/^\d{4}-\d{2}-\d{2}T.*(Z|[+-]\d{2}:?\d{2})$/.test(v)) {
      const d = new Date(v);
      return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }
    return v.slice(0, 10);
  }
  function intList(csv) {
    return String(csv == null ? '' : csv).split(',').map(function (x) { return parseInt(x, 10); }).filter(function (x) { return x > 0; });
  }
  /** แถวจาก sql ที่มี {in} แบ่งก้อนละ 100 ค่า (ขีดจำกัด URL ของ /api/sql) */
  async function rowsIn(sql, values) {
    let out = [];
    for (let i = 0; i < values.length; i += 100) {
      const chunk = values.slice(i, i + 100);
      out = out.concat(await query(sql.replace('{in}', marks(chunk.length)), chunk));
    }
    return out;
  }
  async function preVisitRows(where, params) {
    const sql = 'SELECT ' + PRE_VISIT_COLS + '%s FROM ckup_pre_visit WHERE ' + where + ' ORDER BY ckup_pre_visit_vstdate, ckup_pre_visit_vsttime, ckup_pre_visit_id';
    return (await tryQuery(sql.replace('%s', ', oapp_id'), params)) || (await query(sql.replace('%s', ''), params));
  }
  function sheetNumbers(r) {
    const list = intList(r.ckup_pre_lab_order_num_list);
    return list.length ? list : (Number(r.ckup_pre_lab_order_number) > 0 ? [Number(r.ckup_pre_lab_order_number)] : []);
  }

  async function shapePreVisits(rows, withItems) {
    if (!rows.length) return [];
    const nums = [], progs = [], hns = [];
    rows.forEach(function (r) {
      sheetNumbers(r).forEach(function (n) { if (nums.indexOf(n) < 0) nums.push(n); });
      [Number(r.ckup_pre_visit_prog_id)].concat(intList(r.ckup_pre_visit_prog_list)).forEach(function (p) { if (p > 0 && progs.indexOf(p) < 0) progs.push(p); });
      const hn = String(trim(r.patient_hn)); if (hns.indexOf(hn) < 0) hns.push(hn);
    });
    const progNames = await namesByCode('ckup_prog', 'ckup_prog_id', 'ckup_prog_name', progs, true);
    const statusNames = Object.assign({}, STATUS_NAMES);
    ((await tryQuery('SELECT ckup_visit_status_type_id, ckup_visit_status_type_name FROM ckup_visit_status_type')) || [])
      .forEach(function (s) { statusNames[Number(s.ckup_visit_status_type_id)] = trim(s.ckup_visit_status_type_name); });
    statusNames[1] = STATUS_NAMES[1]; // HOSxP เรียก "รอตรวจ" หน้าจอนี้ใช้ "รอส่งตรวจ" คู่กับ lib/Hosxp.php
    const names = {};
    (await rowsIn('SELECT hn, pname, fname, lname FROM patient WHERE hn IN ({in})', hns)).forEach(function (p) {
      names[String(trim(p.hn))] = ((trim(p.pname) || '') + (trim(p.fname) || '') + ' ' + (trim(p.lname) || '')).trim();
    });
    const pttypeNames = await namesByCode('pttype', 'pttype', 'name', rows.map(function (r) { return trim(r.pttype); }).filter(Boolean), false);
    const heads = {}, services = {};
    if (nums.length) {
      (await rowsIn('SELECT ckup_pre_lab_order_number, form_name, oapp_id, vn FROM ckup_pre_lab_head WHERE ckup_pre_lab_order_number IN ({in})', nums))
        .forEach(function (h) { heads[Number(h.ckup_pre_lab_order_number)] = h; });
      (await rowsIn('SELECT ckup_pre_lab_order_service_id, ckup_pre_lab_order_number, lab_order_type, lab_code, lab_name, price FROM ckup_pre_lab_order_service ' +
        'WHERE ckup_pre_lab_order_number IN ({in}) ORDER BY ckup_pre_lab_order_service_id', nums))
        .forEach(function (x) { const n = Number(x.ckup_pre_lab_order_number); (services[n] = services[n] || []).push(x); });
    }
    // วันและช่วงเวลานัดจากใบนัด oapp + สถานะนัด/ยืนยันนัด (nexttime_end / oapp_confirm_* อาจไม่มีในฐานรุ่นเก่า) ตรงกับ Hosxp::shapePreVisits
    const oappIds = [];
    rows.forEach(function (r) {
      let id = Number(r.oapp_id) || 0;
      sheetNumbers(r).forEach(function (n) { if (!id && heads[n]) id = Number(heads[n].oapp_id) || 0; });
      if (id > 0 && oappIds.indexOf(id) < 0) oappIds.push(id);
    });
    const oapps = {};
    if (oappIds.length) {
      const sql = 'SELECT oapp_id, nextdate, nexttime%s FROM oapp WHERE oapp_id IN ({in})';
      let got = null;
      try { got = await rowsIn(sql.replace('%s', ', nexttime_end, oapp_status_id, oapp_confirm_type_id, oapp_confirm_datetime'), oappIds); } catch (e) { if (e.code !== 'HOSXP_QUERY') throw e; }
      if (!got) try { got = await rowsIn(sql.replace('%s', ', nexttime_end'), oappIds); } catch (e) { if (e.code !== 'HOSXP_QUERY') throw e; }
      (got || await rowsIn(sql.replace('%s', ''), oappIds)).forEach(function (o) { oapps[Number(o.oapp_id)] = o; });
    }
    const hm = function (t) { t = trim(t); return t ? String(t).slice(0, 5) : null; };
    return rows.map(function (r) {
      let oappFromHead = null;
      const sheets = sheetNumbers(r).map(function (n) {
        const h = heads[n], sv = services[n] || [];
        const sheet = {
          number: n, form_name: h ? (trim(h.form_name) || '') : '',
          total: sv.reduce(function (a, x) { return a + Number(x.price || 0); }, 0),
          vn: h && trim(h.vn) ? String(trim(h.vn)) : null
        };
        if (withItems) sheet.items = sv.map(function (x) { return { lab_code: Number(x.lab_code), type: trim(x.lab_order_type) || '', name: trim(x.lab_name) || '', price: Number(x.price || 0) }; });
        if (oappFromHead === null && h && Number(h.oapp_id) > 0) oappFromHead = Number(h.oapp_id);
        return sheet;
      });
      const status = r.ckup_visit_status_type_id == null || r.ckup_visit_status_type_id === '' ? null : Number(r.ckup_visit_status_type_id);
      const progId = Number(r.ckup_pre_visit_prog_id) || null, hn = String(trim(r.patient_hn)), tm = trim(r.ckup_pre_visit_vsttime);
      const oappId = Number(r.oapp_id) || oappFromHead, o = oappId ? oapps[oappId] : null, pt = trim(r.pttype);
      return {
        pre_visit_id: Number(r.ckup_pre_visit_id), hn: hn, name: names[hn] || '', date: dateOnly(r.ckup_pre_visit_vstdate),
        time: tm ? String(tm).slice(0, 5) : null, prog_id: progId, prog_name: progId !== null && progNames[progId] != null ? progNames[progId] : null,
        prog_list: intList(r.ckup_pre_visit_prog_list), pttype: pt ? String(pt) : null,
        pttype_name: pt && pttypeNames[pt] != null ? pttypeNames[pt] : null,
        appt_date: o && dateOnly(o.nextdate) ? dateOnly(o.nextdate) : dateOnly(r.ckup_pre_visit_vstdate),
        reg_date: dateOnly(r.ckup_pre_visit_add_date),
        time_from: o && hm(o.nexttime) ? hm(o.nexttime) : (tm ? String(tm).slice(0, 5) : null),
        time_to: o ? hm(o.nexttime_end) : null,
        status_id: status, status_name: status !== null ? (statusNames[status] != null ? statusNames[status] : String(status)) : '',
        ovst_id: Number(r.ckup_ovst_id) || null, oapp_id: oappId,
        oapp_status_id: o && o.oapp_status_id != null && o.oapp_status_id !== '' ? Number(o.oapp_status_id) : null,
        confirmed: o && 'oapp_confirm_type_id' in o ? Number(o.oapp_confirm_type_id) === 1 : null,
        confirmed_at: o && o.oapp_confirm_datetime && Number(o.oapp_confirm_type_id) === 1 ? String(trim(o.oapp_confirm_datetime)).replace('T', ' ').slice(0, 16) : null,
        lab_orders: sheetNumbers(r), sheets: sheets, total: sheets.reduce(function (a, s) { return a + s.total; }, 0),
        note: trim(r.ckup_pre_visit_note) ? String(trim(r.ckup_pre_visit_note)) : null
      };
    });
  }

  /** นัดตรวจสุขภาพช่วงวันที่ from–to (ไม่ส่ง to = วันเดียว) รูปแบบเดียวกับ Hosxp::preVisits · by 'reg' = ตามวันที่ลงทะเบียน */
  async function preVisits(from, to, by) {
    const col = by === 'reg' ? 'ckup_pre_visit_add_date' : 'ckup_pre_visit_vstdate';
    return shapePreVisits(await preVisitRows(col + ' BETWEEN ? AND ?', [from, to || from]), false);
  }

  /** นัดเดียวพร้อมรายการในใบ Lab และใบนัด oapp (รูปแบบเดียวกับ Hosxp::preVisitDetail) */
  async function preVisitDetail(id) {
    const rows = await shapePreVisits(await preVisitRows('ckup_pre_visit_id = ?', [Number(id)]), true);
    if (!rows.length) return null;
    const d = rows[0];
    d.oapp = null;
    if (d.oapp_id) {
      const o = (await query('SELECT oapp_id, nextdate, nexttime, nexttime_end, clinic, depcode, note FROM oapp WHERE oapp_id = ?', [d.oapp_id]))[0];
      if (o) d.oapp = { oapp_id: Number(o.oapp_id), nextdate: dateOnly(o.nextdate), nexttime: trim(o.nexttime), nexttime_end: trim(o.nexttime_end), clinic: trim(o.clinic), depcode: trim(o.depcode), note: trim(o.note) };
    }
    return d;
  }

  /** ชื่อฐานที่ BMS Session อ่านอยู่ (PostgreSQL ก่อน แล้ว MySQL) ไม่รู้ = null · ใช้เทียบกับฐานที่ระบบตู้เขียนนัด */
  async function databaseName() {
    const r = (await tryQuery('SELECT current_database() AS d')) || (await tryQuery('SELECT DATABASE() AS d'));
    return r && r[0] && trim(r[0].d) ? String(trim(r[0].d)) : null;
  }

  /** ทดสอบอ่าน: นับ lab_items พร้อมเวลา */
  async function ping() {
    const t = performance.now();
    const r = await query('SELECT COUNT(*) AS n FROM lab_items');
    return { lab_items: Number(r[0] ? r[0].n : 0), ms: Math.round(performance.now() - t) };
  }

  return { setConnection: setConnection, active: active, query: query, named: named, packages: packages, labNames: labNames, searchLabs: searchLabs, ping: ping,
    preVisits: preVisits, preVisitDetail: preVisitDetail, databaseName: databaseName };
})();
