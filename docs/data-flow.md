# Data flow: ตู้ Kiosk ตรวจสุขภาพตามสิทธิ์ (Kiosk-CheckUP)

> ฉบับ 17/12/2569 · เขียนจากการอ่านโค้ดใน repo (ไม่ได้ต่อฐานจริง) · ดูเป็นภาพได้ที่ [`data-flow.html`](data-flow.html)
>
> แบ่งตาม 5 ขั้นตอนที่ผู้ใช้กำหนด แต่ละขั้นบอกว่า **มีในโค้ดแล้ว** หรือ **ยังต้องสร้าง/รออนุมัติ** โดยอ้างไฟล์และตารางจริง

**สัญลักษณ์สถานะ**

| ป้าย | ความหมาย |
|---|---|
| ✅ มีแล้ว | ทำงานในโค้ดของตู้ (`api/kiosk/*`) แล้ว |
| 🟡 บางส่วน | มีโครง/ช่องเสียบ หรือทำได้เฉพาะหน้าเจ้าหน้าที่หรือฐานทดสอบ ตู้ยังไม่ได้ใช้ |
| ⛔ ยังไม่มี | ยังไม่มีโค้ด หรือรอทีม HOSxP อนุมัติ |

**ผู้เกี่ยวข้อง**

| ผู้เกี่ยวข้อง | ในระบบนี้คือ |
|---|---|
| คนไข้ | ผู้ใช้ตู้ (เสียบบัตร / กดเลือก) |
| ตู้ | หน้าจอ `kiosk/` (`app.js`, `card-reader.js`, `api.js`) + agent อ่านบัตรบนเครื่องตู้ (`card_reader_url`) |
| API ระบบตู้ | PHP `api/routes/kiosk.php` → `api/lib/Kiosk.php`, `Patients.php`, `Rights.php`, `Eligibility.php`, `Rules.php`, `Slots.php`, `Booking.php`, `Hosxp.php` |
| ฐานระบบตู้ | ตาราง `checkup_*` อยู่ **ในฐานเดียวกับ HOSxP** (`config.db`, ผู้ใช้ที่อ่าน HOSxP ได้อย่างเดียวและเขียนได้เฉพาะ `checkup_*`) |
| HOSxP | ตารางหลัก (`patient`, `pttype`, `ovst`, `lab_head`, `lab_order`, `holiday`, `ckup_prog`, `ckup_prog_detail`, `oapp` …) ตู้อ่านฐานตรงผ่าน `Db` |
| Web สิทธิ | บริการตรวจสิทธิ์ออนไลน์ (สปสช.) **ยังไม่มีในโค้ด** |
| เจ้าหน้าที่ | หน้า `staff/` ตั้งค่าล่วงหน้า (Package/เงื่อนไข · Slot) ไม่ได้อยู่ในเส้นทางของตู้แต่ป้อนข้อมูลให้ตู้ |

---

## ภาพรวม

```mermaid
flowchart LR
  classDef done fill:#E3F1EF,stroke:#0E6B63,color:#10201E
  classDef part fill:#FFF6E5,stroke:#8A5300,color:#10201E
  classDef todo fill:#FDECEA,stroke:#B42318,color:#B42318,stroke-dasharray:5 4

  subgraph PRE["งานตรวจสุขภาพ (ล่วงหน้า) · staff/"]
    P1["อ่าน Package HOSxP<br/>ckup_prog → ckup_prog_detail"]:::done
    P2["ตั้งเงื่อนไขต่อรายการ<br/>checkup_rule + checkup_rule_lab"]:::done
    P3["เปิด Slot<br/>ตารางคิว HOSxP opd_qs_slot (ข้าม holiday)"]:::done
    P1 --> P2
  end

  S1["1 เสียบบัตร<br/>อ่าน cid → patient + pttype<br/>สิทธิ์จาก HOSxP"]:::done
  W["Web สิทธิ (สปสช.)"]:::todo
  S2["2 รายการตรวจฟรี<br/>Eligibility กรองกฎ<br/>+ รอบตรวจจาก lab_head"]:::done
  S2b["อ่าน Package สด + สั่ง lab"]:::todo
  S3["3 เลือกวัน/ช่วงเวลา<br/>คิวว่างใน opd_qs_slot"]:::done
  S4["4 ยืนยัน → checkup_booking<br/>+ ตัด Slot + ใบนัด"]:::done
  S4b["เขียนนัด oapp / ข้อมูล checkup ฝั่ง HOSxP"]:::todo
  S5["5 มาตามนัด เปิด visit<br/>ยืนยันการตรวจ"]:::todo

  S1 -.-> W
  S1 --> S2 --> S3 --> S4 --> S5
  S2 -.-> S2b
  S4 -.-> S4b
  P2 ==> S2
  P3 ==> S3
```

