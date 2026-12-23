-- ข้อมูลสมมติสำหรับเครื่องพัฒนา (ไม่ใช่ผู้ป่วยจริง เลขบัตรขึ้นต้น 11000000000 ผ่าน checksum แต่ไม่มีอยู่จริง)
-- วันที่อ้างอิงการสาธิต: 2026-12-16 (ตั้งใน api/config.php -> demo_today)
-- Slot นัดและการจองตัวอย่างสร้างโดย tools/setup_db.php (อิงวันที่วันนี้)

-- ---------- ค่าตั้ง ----------
UPDATE checkup_setting SET v = 'โรงพยาบาลตัวอย่าง (ข้อมูลทดสอบ)' WHERE k = 'hospital_name';
UPDATE checkup_setting SET v = 'จุดตรวจสุขภาพ อาคารผู้ป่วยนอก ชั้น 1' WHERE k = 'location';
UPDATE checkup_setting SET v = 'CHK' WHERE k = 'checkup_departments';

-- ---------- กฎตัวอย่าง (rule_id 1-7) ค่าตัวอย่าง ต้องยืนยันกับประกาศ สปสช./สปส. ปีงบปัจจุบัน
INSERT INTO checkup_rule
 (package_id, package_name, prog_detail_id, item_code, item_name, right_group, sex, age_min, age_max, interval_month, need_fasting, prep_note, claim_code, effective_from)
VALUES
 (1, 'PKG01 ตรวจสุขภาพ 35–59 ปี (บัตรทอง)', 11, 'FBS', 'ระดับน้ำตาลในเลือด (FBS)', 'UC', NULL, 35, 59, 36, 1, 'งดน้ำงดอาหาร 8 ชั่วโมง', '[รหัส]', '2026-10-01'),
 (1, 'PKG01 ตรวจสุขภาพ 35–59 ปี (บัตรทอง)', 12, 'LIPID', 'ไขมันในเลือด (Cholesterol, HDL)', 'UC', NULL, 35, 59, 60, 0, NULL, '[รหัส]', '2026-10-01'),
 (1, 'PKG01 ตรวจสุขภาพ 35–59 ปี (บัตรทอง)', 13, 'CBC', 'ความสมบูรณ์ของเม็ดเลือด (CBC)', 'UC', NULL, 35, 59, 12, 0, NULL, '[รหัส]', '2026-10-01'),
 (1, 'PKG01 ตรวจสุขภาพ 35–59 ปี (บัตรทอง)', 14, 'CR', 'การทำงานของไต (Creatinine, eGFR)', 'UC', NULL, 35, 59, 12, 0, NULL, NULL, '2026-10-01'),
 (2, 'PKG02 คัดกรองมะเร็งลำไส้', 21, 'FIT', 'คัดกรองมะเร็งลำไส้ (FIT test)', 'ALL', NULL, 50, 70, 24, 0, 'รับชุดเก็บอุจจาระกลับไปทำที่บ้าน', '[รหัส]', '2026-10-01'),
 (3, 'PKG03 ตรวจสุขภาพประกันสังคม 35+', 31, 'FBS', 'ระดับน้ำตาลในเลือด (FBS)', 'SSS', NULL, 35, NULL, 12, 1, 'งดน้ำงดอาหาร 8 ชั่วโมง', '[รหัส]', '2026-10-01'),
 (3, 'PKG03 ตรวจสุขภาพประกันสังคม 35+', 32, 'CBC', 'ความสมบูรณ์ของเม็ดเลือด (CBC)', 'SSS', NULL, 35, NULL, 12, 0, NULL, '[รหัส]', '2026-10-01');

-- กฎเพิ่มเติม: FBS บัตรทองอายุ 60 ปีขึ้นไป ปีละครั้ง (สาธิตกฎหลายช่วงอายุของรายการเดียวกัน)
INSERT INTO checkup_rule
 (package_id, package_name, prog_detail_id, item_code, item_name, right_group, sex, age_min, age_max, interval_month, need_fasting, prep_note, claim_code, effective_from)
