-- Package ตรวจสุขภาพของ HOSxP (ckup_prog / ckup_prog_detail)
-- 1) ผูกกฎสิทธิ์กับรายการใน Package: checkup_rule.prog_detail_id = ckup_prog_detail.ckup_prog_detail_id
--    (package_id = ckup_prog.ckup_prog_id) เงื่อนไขสิทธิ์ยังอยู่ที่ checkup_rule ตามเดิม ไม่เขียนลงตาราง HOSxP
-- 2) บันทึกการแก้ Package ผ่านฐานตรง (ทำได้เฉพาะฐานใน hosxp_direct.write_test_databases)
-- ใช้ได้กับ MariaDB 10.0.2+ (ADD COLUMN IF NOT EXISTS) รันซ้ำได้

ALTER TABLE checkup_rule ADD COLUMN IF NOT EXISTS prog_detail_id INT NULL AFTER package_name;

CREATE TABLE IF NOT EXISTS checkup_hosxp_pkg_write (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  db_name      VARCHAR(64)  NOT NULL,         -- ฐานที่เขียนจริง (current_database)
  table_name   VARCHAR(40)  NOT NULL,         -- ckup_prog / ckup_prog_detail
  pk           BIGINT       NOT NULL,         -- ckup_prog_id / ckup_prog_detail_id
  action       VARCHAR(10)  NOT NULL,         -- insert / update / delete
  row_before   TEXT         NULL,             -- แถวเดิม (JSON) ใช้คืนค่าเองถ้าแก้ผิด
  row_after    TEXT         NULL,
  created_by   VARCHAR(50)  NOT NULL,
  created_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  KEY ix_pkg_write (db_name, table_name, pk)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