## ลำดับการเรียก (sequence)

```mermaid
sequenceDiagram
  autonumber
  actor C as คนไข้
  participant K as ตู้ (kiosk/)
  participant A as API ระบบตู้ (api/kiosk/*)
  participant D as ฐานระบบตู้ (checkup_*)
  participant H as HOSxP
  participant W as Web สิทธิ

  Note over C,W: ขั้น 1 เสียบบัตร ตรวจสิทธิ
  C->>K: เสียบบัตร
  K->>K: card-reader.js ถาม agent ทุก 1 วิ ได้ {cid} (ไม่มี agent = แป้นกรอกเลข)
  K->>A: POST kiosk/lookup {cid}
  A->>A: kioskGuard (IP) · ตรวจ checksum เลขบัตร
  A->>H: SELECT patient LEFT JOIN pttype WHERE cid = ? (สูงสุด 2 แถว)
  A->>D: checkup_right_map: hipdata_code → right_group
  A--xW: (ยังไม่มี) ตรวจสิทธิ์ออนไลน์

  Note over C,W: ขั้น 2 คำนวณรายการตรวจฟรี
  A->>D: checkup_setting.checkup_departments
  A->>D: checkup_rule + จำนวน checkup_rule_lab ต่อ item_code
  A->>H: รอบตรวจ: MAX(lab_head.order_date) JOIN lab_order JOIN ovst (main_dep ∈ แผนกตรวจสุขภาพ)
  A->>D: checkup_booking นัดที่ยังไม่ถึงวัน (ถ้ามี = แสดงนัดเดิม)
  A-->>K: patient (ชื่อปิดบัง) · free · notDue · existing
  A->>A: PHP session: hn, เวลา, free_rule_ids
  K->>A: GET kiosk/config → checkup_extra (รายการเสริมชำระเอง)
  C->>K: เลือกรายการ

  Note over C,W: ขั้น 3 เลือกวันนัด
  K->>A: GET kiosk/slots?month=YYYY-MM
  A->>H: opd_queue_schedule + opd_qs_slot (นับคิวว่าง) + checkup_slot_closed ช่วง พรุ่งนี้ ถึง booking_months
  A-->>K: date · period · left · closed
  C->>K: เลือกวันและช่วงเวลา

  Note over C,W: ขั้น 4 ยืนยัน
  K->>A: POST kiosk/book {date, period, ruleIds, extraCodes}
  A->>A: ตรวจ session ไม่หมดอายุ · ประเมินสิทธิ์ใหม่ ณ วันนัด
  A->>D: GET_LOCK(ต่อ HN)
  A->>D: BEGIN · ตรวจนัดค้าง FOR UPDATE · INSERT checkup_booking · UPDATE opd_qs_slot SET slot_register=Y WHERE คิวยังว่าง (ทีละคิว) · COMMIT
  A--xH: Hosxp::writeAppointment → oapp (ปิดอยู่ oapp_write_enabled = false)
  A-->>K: ข้อมูลใบนัด
  K->>C: พิมพ์ใบนัด (window.print 80 มม.)

  Note over C,W: ขั้น 5 มาตามนัด (ยังไม่มีในโค้ด)
  C->>K: เสียบบัตรวันนัด
  K->>A: POST kiosk/lookup → เห็น "มีนัดอยู่แล้ว" + พิมพ์ซ้ำได้เท่านั้น
  A--xH: (ยังไม่มี) เปิด visit ovst · ckup_ovst · สั่ง lab
  A--xD: (ยังไม่มี) checkup_booking.status = VISITED + vn
```

---

## ขั้น 1 · เสียบบัตรประชาชนที่ตู้ >> ตรวจสอบสิทธิ

