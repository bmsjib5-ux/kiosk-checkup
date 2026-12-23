// ช่องตัวเลือก (<select>) ทุกหน้าจอพิมพ์ค้นหาได้ (ผู้ใช้ขอ 22/12/2569)
// <select> เดิมยังอยู่ครบ (ค่า, change, required, disabled) แค่เปิดรายการของเราแทนของเบราว์เซอร์ หน้าจอใหม่จึงไม่ต้องทำอะไรเพิ่ม
// ใส่ data-native ที่ <select> ถ้าต้องการรายการแบบเดิม · เบราว์เซอร์ที่ไม่มี popover ใช้แบบเดิม
(function () {
  if (!('popover' in HTMLElement.prototype)) return;
  let cur = null; // { sel, pop, input, list, rows, at }
  let seq = 0;

  function usable(el) {
    const s = el && el.closest ? el.closest('select') : null;
    return s && !s.multiple && !(s.size > 1) && !s.disabled && !('native' in s.dataset) ? s : null;
  }
  const norm = function (t) { return t.toLowerCase().replace(/\s+/g, ' ').trim(); };

  function close(refocus) {
    if (!cur) return;
    const c = cur;
    cur = null;
    c.off.abort();
    c.pop.remove();
    if (refocus && c.sel.isConnected) c.sel.focus({ preventScroll: true });
  }

  function place() {
    if (!cur) return;
    const r = cur.sel.getBoundingClientRect(), vw = document.documentElement.clientWidth, vh = window.innerHeight;
    if (!cur.sel.isConnected || r.bottom < 0 || r.top > vh) return close(false);
    const below = vh - r.bottom - 12, above = r.top - 12;
    const up = below < 280 && above > below;
    const st = cur.pop.style;
    st.minWidth = Math.min(Math.max(r.width, 240), vw - 16) + 'px';
    st.maxWidth = Math.min(Math.max(r.width, 560), vw - 16) + 'px';
    st.maxHeight = Math.min(up ? above : below, 420) + 'px';
    st.top = up ? 'auto' : r.bottom + 4 + 'px';
    st.bottom = up ? vh - r.top + 4 + 'px' : 'auto';
    st.left = Math.max(8, Math.min(r.left, vw - cur.pop.offsetWidth - 8)) + 'px';
  }

  function mark(i, scroll) {
    const rows = cur.rows;
    if (rows[cur.at]) rows[cur.at].el.classList.remove('on');
    cur.at = i;
    const row = rows[i];
    if (!row) { cur.input.removeAttribute('aria-activedescendant'); return; }
    row.el.classList.add('on');
    cur.input.setAttribute('aria-activedescendant', row.el.id);
    if (scroll) row.el.scrollIntoView({ block: 'nearest' });
  }
  function move(step) {
    const n = cur.rows.length;
    let i = cur.at;
    for (let k = 0; k < n; k++) {
      i = (i + step + n) % n;
      if (!cur.rows[i].opt.disabled) return mark(i, true);
    }
  }

  function draw(first) {
    const words = norm(cur.input.value).split(' ').filter(Boolean);
    cur.list.textContent = '';
    cur.rows = [];
    cur.at = -1;
    Array.prototype.forEach.call(cur.sel.options, function (o) {
      if (o.hidden) return;
      const t = norm(o.textContent);
      if (!words.every(function (w) { return t.indexOf(w) >= 0; })) return;
      const el = document.createElement('div');
      el.className = 'pick-opt';
      el.id = cur.id + '-' + o.index;
      el.setAttribute('role', 'option');
      el.setAttribute('aria-selected', String(o.selected));
      if (o.disabled) el.setAttribute('aria-disabled', 'true');
      el.textContent = o.textContent.trim() || '–';
      cur.list.appendChild(el);
      cur.rows.push({ el: el, opt: o });
    });
    if (!cur.rows.length) {
      const none = document.createElement('div');
      none.className = 'pick-none muted';
      none.textContent = 'ไม่พบตัวเลือกที่ค้นหา';
      cur.list.appendChild(none);
    }
    let i = first ? cur.rows.findIndex(function (r) { return r.opt.selected && !r.opt.disabled; }) : -1;
    if (i < 0) i = cur.rows.findIndex(function (r) { return !r.opt.disabled; });
    mark(i, true);
  }

  function choose(row) {
    if (!row || row.opt.disabled) return;
    const sel = cur.sel, changed = sel.selectedIndex !== row.opt.index;
    if (changed) sel.selectedIndex = row.opt.index;
    close(true);
    if (changed) {
      sel.dispatchEvent(new Event('input', { bubbles: true }));
      sel.dispatchEvent(new Event('change', { bubbles: true }));
    }
  }

  function open(sel, typed) {
    close(false);
    const pop = document.createElement('div'), input = document.createElement('input'), list = document.createElement('div');
    const id = 'pick' + (++seq), off = new AbortController();
    pop.className = 'pick-pop';
    pop.popover = 'auto';
    const name = sel.getAttribute('aria-label') || (sel.labels && sel.labels[0] && sel.labels[0].firstChild ? sel.labels[0].firstChild.textContent.trim() : '') || 'ตัวเลือก';
    input.type = 'text';
    input.placeholder = 'พิมพ์เพื่อค้นหา';
    input.autocomplete = 'off';
    input.spellcheck = false;
    input.value = typed || '';
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-label', 'ค้นหา ' + name);
    input.setAttribute('aria-expanded', 'true');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-controls', id);
    list.id = id;
    list.className = 'pick-list';
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', name);
    pop.append(input, list);
    // อยู่ใน <dialog> เดียวกับช่อง: ส่วนนอก dialog ที่เปิดแบบ modal กดไม่ได้ · ไม่อยู่ใน <form>/<label> เพื่อไม่ให้ค่าและ Enter หลุดไปที่ฟอร์ม
    (sel.closest('dialog') || document.body).appendChild(pop);
    cur = { sel: sel, pop: pop, input: input, list: list, rows: [], at: -1, id: id, off: off };
    const on = { signal: off.signal };
    pop.showPopover();
    draw(!typed);
    place();
    input.focus({ preventScroll: true });
    input.addEventListener('input', function (e) { e.stopPropagation(); draw(false); }, on);
    input.addEventListener('change', function (e) { e.stopPropagation(); }, on);
    input.addEventListener('keydown', function (e) {
      if (e.isComposing) return;
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); move(e.key === 'ArrowDown' ? 1 : -1); }
      else if (e.key === 'Enter') { e.preventDefault(); choose(cur.rows[cur.at]); }
      else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(true); }
      else if (e.key === 'Tab') close(true);
    }, on);
    list.addEventListener('mousedown', function (e) { e.preventDefault(); }, on); // โฟกัสอยู่ที่ช่องค้นหาตลอด
    const hit = function (e) { const el = e.target.closest('.pick-opt'); return el ? cur.rows.findIndex(function (r) { return r.el === el; }) : -1; };
    list.addEventListener('mousemove', function (e) { const i = hit(e); if (i >= 0 && i !== cur.at && !cur.rows[i].opt.disabled) mark(i, false); }, on);
    list.addEventListener('click', function (e) { const i = hit(e); if (i >= 0) choose(cur.rows[i]); }, on);
    pop.addEventListener('toggle', function (e) { if (e.newState === 'closed' && cur && cur.pop === pop) close(false); }, on);
    window.addEventListener('resize', place, on);
    document.addEventListener('scroll', function (e) { if (!pop.contains(e.target)) place(); }, { signal: off.signal, capture: true });
  }

  // เปิดตอน click ไม่ใช่ mousedown: popover ปิดตัวเองตอนปล่อยเมาส์ถ้าเปิดไว้ก่อนหน้า
  // downSel กัน click ที่ <label> ส่งต่อมา (แบบเดิมกดป้ายแค่ย้ายโฟกัส) · wasOpen = กดช่องเดิมซ้ำเพื่อปิด
  let downSel = null, wasOpen = false;
  document.addEventListener('mousedown', function (e) {
    downSel = e.button === 0 ? usable(e.target) : null;
    if (!downSel) return;
    wasOpen = !!cur && cur.sel === downSel;
    e.preventDefault(); // ไม่ให้เบราว์เซอร์เปิดรายการของตัวเอง
  }, true);
  document.addEventListener('click', function (e) {
    const sel = downSel;
    downSel = null;
    if (!sel || usable(e.target) !== sel) return;
    if (wasOpen) close(true); else open(sel);
  });
  document.addEventListener('keydown', function (e) {
    const sel = e.target.tagName === 'SELECT' ? usable(e.target) : null;
    if (!sel || e.ctrlKey || e.metaKey || e.isComposing) return;
    if (e.key === ' ' || e.key === 'Enter' || e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); open(sel); }
    else if (e.key.length === 1 && !e.altKey) { e.preventDefault(); open(sel, e.key); }
  });
})();
