-- CheckUP: รหัสบริการจากผลเช็กสิทธิ์ สปสช. (service_list: service_id เช่น PP334) และการจับคู่กับรายการ HOSxP
-- รายการรหัสบริการนำเข้าจากหน้าเจ้าหน้าที่ (วาง/อัปโหลด JSON ผลเช็กสิทธิ์) ระบบเก็บเฉพาะ service_list
-- ไม่เก็บเลขบัตร ชื่อ วันเกิด หรือข้อมูลสิทธิ์รายบุคคล
CREATE TABLE IF NOT EXISTS checkup_nhso_service (
  service_id   VARCHAR(20)  NOT NULL PRIMARY KEY,
  service_name VARCHAR(500) NOT NULL,
  class_id     VARCHAR(10)  NULL,               -- AC / GNP / MDA / SSS ...
  class_name   VARCHAR(200) NULL,
  target_group VARCHAR(100) NULL,               -- package_target_group
  package_type VARCHAR(50)  NULL,
  service_type VARCHAR(50)  NULL,
  ignored      TINYINT(1)   NOT NULL DEFAULT 0, -- 1 = ไม่เกี่ยวกับตู้ (วัคซีน เยี่ยมบ้าน ฯลฯ) ไม่ต้อง map
  first_seen   DATETIME     NOT NULL,
  last_seen    DATETIME     NOT NULL,
  updated_by   VARCHAR(50)  NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- 1 รหัสบริการ -> หลายรายการ HOSxP · item_type ตรงกับ ckup_prog_detail_type:
-- 1 = ค่าบริการ (nondrugitems.icode) · 2 = Lab (lab_items.lab_items_code) · 3 = Lab Group (lab_items_sub_group.lab_items_sub_group_code) · 4 = X-Ray (xray_items.xray_items_code)
CREATE TABLE IF NOT EXISTS checkup_nhso_service_map (
  service_id  VARCHAR(20)  NOT NULL,
  item_type   TINYINT      NOT NULL,
  item_code   INT          NOT NULL,
  item_name   VARCHAR(200) NOT NULL,              -- ชื่อ ณ ตอนจับคู่ (แสดงผล)
  updated_by  VARCHAR(50)  NULL,
  updated_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (service_id, item_type, item_code),
  KEY idx_nhso_map_item (item_type, item_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
