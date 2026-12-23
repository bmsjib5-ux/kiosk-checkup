-- CheckUP: ยืนยันนัดตรวจสุขภาพจากหน้าเจ้าหน้าที่ (เลือกหลายคน / ทีละคน / ยิงบาร์โค้ด HN)
-- เขียนช่องยืนยันนัดของ oapp ใน HOSxP (oapp_confirm_type_id/datetime/method/note) เฉพาะฐานใน hosxp_direct.write_test_databases
-- จดค่าเดิมไว้ทุกครั้ง ยกเลิกการยืนยันคืนค่าเดิมด้วยเลขที่จด (และเฉพาะเมื่อ HOSxP ยังไม่ได้แก้ต่อ)
CREATE TABLE IF NOT EXISTS checkup_previsit_confirm (
  id                    INT AUTO_INCREMENT PRIMARY KEY,
  db_name               VARCHAR(64)  NOT NULL,
  ckup_pre_visit_id     BIGINT       NOT NULL,
  oapp_id               BIGINT       NOT NULL,
  hn                    VARCHAR(20)  NOT NULL,
  method                VARCHAR(10)  NOT NULL,  -- CLICK = กดในหน้าจอ · SCAN = ยิงบาร์โค้ด HN
  set_datetime          DATETIME     NOT NULL,  -- ค่า oapp_confirm_datetime ที่เขียน (ใช้เช็กก่อนคืนค่า)
  prev_confirm_type_id  INT          NULL,
  prev_confirm_datetime DATETIME     NULL,
  prev_confirm_method   VARCHAR(15)  NULL,
  prev_confirm_note     VARCHAR(150) NULL,
  created_by            VARCHAR(50)  NULL,
  created_at            TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  undone_at             DATETIME     NULL,
  undone_by             VARCHAR(50)  NULL,
  KEY idx_previsit_confirm_pv (db_name, ckup_pre_visit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