| | สถานะ | รายละเอียด (โค้ดจริง) |
|---|---|---|
| อ่านบัตร | 🟡 | `kiosk/card-reader.js` ถาม agent ที่ `card_reader_url` ทุก 1 วินาที รับ `{"cid": "..."}` · agent ยังจำลอง ว่าง = แป้นกรอกเลขบัตร · โหมดสาธิตเลือกผู้ป่วยจาก `patient` |
| ค้นผู้ป่วย | ✅ | `POST api/kiosk/lookup` → `Kiosk::lookup` → `Patients::byCid` → `Hosxp::findPatientsByCid`: `patient LEFT JOIN pttype` เงื่อนไข `cid = ?` และ `death <> 'Y'` อ่านสูงสุด 2 แถว (เจอ 2 HN = `DUPLICATE_HN` ให้ติดต่อเจ้าหน้าที่) |
| สิทธิ์ | ✅ จาก HOSxP | `Rights::forHipdata`: `pttype.hipdata_code` → `checkup_right_map` → `right_group` (UC / SSS / OFC) แปลงไม่ได้ = `OTHER` · `source = 'HOSXP'` |
| **ตรวจสิทธิจาก Web สิทธิ** | ⛔ | ไม่มีโค้ดเรียกภายนอก มีแค่คอมเมนต์ช่องเสียบใน `Rights.php` ("ให้คืน source = 'NHSO' เมื่อยืนยันกับ สปสช.") ตู้แสดงที่มาของสิทธิ์ (`right_source`) ไว้แล้ว |

**อ่าน:** HOSxP `patient`, `pttype` · ระบบตู้ `checkup_right_map`
**เขียน:** PHP session ของตู้ (`$_SESSION['kiosk']` = `hn`, `at`, `free_rule_ids`) ไม่มีการเขียนฐาน

## ขั้น 2 · ได้สิทธิและรายการตรวจ >> เช็ค Package ใน HOSxP แล้ว map รายการที่ตรวจได้จริง

**สิ่งที่โค้ดทำตอนนี้ (✅)** – `Patients::evaluate` → `Eligibility::evaluate` (ฟังก์ชันเดียวกับรายงานเคลม)

1. `Hosxp::checkupDepartments()` อ่าน `checkup_setting.checkup_departments` (ว่าง = ตู้หยุดทำงาน)
2. `Rules::forEligibility()` อ่าน `checkup_rule` ทุกแถว + นับ `checkup_rule_lab` ต่อ `item_code` (`has_lab`)
3. กรองต่อ `item_code`: ผูก lab แล้ว · `active = 1` · วันนี้อยู่ในช่วง `effective_from`–`effective_to` · สิทธิ์ตรง (ตรงกลุ่มก่อน แล้ว `ALL`) · เพศ · อายุ ณ วันที่ · มี `claim_code`
4. รอบตรวจ: `Hosxp::lastCheckupLabDate` = `MAX(lab_head.order_date)` ของ lab ที่ผูกใน `checkup_rule_lab` เฉพาะ visit ที่ `ovst.main_dep` อยู่ในแผนกตรวจสุขภาพ ยังไม่ครบ `interval_month` = ไปอยู่ `notDue` (บอกวันที่ตรวจได้อีก) · และ `LabHistory` เช็กผล Lab จากทุกแผนก (ยืนยันแล้วและมีผล): ทั่วไปในปีงบเดียวกัน / คลินิกพิเศษภายใน 3 เดือน = `notDue` เช่นกัน
5. นัดเดิม: `Booking::activeFor` อ่าน `checkup_booking` (BOOKED, วันนัด ≥ วันนี้) ถ้ามี ตู้แสดงนัดเดิมแทนการจองใหม่
6. รายการเสริมที่ชำระเอง: `GET kiosk/config` อ่าน `checkup_extra`

**Package ของ HOSxP เข้ามาเกี่ยวตรงไหน (🟡)**