VALUES
 (4, 'PKG04 ตรวจสุขภาพ 60 ปีขึ้นไป (บัตรทอง)', 41, 'FBS', 'ระดับน้ำตาลในเลือด (FBS)', 'UC', NULL, 60, NULL, 12, 1, 'งดน้ำงดอาหาร 8 ชั่วโมง', '[รหัส]', '2026-10-01');

-- ---------- lab ใน HOSxP + การผูกกับรายการตรวจ ----------
INSERT INTO lab_items (lab_items_code, lab_items_name, lab_items_sub_group_code, service_price) VALUES
 (101, 'Glucose (FBS)', NULL, 40), (102, 'Cholesterol', 10, 60), (103, 'HDL-Cholesterol', 10, 80), (104, 'CBC', NULL, 90),
 (105, 'Creatinine', NULL, 50), (106, 'FIT test', NULL, 60), (107, 'HbA1c', NULL, 150), (108, 'Uric acid', NULL, 60);

UPDATE lab_items SET lab_items_normal_value = '70 - 100', lab_items_group = 2 WHERE lab_items_code = 101;
UPDATE lab_items SET lab_items_normal_value = '< 200', lab_items_group = 2 WHERE lab_items_code = 102;

INSERT INTO lab_items_sub_group (lab_items_sub_group_code, lab_items_sub_group_name, group_price) VALUES
 (10, 'Lipid profile (Cholesterol, HDL)', 140);

INSERT INTO xray_items (xray_items_code, xray_items_name, service_price) VALUES
 (1, 'Chest PA (CXR)', 170);

-- ---------- Package ใน HOSxP (ckup_prog) ตรงกับกฎตัวอย่างด้านบน ----------
INSERT INTO ckup_prog_detail_type (ckup_prog_detail_type_id, ckup_prog_detail_type_name) VALUES
 (1, 'ค่าบริการ'), (2, 'Lab'), (3, 'Lab Group'), (4, 'X-Ray');

INSERT INTO ckup_prog (ckup_prog_id, ckup_prog_name, ckup_prog_price, ckup_prog_date, ckup_prog_year, ckup_prog_active) VALUES
 (1, 'PKG01 ตรวจสุขภาพ 35–59 ปี (บัตรทอง)', 0, '2026-10-01', '2570', 'Y'),
 (2, 'PKG02 คัดกรองมะเร็งลำไส้', 0, '2026-10-01', '2570', 'Y'),
 (3, 'PKG03 ตรวจสุขภาพประกันสังคม 35+', 0, '2026-10-01', '2570', 'Y'),
 (4, 'PKG04 ตรวจสุขภาพ 60 ปีขึ้นไป (บัตรทอง)', 0, '2026-10-01', '2570', 'Y');

-- รายการ 33 (CXR) ยังไม่มีเงื่อนไขสิทธิ์ ใช้สาธิต "ยังไม่ตั้งเงื่อนไข"
-- รายการ 15 (Uric acid) ยังไม่มีเงื่อนไขของตัวเอง ใช้สาธิตเงื่อนไขระดับ Package (checkup_pkg_rule)
INSERT INTO ckup_prog_detail (ckup_prog_detail_id, ckup_prog_id, ckup_prog_detail_type_id, ckup_prog_detail_items_code, ckup_prog_detail_qty, ckup_prog_detail_price, ckup_prog_detail_unit) VALUES
 (11, 1, 2, 101, 1, 40, 'test'), (12, 1, 3, 10, 1, 140, 'test'), (13, 1, 2, 104, 1, 90, 'test'), (14, 1, 2, 105, 1, 50, 'test'), (15, 1, 2, 108, 1, 60, 'test'),
 (21, 2, 2, 106, 1, 60, 'test'),
 (31, 3, 2, 101, 1, 40, 'test'), (32, 3, 2, 104, 1, 90, 'test'), (33, 3, 4, 1, 1, 170, 'ครั้ง'),
 (41, 4, 2, 101, 1, 40, 'test');

