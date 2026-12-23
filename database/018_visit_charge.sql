-- เปิด visit ลงรายการสั่ง Lab (lab_order_service) และค่าใช้จ่าย (opitemrece) ด้วย: จดเลขทุกแถวไว้ลบคืนตอนยกเลิก visit
ALTER TABLE checkup_visit_open ADD COLUMN IF NOT EXISTS lab_service_ids TEXT NULL;
ALTER TABLE checkup_visit_open ADD COLUMN IF NOT EXISTS charge_guids TEXT NULL;
