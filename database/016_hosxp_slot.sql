-- CheckUP: Slot นัดอยู่ที่ตารางคิวของ HOSxP (opd_queue_schedule / opd_qs_slot / opd_qs_slot_summary)
-- (21/12/2569 ผู้ใช้เลือก "HOSxP อย่างเดียว" ตู้จองคิวทุกประเภท) (ตาราง checkup_slot เดิมตัดออกจากระบบแล้ว 23/12/2569)
-- เขียน HOSxP ได้เฉพาะฐานใน hosxp_direct.write_test_databases · รันซ้ำได้ (MariaDB 10.0.2+)

-- คิวใน HOSxP ที่ใบนัดของตู้จองไว้ (opd_qs_slot.ref_key = 'CKBK:<booking_id>') และฐานที่จอง
ALTER TABLE checkup_booking ADD COLUMN IF NOT EXISTS qs_slot_id BIGINT NULL;
ALTER TABLE checkup_booking ADD COLUMN IF NOT EXISTS qs_db VARCHAR(64) NULL;

-- ปิดรับจองจากตู้ (HOSxP ไม่มีช่องปิดรับ) slot_period = 'ALL' คือทั้งวัน
CREATE TABLE IF NOT EXISTS checkup_slot_closed (
  slot_date   DATE        NOT NULL,
  slot_period VARCHAR(11) NOT NULL,
  closed_by   VARCHAR(50) NULL,
  closed_at   TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (slot_date, slot_period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ทุกแถวที่แท็บ Slot นัดสร้าง/แก้ในตารางคิวของ HOSxP (ลบ/คืนค่าด้วยเลขที่จดไว้เท่านั้น)
-- action: INSERT (row_before ว่าง) / UPDATE (row_before = ค่าเดิมก่อนแก้)
CREATE TABLE IF NOT EXISTS checkup_hosxp_qs_write (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  db_name       VARCHAR(64)  NOT NULL,
  table_name    VARCHAR(40)  NOT NULL,
  pk            BIGINT       NOT NULL,
  pk_text       VARCHAR(30)  NULL,
  action        VARCHAR(10)  NOT NULL,
  schedule_date DATE         NULL,
  row_before    TEXT         NULL,
  created_by    VARCHAR(50)  NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at    DATETIME     NULL,
  deleted_by    VARCHAR(50)  NULL,
  KEY idx_qs_write_row (db_name, table_name, pk)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- แถวที่คีย์เป็นข้อความ (clinic.clinic ของการเปิด/ปิดจองคิวผ่านแอป use_app_qs_slot): pk = 0, pk_text = รหัส
ALTER TABLE checkup_hosxp_qs_write ADD COLUMN IF NOT EXISTS pk_text VARCHAR(30) NULL;