-- จุดบริการ (ตัวอย่างตามหน้าจอ HOSxP) · รายการ 15 (Uric acid) ไม่ระบุจุดบริการ ใช้สาธิตรายการที่เพิ่มนอกแคตตาล็อก
INSERT INTO ckup_service (ckup_service_id, ckup_service_name, ckup_service_active, staff) VALUES
 (1, 'Chemistry', 'Y', 'demo'), (2, 'Hematology', 'Y', 'demo'), (3, 'Microscopy', 'Y', 'demo'), (4, 'X-Ray', 'Y', 'demo'), (5, 'ยกเลิกแล้ว', 'N', 'demo');
INSERT INTO ckup_service_detail (ckup_service_detail_id, nondrug_icode, ckup_service_id, ckup_prog_detail_type_id, ckup_service_items_code) VALUES
 (1, NULL, 1, 2, 101), (2, NULL, 1, 3, 10), (3, NULL, 1, 2, 105), (4, NULL, 1, 2, 107), (5, NULL, 1, 2, 108),
 (6, NULL, 2, 2, 104), (7, NULL, 3, 2, 106), (8, NULL, 4, 4, 1);
INSERT INTO ckup_room_service (ckup_room_service_id, ckup_service_id, depcode) VALUES
 (1, 1, 'CHK'), (2, 2, 'CHK'), (3, 3, 'CHK'), (4, 4, 'CHK');
INSERT INTO ckup_prog_service (ckup_prog_service_id, ckup_service_id, ckup_prog_id, ckup_mobile_link) VALUES
 (1, 1, 1, 'Y'), (2, 2, 1, 'Y'), (3, 3, 2, 'N'), (4, 1, 3, 'Y'), (5, 2, 3, 'Y'), (6, 4, 3, 'N'), (7, 1, 4, 'Y');
UPDATE ckup_prog_detail SET ckup_service_id = 1 WHERE ckup_prog_detail_id IN (11, 12, 14, 31, 41);
UPDATE ckup_prog_detail SET ckup_service_id = 2 WHERE ckup_prog_detail_id IN (13, 32);
UPDATE ckup_prog_detail SET ckup_service_id = 3 WHERE ckup_prog_detail_id = 21;
UPDATE ckup_prog_detail SET ckup_service_id = 4 WHERE ckup_prog_detail_id = 33;
UPDATE ckup_prog SET ckup_split_lab_form = 'Y', ckup_split_lab_option = 'SEV', ckup_split_detail = 'Y', ckup_check_order = 'Y', ckup_receive_charge = 'N' WHERE ckup_prog_id = 1;
UPDATE ckup_prog SET ckup_prog_use_sex = 'Y', ckup_prog_sex_id = '2' WHERE ckup_prog_id = 2;
INSERT INTO paidst (paidst, name) VALUES ('01', 'ชำระเองเบิกได้'), ('02', 'ลูกหนี้สิทธิ'), ('03', 'ชำระเองเบิกไม่ได้');
INSERT INTO ckup_ovst (ckup_ovst_id, vn, patient_hn, vstdate, ckup_prog_id) VALUES
 (1, '690301080001', '0060034', '2026-03-01', 3), (2, '691201080001', '0060034', '2026-12-01', 3);

INSERT INTO checkup_rule_lab (item_code, lab_items_code) VALUES
 ('FBS', 101), ('LIPID', 102), ('LIPID', 103), ('CBC', 104), ('CR', 105), ('FIT', 106);

INSERT INTO checkup_extra (item_code, item_name, price, sort_order) VALUES
 ('HBA1C', 'น้ำตาลสะสม (HbA1c)', 150.00, 1),
 ('URIC',  'กรดยูริก (Uric acid)', 60.00, 2);