- **ตู้ไม่ได้อ่าน `ckup_prog` / `ckup_prog_detail` ตอนใช้งาน** การ "map" เกิดตอนเจ้าหน้าที่ตั้งค่า ไม่ใช่ตอนคนไข้เสียบบัตร
- แท็บ "ตั้งค่า Package" (`GET api/staff/packages` → `Hosxp::packages()`) อ่าน `ckup_prog` → `ckup_prog_detail` + ชื่อจาก `lab_items` / `lab_items_sub_group` / `xray_items` / `nondrugitems` (ผ่าน BMS Session หรือฐานตรง)
- เจ้าหน้าที่กด "+ เงื่อนไข" ที่รายการ → ฟอร์มเติม `item_name`, `item_code` และ lab ให้อัตโนมัติ (type 2 Lab = ตัวเอง, type 3 Lab Group = lab ทุกตัวในกลุ่มจาก `lab_items.lab_items_sub_group_code`) → บันทึก `checkup_rule` (`package_id` = `ckup_prog_id`, `prog_detail_id` = `ckup_prog_detail_id`) + `checkup_rule_lab` ใน transaction เดียว
- ผลคือรายการที่ตู้แสดงคือ "กฎที่ผูกกับรายการใน Package" ไม่ใช่ Package สด จึงมีช่องว่าง:
  - ตู้ไม่ดู `ckup_prog_active` และไม่รู้ว่ารายการถูกลบจาก Package แล้ว (กฎยังอยู่ ตู้ยังแสดง)
  - กฎเก่าที่ `prog_detail_id` ว่าง ตู้ยังใช้ตามเดิม
  - ไม่มีแนวคิด "Package ต่อกลุ่มสิทธิ์" ในโค้ด `right_group` อยู่ที่กฎรายแถว `package_id` เป็นแค่ป้ายกลุ่ม

**ยังไม่มี (⛔)**

- นำรายการจาก Web สิทธิ (ถ้า Web ส่งรายการกลับมา) มาเทียบกับรายการใน Package แบบอัตโนมัติ
- "ดึงมาสั่ง" – ตู้ไม่สร้างใบสั่ง lab ใด ๆ ใน HOSxP (ไม่มีการเขียน `lab_head` / `lab_order` / ตารางนัด lab)
- ตาราง `ckup_entitle_rule` ของ HOSxP ไม่ถูกอ้างถึงในโค้ดเลย (ไม่มีใน `database/dev/900_hosxp_mock.sql` ด้วย)

**อ่าน:** ระบบตู้ `checkup_setting`, `checkup_rule`, `checkup_rule_lab`, `checkup_booking`, `checkup_extra` · HOSxP `lab_head`, `lab_order`, `ovst`
**อ่าน (ตอนตั้งค่า · staff):** HOSxP `ckup_prog`, `ckup_prog_detail`, `lab_items`, `lab_items_sub_group`, `xray_items`, `nondrugitems`
**เขียน:** ไม่มี (ตอนตั้งค่า: `checkup_rule`, `checkup_rule_lab` · ฐานทดสอบเท่านั้น: `ckup_prog`, `ckup_prog_detail` + log `checkup_hosxp_pkg_write`)

## ขั้น 3 · เลือกวันนัดจาก Slot ของคลินิกตรวจสุขภาพ

| | สถานะ | รายละเอียด |
|---|---|---|
| เปิด Slot | ✅ (staff) | `HosxpSlots::create` เปิดตารางคิวใน HOSxP แบบ slot-admin: วัน × ช่วงเวลาหลัก (`opd_queue_slot`) × จำนวนต่อประเภทคิว (`opd_queue_slot_type`) → `opd_queue_schedule` + `opd_qs_slot` 1 แถว/คิว + `opd_qs_slot_summary` ข้ามวันหยุด HOSxP `holiday` วันในสัปดาห์ที่ไม่เลือก และวันที่มีตารางแล้ว · เพิ่ม/ลดคิว ลบตาราง (เฉพาะคิวว่างที่ระบบนี้สร้าง) · เขียนได้เฉพาะฐานใน `write_test_databases` จดใน `checkup_hosxp_qs_write` |
| ปิดรับจากตู้ | ✅ (staff) | `checkup_slot_closed` รายช่วงหรือทั้งวัน (ไม่แตะ HOSxP) |
| ตู้อ่าน Slot | ✅ | `GET api/kiosk/slots?month=` → `Slots::month` → `HosxpSlots::month`: ตารางของคลินิก `hosxp_slot.clinic` (doctor_code) นับคิวว่าง = `slot_register`/`slot_busy` ไม่ใช่ Y และยังไม่มี vn · `Kiosk::window()` เปิดให้เลือกตั้งแต่พรุ่งนี้ถึงสิ้นเดือนที่ `booking_months` |

**อ่าน:** HOSxP `opd_queue_slot`, `opd_queue_slot_type`, `opd_queue_schedule`, `opd_qs_slot`, `holiday` · ระบบตู้ `checkup_slot_closed`
**เขียน:** ไม่มี (staff: HOSxP `opd_queue_schedule`, `opd_qs_slot`, `opd_qs_slot_summary`, `opd_qs_limit_type`, `opd_qs_limit` · ระบบตู้ `checkup_hosxp_qs_write`, `checkup_slot_closed`)

