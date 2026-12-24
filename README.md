# CheckUP – Kiosk ตรวจสุขภาพตามสิทธิ์ (HOSxP)

> ตอนนี้เปิดเฉพาะการตั้งค่า Package, Slot นัด และ Map รหัส สปสช. (`settings_only` ใน `api/config.php`) ส่วนตู้ นัด visit และเคลมปิดไว้ก่อน เปิดกลับ: ตั้งเป็น `false` แล้วรัน `php tools/init_db.php`

ตู้ Kiosk ให้ประชาชนเช็กสิทธิ์ตรวจสุขภาพ เลือกรายการตรวจฟรี และนัดหมายเอง
โดยเชื่อมกับ HOSxP พร้อมหน้าจอเจ้าหน้าที่สำหรับตั้งค่า Package และเงื่อนไขสิทธิ์ เปิด Slot นัด และตรวจเงื่อนไขเคลม

## โครงสร้างโฟลเดอร์

| โฟลเดอร์ / ไฟล์ | เนื้อหา |
|---|---|
| `docs/requirements.md` | ความต้องการ 5 ข้อ, ข้อแนะนำการออกแบบ, กระบวนการทำงาน |
| `database/001_checkup_tables.sql` | ตารางเสริม: กฎสิทธิ์, การจองจากตู้ |
| `database/002_claim_check.sql` | คิวรีตรวจเงื่อนไขเคลม lab (6 จุด) แบบอ่านอย่างเดียว (รายงานจริงอยู่ที่ `api/lib/Claims.php`) |
| `database/003_checkup_support.sql` | ตารางเสริม: ผูกรายการกับ lab HOSxP, รายการเสริม, ค่าตั้ง, แปลงสิทธิ์, บัญชีเจ้าหน้าที่ |
| `database/005_package_link.sql` | ผูกเงื่อนไขสิทธิ์กับรายการใน Package ของ HOSxP (`checkup_rule.prog_detail_id`) + บันทึกการแก้ Package ผ่านฐานตรง |
| `database/008_api_log.sql` | audit log ของ REST API v1 (`checkup_api_log`) ดู `docs/rest-api.md` |
| `database/010_nhso_class.sql` | กลุ่มสิทธิ์ สปสช. (`checkup_nhso_class`, class_id เช่น AB AC GNP MDA RDA SSS) · รหัสบริการ-กลุ่ม (`checkup_nhso_service_class` รหัสเดียวอยู่ได้หลายกลุ่ม) · เงื่อนไข `nhso_class_id` ในกฎรายการ/กฎทั้ง Package |
| `database/009_nhso_service_map.sql` | รหัสบริการ สปสช. (`checkup_nhso_service`, นำเข้าจาก JSON ผลเช็กสิทธิ์) และการจับคู่กับ Lab / Lab Group / X-Ray ของ HOSxP (`checkup_nhso_service_map`) |
| `database/017_nhso_service_group.sql` | ข้อมูลพื้นฐานรหัสบริการ สปสช. 135 รหัส แยกตามกลุ่มบริการ (ไฟล์ PCHECK_PHR_BENEFIT) |
| `database/019_nhso_class_seed.sql` | ตัวเลือกกลุ่มสิทธิ์ สปสช. 6 กลุ่ม และรหัสบริการในแต่ละกลุ่ม 92 คู่ (+ 6 รหัสที่ไม่มีใน 017) |
| เมนูตั้งค่า (`staff/basetab.js`, `api/lib/BaseTables.php`) | สร้างตารางพื้นฐาน `checkup_` พร้อมข้อมูลตัวเลือกการจับคู่ แสดงจำนวนแถวและส่วนที่ยังขาด · ข้อมูลเดิมไม่ถูกทับหรือลบ · การจับคู่กับ Lab / X-Ray ของแต่ละโรงพยาบาลไม่ได้ใส่ให้ |
| แท็บคู่มือใช้งาน (`staff/guidetab.js`, `staff/guide/`) | คู่มือเจ้าหน้าที่ 5 เมนูพร้อมภาพ แก้ข้อความที่ `staff/guide/index.html` แล้วรัน `python tools/guide_docs.py` ให้ฉบับ HTML/PDF ใน `docs/` ตรงกัน |
| แท็บทะเบียนนัด (`staff/registry.js`, `Hosxp::registry`) | นัดตรวจสุขภาพจาก `ckup_pre_visit` ของ HOSxP ตามช่วงวันนัด อ่านอย่างเดียว |
| `hosxp_read = 'bms'` ใน `api/config.php` | หน้าเจ้าหน้าที่อ่าน HOSxP ผ่าน BMS Session เท่านั้น · เปิด Slot และแก้ Package เขียนทาง `hosxp_direct` เมื่อเป็นฐานเดียวกับ session |
| `database/pg/` | ฉบับ PostgreSQL สำหรับ HOSxP ที่ใช้ฐาน PG: `001_checkup_pg.sql` ตาราง `checkup_` ทั้งหมด (รวม 001, 003-010) · `002_defaults_pg.sql` ค่าตั้งต้น (ค่าตั้งระบบ, แปลงสิทธิ์) · สร้างไฟล์รวมด้วย `tools/pg_sql.php` |
| `database/dev/` | ตาราง HOSxP จำลอง + ข้อมูลทดสอบ (ผู้ป่วยสมมติ) ใช้กับฐาน `_dev` / `_test` เท่านั้น |
| `api/` | API ภาษา PHP (ไม่มี composer) – `lib/Eligibility.php` คือฟังก์ชันคำนวณสิทธิ์ตัวเดียวที่ตู้และรายงานเคลมใช้ร่วมกัน · `lib/Hosxp.php` อ่านตาราง HOSxP แบบ read-only (ฐานตรง หรือผ่าน `lib/BmsSession.php`) · `lib/HosxpDirect.php` ต่อฐาน HOSxP ตรงเพื่อทดสอบบันทึกนัดลง `oapp` |
| `kiosk/` | หน้าจอตู้ 4 ขั้นตอน (HTML/CSS/JS ล้วน) เรียก `api/kiosk/*` |
| `staff/` | หน้าจอเจ้าหน้าที่ (หน้าแรก `/` พามาที่นี่): ตั้งค่า Package · Slot นัด · ตรวจเคลม · Map รหัส สปสช. · การเชื่อมต่อ เรียก `api/staff/*` (ล็อกอินด้วย BMS Session หรือชื่อผู้ใช้) |
| `tools/pg_sql.php` | สร้างไฟล์ SQL รวมสำหรับฐาน PostgreSQL (`database/pg/checkup_pg_setup.sql`) · `--admin <ชื่อ>` เพิ่มบัญชีผู้ดูแลคนแรก (ถามรหัสผ่าน) · `--apply --db checkup_..._test [--create]` รันกับฐานทดสอบ PG ได้เลย |
| `tools/setup_db.php` | สร้างฐานทดสอบใหม่ (ลบฐานเดิม) รับเฉพาะชื่อ `checkup..._dev` / `checkup..._test` · `--pg` สร้างบน PostgreSQL (`checkup_pg_test`) |
| แท็บการเชื่อมต่อ → โครงสร้างตาราง | ตรวจตาราง `checkup_` และตาราง HOSxP ที่ระบบอ่าน ว่ามีครบทุกคอลัมน์ไหม · ปุ่มสร้าง/อัปเดตโครงสร้าง (เฉพาะ `checkup_` ไม่ลบข้อมูลเดิม) |
| `tests/` | ชุดทดสอบ `php tests/run.php` (ใช้ฐาน `checkup_test`) |
| `router.php` | router สำหรับ `php -S` ตอนพัฒนา |

