-- CheckUP: บันทึกการเรียก REST API v1 (audit log) ว่าเครื่องตู้ไหนเปิดดูสิทธิ์หรือจองนัดให้ HN ใด เมื่อไร
-- เก็บ HN ไม่เก็บเลขบัตรประชาชน · status 0 = เริ่มคำขอแล้วแต่ยังไม่จบ (ระบบเขียนแถวก่อนอ่านข้อมูลผู้ป่วย
-- ถ้าเขียนไม่ได้จะไม่ตอบข้อมูล) · client NULL = API key ไม่ผ่าน (401/403)
-- ตารางนี้ไม่ลบข้อมูลเอง ถ้าต้องการกำหนดอายุเก็บ ให้ลบตาม created_at ตามนโยบายของโรงพยาบาล
CREATE TABLE IF NOT EXISTS checkup_api_log (
  log_id     BIGINT AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME     NOT NULL,
  client     VARCHAR(40)  NULL,
  ip         VARCHAR(45)  NOT NULL,
  method     VARCHAR(8)   NOT NULL,
  path       VARCHAR(100) NOT NULL,
  status     SMALLINT     NOT NULL DEFAULT 0,
  error_code VARCHAR(40)  NULL,
  hn         VARCHAR(20)  NULL,
  booking_id INT          NULL,
  KEY idx_api_log_time (created_at),
  KEY idx_api_log_hn (hn)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
