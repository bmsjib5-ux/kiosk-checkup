-- CheckUP: บันทึกการส่งใบนัดจากตู้เข้า HOSxP (oapp + ckup_pre_visit + ckup_pre_lab_head/order/order_service)
-- ผ่าน REST POST /api/v1/bookings/{id}/hosxp เขียนได้เฉพาะฐานใน hosxp_direct.write_test_databases
-- จดเลขทุกแถวที่เขียนไว้ ลบคืนได้ด้วยเลขที่จดเท่านั้น (ไม่ลบด้วยช่วงวันที่)
CREATE TABLE IF NOT EXISTS checkup_hosxp_visit_write (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  booking_id        INT          NOT NULL,
  db_name           VARCHAR(64)  NOT NULL,
  hn                VARCHAR(20)  NOT NULL,
  oapp_id           BIGINT       NOT NULL,
  ckup_pre_visit_id BIGINT       NOT NULL,
  lab_order_numbers VARCHAR(250) NULL,      -- ckup_pre_lab_order_number คั่นด้วย ,
  service_ids       TEXT         NULL,      -- ckup_pre_lab_order_service_id คั่นด้วย ,
  created_by        VARCHAR(50)  NULL,
  created_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  deleted_at        DATETIME     NULL,
  deleted_by        VARCHAR(50)  NULL,
  KEY idx_visit_write_booking (booking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