## ขั้น 4 · ตู้ยืนยันข้อมูล เก็บ 2 ส่วน

`POST api/kiosk/book {date, period, ruleIds, extraCodes}` → `Kiosk::book` → `Booking::book`

1. session ของตู้ต้องไม่หมดอายุ (`kiosk_session_minutes`) · วันที่อยู่ในช่วงที่เปิด · ช่วงเวลารูปแบบถูก
2. **ประเมินสิทธิ์ใหม่ ณ วันนัด** (อายุคิด ณ วันรับบริการ) รายการต้องอยู่ใน `free_rule_ids` ตอน lookup และยังฟรีในวันนัด ไม่งั้น `ITEM_NOT_ELIGIBLE`
3. `GET_LOCK` ต่อ HN (กันสองตู้จองพร้อมกัน) แล้ว transaction เดียว:
   `SELECT … checkup_booking … FOR UPDATE` (มีนัดค้าง = `ALREADY_BOOKED`) →
   ช่วงนั้นไม่ได้ปิดรับใน `checkup_slot_closed` →
   `INSERT checkup_booking (hn, slot_date, slot_period, right_group, items, status='BOOKED')` →
   `HosxpSlots::claim`: `UPDATE opd_qs_slot SET slot_register = 'Y', ref_key = 'CKBK:<booking_id>' WHERE opd_qs_slot_id = ? AND คิวยังว่าง` ทีละคิว (priority ของประเภทคิวน้อยก่อน แล้วเลขคิวน้อยก่อน · 0 แถว = ลองคิวถัดไป · หมด = `SLOT_FULL`) → จด `qs_slot_id`, `qs_db` ในใบนัด (คิว HOSxP ล้มหลังจองแล้ว = คืนคิว) · ยกเลิกใบนัด = คืนคิว (`slot_register = 'N'` เฉพาะคิวที่ ref_key ตรงและยังไม่มี vn)
4. `Hosxp::writeAppointment` → คืน `null` เพราะ `oapp_write_enabled = false` (ถ้าเปิด flag ตอนนี้จะ throw `NOT_IMPLEMENTED` หลัง COMMIT แล้ว)
5. คืนข้อมูลใบนัด ตู้พิมพ์ด้วย `window.print()` กระดาษ 80 มม.

| ส่วนที่ผู้ใช้ต้องการ | ที่เก็บตอนนี้ | สถานะ |
|---|---|---|
| **นัดหมาย** (ข้อมูลการนัด + slot) ฝั่งระบบตู้ | `checkup_booking.slot_date`, `slot_period`, `status`, `qs_slot_id` + HOSxP `opd_qs_slot` (slot_register/ref_key) | ✅ |
| นัดหมายฝั่ง HOSxP | `oapp` (+ `checkup_booking.oapp_id`) | ⛔ รอทีม HOSxP อนุมัติ |
| **check up** (รายการตรวจ + วันที่จะมาตรวจ) ฝั่งระบบตู้ | `checkup_booking.items` (TEXT เก็บ JSON: `rule_id`, `item_code`, `item_name`, `free`, `price`, `need_fasting`, `prep_note`) แถวเดียวกับนัด | ✅ (ไม่ได้แยกตาราง) |
| check up ฝั่ง HOSxP | `ckup_ovst` / นัด lab ล่วงหน้า / ใบสั่ง lab | ⛔ ไม่มีโค้ด (`ckup_ovst` ต้องมี `vn` จึงยังเขียนก่อนมี visit ไม่ได้) |

**อ่าน:** ระบบตู้ `checkup_rule`, `checkup_rule_lab`, `checkup_extra`, `checkup_booking` · HOSxP `patient`, `pttype`, `lab_head`, `lab_order`, `ovst`
**เขียน:** ระบบตู้ `checkup_booking` (INSERT) · HOSxP `opd_qs_slot` (จองคิว เฉพาะฐานใน `write_test_databases`)

## ขั้น 5 · คนไข้มาตามนัด เปิด visit ที่ตู้ + ยืนยันการตรวจ checkup

**⛔ ยังไม่มีในโค้ดทั้งขั้น**

