-- CheckUP: เก็บ JSON ของคำขอและคำตอบใน audit log ของ REST API v1 (เจ้าหน้าที่คลิกแถวในแท็บการเชื่อมต่อเพื่อดู)
-- เลขบัตรประชาชนถูกปิดก่อนบันทึกทุกครั้ง (ช่อง cid และตัวเลข 13 หลัก) · เก็บไม่เกิน 60,000 ตัวอักษรต่อช่อง
-- รันซ้ำได้
ALTER TABLE checkup_api_log ADD COLUMN IF NOT EXISTS request_json MEDIUMTEXT NULL AFTER booking_id;
ALTER TABLE checkup_api_log ADD COLUMN IF NOT EXISTS response_json MEDIUMTEXT NULL AFTER request_json;