## วิธีรัน (เครื่องพัฒนา)

ต้องมี PHP 8.1+ (pdo_mysql) และ MySQL/MariaDB ที่ล็อกอินสร้างฐานได้

1. คัดลอก `api/config.example.php` เป็น `api/config.php` แล้วแก้ host / user / password ของฐาน
2. สร้างฐานทดสอบพร้อมข้อมูลจำลอง (สร้างใหม่ทุกครั้ง ข้อมูลเดิมในฐานนี้หายหมด):
   ```
   php tools/setup_db.php checkup_dev
   php tools/setup_db.php checkup_test
   ```
   สคริปต์ยอมรับเฉพาะชื่อฐานที่ลงท้าย `_dev` หรือ `_test` **ห้ามชี้ไปที่ฐาน HOSxP จริง**
3. รันเซิร์ฟเวอร์: ดับเบิลคลิก `start.bat` (พอร์ต 8082 เปิดหน้าเจ้าหน้าที่ให้เอง · `start.bat 8090` เปลี่ยนพอร์ต · `start.bat 8082 lan` ให้เครื่องอื่นเข้าได้ ถ้าพอร์ตมีเซิร์ฟเวอร์แบบรับเฉพาะเครื่องตัวเองค้างอยู่ จะเตือนพร้อม PID ให้ปิดก่อน) หรือ `php -S 127.0.0.1:8080 router.php` (หรือ config `kiosk-checkup` ใน `.claude/launch.json` พอร์ต 8082)
   - เจ้าหน้าที่: http://localhost:8080/ (พาไป `/staff/`) – บัญชีทดสอบอยู่ที่ `dev_staff` ใน `api/config.php`
   - ตู้: http://localhost:8080/kiosk/ (ต่อท้าย `?kiosk` เพื่อซ่อนแผงโหมดสาธิต)