- ไม่มี route ของตู้สำหรับ "มาถึงแล้ว / เปิด visit" (`api/routes/kiosk.php` มีแค่ `config`, `lookup`, `slots`, `book`, `reset`)
- วันนัดถ้าเสียบบัตร `lookup` จะเจอนัด (`activeFor` รวมวันนี้) ตู้แสดง "คุณมีนัดตรวจสุขภาพอยู่แล้ว" + พิมพ์ใบนัดซ้ำได้เท่านั้น จุดนี้คือที่ต่อขั้น 5 ได้ง่ายที่สุด
- สถานะ `VISITED` มีในคอมเมนต์ของ `001_checkup_tables.sql` แต่ไม่มีโค้ดใดตั้งค่า และ `checkup_booking` ยังไม่มีคอลัมน์ `vn`
- ไม่มีการเขียน `ovst` (เปิด visit), `ckup_ovst` (ทะเบียนตรวจสุขภาพ), `lab_head` / `lab_order` (สั่ง lab)
- ตามเอกสาร `docs/requirements.md` วันนัดตอนนี้คือ **เจ้าหน้าที่เปิด visit และสั่ง lab ตาม Package ใน HOSxP เอง**
- ข้อสำคัญ: รายงานเคลมและการนับรอบตรวจอ่าน `ovst.main_dep` ∈ `checkup_departments` ไม่ว่าเปิด visit ทางไหน ต้องเปิดด้วยแผนกตรวจสุขภาพ ไม่งั้นรายการนั้นจะไม่ถูกนับรอบและไม่ขึ้นรายงานเคลม

**จะต้องอ่าน/เขียน (ยังไม่ยืนยัน):** HOSxP `ovst` (+ ตารางที่ HOSxP สร้างคู่ตอนเปิด visit), `ckup_ovst`, `lab_head`/`lab_order` · ระบบตู้ `checkup_booking.status`/`vn`

---

## สรุปตารางที่อ่าน/เขียน

| ตาราง | ฝั่ง | ขั้น 1 | ขั้น 2 | ขั้น 3 | ขั้น 4 | ขั้น 5 | ตั้งค่าล่วงหน้า (staff) |
|---|---|---|---|---|---|---|---|
| `patient` | HOSxP | R | | | R | | |
| `pttype` | HOSxP | R | | | R | | |
| `lab_head`, `lab_order` | HOSxP | | R (รอบตรวจ) | | R (ประเมินใหม่) | ⛔ W สั่ง lab | |
| `ovst` | HOSxP | | R (`main_dep`) | | R | ⛔ W เปิด visit | |
| `holiday` | HOSxP | | | | | | R |
| `ckup_prog`, `ckup_prog_detail` | HOSxP | | (ตู้ไม่อ่าน) | | | | R · W เฉพาะฐานทดสอบ |
| `lab_items`, `lab_items_sub_group`, `xray_items`, `nondrugitems` | HOSxP | | | | | | R |
| `oapp` | HOSxP | | | | ⛔ W (ปิดอยู่) | | W เฉพาะฐานทดสอบ |
| `ckup_ovst` | HOSxP | | | | | ⛔ W | |
| `ckup_entitle_rule` | HOSxP | | ไม่ได้ใช้ | | | | |
| `checkup_right_map` | ระบบตู้ | R | | | R | | |
| `checkup_setting` | ระบบตู้ | | R | | R | | R/W |
| `checkup_rule`, `checkup_rule_lab` | ระบบตู้ | | R | | R | | R/W |
| `checkup_extra` | ระบบตู้ | | R | | R | | |
| `opd_queue_schedule`, `opd_qs_slot`, `opd_qs_slot_summary` | HOSxP | | | R | W (จองคิว `opd_qs_slot`) | | R/W (เปิด/แก้ตาราง เฉพาะ `write_test_databases`) |
| `checkup_slot_closed`, `checkup_hosxp_qs_write` | ระบบตู้ | | | R | | | R/W |
| `checkup_booking` | ระบบตู้ | | R (นัดเดิม) | R (นับ) | W (INSERT) | ⛔ W (VISITED/vn) | R/W (ยกเลิก) |
| `checkup_hosxp_pkg_write` | ระบบตู้ | | | | | | W (log การทดสอบ) |

R = อ่าน · W = เขียน · ⛔ = ยังไม่มีในโค้ด

---

## จุดที่ยังขาด / ต้องตัดสินใจ

