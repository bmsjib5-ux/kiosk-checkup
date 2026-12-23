// ช่องเสียบเครื่องอ่านบัตรประชาชน
// ตู้จริงมีโปรแกรม agent บนเครื่องตู้ (ตั้ง URL ใน api/config.php -> card_reader_url)
// agent ต้องตอบ JSON {"cid":"1234567890123"} เมื่อมีบัตรเสียบอยู่ และ {"cid":null} เมื่อไม่มีบัตร
// ไม่ได้ตั้ง URL = ไม่มีเครื่องอ่าน ตู้จะใช้แป้นกรอกเลขบัตรบนจอแทน
(function () {
  let url = '', timer = null, lastCid = null, handler = null;

  async function poll() {
    try {
      const res = await fetch(url, { cache: 'no-store' });
      const data = await res.json();
      const cid = data && data.cid ? String(data.cid) : null;
      if (cid && cid !== lastCid && handler) handler(cid);
      lastCid = cid; // ต้องถอดบัตรก่อนจึงอ่านบัตรเดิมซ้ำ
    } catch (e) {
      // agent ไม่ตอบ: รอรอบถัดไป
    }
  }

  window.CardReader = {
    available: function () { return !!url; },
    start: function (readerUrl, onCid) {
      url = readerUrl || '';
      handler = onCid;
      if (!url || timer) return;
      timer = setInterval(poll, 1000);
    },
    // ให้ปุ่ม "อ่านบัตรแล้ว" อ่านทันที และยอมให้อ่านบัตรเดิมซ้ำ
    readNow: function () { lastCid = null; return poll(); }
  };
})();
