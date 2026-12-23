-- CheckUP: ตรวจเงื่อนไขเคลม lab ตรวจสุขภาพ 6 จุด
-- หมายเหตุ: รายงานตรวจเคลมที่ใช้งานจริงอยู่ที่ api/lib/Claims.php ซึ่งเรียก api/lib/Eligibility.php ตัวเดียวกับตู้
-- (นับประวัติเฉพาะ visit ตรวจสุขภาพ ตาม checkup_setting.checkup_departments) ไฟล์นี้เก็บไว้เป็นคิวรีอ้างอิงสำหรับตรวจย้อนหลังด้วยมือ
-- lab_order_view คือ view ที่ต้องสร้างให้ตรงกับโครงสร้าง HOSxP ของ รพ. (เดิม / XE)
-- คอลัมน์ที่ต้องมี: vn, hn, service_date, birthday, sex, right_group, lab_code, result_confirmed (0/1)

SELECT
  o.vn, o.hn, o.service_date, o.lab_code, r.item_name,
  TIMESTAMPDIFF(YEAR, o.birthday, o.service_date)                         AS age_at_service,
  (TIMESTAMPDIFF(YEAR, o.birthday, o.service_date) BETWEEN r.age_min
     AND COALESCE(r.age_max, 200))                                        AS ok_age,
  (r.sex IS NULL OR r.sex = o.sex)                                        AS ok_sex,
  (r.right_group = 'ALL' OR r.right_group = o.right_group)                AS ok_right,
  (prev.last_date IS NULL
     OR prev.last_date < DATE_SUB(o.service_date, INTERVAL r.interval_month MONTH)) AS ok_interval,
  (r.claim_code IS NOT NULL)                                              AS ok_claim_code,
  (o.result_confirmed = 1)                                                AS ok_result,
  prev.last_date                                                          AS last_claimed
FROM lab_order_view o
JOIN checkup_rule r
  ON r.item_code = o.lab_code
 AND r.active = 1
 AND o.service_date BETWEEN r.effective_from AND COALESCE(r.effective_to, '9999-12-31')
 AND (r.right_group = 'ALL' OR r.right_group = o.right_group)
LEFT JOIN LATERAL (
  SELECT MAX(p.service_date) AS last_date
  FROM lab_order_view p
  WHERE p.hn = o.hn AND p.lab_code = o.lab_code AND p.service_date < o.service_date
) prev ON TRUE
WHERE o.service_date BETWEEN :date_from AND :date_to
ORDER BY o.service_date, o.hn, o.lab_code;

-- หมายเหตุ: LATERAL ต้องใช้ MySQL 8.0.14+ ถ้า MariaDB / MySQL เก่า ให้เปลี่ยนเป็น correlated subquery:
--   (SELECT MAX(p.service_date) FROM lab_order_view p
--     WHERE p.hn = o.hn AND p.lab_code = o.lab_code AND p.service_date < o.service_date) AS last_claimed