1. **Web สิทธิ** – ใช้บริการไหน (ตรวจสิทธิ์ สปสช. / Authen) เรียกจากเซิร์ฟเวอร์หรือ agent บนตู้ token/บัตรเจ้าหน้าที่อยู่ที่ไหน ผลแปลงเป็น `right_group` อย่างไร (ต่อ `checkup_right_map` หรือรหัสสิทธิ์หลักของ สปสช.) และถ้า Web ล่มจะใช้สิทธิ์ใน HOSxP แทนหรือหยุด · ช่องเสียบอยู่ที่ `Rights::forHipdata` (`source = 'NHSO'`)
2. **"ได้สิทธิและรายการตรวจแล้ว" มาจากไหน** – ถ้า Web สิทธิส่งรายการตรวจกลับมา ต้องกำหนดรหัสที่ใช้จับคู่กับรายการใน Package (รหัสเคลม `claim_code`? รหัสกลาง lab?) และถ้าขัดกับกฎใน `checkup_rule` ใครชนะ · ตอนนี้ตู้คำนวณเองทั้งหมดจากกฎ
3. **กลุ่มสิทธิ์ ↔ Package** – ตอนนี้ไม่มีตาราง "สิทธิ์ X ใช้ Package Y" สิทธิ์อยู่ที่กฎรายแถว ทางเลือก: (ก) คงแบบเดิม (ข) เพิ่มตารางแมปกลุ่มสิทธิ์ → `ckup_prog_id` แล้วให้ตู้อ่าน `ckup_prog_detail` สด (กรอง `ckup_prog_active`) ใช้ `checkup_rule` แค่เงื่อนไขอายุ/เพศ/รอบตรวจ
4. **`checkup_rule` หรือ `ckup_entitle_rule`** – โค้ดใช้ `checkup_rule` อย่างเดียว (ตู้และรายงานเคลม) ต้องดูโครงสร้างและข้อมูลจริงของ `ckup_entitle_rule` ก่อน ถ้าจะใช้ต้องเลือกแหล่งเดียว ไม่งั้นตู้กับเคลมจะไม่ตรงกัน (AGENTS.md กำหนดให้มีฟังก์ชันคำนวณสิทธิ์ตัวเดียว)
5. **Package เปลี่ยนแล้วกฎไม่ตาม** – ตู้ไม่ตรวจ `ckup_prog_active` และไม่รู้ว่ารายการถูกลบออกจาก Package จะให้ตู้ซ่อนกฎที่ `prog_detail_id` ไม่มีแล้ว/Package ปิด หรือให้หน้าเจ้าหน้าที่เตือน
6. **"สั่ง" lab ตอนไหน** – ตอนจอง (นัด lab ล่วงหน้าใน HOSxP) หรือวันมาตรวจ (สั่งใน visit) ต้องเขียนตาราง HOSxP ซึ่ง AGENTS.md ห้ามยกเว้นนัดที่ทีม HOSxP อนุมัติ
7. **การเขียน `oapp`** – รอทีม HOSxP อนุมัติ และต้องกำหนดรหัสคลินิก/แผนก `vn` ที่ผูก (ทางทดสอบใช้ visit ล่าสุด) `app_cause` และจะใส่รายการตรวจใน `note` หรือไม่ · `Hosxp::writeAppointment` ยังเป็นตัวว่าง (เปิด flag แล้วจะ error หลังจองสำเร็จ)
8. **ข้อมูล check up แยกตารางหรือไม่** – ตอนนี้รายการตรวจเป็น JSON ใน `checkup_booking.items` ถ้าต้องรายงาน/ยืนยันทีละรายการ อาจแยกเป็นตาราง `checkup_booking_item`
9. **ขั้น 5 เปิด visit ที่ตู้** – การสร้าง `ovst` คือแกนกลางของ HOSxP (เลข vn, คิว, ตารางคู่) ควรทำผ่านช่องทางที่ HOSxP รองรับ ไม่ INSERT เอง ต้องคุยกับทีม HOSxP · ต้องเปิดด้วย `main_dep` ในแผนกตรวจสุขภาพ · ต้องมี Authen code ของ สปสช. ในวันรับบริการหรือไม่ · ลงทะเบียน `ckup_ovst` + อัปเดต `checkup_booking` เป็น VISITED พร้อม `vn` (ต้องเพิ่มคอลัมน์)
10. **Slot ต่อคลินิก** – Slot เป็นตารางคิว HOSxP ของคลินิกเดียวตาม `hosxp_slot.clinic` (doctor_code) ถ้ามีหลายจุดตรวจต้องเพิ่มค่าตั้ง