-- ---------- สิทธิ์ ----------
INSERT INTO pttype (pttype, name, isuse, hipdata_code) VALUES
 ('10', 'บัตรทอง (UC)', 'Y', 'UCS'),
 ('20', 'ประกันสังคม', 'Y', 'SSS'),
 ('30', 'ข้าราชการ', 'Y', 'OFC'),
 ('90', 'ชำระเงินเอง', 'Y', NULL);

-- ---------- ผู้ป่วยสมมติ ----------
-- 1 UC 52 ปี: LIPID ยังไม่ครบรอบ, FBS เคยเจาะที่คลินิกเบาหวาน (ไม่นับ) -> FBS ฟรี
-- 2 UC 61 ปี: ได้ FBS (กฎ 60+), FIT ยังไม่ครบรอบ
-- 3 SSS 40 ปี: CBC ยังไม่ครบรอบ, FBS ฟรี
-- 4 UC 26 ปี: ไม่มีรายการฟรี
-- 5 UC 59 ปี (ครบ 60 วันที่ 10 ม.ค. 2570): จอง CBC หลังวันเกิด -> ITEM_NOT_ELIGIBLE
-- 6 SSS 56 ปี: มีนัดอยู่แล้ว (สร้างโดย setup_db.php)
-- 7 UC 46 ปี: ใช้สาธิตรายงานเคลม
INSERT INTO patient (hn, cid, pname, fname, lname, birthday, sex, pttype, death) VALUES
 ('0012345', '1100000000016', 'นาย',    'สมชาย',   'ใจดี',     '1974-05-10', '1', '10', 'N'),
 ('0045821', '1100000000024', 'นาง',    'มาลี',     'ศรีสุข',   '1965-08-02', '2', '10', 'N'),
 ('0060034', '1100000000032', 'นาย',    'วิชัย',    'มั่นคง',   '1986-02-20', '1', '20', 'N'),
 ('0071122', '1100000000041', 'นางสาว', 'ปรียา',    'แก้วใส',   '2000-09-15', '2', '10', 'N'),
 ('0080456', '1100000000059', 'นาย',    'ประเสริฐ', 'ทองคำ',    '1967-01-10', '1', '10', 'N'),
 ('0090789', '1100000000067', 'นาง',    'บุญมี',    'พากเพียร', '1970-11-30', '2', '20', 'N'),
 ('0100001', '1100000000075', 'นาย',    'อนันต์',   'รุ่งเรือง', '1980-04-04', '1', '10', 'N');

-- ---------- visit + lab ----------
-- main_dep: CHK = ตรวจสุขภาพตามสิทธิ์, DM1 = คลินิกเบาหวาน
INSERT INTO ovst (vn, hn, vstdate, vsttime, pttype, main_dep) VALUES
 ('680301080001', '0012345', '2025-03-01', '08:10:00', '10', 'DM1'),
 ('690112080001', '0012345', '2026-01-12', '08:20:00', '10', 'CHK'),
 ('680610080001', '0045821', '2025-06-10', '09:00:00', '10', 'CHK'),
 ('690301080001', '0060034', '2026-03-01', '07:40:00', '20', 'CHK'),
 ('690210080001', '0100001', '2026-02-10', '08:00:00', '10', 'CHK'),
 ('691102080001', '0100001', '2026-11-02', '07:30:00', '10', 'CHK'),
 ('691020080001', '0071122', '2026-10-20', '08:45:00', '10', 'CHK'),
 ('691201080001', '0060034', '2026-12-01', '07:50:00', '20', 'CHK'),
 ('691115080001', '0080456', '2026-11-15', '08:30:00', '10', 'DM1');

