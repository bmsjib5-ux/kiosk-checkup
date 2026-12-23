// แท็บ "ตั้งค่า": สร้างตารางพื้นฐานของระบบ พร้อมข้อมูลตัวเลือกการจับคู่ (Map รหัส สปสช.)
(function () {
  const GROUPS = [
    ['option', 'ตัวเลือกการจับคู่', 'ระบบเติมข้อมูลให้'],
    ['map', 'การจับคู่', 'แต่ละโรงพยาบาลจับคู่เอง'],
    ['rule', 'เงื่อนไข Package', 'ตั้งที่เมนูตั้งค่า Package'],
    ['system', 'ระบบ', '']
  ];
  let c = null; // {main, api, esc, dialog, dlg}

  async function load(ctx, msg) {
    c = ctx;
    c.main.innerHTML = '<p class="muted">กำลังตรวจตาราง…</p>';
    try { draw(await c.api('GET', 'staff/base-tables'), msg); }
    catch (e) {
      c.main.innerHTML = '<div class="bar"><h2 class="grow">ตั้งค่า</h2><button class="btn" id="btRe">ตรวจอีกครั้ง</button></div><div class="errbox">' + c.esc(e.message) + '</div>';
      c.main.querySelector('#btRe').addEventListener('click', function () { load(c); });
    }
  }

  const DRIVER = { pgsql: 'PostgreSQL', mysql: 'MySQL/MariaDB' };
  const READ = { bms: 'อ่านผ่าน BMS Session', direct: 'อ่านจากฐานตรง', db: 'อ่านจากฐานเดียวกับระบบ' };
  function dbBox(title, use, body) { return '<div class="bt-db"><h4>' + title + '</h4><div>' + body + '</div><p class="small muted">' + use + '</p></div>'; }
  function dbName(name, driver) { return '<b class="bt-dbn">' + c.esc(name || 'ไม่ทราบชื่อฐาน') + '</b> <span class="small muted">' + (DRIVER[driver] || '') + '</span>'; }

  /** ฐาน HOSxP โหลดแยก ช้าหรือต่อไม่ได้ก็ไม่บังตารางด้านล่าง */
  async function loadHosxp(own) {
    const box = c.main.querySelector('#btHosxp');
    let html, same = false;
    try {
      const h = await c.api('GET', 'staff/base-tables/hosxp');
      same = !h.error && h.can_write && h.database === own.database && h.driver === own.driver; // can_write = ตรวจแล้วว่าเป็นเครื่องเดียวกับฐานตรง
      html = h.error ? '<div class="errbox">' + c.esc(h.error) + '</div>'
        : h.read === 'none' ? '<span class="badge warn">ยังไม่ได้เชื่อมต่อ</span> <span class="small">เข้าสู่ระบบด้วย BMS Session เพื่อเชื่อมต่อ</span>'
        : dbName(h.database, h.driver) + '<div class="bt-badges"><span class="badge ok">' + READ[h.read] + '</span> ' +
          (h.can_write ? '<span class="badge ok">บันทึก Slot / Package ได้</span>' : '<span class="badge warn">อ่านอย่างเดียว</span><div class="small">' + c.esc(h.write_note || '') + '</div>') + '</div>';
    } catch (e) { html = '<div class="errbox">' + c.esc(e.message) + '</div>'; }
    if (!box.isConnected) return;
    box.innerHTML = html;
    if (same) c.main.querySelector('#btOwn').innerHTML = '<span class="badge ok">อยู่ในฐาน HOSxP เดียวกัน</span>';
  }

  function badge(t) {
    if (t.status === 'missing') return '<span class="badge err">ยังไม่มีตาราง</span>';
    if (t.status === 'columns') return '<span class="badge warn">คอลัมน์ขาด ' + t.missing.length + '</span>';
    if (t.seed_missing) return '<span class="badge warn">ข้อมูลตัวเลือกขาด ' + t.seed_missing + '</span>';
    return '<span class="badge ok">พร้อมใช้</span>';
  }

  function draw(r, msg) {
    const esc = c.esc, num = function (n) { return Number(n).toLocaleString('th-TH'); };
    const noTable = r.tables.filter(function (t) { return t.status === 'missing'; });
    const noCol = r.tables.filter(function (t) { return t.status === 'columns'; });
    const noSeed = r.tables.reduce(function (a, t) { return a + t.seed_missing; }, 0);
    const todo = [];
    if (noTable.length) todo.push('สร้างตาราง ' + noTable.length + ' ตาราง');
    if (noCol.length) todo.push('เพิ่มคอลัมน์ใน ' + noCol.length + ' ตาราง');
    if (noSeed) todo.push('เติมข้อมูลตัวเลือก ' + num(noSeed) + ' แถว');
    const rows = GROUPS.map(function (g) {
      const list = r.tables.filter(function (t) { return t.group === g[0]; });
      return '<tr class="bt-g"><th colspan="4" scope="colgroup">' + g[1] + (g[2] ? ' <span class="small muted">' + g[2] + '</span>' : '') + '</th></tr>' + list.map(function (t) {
        return '<tr><td>' + esc(t.label) + '</td><td><code>' + esc(t.table) + '</code></td><td class="bt-n">' + (t.rows === null ? '–' : num(t.rows)) + '</td><td>' + badge(t) + '</td></tr>';
      }).join('');
    }).join('');
    c.main.innerHTML = '<div class="cn"><div class="bar"><h2 class="grow">ตั้งค่า</h2><button class="btn" id="btRe">ตรวจอีกครั้ง</button></div>' +
      '<section class="card"><h3>ฐานข้อมูลที่ใช้</h3><div class="bt-dbs">' +
      dbBox('ฐาน HOSxP', 'ผู้ป่วย นัด Package และตารางคิว', '<span id="btHosxp"><span class="muted">กำลังตรวจ…</span></span>') +
      dbBox('ฐานของระบบนี้', 'เงื่อนไข Package การจับคู่ และตารางพื้นฐานด้านล่าง', dbName(r.database, r.driver) + '<div class="bt-badges" id="btOwn"></div>') + '</div></section>' +
      '<section class="card"><div class="bar"><h3 class="grow">ตารางพื้นฐานและข้อมูลตัวเลือกการจับคู่</h3>' +
      (r.ok ? '<span class="badge ok">ครบ ' + r.tables.length + ' ตาราง</span>' : '<button class="btn primary" id="btGo">สร้างตารางและข้อมูลตัวเลือก</button>') + '</div>' +
      '<div id="btMsg" aria-live="polite">' + (msg || '') + '</div>' +
      (todo.length ? '<p>ฐาน <b>' + esc(r.database) + '</b> ต้อง' + esc(todo.join(' ')) + '</p>' : '') +
      '<div class="tbl bt-tbl"><table><thead><tr><th>ข้อมูล</th><th>ตาราง</th><th class="bt-n">จำนวนแถว</th><th>สถานะ</th></tr></thead><tbody>' + rows + '</tbody></table></div></section></div>';
    c.main.querySelector('#btRe').addEventListener('click', function () { load(c); });
    loadHosxp(r);
    const go = c.main.querySelector('#btGo');
    if (go) go.addEventListener('click', function () { ask(r, todo); });
  }

  function ask(r, todo) {
    c.dialog('สร้างตารางและข้อมูลตัวเลือก',
      '<p>จะทำกับฐาน <b>' + c.esc(r.database) + '</b></p><ul>' + todo.map(function (t) { return '<li>' + c.esc(t) + '</li>'; }).join('') + '</ul>' +
      '<p class="small muted">แตะเฉพาะตารางที่ขึ้นต้น checkup_ ข้อมูลเดิมไม่ถูกทับหรือลบ</p><div id="dlgMsg"></div>',
      '<button class="btn" data-close>ยกเลิก</button><button class="btn primary" id="btOk">สร้าง</button>');
    c.dlg.querySelector('#btOk').addEventListener('click', async function (ev) {
      ev.target.disabled = true;
      try {
        const u = await c.api('POST', 'staff/base-tables', {});
        c.dlg.close();
        const done = [];
        if (u.created_tables.length) done.push('สร้างตาราง ' + u.created_tables.length + ' ตาราง');
        if (u.added_columns.length) done.push('เพิ่มคอลัมน์ ' + u.added_columns.length + ' คอลัมน์');
        u.added_rows.forEach(function (a) { done.push(a.label + ' ' + a.rows.toLocaleString('th-TH') + ' แถว'); });
        draw(u.status, (done.length ? '<div class="okbox">เสร็จแล้ว: ' + c.esc(done.join(' · ')) + '</div>' : '') +
          (u.errors.length ? '<div class="errbox">บางส่วนไม่สำเร็จ: ' + c.esc(u.errors.join(' · ')) + '</div>' : ''));
      } catch (e) {
        c.dlg.querySelector('#dlgMsg').innerHTML = '<div class="errbox">' + c.esc(e.message) + '</div>';
        ev.target.disabled = false;
      }
    });
  }

  window.BaseTab = { load: load };
})();
