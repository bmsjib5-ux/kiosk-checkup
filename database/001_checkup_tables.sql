-- CheckUP: ตารางเสริมสำหรับ Kiosk ตรวจสุขภาพ (MySQL / MariaDB 10.0+)
-- ต้องเป็น InnoDB (transaction / FOR UPDATE) เพราะ server HOSxP หลายแห่งตั้ง default เป็น MyISAM
-- เขียนให้รันได้บน MariaDB 10.0: ไม่ใช้ชนิด JSON (เก็บเป็น TEXT) และ CHECK ไม่ถูกบังคับในรุ่นเก่า (กันด้วย WHERE booked < capacity ในโค้ด)
-- ไม่แก้ตารางหลักของ HOSxP ทุกตารางขึ้นต้นด้วย checkup_

-- กฎสิทธิ์: 1 แถว = lab 1 รายการใน Package ต่อ 1 กลุ่มสิทธิ์
CREATE TABLE IF NOT EXISTS checkup_rule (
  rule_id        INT AUTO_INCREMENT PRIMARY KEY,
  package_id     INT NOT NULL,                 -- อ้างถึง Package ใน HOSxP
  package_name   VARCHAR(200) NOT NULL,
  item_code      VARCHAR(20)  NOT NULL,        -- lab code ใน HOSxP
  item_name      VARCHAR(200) NOT NULL,
  right_group    VARCHAR(10)  NOT NULL DEFAULT 'ALL',  -- UC / SSS / OFC / ALL
  sex            CHAR(1)      NULL,            -- 1=ชาย 2=หญิง NULL=ทุกเพศ
  age_min        TINYINT      NOT NULL,
  age_max        TINYINT      NULL,            -- NULL = ไม่จำกัด
  interval_month SMALLINT     NOT NULL,        -- 12 = ปีละครั้ง
  need_fasting   TINYINT(1)   NOT NULL DEFAULT 0,
  prep_note      VARCHAR(200) NULL,            -- คำแนะนำเตรียมตัว แสดงที่ตู้
  claim_code     VARCHAR(30)  NULL,            -- NULL = ยังไม่ผูก -> ไม่แสดงที่ตู้
  active         TINYINT(1)   NOT NULL DEFAULT 1,
  effective_from DATE         NOT NULL,
  effective_to   DATE         NULL,
  updated_by     VARCHAR(50)  NULL,
  updated_at     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_rule_lookup (active, right_group, item_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- การจองจากตู้ (เก็บรายการที่เลือก แล้วค่อยบันทึกนัดลงตารางนัดของ HOSxP)
CREATE TABLE IF NOT EXISTS checkup_booking (
  booking_id   INT AUTO_INCREMENT PRIMARY KEY,
  hn           VARCHAR(9)  NOT NULL,
  slot_date    DATE        NOT NULL,
  slot_period  VARCHAR(11) NOT NULL,
  right_group  VARCHAR(10) NOT NULL,
  items        TEXT        NOT NULL,           -- JSON: [{"rule_id":1,"item_code":"FBS","free":true}, ...]
  oapp_id      INT         NULL,               -- id นัดใน HOSxP หลังบันทึกสำเร็จ
  status       VARCHAR(10) NOT NULL DEFAULT 'BOOKED',  -- BOOKED / CANCELLED / VISITED
  created_at   TIMESTAMP   DEFAULT CURRENT_TIMESTAMP,
  KEY idx_booking_hn (hn, slot_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- กฎสิทธิ์จริงให้งานประกันกรอกที่หน้าจอเจ้าหน้าที่ (แท็บกฎสิทธิ์) ตามประกาศ สปสช./สปส. ปีงบปัจจุบัน
-- กฎตัวอย่างสำหรับเครื่องพัฒนาอยู่ที่ database/dev/901_seed.sql (ไม่ใส่ที่นี่ เพราะรหัสเคลมตัวอย่างจะถูกนับว่าผูกแล้ว)