INSERT INTO lab_head (lab_order_number, vn, hn, order_date, report_date, confirm_report, department) VALUES
 (5001, '680301080001', '0012345', '2025-03-01', '2025-03-01', 'Y', 'OPD'),
 (5002, '690112080001', '0012345', '2026-01-12', '2026-01-12', 'Y', 'OPD'),
 (5003, '680610080001', '0045821', '2025-06-10', '2025-06-10', 'Y', 'OPD'),
 (5004, '690301080001', '0060034', '2026-03-01', '2026-03-01', 'Y', 'OPD'),
 (5005, '690210080001', '0100001', '2026-02-10', '2026-02-10', 'Y', 'OPD'),
 (5006, '691102080001', '0100001', '2026-11-02', '2026-11-02', 'N', 'OPD'),
 (5007, '691020080001', '0071122', '2026-10-20', '2026-10-20', 'Y', 'OPD'),
 (5008, '691201080001', '0060034', '2026-12-01', '2026-12-01', 'Y', 'OPD'),
 (5009, '691115080001', '0080456', '2026-11-15', '2026-11-15', 'Y', 'OPD');

INSERT INTO lab_order (lab_order_number, lab_items_code, lab_order_result, confirm) VALUES
 (5001, 101, '132', 'Y'),
 (5002, 102, '210', 'Y'), (5002, 103, '48', 'Y'),
 (5003, 106, 'Negative', 'Y'),
 (5004, 104, 'ปกติ', 'Y'),
 (5005, 104, 'ปกติ', 'Y'),
 (5006, 101, '98', 'Y'), (5006, 104, 'ปกติ', 'Y'), (5006, 105, '0.9', 'Y'),
 (5006, 102, '190', 'Y'), (5006, 103, NULL, 'N'),
 (5007, 101, '88', 'Y'),
 (5008, 102, '175', 'Y'), (5008, 103, '52', 'Y'),
 (5009, 101, '140', 'Y');

INSERT INTO holiday (holiday_date, day_name) VALUES
 ('2026-12-31', 'วันสิ้นปี'),
 ('2027-01-01', 'วันขึ้นปีใหม่');

-- รหัสคลินิก/ห้องตรวจ/ผู้ใช้สมมติ สำหรับทดสอบบันทึกนัด
INSERT INTO clinic (clinic, name, active_status) VALUES
 ('045', 'ตรวจสุขภาพ (สมมติ)', 'Y'),
 ('001', 'อายุรกรรม (สมมติ)', 'Y');
INSERT INTO clinic (clinic, name, active_status, chronic) VALUES
 ('010', 'เบาหวาน (สมมติ)', 'Y', 'Y'),
 ('011', 'ความดันโลหิตสูง (สมมติ)', 'Y', 'Y');
INSERT INTO clinicmember (clinicmember_id, hn, clinic, regdate, dchdate, discharge, clinic_member_status_id) VALUES
 (1, '0080456', '010', '2024-01-10', NULL, NULL, NULL),
 (2, '0045821', '011', '2023-05-02', NULL, 'N', 3),
 (3, '0060034', '010', '2022-03-01', '2026-06-01', 'Y', 1),
 (4, '0090789', '011', '2022-03-01', NULL, NULL, 2),
 (5, '0012345', '045', '2022-03-01', NULL, 'N', 3);
-- ตารางคิวนัด (ช่วงเวลา/ประเภทคิวตาม hosxp4_test) ตารางรายวันสร้างโดย tools/setup_db.php
INSERT INTO opd_queue_slot (opd_queue_slot_id, opd_queue_slot_name, opd_queue_slot_start_time, opd_queue_slot_finish_time) VALUES
 (1, 'เวลา 08.00 - 08.59', '08:00:00', '08:59:59'),
 (2, 'เวลา 09.00 - 09.59', '09:00:00', '09:59:59'),
 (3, 'เวลา 10.00 - 10.59', '10:00:00', '10:59:59'),
 (18, 'เช้า 08.30-12.00', '08:30:00', '12:00:00'),
 (19, 'บ่าย 13.00-16.00', '13:00:00', '16:00:00');
INSERT INTO opd_queue_slot_type (opd_queue_slot_type_id, opd_queue_slot_type_name, time_minute, queue_priority_id) VALUES
 (1, 'ผู้ป่วย Walkin', 10, 3),
 (2, 'ผู้ป่วยนัดหมาย', 10, 2),
 (3, 'ผู้ป่วยนัด Online', 10, 1);
