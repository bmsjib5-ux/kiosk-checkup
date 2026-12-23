-- CheckUP: ตู้ภายนอกส่งนัดเข้า HOSxP ด้วย JSON โดยไม่ผ่านใบนัดของระบบตู้ (REST POST /api/v1/appointments, v1.7.0)
-- จดในตารางเดียวกับทาง booking: booking_id ว่างได้ แยกด้วย source
-- source    : BOOKING = ส่งจากใบนัดของระบบตู้ (เดิม) / REST_DIRECT = ตู้ภายนอกส่งรายการเอง
-- client    : ชื่อเครื่องจาก rest_api.clients (REST_DIRECT เท่านั้น)
-- ref       : เลขอ้างอิงของตู้ภายนอก ใช้กันส่งซ้ำ
-- appt_date : วันนัด (ทั้งสองทาง)
-- ใช้ได้กับ MariaDB 10.0.2+ (ADD COLUMN IF NOT EXISTS) รันซ้ำได้
ALTER TABLE checkup_hosxp_visit_write MODIFY booking_id INT NULL;
ALTER TABLE checkup_hosxp_visit_write ADD COLUMN IF NOT EXISTS source VARCHAR(12) NOT NULL DEFAULT 'BOOKING' AFTER booking_id;
ALTER TABLE checkup_hosxp_visit_write ADD COLUMN IF NOT EXISTS client VARCHAR(50) NULL AFTER source;
ALTER TABLE checkup_hosxp_visit_write ADD COLUMN IF NOT EXISTS ref VARCHAR(64) NULL AFTER client;
ALTER TABLE checkup_hosxp_visit_write ADD COLUMN IF NOT EXISTS appt_date DATE NULL AFTER ref;