4. ทดสอบ: `php tests/run.php` (กรองชื่อได้ เช่น `php tests/run.php Booking`)

ใช้ Apache (XAMPP) แทนได้: ชี้ alias ไปที่โฟลเดอร์โปรเจกต์ `api/.htaccess` จะส่งทุกคำขอเข้า `api/index.php`
ส่วน `tools/ tests/ database/` มี `.htaccess` ปิดการเข้าถึงไว้แล้ว (ต้องเปิด `AllowOverride All`)

**หมายเหตุฐานข้อมูล BMS (MariaDB 10.0):** เซิร์ฟเวอร์ตั้ง charset เป็น tis620 และไม่สนใจ charset ที่ client ขอ
โค้ดจึงสั่ง `SET NAMES utf8` ทุกครั้งที่เชื่อมต่อ และตาราง `checkup_` ทุกตารางระบุ `ENGINE=InnoDB`
(ค่าเริ่มต้นเป็น MyISAM ซึ่งไม่มี transaction ทำให้กันจองเกินไม่ได้) · ไม่มี JSON type / CTE / window function

### หน้าเจ้าหน้าที่ต่อ HOSxP ผ่าน BMS Session

- เข้าได้ทุกรหัสสถานพยาบาล · ถ้าจะจำกัด ตั้ง `bms_session.hospital_code` เป็นรหัส 5 หลัก (หลายแห่งคั่นด้วยจุลภาค) · เงื่อนไข/การจับคู่/ค่าตั้งเก็บในฐาน `db` ชุดเดียว ไม่แยกตามสถานพยาบาล session ที่เป็นคนละฐานกับ `hosxp_direct` ของเครื่องจึงดูได้แต่บันทึกไม่ได้ (ยังไม่ได้ตั้ง `hosxp_direct` = ไม่มีฐานให้เทียบ จึงไม่กัน)
- ลิงก์ในเมนู HOSxP ให้ชี้ `http://<เครื่องตู้>/?bms-session-id=...` (แนบ `marketplace-token` ถ้ามี) หน้าเว็บจะเข้าระบบเองแล้วลบ id ออกจากแถบที่อยู่
- ล็อกอินแบบนี้ หน้าเจ้าหน้าที่อ่าน patient / lab / ovst / lab_items / holiday ผ่าน `/api/sql` (อ่านอย่างเดียว) ส่วนตาราง `checkup_` ยังอ่าน/เขียนที่ฐาน `db` · ตู้อ่านฐานตรงเหมือนเดิม
- ข้อจำกัดของ BMS Session: ชื่อ/เลขบัตรผู้ป่วยเป็นค่าว่างถ้าไม่มี marketplace-token (เปิดจาก HOSxP dashboard), รายงานเคลมอ่านทีละเดือน (คำสั่งเกิน ~10 วินาทีขาด)
- token ของ session (`bms_session_code`) เก็บใน PHP session และส่งให้เบราว์เซอร์ของเจ้าหน้าที่ที่ล็อกอินด้วย session นั้นผ่าน `staff/me` (`bms_api`) เพื่อให้หน้าเว็บอ่าน HOSxP เองได้ หมดอายุตาม session หรือ `max_hours`

