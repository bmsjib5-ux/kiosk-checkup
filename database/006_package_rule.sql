-- เงื่อนไขสิทธิ์ระดับ Package (ค่าตั้งต้นของทุกรายการใน Package)
-- รายการใน Package (ckup_prog_detail ที่เป็น Lab / Lab Group) ที่ไม่มีเงื่อนไขของตัวเองใน checkup_rule (active = 1)
-- ใช้เงื่อนไขของ Package นี้แทน · รายการที่ตั้งเงื่อนไขเองแล้วใช้ของตัวเอง (แก้ทับ)
-- ฟังก์ชันคำนวณสิทธิ์ตัวเดียว (Rules::forEligibility -> Eligibility) ใช้ทั้งตู้และรายงานเคลม
-- 1 Package มีได้หลายแถว (เช่น แยกกลุ่มสิทธิ์ หรือช่วงอายุ) รันซ้ำได้

CREATE TABLE IF NOT EXISTS checkup_pkg_rule (
  pkg_rule_id    INT AUTO_INCREMENT PRIMARY KEY,
  package_id     INT NOT NULL,                 -- ckup_prog.ckup_prog_id ใน HOSxP
  package_name   VARCHAR(200) NOT NULL,
  right_group    VARCHAR(10)  NOT NULL DEFAULT 'ALL',
  sex            CHAR(1)      NULL,            -- 1=ชาย 2=หญิง NULL=ทุกเพศ
  age_min        TINYINT      NOT NULL,
  age_max        TINYINT      NULL,
  interval_month SMALLINT     NOT NULL,
  need_fasting   TINYINT(1)   NOT NULL DEFAULT 0,
  prep_note      VARCHAR(200) NULL,
  claim_code     VARCHAR(30)  NULL,            -- NULL = ไม่แสดงที่ตู้
  active         TINYINT(1)   NOT NULL DEFAULT 1,
  effective_from DATE         NOT NULL,
  effective_to   DATE         NULL,
  updated_by     VARCHAR(50)  NULL,
  updated_at     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_pkg_rule (package_id, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