INSERT INTO kskdepartment (depcode, department, depcode_active) VALUES
 ('CHK', 'ห้องตรวจสุขภาพ (สมมติ)', 'Y');
INSERT INTO officer (officer_id, officer_login_name, officer_name, officer_doctor_code) VALUES
 (1, 'checkup', 'เจ้าหน้าที่ทดสอบ', '0001');
INSERT INTO oapp (oapp_id, hn, vn, vstdate, nextdate, clinic, oapp_status_id) VALUES
 (100, '0012345', '690112080001', '2026-01-12', '2026-01-20', '001', 2);

-- ---------- รหัสบริการ สปสช. กลุ่ม AC (จากไฟล์ตัวอย่างผลเช็กสิทธิ์) + การจับคู่กับรายการ HOSxP จำลอง ----------
-- BK356 อยู่ทั้งกลุ่ม AB และ AC · ใช้สาธิต GET /api/v1/nhso/packages?class_id=AC และ nhso_status = eligible ที่ตู้
-- กลุ่มสิทธิ์ตั้งต้นของจริง (019) ล้างก่อน ใช้ชุดตัวอย่างที่เทสต์อ้างจำนวนแทน
DELETE FROM checkup_nhso_service_class;
DELETE FROM checkup_nhso_class;
DELETE FROM checkup_nhso_service WHERE updated_by = 'nhso-json';
INSERT INTO checkup_nhso_class (class_id, class_name, active, source, updated_by) VALUES
  ('AB', 'กลุ่มอายุ 6-24 ปี', 1, 'import', 'dev-seed'),
  ('AC', 'กลุ่มอายุ 25-59 ปี', 1, 'import', 'dev-seed');
-- สองรหัสนี้มากับข้อมูลพื้นฐาน (017) แล้ว ใช้แถวตัวอย่างที่มีกลุ่มสิทธิ์แทน
DELETE FROM checkup_nhso_service WHERE service_id IN ('BK356', 'PP282');
INSERT INTO checkup_nhso_service (service_id, service_name, class_id, class_name, target_group, package_type, service_type, ignored, first_seen, last_seen, updated_by) VALUES
  ('BK356', 'บริการตรวจสุขภาพที่จำเป็นช่วงอายุ 15-34 ปี', 'AB', 'กลุ่มอายุ 6-24 ปี', 'ทั่วไป', 'General', 'ทั้งหมด', 0, '2026-12-16 08:00:00', '2026-12-16 08:00:00', 'dev-seed'),
  ('PP282', 'ตรวจคัดกรองสุขภาพกาย', 'AC', 'กลุ่มอายุ 25-59 ปี', 'ทั่วไป', 'General', 'ทั้งหมด', 0, '2026-12-16 08:00:00', '2026-12-16 08:00:00', 'dev-seed');
INSERT INTO checkup_nhso_service_class (service_id, class_id, first_seen, last_seen) VALUES
  ('BK356', 'AB', '2026-12-16 08:00:00', '2026-12-16 08:00:00'),
  ('BK356', 'AC', '2026-12-16 08:00:00', '2026-12-16 08:00:00'),
  ('PP282', 'AC', '2026-12-16 08:00:00', '2026-12-16 08:00:00');
INSERT INTO checkup_nhso_service_map (service_id, item_type, item_code, item_name, updated_by) VALUES
  ('BK356', 2, 101, 'Glucose (FBS)', 'dev-seed'),
  ('BK356', 2, 104, 'CBC', 'dev-seed'),
  ('PP282', 2, 105, 'Creatinine', 'dev-seed'),
  ('PP282', 3, 10, 'Lipid profile (Cholesterol, HDL)', 'dev-seed'),
  ('PP282', 4, 1, 'Chest PA (CXR)', 'dev-seed');

