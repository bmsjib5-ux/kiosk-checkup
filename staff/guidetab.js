// แท็บ "คู่มือใช้งาน" (ผู้ใช้ขอ 23/12/2569): ดึง #guide จาก guide/index.html มาแสดง · แก้ข้อความที่ไฟล์นั้นไฟล์เดียว
(function () {
  let html = null; // จำไว้ในหน้า เปิดแท็บซ้ำไม่ต้องโหลดใหม่
  let spy = null;

  /** ctx = {main, esc, active(): ยังอยู่แท็บนี้ไหม, gotoTab(name), closed: [แท็บที่ปิด]} */
  async function load(ctx) {
    if (spy) { window.removeEventListener('scroll', spy); spy = null; }
    try {
      if (html === null) {
        const r = await fetch('guide/index.html');
        if (!r.ok) throw new Error('HTTP ' + r.status);
        const g = new DOMParser().parseFromString(await r.text(), 'text/html').getElementById('guide');
        if (!g) throw new Error('ไฟล์คู่มือไม่สมบูรณ์');
        g.querySelectorAll('img').forEach(function (i) { i.setAttribute('src', 'guide/' + i.getAttribute('src')); });
        g.querySelectorAll('figure a').forEach(function (a) { a.setAttribute('href', 'guide/' + a.getAttribute('href')); });
        html = g.outerHTML;
      }
    } catch (e) {
      if (ctx.active()) ctx.main.innerHTML = '<div class="errbox" role="alert">เปิดคู่มือไม่ได้ (' + ctx.esc(e.message) + ') กรุณากดแท็บนี้อีกครั้ง</div>';
      return;
    }
    if (!ctx.active()) return;
    ctx.main.innerHTML = html;
    const guide = ctx.main.querySelector('#guide'), nav = guide.querySelector('.g-nav');
    const pinned = document.querySelector('.pinned');
    const measure = function () { // ความสูงแถบที่ตรึงไว้ เปลี่ยนตามความกว้างหน้าต่าง
      guide.style.setProperty('--g-top', (pinned ? pinned.offsetHeight : 0) + 'px');
      guide.style.setProperty('--g-nav', nav.offsetHeight + 'px');
    };
    nav.insertAdjacentHTML('beforeend', '<a class="g-full" href="guide/index.html" target="_blank">เปิดหน้าเต็ม / พิมพ์</a>');
    measure();
    const links = Array.from(nav.querySelectorAll('a[href^="#"]'));
    const mark = function (id) {
      links.forEach(function (a) {
        const on = a.getAttribute('href') === '#' + id;
        a.classList.toggle('on', on);
        if (on) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current');
        if (on && nav.scrollWidth > nav.clientWidth) nav.scrollLeft = a.offsetLeft - 12;
      });
    };
    links.forEach(function (a) {
      a.addEventListener('click', function (e) {
        e.preventDefault(); // ไม่เปลี่ยน URL ของหน้าเจ้าหน้าที่
        measure();
        guide.querySelector(a.getAttribute('href')).scrollIntoView({ block: 'start' }); spy();
      });
    });
    guide.querySelectorAll('.g-go').forEach(function (b) {
      if (ctx.closed.indexOf(b.dataset.goto) >= 0) { b.remove(); return; }
      b.addEventListener('click', function () { ctx.gotoTab(b.dataset.goto); });
    });
    let cur = 'g-start';
    mark(cur);
    // ไฮไลต์หัวข้อสุดท้ายที่เลื่อนพ้นแถบหัวข้อแล้ว · คำนวณตอนเลื่อน จึงถูกแม้ย่อ/ขยายหน้าต่าง
    const secs = Array.from(guide.querySelectorAll('section'));
    spy = function () {
      if (!guide.isConnected) { window.removeEventListener('scroll', spy); return; }
      const line = nav.getBoundingClientRect().bottom + 40;
      const now = secs.filter(function (s) { return s.getBoundingClientRect().top <= line; }).pop() || secs[0];
      if (now.id !== cur) mark(cur = now.id);
    };
    window.addEventListener('scroll', spy, { passive: true });
    window.scrollTo(0, 0);
  }

  window.GuideTab = { load: load };
})();