### ตั้งค่า Package (แท็บแรกของหน้าเจ้าหน้าที่)

- ล็อกอินด้วย BMS Session: หน้าเว็บอ่าน Package / ชื่อ lab / ค้นหา lab จาก HOSxP เองในเบราว์เซอร์ (`staff/hosxp.js` ยิง `{bms_url}/api/sql` ด้วย token ของ session ที่ได้จาก `staff/me`) PHP ไม่ได้อ่าน HOSxP ให้ในส่วนนี้
  การบันทึกเงื่อนไข/Slot, ทดลองกับผู้ป่วย, รายงานเคลม และตรวจรหัส lab ตอนบันทึก ยังทำที่ API (ฟังก์ชันคำนวณสิทธิ์ต้องเป็นตัวเดียวกับตู้) · ล็อกอินด้วยรหัสผ่านหรือเลือกแหล่ง "ฐานตรงทดสอบ" ยังอ่านผ่าน API เหมือนเดิม

- Package และรายการอ่านจากทะเบียนตรวจสุขภาพของ HOSxP: `ckup_prog` (หัว) → `ckup_prog_detail` (รายการ)
  `ckup_prog_detail_type_id` 2 Lab = `lab_items_code`, 3 Lab Group = `lab_items_sub_group_code` (lab ในกลุ่มจาก `lab_items.lab_items_sub_group_code`), 4 X-Ray = `xray_items_code`
- หน้ารายละเอียด Package แสดงค่าตั้งแบบหน้าจอข้อมูล Package ของ HOSxP (`ckup_prog`): ปี ยกเลิกการใช้ ตรวจสอบ Order ก่อนสั่ง แยกใบ Lab (`ckup_split_lab_form` + `ckup_split_lab_option` SEV = แยกตามบริการตรวจ)
  ตรวจสอบเพศ (`ckup_prog_use_sex` + `ckup_prog_sex_id`) ราคา ส่วนลด ราคารายการรวม รหัสค่าใช้จ่าย (`ckup_prog_icode`) แยกรายการค่าใช้จ่าย คิดเงินเมื่อสั่ง/รับ (`ckup_receive_charge`) ประเภทการชำระเงิน (`paidst`) และจำนวน visit ที่ใช้แล้ว (`ckup_ovst`)
  ราคารายการรวมนับแบบ HOSxP คือเฉพาะรายการที่มีจุดบริการ
- รายการจัดกลุ่มตามจุดบริการ: `ckup_prog_service` (จุดบริการของ Package, `ckup_mobile_link` = ส่ง HL7) → `ckup_service` → ห้องตรวจ `ckup_room_service.depcode` (ชื่อจาก `kskdepartment`) · รายการชี้จุดบริการด้วย `ckup_prog_detail.ckup_service_id`
- เงื่อนไขสิทธิ์ (กลุ่มสิทธิ์ เพศ อายุ รอบตรวจ รหัสเคลม) ตั้งต่อรายการ เก็บใน `checkup_rule` ฝั่งระบบตู้ (`package_id` = `ckup_prog_id`, `prog_detail_id` = `ckup_prog_detail_id`) ตู้และรายงานเคลมใช้ชุดเดียวกันเหมือนเดิม
- เงื่อนไขทั้ง Package (`checkup_pkg_rule`, สคริปต์ 006) = ค่าตั้งต้นของรายการ Lab / Lab Group ใน Package ที่ไม่มีเงื่อนไขของตัวเอง (`checkup_rule` active = 1)
  รายการที่ตั้งเงื่อนไขเองใช้ของตัวเอง (แก้ทับ) · `Rules::forEligibility()` กางเป็นกฎรายรายการ (rule_id ติดลบ) ให้ตู้และรายงานเคลมใช้ฟังก์ชันเดียวกัน
  รหัสรายการใช้รหัสเดิมถ้า lab ชุดเดียวกันมีอยู่แล้ว ไม่งั้น `LAB<รหัส lab>` / `LG<รหัสกลุ่ม>` · X-Ray / ค่าบริการไม่มี lab จึงต้องตั้งเงื่อนไขเอง