-- ---------- รหัสบริการ สปสช. กลุ่ม SSS (ประกันสังคม) + การจับคู่กับรายการ HOSxP จำลอง ----------
-- PP339 (ตรวจเต้านม) และ PP342 (Finger Rub) ไม่ใช่ Lab/X-Ray ตั้งเป็น "ไม่เกี่ยวกับตู้" (ignored = 1)
INSERT INTO checkup_nhso_class (class_id, class_name, active, source, updated_by) VALUES
  ('SSS', 'สิทธิประกันสังคม', 1, 'import', 'dev-seed');
INSERT INTO checkup_nhso_service (service_id, service_name, class_id, class_name, target_group, package_type, service_type, ignored, first_seen, last_seen, updated_by) VALUES
  ('PP334', 'ตรวจนับเม็ดเลือดอย่างสมบูรณ์ (CBC) (ประกันสังคม)', 'SSS', 'สิทธิประกันสังคม', 'ทั่วไป', 'General', 'ทั้งหมด', 0, '2026-12-16 08:00:00', '2026-12-16 08:00:00', 'dev-seed'),
  ('PP335', 'ค่าบริการเจาะเลือดจากหลอดเลือดดำ ภายหลังอดอาหาร 8 ชั่วโมง ส่งตรวจ Total Cholesterol และ HDL (ประกันสังคม)', 'SSS', 'สิทธิประกันสังคม', 'ทั่วไป', 'General', 'ทั้งหมด', 0, '2026-12-16 08:00:00', '2026-12-16 08:00:00', 'dev-seed'),
  ('PP337', 'เอกซเรย์ทรวงอก (Chest X-ray) (ประกันสังคม)', 'SSS', 'สิทธิประกันสังคม', 'ทั่วไป', 'General', 'ทั้งหมด', 0, '2026-12-16 08:00:00', '2026-12-16 08:00:00', 'dev-seed'),
  ('PP339', 'ตรวจเต้านมโดยแพทย์หรือบุคลากรสาธารณสุข (ประกันสังคม)', 'SSS', 'สิทธิประกันสังคม', 'ทั่วไป', 'General', 'ทั้งหมด', 1, '2026-12-16 08:00:00', '2026-12-16 08:00:00', 'dev-seed'),
  ('PP342', 'ตรวจคัดกรองการได้ยินด้วยวิธี Finger Rub Test (ประกันสังคม)', 'SSS', 'สิทธิประกันสังคม', 'ทั่วไป', 'General', 'ทั้งหมด', 1, '2026-12-16 08:00:00', '2026-12-16 08:00:00', 'dev-seed');
INSERT INTO checkup_nhso_service_class (service_id, class_id, first_seen, last_seen) VALUES
  ('PP334', 'SSS', '2026-12-16 08:00:00', '2026-12-16 08:00:00'),
  ('PP335', 'SSS', '2026-12-16 08:00:00', '2026-12-16 08:00:00'),
  ('PP337', 'SSS', '2026-12-16 08:00:00', '2026-12-16 08:00:00'),
  ('PP339', 'SSS', '2026-12-16 08:00:00', '2026-12-16 08:00:00'),
  ('PP342', 'SSS', '2026-12-16 08:00:00', '2026-12-16 08:00:00');
INSERT INTO checkup_nhso_service_map (service_id, item_type, item_code, item_name, updated_by) VALUES
  ('PP334', 2, 104, 'CBC', 'dev-seed'),
  ('PP335', 3, 10, 'Lipid profile (Cholesterol, HDL)', 'dev-seed'),
  ('PP337', 4, 1, 'Chest PA (CXR)', 'dev-seed');

-- สถานะนัดตรวจสุขภาพ (ตรงกับ HOSxP)
INSERT INTO ckup_visit_status_type (ckup_visit_status_type_id, ckup_visit_status_type_name) VALUES
  (1, 'รอตรวจ'), (2, 'กำลังตรวจ'), (3, 'รอผล'), (4, 'รายงานผล');
