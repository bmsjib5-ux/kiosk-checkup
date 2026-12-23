-- CheckUP: ตารางเสริมสำหรับระบบตู้ใช้งานจริง (MariaDB 10.0+)
-- ไม่แก้ตารางหลักของ HOSxP ทุกตารางขึ้นต้นด้วย checkup_

-- ผูกรายการตรวจของกฎ (checkup_rule.item_code) กับ lab ใน HOSxP (lab_items.lab_items_code)
-- 1 รายการตรวจผูกได้หลาย lab เช่น ไขมัน = Cholesterol + HDL
-- รายการที่ยังไม่ผูก lab ใดเลย จะไม่แสดงที่ตู้
CREATE TABLE IF NOT EXISTS checkup_rule_lab (
  item_code      VARCHAR(20) NOT NULL,
  lab_items_code INT         NOT NULL,
  updated_by     VARCHAR(50) NULL,
  updated_at     TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (item_code, lab_items_code),
  KEY idx_rule_lab_code (lab_items_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- รายการเสริมที่ชำระเงินเอง แสดงที่ตู้
CREATE TABLE IF NOT EXISTS checkup_extra (
  item_code  VARCHAR(20)   NOT NULL PRIMARY KEY,
  item_name  VARCHAR(200)  NOT NULL,
  price      DECIMAL(10,2) NOT NULL,
  active     TINYINT(1)    NOT NULL DEFAULT 1,
  sort_order SMALLINT      NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ค่าตั้งระบบ
--   hospital_name        ชื่อโรงพยาบาล (หัวจอตู้ / ใบนัด)
--   location             จุดตรวจสุขภาพ (ใบนัด)
--   checkup_departments  รหัสแผนก (ovst.main_dep) ของ visit ตรวจสุขภาพตามสิทธิ์ คั่นด้วยจุลภาค
--                        ใช้นับรอบตรวจ ถ้าว่าง ตู้จะไม่ทำงาน (กันตัดสินสิทธิ์ผิด)
--   history_check           1 = เช็กผล Lab ใน HOSxP ทุกแผนก (ทั่วไป: ปีงบเดียวกันไม่ฟรีซ้ำ)
--   history_special_months  ผู้ป่วยคลินิกพิเศษ: ไม่ฟรีซ้ำภายในกี่เดือน
--   history_clinics         รหัสคลินิกพิเศษ คั่นด้วยจุลภาค ว่าง = ทุกคลินิกที่ clinic.chronic = 'Y'
--   slot_prefix:<doctor_code>  อักษรนำเลขคิวที่ตั้งจากแท็บ Slot นัด (มีเมื่อเจ้าหน้าที่ตั้ง)
CREATE TABLE IF NOT EXISTS checkup_setting (
  k VARCHAR(50)  NOT NULL PRIMARY KEY,
  v VARCHAR(500) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT IGNORE INTO checkup_setting (k, v) VALUES
 ('hospital_name', '[ชื่อโรงพยาบาล]'),
 ('location', '[จุดตรวจสุขภาพ อาคาร/ชั้น]'),
 ('checkup_departments', ''),
 ('history_check', '1'),
 ('history_special_months', '3'),
 ('history_clinics', '');

-- แปลงสิทธิ์ HOSxP (pttype.hipdata_code) เป็นกลุ่มสิทธิ์ของกฎ
-- แปลงไม่ได้ = OTHER (เห็นเฉพาะกฎ ALL)
CREATE TABLE IF NOT EXISTS checkup_right_map (
  hipdata_code VARCHAR(6)   NOT NULL PRIMARY KEY,
  right_group  VARCHAR(10)  NOT NULL,
  right_name   VARCHAR(200) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT IGNORE INTO checkup_right_map (hipdata_code, right_group, right_name) VALUES
 ('UCS', 'UC',  'หลักประกันสุขภาพแห่งชาติ (บัตรทอง)'),
 ('WEL', 'UC',  'หลักประกันสุขภาพแห่งชาติ (บัตรทอง)'),
 ('SSS', 'SSS', 'ประกันสังคม'),
 ('OFC', 'OFC', 'ข้าราชการ'),
 ('LGO', 'OFC', 'ข้าราชการส่วนท้องถิ่น');

-- บัญชีเจ้าหน้าที่ (หน้าจอตั้งกฎ / Slot / ตรวจเคลม)
CREATE TABLE IF NOT EXISTS checkup_staff (
  staff_id      INT AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(50)  NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  display_name  VARCHAR(100) NOT NULL,
  active        TINYINT(1)   NOT NULL DEFAULT 1,
  UNIQUE KEY uq_staff_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