- เงื่อนไขที่ยังไม่ผูกรายการ (เช่นกฎเดิมก่อนมีแท็บนี้) อยู่ส่วนล่าง ตู้ยังใช้ตามเดิม กด "แก้ไข" แล้วเลือกรายการเพื่อผูก
- ช่อง "แหล่ง Package" เลือก "ฐานตรงทดสอบ" ได้เมื่อตั้ง `hosxp_direct`: เพิ่ม/แก้ Package และเพิ่ม/ลบรายการลง `ckup_prog` / `ckup_prog_detail`
  ปุ่ม "+ เลือกรายการ" ทำแบบ HOSxP: เลือกจุดบริการ แล้วเลือกจากแคตตาล็อกของจุดบริการ (`ckup_service_detail`) รหัสค่าใช้จ่ายของรายการใช้ `nondrug_icode` ของแคตตาล็อก
  ติ๊กได้หลายรายการ (ข้ามจุดบริการได้ + เลือกทั้งหมดที่แสดง) บันทึกครั้งเดียวผ่าน `staff/direct/packages/{id}/items/bulk` ใน transaction เดียว รายการใดผิด = ไม่เพิ่มเลย
  จุดบริการที่ยังไม่ผูกกับ Package จะเพิ่มแถว `ckup_prog_service` ให้ (PK จาก `get_serialnumber('ckup_prog_service_id')`) · ลบรายการไม่ลบการผูกจุดบริการ
  เฉพาะฐานใน `write_test_databases` (ตรวจชื่อฐานจริงก่อนเขียน) PK ขอจาก `get_serialnumber('ckup_prog_id' / 'ckup_prog_detail_id')`
  ลบรายการด้วย `ckup_prog_detail_id` + `ckup_prog_id` เท่านั้น ทุกการแก้จดแถวก่อน/หลังไว้ใน `checkup_hosxp_pkg_write` (ไม่มีปุ่มลบทั้ง Package ใช้ "ปิดใช้" แทน)

### ฐาน HOSxP ตรง (`hosxp_direct`)

- ตั้ง driver `mysql`/`pgsql`, host, ชื่อฐาน, ผู้ใช้ (หรือกด "ตั้งค่าฐาน" ในแท็บการเชื่อมต่อ) และ `write_test_databases` = ชื่อฐานที่ยอมให้เขียน เช่น `hosxp4_test` (แก้ได้ใน `api/config.php` เท่านั้น)
- ระบบตรวจชื่อฐานจริง (`DATABASE()` / `current_database()`) ทุกครั้งก่อนเขียน ไม่อยู่ในรายชื่อ = ไม่เขียน **ห้ามใส่ฐาน HOSxP ที่ใช้งานจริง**
- ตู้ยังไม่เขียนนัดจริง (`oapp_write_enabled` = false) จนกว่าทีม HOSxP อนุมัติ

### ก่อนใช้กับ HOSxP จริง

- ตั้ง `demo_today` เป็น `null` และ `demo_mode` เป็น `false`, ใส่ `kiosk_allow_ips` เป็น IP ของตู้
- ตั้ง `checkup_setting.checkup_departments` เป็นรหัสแผนก (ovst.main_dep) ของคลินิกตรวจสุขภาพ (ว่าง = ตู้ใช้งานไม่ได้)
- ผูก `checkup_rule_lab` กับรหัส lab ใน HOSxP และใส่รหัสเคลมทุกกฎ (กฎที่ยังไม่ผูกจะไม่แสดงที่ตู้)
- สร้างบัญชีเจ้าหน้าที่จริงในตาราง `checkup_staff` (รหัสผ่านเก็บแบบ `password_hash`)
- ให้ทีม HOSxP อนุมัติการบันทึกนัดลง `oapp` ก่อนเปิด `oapp_write_enabled` (ตอนนี้นัดอยู่ใน `checkup_booking` เท่านั้น)
- อุปกรณ์ที่ยังจำลอง: เครื่องอ่านบัตร (ใส่ URL ของ agent ที่ `card_reader_url` ตอบ `{"cid": "..."}`),
  ตรวจสิทธิ์ สปสช. (ตอนนี้ใช้สิทธิ์ใน HOSxP), เครื่องพิมพ์ใบนัด (ใช้ `window.print()` ขนาดกระดาษ 80 มม.)

