-- ช่องเงื่อนไขสิทธิ์ที่ยังขาด เทียบกับตารางกฎสิทธิ์ของ HOSxP (ckup_entitle_rule) ใส่ทั้งกฎรายการ (checkup_rule) และกฎทั้ง Package (checkup_pkg_rule)
-- born_before_be : เกิดก่อน พ.ศ. นี้ (เช่น 2535 = เกิด พ.ศ. 2534 หรือก่อนนั้น) NULL = ไม่จำกัด
-- interval_kind  : วิธีนับรอบตรวจ M = ทุก N เดือนนับจากวันตรวจครั้งก่อน (เดิม)
--                  F = ทุก N ปีงบประมาณ (เริ่ม 1 ต.ค.) เก็บ N ปี เป็น interval_month = N * 12
--                  O = ตรวจได้ครั้งเดียว (เคยตรวจแล้วไม่ได้อีก) interval_month = 0
-- payer_fund     : กองทุนผู้จ่าย เช่น NHSO (สปสช.) / SSO (สปส.)
-- claim_system   : ช่องทางส่งเคลม เช่น KTB / e-Claim
-- rate           : อัตราจ่ายต่อครั้ง (บาท)
-- source_note    : อ้างอิงประกาศ / หมายเหตุ
-- ใช้ได้กับ MariaDB 10.0.2+ (ADD COLUMN IF NOT EXISTS) รันซ้ำได้

ALTER TABLE checkup_rule ADD COLUMN IF NOT EXISTS born_before_be SMALLINT NULL AFTER age_max;
ALTER TABLE checkup_rule ADD COLUMN IF NOT EXISTS interval_kind CHAR(1) NOT NULL DEFAULT 'M' AFTER born_before_be;
ALTER TABLE checkup_rule ADD COLUMN IF NOT EXISTS payer_fund VARCHAR(10) NULL AFTER claim_code;
ALTER TABLE checkup_rule ADD COLUMN IF NOT EXISTS claim_system VARCHAR(20) NULL AFTER payer_fund;
ALTER TABLE checkup_rule ADD COLUMN IF NOT EXISTS rate DECIMAL(10,2) NULL AFTER claim_system;
ALTER TABLE checkup_rule ADD COLUMN IF NOT EXISTS source_note VARCHAR(250) NULL AFTER rate;

ALTER TABLE checkup_pkg_rule ADD COLUMN IF NOT EXISTS born_before_be SMALLINT NULL AFTER age_max;
ALTER TABLE checkup_pkg_rule ADD COLUMN IF NOT EXISTS interval_kind CHAR(1) NOT NULL DEFAULT 'M' AFTER born_before_be;
ALTER TABLE checkup_pkg_rule ADD COLUMN IF NOT EXISTS payer_fund VARCHAR(10) NULL AFTER claim_code;
ALTER TABLE checkup_pkg_rule ADD COLUMN IF NOT EXISTS claim_system VARCHAR(20) NULL AFTER payer_fund;
ALTER TABLE checkup_pkg_rule ADD COLUMN IF NOT EXISTS rate DECIMAL(10,2) NULL AFTER claim_system;
ALTER TABLE checkup_pkg_rule ADD COLUMN IF NOT EXISTS source_note VARCHAR(250) NULL AFTER rate;
