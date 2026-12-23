-- CheckUP: เปิด visit อัตโนมัติตามเวลานัด (ขั้นที่ 1: visit + ใบ Lab ตามสิทธิ์)
-- จดทุก visit ที่ระบบเปิดใน HOSxP (เฉพาะฐานใน hosxp_direct.write_test_databases) พร้อมเลขทุกแถวที่สร้าง
-- ยกเลิก visit ลบด้วยเลขที่จดไว้เท่านั้น · status: OPENED / SKIPPED / FAILED / UNDONE (เจ้าหน้าที่กด) / NO_SHOW (ยกเลิกเองตอนจบวัน)
CREATE TABLE IF NOT EXISTS checkup_visit_open (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  db_name           VARCHAR(64)  NOT NULL,
  ckup_pre_visit_id BIGINT       NOT NULL,
  write_id          INT          NULL,      -- id ของ checkup_hosxp_visit_write (นัดที่ส่งจากตู้)
  oapp_id           BIGINT       NULL,
  hn                VARCHAR(20)  NOT NULL,
  appt_date         DATE         NOT NULL,
  vn                VARCHAR(13)  NULL,
  ckup_ovst_id      BIGINT       NULL,
  lab_order_numbers VARCHAR(250) NULL,      -- เลข lab_head ที่สร้าง คั่นด้วย ,
  oqueue            INT          NULL,
  status            VARCHAR(10)  NOT NULL,
  reason            VARCHAR(250) NULL,
  attempts          INT          NOT NULL DEFAULT 0,
  pttype            VARCHAR(10)  NULL,
  lab_items         INT          NULL,
  created_by        VARCHAR(50)  NULL,
  created_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME     NULL,
  undone_at         DATETIME     NULL,
  undone_by         VARCHAR(50)  NULL,
  KEY idx_visit_open_pv (db_name, ckup_pre_visit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- รอบล่าสุดของงานตั้งเวลา (หน้าจอแสดง "รอบล่าสุด HH:MM" เกิน 15 นาทีขึ้นสีแดง)
CREATE TABLE IF NOT EXISTS checkup_job_run (
  job         VARCHAR(40) NOT NULL PRIMARY KEY,
  last_run_at DATETIME    NULL,
  last_result TEXT        NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
