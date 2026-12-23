# REST API v1 สำหรับโปรแกรมตู้ภายนอก

> **ปิดใช้งานชั่วคราวตั้งแต่ 23/12/2569:** ทุกเส้นใน `/api/v1/` ตอบ HTTP 503 รหัส `FEATURE_CLOSED` จนกว่าจะตั้ง `'settings_only' => false` ใน `api/config.php`

ใช้เมื่อตู้ไม่ได้เปิดหน้าเว็บ `kiosk/` แต่เป็นโปรแกรมของผู้ขายตู้ (C#, Android, Electron ฯลฯ) ที่ต้องเช็กสิทธิ์และจองนัดเอง
ตัวคำนวณสิทธิ์และการจองเป็นตัวเดียวกับหน้าเว็บตู้ (`Kiosk::bookFor`, `Eligibility`) ผลจึงตรงกันทุกช่องทาง

- ที่อยู่: `http://<เซิร์ฟเวอร์>/api/v1/...`
- เอกสาร OpenAPI 3 (เปิดใน Swagger UI / Postman ได้): `GET /api/v1/openapi.json` ไม่ต้องใช้ key
- โค้ด: `api/routes/v1.php` (เส้นทาง) · `api/lib/RestApi.php` (ยืนยันตัว, CORS, endpoint) · `api/openapi-v1.json`

## เปิดใช้งาน

1. สร้าง key ต่อเครื่องตู้: `php tools/new_api_key.php kiosk-opd-1 > api/keys/kiosk-opd-1.txt`
   - เก็บผลไว้ใน `api/keys/` (โฟลเดอร์นี้ไม่เข้า git และเว็บเปิดไฟล์ในนั้นไม่ได้) ไม่ต้องพิมพ์ key ออกจอ
2. คัดลอกบรรทัด `'kiosk-opd-1' => ['key_sha256' => ..., 'ips' => []]` ไปใส่ใน `api/config.php` → `rest_api.clients`
   - ใส่ IP ของตู้ใน `ips` เพื่อให้ key ใช้ได้จากเครื่องนั้นเท่านั้น (แนะนำ)
   - ระบบเก็บแค่ sha256 ของ key ถ้าหาย ให้สร้างใหม่แล้วลบบรรทัดเดิม (ลบบรรทัด = ยกเลิก key)
3. ให้ key ตัวจริงกับผู้ดูแลโปรแกรมตู้ ส่งใน header `X-API-Key` ทุกคำขอ
4. `cors_origins` ใช้เฉพาะเมื่อเรียกจากหน้าเว็บที่อยู่คนละโดเมน แอปทั่วไปไม่ต้องตั้ง

ไม่มี client ใน `rest_api.clients` = API ปิด (ตอบ 503 `API_DISABLED`)

## วิธีใช้ key

key เป็นข้อความขึ้นต้นด้วย `ck_` ตามด้วยตัวอักษร 48 ตัว ไม่มีวันหมดอายุ ใช้ได้จนกว่าผู้ดูแลจะลบบรรทัดของเครื่องนั้นออกจาก `api/config.php`

1. รับ key จากผู้ดูแลระบบ (เปิดไฟล์ `api/keys/<ชื่อเครื่อง>.txt` บนเซิร์ฟเวอร์ แล้วคัดลอกค่าที่ขึ้นต้นด้วย `ck_`) ส่งต่อทางช่องส่วนตัว ห้ามโพสต์ในกลุ่ม
2. เก็บ key ไว้ในค่าตั้งของโปรแกรมตู้ (ไฟล์ config / ตัวแปรสภาพแวดล้อม) ห้ามเขียนไว้ในโค้ดที่เข้า git
3. ส่ง header `X-API-Key: <key>` ทุกคำขอ (ยกเว้น `openapi.json`) ห้ามส่ง key ทาง URL หรือ query string
4. ทดสอบด้วย `GET /api/v1/health` ถ้าได้ `"client": "<ชื่อเครื่อง>"` กลับมาแปลว่า key ใช้ได้

```powershell
curl.exe -s http://<เซิร์ฟเวอร์>/api/v1/health -H "X-API-Key: <key>"
```

```json
{"ok": true, "data": {"status": "ok", "version": "1.10.0", "client": "kiosk-opd-1", "today": "2026-12-16"}}
```

ตัวอย่างในโปรแกรม (JavaScript / Node.js)

```js
const API = 'http://<เซิร์ฟเวอร์>/api/v1';
const KEY = process.env.CHECKUP_API_KEY; // อ่านจากค่าตั้ง ไม่เขียนลงโค้ด

async function call(method, path, body) {
  const res = await fetch(API + path, {
    method,
    headers: { 'X-API-Key': KEY, 'Content-Type': 'application/json' },
    body: body ? JSON.stringify(body) : undefined,
  });
  const json = await res.json();
  if (!json.ok) throw new Error(json.error.code + ': ' + json.error.message);
  return json.data;
}

const who = await call('POST', '/patients/lookup', { cid: '1100000000016' });
```

ตัวอย่าง C# อยู่ที่หัวข้อ "ตัวอย่าง C# (.NET)" ด้านล่าง

### key ไม่ผ่าน

| ผล | สาเหตุ | แก้ |
|---|---|---|
| 401 `UNAUTHORIZED` "ต้องส่ง API key ใน header X-API-Key" | ไม่ได้ส่ง header เช่น เปิด URL ตรงในเบราว์เซอร์ (เบราว์เซอร์ไม่ส่ง header ให้) | เรียกผ่าน curl, Postman หรือโปรแกรม แล้วใส่ header |
| 401 `UNAUTHORIZED` "API key ไม่ถูกต้อง" | key คัดลอกไม่ครบ มีช่องว่าง/เครื่องหมายคำพูดติดมา ส่ง hash แทน key หรือ key ถูกยกเลิกแล้ว | คัดลอกใหม่จากไฟล์ใน `api/keys/` ถ้าหาไม่เจอให้ผู้ดูแลสร้างใหม่ |
| 403 `FORBIDDEN` | key ล็อก IP ไว้ (`ips`) และเรียกจากเครื่องอื่น | เรียกจากเครื่องที่กำหนด หรือให้ผู้ดูแลเพิ่ม IP |
| 503 `API_DISABLED` | ยังไม่มีเครื่องใดใน `rest_api.clients` | ผู้ดูแลเพิ่ม key ตามหัวข้อ "เปิดใช้งาน" |

- ทุกคำขอที่ key ไม่ผ่านถูกบันทึกเป็น "key ไม่ผ่าน" (เวลา, IP, ผล) ดูได้ที่หน้าเจ้าหน้าที่ แท็บ **การเชื่อมต่อ** → "REST API สำหรับโปรแกรมตู้ภายนอก" ใช้ดูว่าเครื่องไหน (IP) ส่ง key ผิด
- key ใช้เรียกได้ทุก endpoint รวมถึงการจองและส่งใบนัดเข้า HOSxP ทดสอบด้วยเลขบัตรสมมติในฐานทดสอบเท่านั้น
- อย่าใส่ key ในหน้าเว็บที่เปิดจากเบราว์เซอร์ผู้ใช้ (ใครก็เปิดดูโค้ดหน้าเว็บได้) เรียกจากโปรแกรมตู้หรือเซิร์ฟเวอร์ของผู้ขายตู้เท่านั้น

## ขั้นตอนของตู้

| ขั้น | คำขอ | หมายเหตุ |
|---|---|---|
| เปิดโปรแกรม | `GET /api/v1/health` | ทดสอบ key ได้ชื่อเครื่องกลับมา |
| | `GET /api/v1/config` | ชื่อ รพ., `booking_from`–`booking_to`, รายการเสริม `extras` |
| เสียบบัตร | `POST /api/v1/patients/lookup` `{"cid":"..."}` | ได้ `patient` (+ `nhso`), `free` (ตรวจฟรีวันนี้), `notDue`, `nhsoDenied`, `existing` (นัดเดิม) |
| เลือกวัน | `GET /api/v1/slots?month=2027-01` | `left` = ที่ว่าง, `closed: true` = เลือกไม่ได้ |
| ยืนยัน | `POST /api/v1/bookings` | ได้ใบนัด (HTTP 201) ไปพิมพ์ |
| ส่งเข้า HOSxP | `POST /api/v1/bookings/{booking_id}/hosxp` `{"cid":"..."}` | เขียน oapp + ckup_pre_* (ตั้งแต่ v1.6.0 · ตอนนี้เฉพาะฐานทดสอบ) |
| (ตู้ที่จองเอง) | `POST /api/v1/appointments` | ส่งนัด + รายการครั้งเดียว ไม่ผ่านใบนัด ไม่ตรวจสิทธิ์ (ตั้งแต่ v1.7.0 ดูหัวข้อด้านล่าง) |
| ผู้ป่วยมาถึง | `POST /api/v1/appointments/confirm` `{"cid":"...","open_visit":true}` | ยืนยันนัด + เปิด visit ทันที (ตั้งแต่ v1.8.0 ดูหัวข้อด้านล่าง) |
| (ถ้าใช้) | `GET /api/v1/nhso/services?class_id=SSS` | รหัสบริการ สปสช. ทั้งหมดในกลุ่มสิทธิ์ + รายการ HOSxP ที่จับคู่ |
| (ถ้าใช้) | `GET /api/v1/nhso/packages?class_id=AC` | Package ของ HOSxP + รายการที่อยู่ในกลุ่มสิทธิ์ |

ตัวอย่างคำขอจอง

```json
{
  "cid": "1100000000016",
  "date": "2027-01-12",
  "period": "07:00-08:00",
  "ruleIds": [1, 3],
  "extraCodes": ["HBA1C"]
}
```

- `ruleIds` เอาจาก `rule_id` ใน `free` ของ lookup (ติดลบได้ = กฎจาก Package) `extraCodes` เอาจาก `extras` ของ config
- ทุกรายการใน `free` / `notDue` / `nhsoDenied` และในใบนัดมี `package_id` (ckup_prog_id ของ HOSxP) และ `package_name` ให้ตู้จัดกลุ่มตาม Package ได้ (ตั้งแต่ v1.4.0) · รายการเสริมเป็น `null`
- ไม่มี session: ส่งเลขบัตรมาใหม่ตอนจอง ระบบคำนวณสิทธิ์ใหม่ รายการฟรีต้องฟรีทั้งวันนี้และ ณ วันนัด (อายุคิด ณ วันรับบริการ)
- เลขบัตรส่งใน body เท่านั้น ห้ามใส่ใน URL (URL ถูกเก็บใน log ของเว็บเซิร์ฟเวอร์)
- ผลไม่มีเลขบัตรและวันเกิด ชื่อปิดบังนามสกุล

## ตัวอย่างคำตอบ

ตัวอย่างในหัวข้อนี้ได้จากการเรียกฟังก์ชันของ `RestApi` กับฐานทดสอบ `checkup_test` (ข้อมูลจำลองใน `database/dev/`) ไม่ใช่ข้อมูลผู้ป่วยจริง ยกเว้นที่เขียนว่า "ตามโค้ด" ซึ่งประกอบจากโค้ดเพราะไม่ได้จองจริง

`GET /api/v1/health`

```json
{"ok": true, "data": {"status": "ok", "version": "1.10.0", "client": "kiosk-opd-1", "today": "2026-12-16"}}
```

`GET /api/v1/config`

```json
{"ok": true, "data": {
  "hospital_name": "โรงพยาบาลตัวอย่าง (ข้อมูลทดสอบ)",
  "location": "จุดตรวจสุขภาพ อาคารผู้ป่วยนอก ชั้น 1",
  "today": "2026-12-16",
  "booking_from": "2026-12-17",
  "booking_to": "2027-02-28",
  "booking_months": 3,
  "extras": [
    {"item_code": "HBA1C", "item_name": "น้ำตาลสะสม (HbA1c)", "price": 150},
    {"item_code": "URIC", "item_name": "กรดยูริก (Uric acid)", "price": 60}
  ]}}
```

`POST /api/v1/patients/lookup` body `{"cid": "1100000000016"}`

```json
{"ok": true, "data": {
  "patient": {
    "hn": "0012345",
    "name": "นายสมชาย ใจ***",
    "sex": "1",
    "age": 52,
    "right_group": "UC",
    "right_name": "หลักประกันสุขภาพแห่งชาติ (บัตรทอง)",
    "right_source": "HOSXP",
    "nhso": {"checked": false, "reason": "DISABLED", "message": "ยังไม่ได้เปิดการเช็กสิทธิ์กับ สปสช."}
  },
  "free": [
    {"rule_id": 1, "item_code": "FBS", "item_name": "ระดับน้ำตาลในเลือด (FBS)",
     "package_id": 1, "package_name": "PKG01 ตรวจสุขภาพ 35–59 ปี (บัตรทอง)",
     "need_fasting": 1, "prep_note": "งดน้ำงดอาหาร 8 ชั่วโมง",
     "nhso_status": "unverified", "nhso_service_id": null},
    {"rule_id": 3, "item_code": "CBC", "item_name": "ความสมบูรณ์ของเม็ดเลือด (CBC)",
     "package_id": 1, "package_name": "PKG01 ตรวจสุขภาพ 35–59 ปี (บัตรทอง)",
     "need_fasting": 0, "prep_note": null,
     "nhso_status": "unverified", "nhso_service_id": null}
  ],
  "notDue": [
    {"rule_id": 2, "item_code": "LIPID", "item_name": "ไขมันในเลือด (Cholesterol, HDL)",
     "package_id": 1, "package_name": "PKG01 ตรวจสุขภาพ 35–59 ปี (บัตรทอง)",
     "need_fasting": 0, "prep_note": null, "last_date": "2026-01-12", "next_date": "2031-01-12",
     "reason": "ROUND", "reason_text": "ยังไม่ครบรอบตรวจ"}
  ],
  "nhsoDenied": [],
  "existing": null
}}
```

- `sex` เป็นรหัส `"1"` ชาย `"2"` หญิง · `notDue` = ตรวจไปแล้วในรอบนี้ (`next_date` = วันที่ตรวจได้อีก)
- ตั้งแต่ v1.9.0 `notDue` มี `reason` และ `reason_text` (แสดงบนจอได้เลย): `ROUND` ยังไม่ครบรอบของเงื่อนไข · `FISCAL_YEAR` HOSxP มีผลรายการนี้แล้วในปีงบประมาณนี้ (จากแผนกใดก็ได้) · `RECENT_MONTHS` ผู้ป่วยคลินิกพิเศษมีผลแล้วภายใน 3 เดือน (โรงพยาบาลปรับจำนวนเดือนได้) · จองผ่าน `POST bookings` รายการเหล่านี้ได้ `ITEM_NOT_ELIGIBLE`
- ตัวอย่างนี้ปิดการเช็ก สปสช. (`nhso.checked: false`) รายการจึงเป็น `unverified` ทั้งหมด เมื่อเปิดเช็กแล้วรายการที่จับคู่ไว้จะเป็นเช่น `{"item_code": "CBC", ..., "nhso_status": "eligible", "nhso_service_id": "BK433"}` (ทดสอบกับ `hosxp4_test` แล้ว: LIPID → PP335, CBC → BK433)
- `existing` = นัดที่ยังไม่ถึงวัน รูปเดียวกับใบนัดด้านล่าง หรือ `null`

`GET /api/v1/slots?month=2027-01` (ตัดมา 3 ช่วง)

```json
{"ok": true, "data": [
  {"date": "2027-01-04", "period": "07:00-08:00", "capacity": 12, "left": 12, "closed": false},
  {"date": "2027-01-04", "period": "08:00-09:00", "capacity": 12, "left": 12, "closed": false},
  {"date": "2027-01-04", "period": "09:00-10:00", "capacity": 8, "left": 8, "closed": false}
]}
```

`POST /api/v1/bookings` → HTTP 201 (ตามโค้ด `Booking::slip`)

```json
{"ok": true, "data": {
  "booking_id": 1042,
  "hn": "0012345",
  "name": "นายสมชาย ใจ***",
  "right_name": "หลักประกันสุขภาพแห่งชาติ (บัตรทอง)",
  "date": "2027-01-12",
  "period": "07:00-08:00",
  "hospital_name": "โรงพยาบาลตัวอย่าง (ข้อมูลทดสอบ)",
  "location": "จุดตรวจสุขภาพ อาคารผู้ป่วยนอก ชั้น 1",
  "items": [
    {"rule_id": 1, "item_code": "FBS", "item_name": "ระดับน้ำตาลในเลือด (FBS)",
     "package_id": 1, "package_name": "PKG01 ตรวจสุขภาพ 35–59 ปี (บัตรทอง)",
     "need_fasting": 1, "prep_note": "งดน้ำงดอาหาร 8 ชั่วโมง",
     "nhso_status": "unverified", "nhso_service_id": null, "free": true},
    {"item_code": "HBA1C", "item_name": "น้ำตาลสะสม (HbA1c)", "package_id": null, "package_name": null,
     "free": false, "price": 150, "need_fasting": 0, "prep_note": null}
  ],
  "prep": ["งดน้ำงดอาหาร 8 ชั่วโมง", "นำบัตรประชาชนมาด้วย", "รายการเสริมชำระเงินที่การเงินในวันนัด"]
}}
```

ผิดพลาด เช่น เลขบัตรผิด checksum (HTTP 400) และไม่พบผู้ป่วย (HTTP 404)

```json
{"ok": false, "error": {"code": "CID_INVALID", "message": "เลขบัตรประชาชนไม่ถูกต้อง กรุณาตรวจสอบอีกครั้ง"}}
```

```json
{"ok": false, "error": {"code": "PATIENT_NOT_FOUND", "message": "ไม่พบข้อมูลในระบบโรงพยาบาล กรุณาติดต่อเจ้าหน้าที่"}}
```

## รหัสบริการ สปสช. ตามกลุ่มสิทธิ์ (ตั้งแต่ v1.3.0)

ตู้ส่ง `class_id` (กลุ่มสิทธิ์ของ สปสช. เช่น `SSS`, `AC`, `GNP`, `MDA`) มาถาม ได้รหัสบริการทั้งหมดในกลุ่ม พร้อมรายการ HOSxP ที่เจ้าหน้าที่จับคู่ไว้ในแท็บ Map รหัส สปสช. ไม่มีข้อมูลผู้ป่วย จึงไม่บันทึก audit log

| คำขอ | ผล |
|---|---|
| `GET /api/v1/nhso/classes` | กลุ่มสิทธิ์ทั้งหมด `[{class_id, class_name, count}]` |
| `GET /api/v1/nhso/services?class_id=SSS` | รหัสบริการในกลุ่ม · หลายกลุ่ม `?class_id=SSS,AC` |
| `POST /api/v1/nhso/services` `{"class_id": "SSS"}` | เหมือน GET · `class_id` เป็นอาร์เรย์ได้ `["SSS","AC"]` |

```json
{"ok": true, "data": {
  "classes": [{"class_id": "SSS", "class_name": "สิทธิประกันสังคม", "count": 5}],
  "count": 5,
  "services": [
    {"service_id": "PP334", "service_name": "ตรวจนับเม็ดเลือดอย่างสมบูรณ์ (CBC) (ประกันสังคม)",
     "class_id": "SSS", "class_name": "สิทธิประกันสังคม", "target_group": "ทั่วไป", "package_type": "General", "service_type": "ทั้งหมด",
     "ignored": false,
     "items": [{"type": 2, "type_name": "Lab", "code": 201, "name": "CBC"}]}
  ]}}
```

- `items` ว่าง = ยังไม่จับคู่ · `ignored: true` = เจ้าหน้าที่ตั้งว่าไม่เกี่ยวกับตู้
- รหัสเดียวอยู่ได้หลายกลุ่ม (`class_ids` เช่น BK356 = `["AB","AC"]`) · `class_id` = กลุ่มที่ถามซึ่งรหัสนี้อยู่
- `/nhso/classes` คืนกลุ่มที่เปิดใช้ทั้งหมด (จากตาราง `checkup_nhso_class`) รวมกลุ่มที่ยังไม่มีรหัสบริการ (`count: 0`)
- กลุ่มที่ไม่มีในระบบ = 404 `CLASS_NOT_FOUND` (`error.missing` = กลุ่มที่ไม่พบ, `error.classes` = กลุ่มที่มี) · ไม่ส่ง `class_id` = 400 `BAD_REQUEST`

## Package ของ HOSxP ตามกลุ่มสิทธิ์ (ตั้งแต่ v1.5.0)

ตู้ส่ง `class_id` มาถาม ได้ Package ที่เปิดใช้ใน HOSxP (`ckup_prog`) ที่มีรายการ (`ckup_prog_detail`) ของกลุ่มนั้น แต่ละ Package แสดงเฉพาะรายการที่อยู่ในกลุ่ม ไม่มีข้อมูลผู้ป่วย จึงไม่บันทึก audit log

| คำขอ | ผล |
|---|---|
| `GET /api/v1/nhso/packages?class_id=AC` | Package + รายการของกลุ่ม · หลายกลุ่ม `?class_id=AC,SSS` |
| `POST /api/v1/nhso/packages` `{"class_id": "AC"}` | เหมือน GET · `class_id` เป็นอาร์เรย์ได้ |

```json
{"ok": true, "data": {
  "classes": [{"class_id": "SSS", "class_name": "สิทธิประกันสังคม", "count": 5}],
  "count": 1,
  "packages": [
    {"package_id": 3, "package_name": "PKG03 ตรวจสุขภาพประกันสังคม 35+", "price": 0, "year": "2570", "item_count": 3,
     "items": [
       {"detail_id": 32, "type_id": 2, "type_name": "Lab", "items_code": 104, "name": "CBC", "qty": 1, "price": 90,
        "service_ids": ["PP334"], "rule_ids": [], "via": ["map"]}
     ]}
  ],
  "unmapped_service_ids": ["PP335", "PP337"]
}}
```

- รายการตรงกลุ่มเมื่อ (`via`):
  - `map` = จับคู่กับรหัสบริการของกลุ่มในแท็บ Map รหัส สปสช. เทียบระดับ lab (Lab Group ตรงด้วย lab ข้างใน · X-Ray เทียบรหัส) · `service_ids` = รหัสที่ตรง
  - `rule` = เงื่อนไขของรายการตั้ง "กลุ่มสิทธิ์ สปสช." เป็นกลุ่มนี้ · `package_rule` = เงื่อนไขของทั้ง Package ตั้งกลุ่มนี้ (`rule_ids` ติดลบ) · นับเฉพาะเงื่อนไขที่ยังใช้วันนี้
- `item_count` = รายการทั้งหมดใน Package · `items` = เฉพาะที่อยู่ในกลุ่มที่ถาม
- `unmapped_service_ids` = รหัสบริการในกลุ่มที่ยังไม่จับคู่ (ไปจับคู่ที่แท็บ Map รหัส สปสช.)
- การจับคู่เป็นระดับรายการ รายการเดียวกัน (เช่น CBC) อยู่หลาย Package ก็ขึ้นทุก Package · นี่เป็นข้อมูลอ้างอิงของ Package ไม่ใช่สิทธิ์รายบุคคล เช็กสิทธิ์ผู้ป่วยใช้ `patients/lookup`
- อ่าน HOSxP ไม่ได้ = 502 `HOSXP_QUERY`

## ส่งใบนัดเข้า HOSxP (ตั้งแต่ v1.6.0)

`POST /api/v1/bookings/{booking_id}/hosxp` body `{"cid":"<เลขบัตรของเจ้าของใบนัด>"}` ใช้หลังจองสำเร็จ ใบละครั้ง เขียน 5 ตารางของ HOSxP ใน transaction เดียว (ผิดตรงไหนย้อนทั้งหมด)

| ตาราง | แถว | ค่าที่ใส่ |
|---|---|---|
| `oapp` | 1 | `nextdate`/`nexttime`/`nexttime_end` = วันและช่วงเวลาที่จอง · `vn` = visit ล่าสุดของผู้ป่วย · `clinic`/`depcode`/`doctor`/`app_user` จากค่าตั้ง · `lab_list_text` = ชื่อรายการ Lab · `oapp_status_id` = 1 |
| `ckup_pre_visit` | 1 | วัน/เวลานัด, `ckup_pre_visit_prog_list` = Package ที่ใช้, `pttype` ของผู้ป่วย, สถานะ 1 รอส่งตรวจ, `ckup_pre_lab_order_num_list` = เลขใบ Lab ทั้งหมด |
| `ckup_pre_lab_head` | ใบละ 1 | แยกใบตามจุดบริการของรายการ (`ckup_prog_detail.ckup_service_id`) `form_name` = `CHECKUP-<ชื่อจุดบริการ>` · `oapp_id` ผูกกับนัด |
| `ckup_pre_lab_order_service` | รายการละ 1 | Lab Group = `PROFILE`, Lab = `ITEM` ราคา/icode จาก `ckup_prog_detail` (ว่างใช้ของแคตตาล็อก) |
| `ckup_pre_lab_order` | Lab ละ 1 | Lab Group แตกเป็น Lab ย่อยที่เปิดใช้ · `order_type` A · `confirm` N |

- ทางนี้ (ใบนัดจาก `POST /bookings`) ตู้ส่งแค่เลขใบนัดกับเลขบัตร ห้ามส่งรายการ/ราคา/รหัส Lab เอง (ตู้ที่จองเองส่งรายการได้ทาง `POST /appointments` ด้านล่าง) ระบบอ่านจากใบนัดที่จองไว้และ Package ของ HOSxP (รายการ → `checkup_rule.prog_detail_id`)
- เลขบัตรต้องเป็นของเจ้าของใบนัด ไม่ใช่ตอบ 404 `BOOKING_NOT_FOUND` (ไม่บอกว่าเลขใบนัดมีจริงไหม)
- ส่งซ้ำตอบ 409 `ALREADY_SENT` พร้อม `oapp_id` เดิม · ใบนัดที่ยกเลิกแล้วตอบ 409 `BOOKING_NOT_ACTIVE`
- `ckup_pre_visit.oapp_id` (ช่องเสริม ไม่มีใน HOSxP มาตรฐาน) ใส่เลขนัดคู่กันเมื่อฐานมีช่องนี้ ฐานที่ไม่มีข้ามไป · เพิ่มช่องด้วย `php tools/hosxp_pre_visit_oapp.php` (แสดง SQL) / `--apply` (ฐานใน `write_test_databases` เท่านั้น และเติมเลขนัดให้ชุดที่ส่งไว้) ฐานจริงต้องให้ทีม HOSxP อนุมัติก่อน
- รายการในใบนัดจำ `package_id` ไว้ ถ้า `ckup_prog_detail` ในฐานที่เขียนเป็นของ Package อื่น (กฎผูกไว้กับอีกฐาน) ตอบ 409 `PACKAGE_MISMATCH` และไม่เขียนเลย
- ทดสอบครบวงกับฐานทดสอบ: ตั้ง `rest_api.hosxp_read = 'direct'` (เฉพาะ REST) หรือ `hosxp_read = 'direct'` ระดับบนสุดของ `api/config.php` (ทั้งระบบ: หน้าเจ้าหน้าที่ ตู้ และ REST) ให้ lookup / packages / bookings อ่าน HOSxP จากฐานเดียวกับที่ส่งเข้า (`hosxp_direct`) และกฎต้องผูกกับ Package ของฐานนั้น
- X-Ray และรายการเสริมไม่อยู่ในใบ Lab แจ้งใน `skipped` · ไม่มีรายการไหนผูก Package เลยตอบ 422 `NOTHING_TO_SEND`
- เลข PK ขอจาก `get_serialnumber` แบบ HOSxP (`oapp_id`, `lab_order_number`, `ckup_pre_visit_id`, `ckup_pre_lab_order_service_id`) · ได้เลขที่มีอยู่แล้วระบบขอใหม่ (สูงสุด 20 ครั้ง) ฐานไม่มีฟังก์ชันนี้หรือได้เลขซ้ำครบ 20 ครั้ง ใช้เลขสูงสุด+1 (`max+1`)
- คำตอบบอกวิธีได้เลขของทุกช่องใน `id_methods` (ตั้งแต่ v1.7.1) และของแต่ละใบ Lab ใน `lab_orders[].id_method` · `id_method` เดิมคือของ `oapp_id` (คงไว้ให้ตู้รุ่นเก่า) · ช่องที่มีหลายเลขและได้ต่างวิธีรวมด้วยจุลภาค เช่น `"get_serialnumber,max+1"` · ใช้กับ `POST /appointments` ด้วย
- **ตอนนี้เขียนได้เฉพาะฐานใน `hosxp_direct.write_test_databases`** (403 `WRITE_NOT_ALLOWED`) ฐานจริงรอทีม HOSxP อนุมัติ
- ตั้งค่าใน `api/config.php` หัวข้อ `hosxp_visit` (`clinic` ต้องใส่ ไม่ใส่ตอบ 503 `VISIT_CONFIG`) และรันสคริปต์ `database/012_hosxp_visit_write.sql` (หรือปุ่มอัปเดตโครงสร้างในแท็บการเชื่อมต่อ)
- ทุกแถวที่เขียนจดเลขไว้ใน `checkup_hosxp_visit_write` ลบคืนได้ทางหน้าเจ้าหน้าที่ API `POST /api/staff/direct/visit-writes/{id}/delete` (ลบตามเลขที่จดไว้เท่านั้น) แล้วส่งใหม่ได้

ตัวอย่างคำตอบ (HTTP 201)

```json
{
  "ok": true,
  "data": {
    "booking_id": 1042,
    "database": "hosxp4_test",
    "oapp_id": 5120001,
    "ckup_pre_visit_id": 90,
    "id_method": "get_serialnumber",
    "id_methods": {"oapp_id": "get_serialnumber", "ckup_pre_lab_order_number": "get_serialnumber",
                   "ckup_pre_lab_order_service_id": "get_serialnumber", "ckup_pre_visit_id": "get_serialnumber"},
    "lab_orders": [
      { "ckup_pre_lab_order_number": 63414877, "id_method": "get_serialnumber", "form_name": "CHECKUP-01 - CHEMISTRY", "services": 3, "orders": 4 },
      { "ckup_pre_lab_order_number": 63414878, "id_method": "get_serialnumber", "form_name": "CHECKUP-02 - HEMATOLOGY", "services": 1, "orders": 1 }
    ],
    "skipped": [ { "item_name": "เอกซเรย์ปอด", "reason": "X-Ray ไม่อยู่ในใบสั่ง Lab" } ]
  }
}
```

## ส่งนัดพร้อมรายการด้วย JSON ไม่ผ่านใบนัด (ตั้งแต่ v1.7.0)

สำหรับโปรแกรมตู้ภายนอกที่มีขั้นเลือกรายการ จองเวลา และตรวจสิทธิ์ของตัวเองอยู่แล้ว ยิงครั้งเดียวจบ ไม่ต้องเรียก `POST /bookings` และไม่ต้องจำ `booking_id`

> **ระบบไม่ตรวจสิทธิ์ และไม่ตัดที่ว่างของช่วงเวลา** สำหรับเส้นทางนี้ ตู้ภายนอกรับผิดชอบเอง (ผู้ใช้อนุมัติ 18/12/2569) · ตู้ที่อยากให้ระบบตรวจสิทธิ์และกันจองเกินให้ใช้ `POST /bookings` แล้ว `bookings/{booking_id}/hosxp` ตามเดิม

| ขั้น | คำขอ | หมายเหตุ |
|---|---|---|
| (ครั้งแรก/เมื่อ Package เปลี่ยน) | `GET /api/v1/nhso/packages?class_id=...` | `items[].detail_id` ของแต่ละ Package คือรหัสที่ใช้ใน `items` (= `ckup_prog_detail_id` ของ HOSxP) |
| ส่งนัด | `POST /api/v1/appointments` | ได้ `oapp_id` (HTTP 201) เก็บไว้ใช้ยกเลิก |
| ยกเลิกนัด | `DELETE /api/v1/appointments/{oapp_id}` body `{"cid":"..."}` | ได้เฉพาะนัดที่ key เดียวกันส่ง และ HOSxP ยังไม่เริ่มตรวจ |

ตัวอย่างคำขอส่งนัด

```json
{
  "cid": "1100000000016",
  "date": "2027-01-12",
  "time_from": "07:00",
  "time_to": "08:00",
  "items": [11, 12, 13, 14],
  "ref": "KIOSK-A-000123",
  "note": "ข้อความสั้น (ไม่บังคับ)"
}
```

| ช่อง | บังคับ | ความหมาย |
|---|---|---|
| `cid` | ใช่ | เลขบัตรประชาชน 13 หลัก (ใน body เท่านั้น) |
| `date` | ใช่ | วันนัด `YYYY-MM-DD` วันนี้หรือหลังจากนี้ |
| `time_from` / `time_to` | ใช่ | `HH:MM` และ `time_to` ต้องหลัง `time_from` |
| `items` | ใช่ | `ckup_prog_detail_id` (= `detail_id` จาก `nhso/packages`) อย่างน้อย 1 รายการ (ไม่เกิน 200) รหัสซ้ำนับเป็นรายการเดียว · Lab เดียวกันจากหลาย Package สั่งครั้งเดียว (ตัวที่ซ้ำอยู่ใน `skipped`) |
| `ref` | ไม่ | เลขอ้างอิงของตู้ `A-Z a-z 0-9 . _ -` ไม่เกิน 64 ตัว ไม่ซ้ำกันต่อเครื่อง (ห้ามใช้เลขบัตรประชาชน) ส่งนัดเดิมซ้ำด้วย `ref` เดิม (เช่นเน็ตหลุดแล้วยิงใหม่) ได้เลขนัดเดิมใน 409 `ALREADY_SENT` ไม่สร้างนัดซ้ำ · `ref` เดิมแต่คนละผู้ป่วยหรือคนละวัน ตอบ 409 `REF_CONFLICT` (ไม่ใช่สำเร็จ) |
| `note` | ไม่ | ต่อท้ายหมายเหตุนัด เก็บเฉพาะอักษรไทยและ ASCII หมายเหตุทั้งข้อความไม่เกิน 250 ตัว |

ตัวอย่างคำตอบ (HTTP 201)

```json
{
  "ok": true,
  "data": {
    "database": "hosxp4_test",
    "hn": "0012345",
    "date": "2027-01-12",
    "time_from": "07:00",
    "time_to": "08:00",
    "oapp_id": 5120002,
    "ckup_pre_visit_id": 91,
    "id_method": "get_serialnumber",
    "id_methods": {"oapp_id": "get_serialnumber", "ckup_pre_lab_order_number": "get_serialnumber",
                   "ckup_pre_lab_order_service_id": "get_serialnumber", "ckup_pre_visit_id": "get_serialnumber"},
    "lab_orders": [
      { "ckup_pre_lab_order_number": 63414879, "id_method": "get_serialnumber", "form_name": "CHECKUP-Chemistry", "services": 3, "orders": 5 },
      { "ckup_pre_lab_order_number": 63414880, "id_method": "get_serialnumber", "form_name": "CHECKUP-Hematology", "services": 1, "orders": 1 }
    ],
    "skipped": []
  }
}
```

- เขียนตารางชุดเดียวกับ "ส่งใบนัดเข้า HOSxP" ข้างบน (ราคา/icode จาก Package ของ HOSxP ไม่รับจากตู้) หมายเหตุนัด = `ส่งจากตู้ภายนอก <ชื่อเครื่อง> อ้างอิง <ref>`
- ทุกรหัสใน `items` ต้องอยู่ใน Package ที่เปิดใช้ของฐานที่เขียน รหัสไหนไม่ผ่าน ตอบ 422 `ITEM_NOT_IN_PACKAGE` พร้อม `error.items` และไม่เขียนอะไรเลย
- X-Ray ยังไม่อยู่ในใบ Lab (แจ้งใน `skipped`) · ไม่มีรายการ Lab เลยตอบ 422 `NOTHING_TO_SEND`
- ผู้ป่วยมีนัดจากทางนี้ในวันเดียวกันอยู่แล้ว ตอบ 409 `DUPLICATE_APPOINTMENT` (พร้อม `error.oapp_id`) ต้องยกเลิกนัดเดิมก่อน
- นัดที่ส่งทางนี้ขึ้นในแท็บนัดตรวจสุขภาพของหน้าเจ้าหน้าที่ ป้าย "ตู้ภายนอก <ชื่อเครื่อง>" ยืนยันนัดได้ตามปกติ
- **ตอนนี้เขียนได้เฉพาะฐานใน `hosxp_direct.write_test_databases`** (403 `WRITE_NOT_ALLOWED`) และต้องรัน `database/015_visit_write_direct.sql` (หรือปุ่มอัปเดตโครงสร้างในแท็บการเชื่อมต่อ)

ยกเลิกนัด: `DELETE /api/v1/appointments/{oapp_id}` body `{"cid":"<เลขบัตรของเจ้าของนัด>"}` ลบ oapp + ckup_pre_visit + ใบ Lab ล่วงหน้าด้วยเลขที่ระบบจดไว้เท่านั้น

```json
{ "ok": true, "data": { "oapp_id": 5120002, "booking_id": null,
  "deleted": { "ckup_pre_lab_order_service": 4, "ckup_pre_lab_order": 6, "ckup_pre_lab_head": 2, "ckup_pre_visit": 1, "oapp": 1 } } }
```

| รหัสข้อผิดพลาด | HTTP | เมื่อไร |
|---|---|---|
| `BAD_REQUEST` | 400 | `items` ว่าง/ไม่ใช่ตัวเลข, `ref` ผิดรูปแบบ |
| `BAD_DATE` | 400 | วันอดีต, เวลาไม่ใช่ `HH:MM`, `time_to` ไม่หลัง `time_from` |
| `CID_INVALID` / `PATIENT_NOT_FOUND` | 400 / 404 | เลขบัตรผิด / ไม่พบผู้ป่วย |
| `ITEM_NOT_IN_PACKAGE` | 422 | รหัสไม่อยู่ใน Package ที่เปิดใช้ (`error.items`) |
| `NOTHING_TO_SEND` / `NO_VISIT` | 422 | ไม่มีรายการ Lab / ผู้ป่วยยังไม่เคยมี visit |
| `ALREADY_SENT` | 409 | `ref` นี้ส่งแล้ว ผู้ป่วยและวันตรงกัน (`error.oapp_id`) ถือว่าสำเร็จได้ |
| `REF_CONFLICT` | 409 | `ref` นี้ถูกใช้กับนัดอื่น (ผู้ป่วยหรือวันไม่ตรง) ต้องใช้ `ref` ใหม่ |
| `DUPLICATE_APPOINTMENT` | 409 | มีนัดจากทางนี้วันเดียวกันแล้ว |
| `BUSY` | 409 | กำลังส่งนัดของผู้ป่วยรายนี้วันเดียวกันจากอีกคำขอ รอแล้วลองใหม่ |
| `APPOINTMENT_NOT_FOUND` | 404 | (ยกเลิก) ไม่ใช่นัดที่เครื่องนี้ส่งให้ผู้ป่วยรายนี้ในฐานที่ต่ออยู่ หรือยกเลิกไปแล้ว |
| `VISIT_STARTED` | 409 | (ยกเลิก) HOSxP เริ่มตรวจหรือลงทะเบียนนัดนี้แล้ว |
| `DELETE_MISMATCH` | 409 | (ยกเลิก) จำนวนแถวใน HOSxP ไม่ตรงกับที่จดไว้ ไม่ลบอะไร ติดต่อผู้ดูแล |
| `WRITE_NOT_ALLOWED` | 403 | (ส่งนัด) ฐานที่ต่ออยู่ไม่อยู่ในรายชื่อฐานทดสอบ |
| `SCHEMA_OUTDATED` | 503 | ฐานระบบตู้ยังไม่ได้รัน `database/015_visit_write_direct.sql` (ไม่เขียน HOSxP) |

## ยืนยันนัด + เปิด visit (ตั้งแต่ v1.8.0)

ตู้รับผู้ป่วย (เสียบบัตรเมื่อมาถึง) ยืนยันนัดตรวจสุขภาพและเปิด visit ได้ในคำขอเดียว ทำงานเหมือนปุ่ม "ยืนยัน + เปิด visit" ในแท็บนัดตรวจสุขภาพของหน้าเจ้าหน้าที่

`POST /api/v1/appointments/confirm`

```json
{ "cid": "1100000000016", "date": "2026-12-28", "oapp_id": 5120002, "open_visit": true }
```

| ช่อง | บังคับ | ความหมาย |
|---|---|---|
| `cid` | ใช่ | เลขบัตรของเจ้าของนัด |
| `date` | ไม่ | วันนัด `YYYY-MM-DD` ไม่ส่ง = วันนี้ |
| `oapp_id` | ไม่ | ระบุนัด ต้องส่งเมื่อผู้ป่วยมีหลายนัดตรวจสุขภาพวันเดียวกัน (ไม่ส่งตอบ 409 `MULTIPLE` พร้อม `error.oapp_ids`) |
| `open_visit` | ไม่ | `true` = เปิด visit + ใบ Lab ทันทีไม่รอถึงเวลานัด (ค่าตั้งต้น `false` = ยืนยันอย่างเดียว ระบบเปิด visit ตามเวลานัดเองถ้าเปิดงานตั้งเวลาไว้) |

ตัวอย่างคำตอบ (HTTP 200)

```json
{
  "ok": true,
  "data": {
    "database": "hosxp4_test",
    "appointment": { "pre_visit_id": 91, "oapp_id": 5120002, "hn": "0012345", "date": "2026-12-28", "time_from": "08:00", "time_to": "12:00" },
    "confirmed": [ { "pre_visit_id": 91, "hn": "0012345", "oapp_id": 5120002, "log_id": 40, "confirmed_at": "2026-12-28 07:41" } ],
    "skipped": [],
    "visit": {
      "opened": [ { "pre_visit_id": 91, "hn": "0012345", "vn": "691228074105", "log_id": 12, "labs": 2, "charges": 4, "charge_note": null } ],
      "skipped": [],
      "failed": []
    }
  }
}
```

- ยืนยันได้ทุกนัดตรวจสุขภาพของผู้ป่วยรายนี้ (นัดจากตู้ จากเจ้าหน้าที่ หรือที่ HOSxP สร้างเอง) ไม่จำกัดเฉพาะนัดที่ key นี้ส่ง · บันทึกผู้ยืนยันเป็น `api:<ชื่อเครื่อง>`
- ยืนยันไว้แล้ว = 200 ไม่เขียนซ้ำ `confirmed` ว่างและ `skipped[].reason = "ALREADY"` · ส่ง `open_visit: true` ซ้ำได้ ถ้าเปิดไปแล้วได้ `visit.skipped[].reason = "ALREADY_OPENED"` ไม่เปิด visit ซ้ำ
- เปิด visit ได้เฉพาะ **นัดวันนี้ที่ระบบตู้ส่งเข้า HOSxP** (ทาง `bookings/{id}/hosxp`, `appointments` หรือหน้าเจ้าหน้าที่) · เขียนชุดเดียวกับเปิด visit อัตโนมัติ (ovst, vn_stat, ovst_seq, visit_pttype, ckup_ovst, lab_head/lab_order/lab_order_service, opitemrece) vstdate/vsttime = วัน-เวลานัด · ยังไม่สั่ง X-ray
- ค่าใช้จ่าย (ตั้งแต่ v1.10.0): รายการ Lab ที่มีสิทธิ์รายการละ 1 แถวใน `opitemrece` สถานะลูกหนี้สิทธิ (`paidst` 02) `charges` = จำนวนรายการที่ลง · ผู้ป่วยไม่มีสิทธิ์ใน HOSxP หรือรายการไม่มีรหัสค่าใช้จ่าย = ไม่ลงรายการนั้น บอกเหตุผลใน `charge_note` (visit และใบ Lab เปิดตามปกติ)
- เปิดไม่ได้ การยืนยันยังสำเร็จ (HTTP 200) เหตุผลอยู่ใน `visit.skipped[]` / `visit.failed[]` / `visit.error`

| `visit.skipped[].reason` | ความหมาย |
|---|---|
| `NOT_TODAY` | ไม่ใช่นัดวันนี้ เปิดได้ในวันนัด |
| `ALREADY_OPENED` | ระบบนี้เปิด visit ของนัดนี้แล้ว |
| `HOSXP_OPENED` | เจ้าหน้าที่เปิด visit ตรวจสุขภาพของผู้ป่วยวันนี้ใน HOSxP แล้ว |
| `NOT_FROM_KIOSK` | นัดไม่ได้ส่งจากระบบตู้ (หรือใบนัดถูกยกเลิก) |
| `PRE_VISIT_STARTED` / `NOT_CONFIRMED` / `PATIENT_NOT_FOUND` | HOSxP เปิดจากนัดนี้แล้ว / ใบนัดปิดไปแล้ว / ไม่พบผู้ป่วย |
| `VISIT_UNDONE` / `VISIT_NO_SHOW` / `VISIT_FAILED` | เคยเปิดแล้วถูกยกเลิก / ปิดวันเป็นไม่มาตามนัด / เปิดไม่สำเร็จครบ 3 ครั้ง |

`visit.failed[].reason = "OPEN_FAILED"` = เขียนไม่สำเร็จ ย้อนทั้งหมด (ลองใหม่ได้ไม่เกิน 3 ครั้ง) · `visit.error.code` เช่น `WRITE_NOT_ALLOWED`, `BUSY` (อีกรอบกำลังเปิดอยู่ ลองใหม่), `SCHEMA_OUTDATED`, `NON_TRANSACTIONAL`

| รหัสข้อผิดพลาด | HTTP | เมื่อไร |
|---|---|---|
| `BAD_REQUEST` / `BAD_DATE` / `CID_INVALID` | 400 | `oapp_id` ไม่ใช่ตัวเลข, `open_visit` ไม่ใช่ true/false / วันที่ผิดรูปแบบ / เลขบัตรผิด |
| `PATIENT_NOT_FOUND` / `NOT_FOUND` | 404 | ไม่พบผู้ป่วย / ไม่พบนัดตรวจสุขภาพของผู้ป่วยวันนั้น |
| `MULTIPLE` | 409 | หลายนัดวันเดียวกัน ส่ง `oapp_id` (`error.oapp_ids`) |
| `WRITE_NOT_ALLOWED` | 403 | ฐานที่ต่ออยู่ไม่อยู่ในรายชื่อฐานทดสอบ (ไม่ยืนยันอะไร) |
| `NO_CONFIRM_FIELDS` | 422 | ตาราง oapp ของฐานนี้ไม่มีช่องยืนยันนัด |

## เช็กสิทธิ์ สปสช. (ตั้งแต่ v1.2.0)

เซิร์ฟเวอร์ระบบตู้เรียกบริการเช็กสิทธิ์ สปสช. เอง (ตั้งใน `api/config.php` → `nhso_check`) ทั้งตอน `patients/lookup` และ `bookings` โปรแกรมตู้ไม่ต้องเรียก สปสช. และส่งผลมาเองไม่ได้

- `patient.right_source = "NHSO"` = สิทธิ์จาก สปสช. ทับสิทธิ์ HOSxP (`maininscl` แปลงผ่าน `checkup_right_map`)
- `patient.nhso` = ผลเช็ก (`checked`, `maininscl`, `subinscl`, `hmain`, `service_ids`, `class_ids`) ไม่มีชื่อ เลขบัตร วันเกิดจาก สปสช.
- กฎที่ตั้ง "กลุ่มสิทธิ์ สปสช." (`nhso_class_id`) ฟรีเฉพาะผู้ป่วยที่ `class_ids` มีกลุ่มนั้น (เช็กไม่ได้ = ใช้กฎ HOSxP ถือว่าผ่าน)
- รายการใน `free` มี `nhso_status` และ `nhso_service_id`

| `nhso_status` | ความหมาย | ฟรี? |
|---|---|---|
| `eligible` | รายการจับคู่กับรหัสบริการ (แท็บ Map รหัส สปสช.) และ สปสช. ให้สิทธิ์ ณ วันนั้น · `nhso_service_id` = รหัสที่ใช้เคลม | ฟรี |
| `unmapped` | รายการยังไม่จับคู่กับรหัส สปสช. ใช้กฎ HOSxP | ฟรี |
| `unverified` | เช็ก สปสช. ไม่ได้ (`patient.nhso.checked = false`, `reason`) ใช้กฎ HOSxP · ตู้ควรขึ้น "ยังไม่ยืนยันกับ สปสช." | ฟรี |
| `not_eligible` | ผ่านกฎ HOSxP แต่ สปสช. ไม่ให้สิทธิ์ · อยู่ใน `nhsoDenied` ไม่อยู่ใน `free` | ไม่ฟรี (จองได้ `ITEM_NOT_ELIGIBLE`) |

ตอนจองเซิร์ฟเวอร์เช็กใหม่ และรหัสบริการต้องยังใช้ได้ ณ วันนัด (`end_date`) · ใบนัดเก็บ `nhso_service_id` ของแต่ละรายการ

## รูปแบบคำตอบ

สำเร็จ `{"ok": true, "data": ...}` · ผิดพลาด `{"ok": false, "error": {"code": "...", "message": "..."}}`
`message` เป็นภาษาไทยที่แสดงบนจอตู้ได้ทันที ให้โปรแกรมตู้ตัดสินใจจาก `code`

| code | HTTP | ความหมาย / ตู้ควรทำ |
|---|---|---|
| `UNAUTHORIZED` | 401 | ไม่มี key / key ผิด |
| `FORBIDDEN` | 403 | key นี้ใช้จาก IP นี้ไม่ได้ |
| `API_DISABLED` | 503 | ยังไม่ได้เปิด REST API |
| `CID_INVALID` | 400 | เลขบัตรผิด checksum ให้กรอกใหม่ |
| `PATIENT_NOT_FOUND` | 404 | ไม่มีในระบบ ให้ติดต่อเจ้าหน้าที่ |
| `DUPLICATE_HN` | 409 | เลขบัตรนี้มีหลาย HN ให้ติดต่อเจ้าหน้าที่ |
| `BIRTHDAY_MISSING` | 422 | ไม่มีวันเกิด ตรวจสิทธิ์ไม่ได้ |
| `BAD_DATE` | 400 | วันหรือช่วงเวลาไม่อยู่ในช่วงที่จองได้ |
| `NO_ITEMS` | 400 | ไม่ได้เลือกรายการ |
| `ITEM_NOT_ELIGIBLE` | 409 | รายการไม่ฟรี ณ วันนัด (`error.items` = ชื่อรายการ) ให้เลือกใหม่ |
| `ALREADY_BOOKED` | 409 | มีนัดอยู่แล้ว (ดู `existing` จาก lookup) |
| `SLOT_FULL` | 409 | ช่วงนี้เต็ม ให้โหลด slots ใหม่แล้วเลือกใหม่ |
| `BUSY` | 409 | อีกเครื่องกำลังจองให้คนเดียวกัน รอแล้วลองใหม่ |
| `AUDIT_LOG` | 503 | บันทึกการใช้งานไม่ได้ ระบบไม่ตอบข้อมูล ให้ติดต่อเจ้าหน้าที่ |
| `CLASS_NOT_FOUND` | 404 | ไม่มีกลุ่มสิทธิ์ (class_id) นี้ (`error.missing`, `error.classes`) |
| `BAD_REQUEST` | 400 | JSON หรือค่าที่ส่งผิดรูปแบบ (`error.field` = ช่องที่ผิด ถ้ามี) · เดือนของ slots ผิด |
| `HOSXP_QUERY` | 502 | อ่านข้อมูล HOSxP ไม่ได้ (nhso/packages) ให้ลองใหม่ / ติดต่อเจ้าหน้าที่ |
| `NOT_FOUND` | 404 | ไม่มี path นี้ |
| `CONFIG` | 500 | `api/config.php` ไม่มีหรือตั้งไม่ครบ ติดต่อผู้ดูแลระบบ |
| `SERVER_ERROR` | 500 | ระบบขัดข้อง |

รหัสเพิ่มเติมของ `POST /bookings/{booking_id}/hosxp`

| code | HTTP | ความหมาย |
|---|---|---|
| `BOOKING_NOT_FOUND` | 404 | ไม่พบใบนัด หรือใบนัดไม่ใช่ของเลขบัตรที่ส่งมา |
| `ALREADY_SENT` | 409 | ใบนัดนี้ส่งแล้ว (มี `oapp_id` เดิมในข้อความ) |
| `BOOKING_NOT_ACTIVE` | 409 | ใบนัดยกเลิกหรือมารับบริการแล้ว |
| `PACKAGE_MISMATCH` | 409 | รายการในใบนัดไม่ตรงกับ Package ของฐานที่เขียน (`error.items`) |
| `BUSY` | 409 | อีกเครื่องกำลังส่งใบนัดนี้ |
| `NOTHING_TO_SEND` | 422 | ไม่มีรายการที่ผูกกับ Package ของ HOSxP (`error.skipped`) |
| `NO_VISIT` | 422 | ผู้ป่วยยังไม่มี visit ใน `ovst` จึงผูกนัดไม่ได้ |
| `NO_TABLE` | 422 | ฐาน HOSxP ไม่มีตารางที่ต้องเขียน (`ckup_pre_*`) |
| `WRITE_NOT_ALLOWED` | 403 | ฐานที่ต่ออยู่ไม่อยู่ใน `hosxp_direct.write_test_databases` |
| `DIRECT_NOT_CONFIGURED` | 400 | ยังไม่ได้ตั้ง `hosxp_direct` |
| `DIRECT_CONNECT` | 502 | ต่อฐาน HOSxP ตรงไม่ได้ |
| `VISIT_CONFIG` | 503 | ค่าตั้ง `hosxp_visit` ไม่ครบ |
| `WRITE_FAILED` | 500 | เขียนไม่สำเร็จ ระบบย้อนทั้งชุดแล้ว |

## บันทึกการเรียกใช้ (audit log)

- ตาราง `checkup_api_log` (สคริปต์ `database/008_api_log.sql`) ดูได้ที่หน้าเจ้าหน้าที่ แท็บ **การเชื่อมต่อ** → "REST API สำหรับโปรแกรมตู้ภายนอก" กรองตามวันที่และ HN
- บันทึกทุกครั้งที่เช็กสิทธิ์ (`patients/lookup`) และจอง (`bookings`): เวลา, ชื่อเครื่อง, IP, ผล (HTTP + code), HN, เลขนัด · ไม่เก็บเลขบัตร
- บันทึกทุกครั้งที่ key ไม่ผ่าน (401/403) ชื่อเครื่องเป็นค่าว่าง ใช้ดูการเดา key
- health / config / slots ที่ key ผ่าน ไม่บันทึก (ไม่มีข้อมูลผู้ป่วย)
- ระบบเขียนแถวก่อนอ่านข้อมูลผู้ป่วย ถ้าเขียนไม่ได้ (เช่น ยังไม่ได้รันสคริปต์ 008) จะตอบ 503 `AUDIT_LOG` และไม่ส่งข้อมูล
- แถวที่ผล = 0 ("ไม่จบ") คือคำขอที่เริ่มแล้วแต่บันทึกผลไม่ได้
- ตั้งแต่สคริปต์ `011_api_log_json.sql` เก็บ JSON คำขอ (`request_json`) และคำตอบที่ส่งกลับ (`response_json` รวม error) ด้วย คลิกแถวในหน้าเจ้าหน้าที่เพื่อดู/คัดลอก · เลขบัตรถูกปิดก่อนบันทึก (ช่อง `cid` และตัวเลข 13 หลักทุกที่) · ไม่เก็บ API key · เกิน 60,000 ตัวอักษรตัดเก็บส่วนต้น · แถวก่อนรัน 011 ไม่มี JSON
- ตารางไม่ลบข้อมูลเอง ให้ลบตาม `created_at` ตามนโยบายเก็บข้อมูลของโรงพยาบาล

## ทดสอบด้วย curl (PowerShell ใช้ `curl.exe`)

```powershell
curl.exe -s http://localhost:8082/api/v1/health -H "X-API-Key: <key>"
```

```powershell
curl.exe -s -X POST http://localhost:8082/api/v1/patients/lookup -H "X-API-Key: <key>" -H "Content-Type: application/json" -d '{\"cid\":\"1100000000016\"}'
```

```powershell
curl.exe -s -X POST http://localhost:8082/api/v1/appointments -H "X-API-Key: <key>" -H "Content-Type: application/json" -d '{\"cid\":\"1100000000016\",\"date\":\"2027-01-12\",\"time_from\":\"07:00\",\"time_to\":\"08:00\",\"items\":[11,13],\"ref\":\"T-1\"}'
```

```powershell
curl.exe -s -X POST http://localhost:8082/api/v1/appointments/confirm -H "X-API-Key: <key>" -H "Content-Type: application/json" -d '{\"cid\":\"1100000000016\",\"open_visit\":true}'
```

```powershell
curl.exe -s -X DELETE http://localhost:8082/api/v1/appointments/<oapp_id> -H "X-API-Key: <key>" -H "Content-Type: application/json" -d '{\"cid\":\"1100000000016\"}'
```

เครื่องพัฒนา (`checkup_dev`) มี key ทดสอบชื่อ `dev-kiosk` อยู่ในคอมเมนต์ของ `api/config.php` แล้ว

## ตัวอย่าง C# (.NET)

```csharp
var http = new HttpClient { BaseAddress = new Uri("http://192.168.1.10:8082/api/v1/") };
http.DefaultRequestHeaders.Add("X-API-Key", apiKey);

var res = await http.PostAsJsonAsync("patients/lookup", new { cid });
var json = await res.Content.ReadFromJsonAsync<JsonElement>();
if (!json.GetProperty("ok").GetBoolean())
{
    var err = json.GetProperty("error");
    ShowMessage(err.GetProperty("message").GetString()); // ข้อความไทยพร้อมแสดง
    return;
}
var free = json.GetProperty("data").GetProperty("free");
```

## ข้อจำกัด

- ส่งใบนัดเข้า HOSxP (`bookings/{id}/hosxp`, `appointments`) เขียนได้เฉพาะฐานทดสอบ ฐานจริงรอทีม HOSxP อนุมัติ · หน้าเว็บตู้ยังไม่ส่ง นัดอยู่ใน `checkup_booking`
- ยกเลิกทาง API ได้เฉพาะนัดที่ส่งด้วย `POST /appointments` (ใบนัดจาก `POST /bookings` ยกเลิกที่หน้าเจ้าหน้าที่) · ยังไม่มี endpoint ดูนัดย้อนหลัง (ใบนัดเดิมได้จาก `existing` ของ lookup)
- `POST /appointments` ไม่ตรวจสิทธิ์และไม่ตัดที่ว่าง: นัดทางนี้ไม่ลดจำนวนที่ว่างใน `GET /slots`
- ใช้ http ใน LAN ของโรงพยาบาลเท่านั้น ถ้าเปิดออกนอกเครือข่ายต้องใช้ https
