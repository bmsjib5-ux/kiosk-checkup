-- CheckUP: กลุ่มสิทธิ์ สปสช. (class_id ใน service_list เช่น AC / GNP / MDA / SSS) เป็นตัวเลือกเงื่อนไขสิทธิ์ใน Package
-- checkup_nhso_class : รายชื่อกลุ่ม เติมอัตโนมัติตอนนำเข้า JSON ผลเช็กสิทธิ์ และเจ้าหน้าที่เพิ่ม/แก้ชื่อเองได้ (source = manual)
-- nhso_class_id      : เงื่อนไขของกฎ (รายการ / ทั้ง Package) ว่าง = ไม่จำกัดกลุ่ม
--                      มีค่า = ผล สปสช. ต้องมีบริการในกลุ่มนี้ (เช็ก สปสช. ไม่ได้ = ใช้กฎ HOSxP ต่อ)
-- ใช้ได้กับ MariaDB 10.0.2+ (ADD COLUMN IF NOT EXISTS) รันซ้ำได้ ต้องรันหลัง 009

CREATE TABLE IF NOT EXISTS checkup_nhso_class (
  class_id    VARCHAR(10)  NOT NULL PRIMARY KEY,
  class_name  VARCHAR(200) NOT NULL,
  note        VARCHAR(250) NULL,
  active      TINYINT(1)   NOT NULL DEFAULT 1,
  source      VARCHAR(10)  NOT NULL DEFAULT 'manual',  -- import = มาจากไฟล์ (นำเข้าใหม่อัปเดตชื่อ) / manual = เจ้าหน้าที่ตั้งเอง
  updated_by  VARCHAR(50)  NULL,
  updated_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- รหัสบริการเดียวอยู่ได้หลายกลุ่ม (เช่น BK356 เป็น AC สำหรับคนหนึ่ง และ AB สำหรับอีกคน) จึงเก็บคู่ รหัสบริการ-กลุ่ม แยก
CREATE TABLE IF NOT EXISTS checkup_nhso_service_class (
  service_id  VARCHAR(20) NOT NULL,
  class_id    VARCHAR(10) NOT NULL,
  first_seen  DATETIME    NOT NULL,
  last_seen   DATETIME    NOT NULL,
  PRIMARY KEY (service_id, class_id),
  KEY idx_nhso_sc_class (class_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT IGNORE INTO checkup_nhso_service_class (service_id, class_id, first_seen, last_seen)
  SELECT service_id, UPPER(class_id), first_seen, last_seen FROM checkup_nhso_service WHERE class_id IS NOT NULL AND class_id <> '';

INSERT IGNORE INTO checkup_nhso_class (class_id, class_name, source, updated_by)
  SELECT class_id, COALESCE(MIN(class_name), class_id), 'import', 'setup'
    FROM checkup_nhso_service WHERE class_id IS NOT NULL AND class_id <> '' GROUP BY class_id;

ALTER TABLE checkup_rule ADD COLUMN IF NOT EXISTS nhso_class_id VARCHAR(10) NULL AFTER right_group;
ALTER TABLE checkup_pkg_rule ADD COLUMN IF NOT EXISTS nhso_class_id VARCHAR(10) NULL AFTER right_group;