## หลักการออกแบบ

**ตั้งเงื่อนไขสิทธิ์ที่ Package + ตาราง `checkup_rule` ใน HOSxP ตู้ทำหน้าที่อ่านและแสดงผลเท่านั้น**
รายงานตรวจเคลมใช้กฎชุดเดียวกัน ตัวเลขจึงตรงกันเสมอ

> ค่ากฎในข้อมูลจำลองและ SQL เป็นตัวอย่าง ต้องให้งานประกันยืนยันกับประกาศ สปสช. / สปส. ปีงบปัจจุบันก่อนใช้งานจริง

## ลำดับการพัฒนาที่แนะนำ

1. ตรวจ Package ใน HOSxP (ข้อ 2)
2. สร้างตาราง `checkup_rule` และกรอกกฎ (ข้อ 3) – ทำได้ที่หน้าจอเจ้าหน้าที่ แท็บตั้งค่า Package
3. รายงานตรวจเคลม – ใช้ทดสอบกฎกับข้อมูลย้อนหลัง (ข้อ 5) – แท็บตรวจเคลม
4. หน้าจอตู้ เชื่อม API จริง (ข้อ 1, 3) ✓
5. ระบบ Slot นัด + พิมพ์ใบนัด (ข้อ 4) ✓ ยกเว้นการบันทึกนัดลง `oapp` ที่รออนุมัติจากทีม HOSxP

### Map รหัส สปสช. (แท็บหน้าเจ้าหน้าที่)

- นำเข้า: วางหรืออัปโหลด JSON ผลเช็กสิทธิ์ (มี `JsonContent.service_list`) ระบบเก็บเฉพาะรหัสบริการ (`service_id` เช่น PP334) ชื่อ และกลุ่ม ไม่เก็บเลขบัตร ชื่อ วันเกิด และล้างช่องข้อความหลังนำเข้า · นำเข้าซ้ำหลายคนได้ รหัสเดิมอัปเดตชื่อ การจับคู่เดิมไม่หาย
- จับคู่: 1 รหัสบริการ → หลายรายการ HOSxP (Lab `lab_items` / Lab Group `lab_items_sub_group` / X-Ray `xray_items` / ค่าบริการ `nondrugitems`) ค้นจาก HOSxP ที่หน้านี้อ่านอยู่ · รหัสที่ไม่ใช่การตรวจ (วัคซีน เยี่ยมบ้าน) ติ๊ก "ไม่เกี่ยวกับตู้"
- กลุ่มสิทธิ์ (`class_id` / `class_name` ของ สปสช.) เลือกกรองได้ในแท็บ และรายการแสดงแยกตามกลุ่ม · รหัสเดียวอยู่ได้หลายกลุ่ม (เช่น BK356 อยู่ทั้ง AB และ AC ตามอายุผู้ป่วย)
- การ์ด "กลุ่มสิทธิ์ สปสช. (class_id)": เติมอัตโนมัติจากไฟล์ที่นำเข้า เจ้าหน้าที่เพิ่ม/แก้ชื่อ/ปิดใช้เองได้ (ชื่อที่แก้เองไฟล์ไม่ทับ) · เป็นตัวเลือก **กลุ่มสิทธิ์ สปสช.** ในเงื่อนไขของ Package (กฎรายการและกฎทั้ง Package) ว่าง = ไม่จำกัด · ตู้ใช้เมื่อเช็ก สปสช. ได้ (ผู้ป่วยต้องมีบริการในกลุ่มนั้น) เช็กไม่ได้ / รายงานเคลม = ถือว่าผ่าน
- ตู้ใช้การจับคู่นี้ตอนเช็กสิทธิ์ สปสช. (`api/config.php` → `nhso_check`, `api/lib/NhsoCheck.php`) ดู `docs/rest-api.md` หัวข้อ "เช็กสิทธิ์ สปสช."
- สิทธิ์หลัก (`maininscl` เช่น SSS / UCS / OFC) ใช้รหัสชุดเดียวกับ `pttype.hipdata_code` จึงแปลงผ่าน `checkup_right_map` เดิมได้
