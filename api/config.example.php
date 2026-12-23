<?php
// คัดลอกไฟล์นี้เป็น api/config.php แล้วแก้ค่าให้ตรงกับเครื่อง
// ค่าตั้งต้นเป็นค่าปลอดภัยสำหรับระบบจริง เครื่องพัฒนาให้ตั้ง name = 'checkup_dev',
// demo_today = '2026-12-16' และ demo_mode = true (ข้อมูลจำลองอิงวันที่นี้)
return [
    // ฐานข้อมูล: ระบบจริงชี้ไปที่ฐาน HOSxP (ตาราง checkup_ อยู่ในฐานเดียวกัน) ด้วยผู้ใช้ที่
    // อ่านตาราง HOSxP ได้อย่างเดียว และเขียนได้เฉพาะตาราง checkup_
    // ฐานของระบบตู้ (ตาราง checkup_ และอ่าน HOSxP ฐานตรง) driver: 'mysql' (ค่าตั้งต้น) หรือ 'pgsql' สำหรับ HOSxP ที่ใช้ PostgreSQL
    // pgsql: port 5432 · pass ว่าง = ให้ libpq อ่านจาก PGPASSWORD / pgpass.conf · สร้างตารางด้วย tools/pg_sql.php หรือปุ่มในแท็บการเชื่อมต่อ
    'db' => [
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'checkup_dev',
        'user' => 'root',
        'pass' => '',
    ],

    'timezone' => 'Asia/Bangkok',

    // true = เปิดเฉพาะการตั้งค่าและ Slot นัด: ปิด API ตู้ (api/kiosk, api/v1) นัดตรวจ เปิด visit ตรวจเคลม และไม่สร้างตารางของส่วนนั้น
    // เปิดกลับ: ตั้งเป็น false แล้วกดอัปเดตโครงสร้างในแท็บการเชื่อมต่อ
    'settings_only' => true,
    // เมนู "การเชื่อมต่อ" ซ่อนอยู่ในโหมดนี้ ตั้งเป็น true เมื่อต้องเข้าไปตั้งค่าฐานหรืออัปเดตโครงสร้าง
    'show_connection' => false,

    // วันที่ใช้แทน "วันนี้" เพื่อให้การสาธิตได้ผลคงที่ ระบบจริงต้องเป็น null
    'demo_today' => null,

    // โหมดสาธิต: ตู้แสดงแผงจำลองเสียบบัตรพร้อมผู้ป่วยตัวอย่าง ระบบจริงต้องเป็น false
    // (ระบบเปิดให้เฉพาะเมื่อชื่อฐานลงท้าย _dev หรือ _test)
    'demo_mode' => false,
    // เลขบัตร (ผ่าน checksum) ที่ไม่มีในระบบ ใช้สาธิตกรณีไม่พบผู้ป่วย
    'demo_unknown_cid' => '1100000000997',

    // IP ที่เรียก API ตู้ได้ (เครื่องตู้) ว่าง = ไม่จำกัด · ใส่ช่วงแบบ CIDR ได้ เช่น '10.91.114.0/24'
    'kiosk_allow_ips' => ['127.0.0.1', '::1'],

    // agent อ่านบัตรประชาชนบนเครื่องตู้ (ตอบ {"cid":"..."} เมื่อเสียบบัตร) ว่าง = ใช้แป้นกรอกเลขบัตร
    'card_reader_url' => '',

    // เขียนนัดลงตาราง oapp ของ HOSxP (รอทีม HOSxP อนุมัติ) ต้องเป็น false จนกว่าจะอนุมัติ
    'oapp_write_enabled' => false,

    // ตู้เลือกวันนัดได้กี่เดือน (นับเดือนนี้)
    'booking_months' => 3,

    // อายุ session ของตู้หลังเสียบบัตร (นาที)
    'kiosk_session_minutes' => 10,

    // BMS Session: เจ้าหน้าที่เปิดหน้าจาก HOSxP (?bms-session-id=...) แล้วหน้าเจ้าหน้าที่อ่าน HOSxP ผ่าน /api/sql
    // (อ่านอย่างเดียว ตู้ยังอ่านฐานตรงตาม db) hospital_code = รหัส รพ. 5 หลักที่อนุญาต ว่าง = ปิดการล็อกอินแบบนี้
    // ล็อกอินครั้งแรกแล้วระบบจะบอกรหัสของ session ให้คัดลอกมาใส่
    'bms_session' => [
        'hospital_code' => '',
        'paste_url' => 'https://hosxp.net/phapi/PasteJSON',
        'timeout' => 20,
        'max_hours' => 12,
    ],

    // ฐาน HOSxP ตรง สำหรับ "ทดสอบ" บันทึกนัดลง oapp (แท็บการเชื่อมต่อในหน้าเจ้าหน้าที่) driver = mysql หรือ pgsql
    // write_test_databases = ชื่อฐานที่ยอมให้เขียน (ตรวจกับชื่อฐานจริงก่อนเขียนทุกครั้ง) ห้ามใส่ฐาน HOSxP ที่ใช้งานจริง
    // 'bms' = หน้าเจ้าหน้าที่อ่าน HOSxP ผ่าน BMS Session เท่านั้น · เปิด Slot / แก้ Package เขียนทาง hosxp_direct เมื่อเป็นฐานเดียวกับ session
    //         (ตู้และ REST API ไม่มี session จึงอ่าน hosxp_direct) ต้องตั้ง bms_session.hospital_code ด้วย
    // 'direct' = หน้าเจ้าหน้าที่ ตู้ และ REST API อ่านตาราง HOSxP ทั้งหมดจาก hosxp_direct · '' = แบบเดิม
    // (ล็อกอินบัญชีระบบ = ฐาน db, ล็อกอิน BMS Session = เบราว์เซอร์อ่านผ่าน /api/sql)
    'hosxp_read' => '',

    'hosxp_direct' => [
        'driver' => 'mysql',
        'host' => '',
        'port' => 3306,
        'name' => '',
        'user' => '',
        'pass' => '',
        // user/pass ใส่แบบเข้ารหัส enc:v1:... ได้ (รูปแบบเดียวกับ config.bat ของเครื่องมือ BMS) คู่กับ key_file
        'key_file' => '',
        'write_test_databases' => [],
    ],

    // Slot นัด = ตารางคิวของ HOSxP (opd_queue_schedule / opd_qs_slot / opd_qs_slot_summary) แบบ slot-admin
    // clinic = clinic_code ของตาราง · doctor_code = รหัสในตารางคิว (รูปตาม tmpl_type: 1 แพทย์ / 2 คลินิก = รหัสคลินิก / 3 'คลินิก:แพทย์')
    // prefix = อักษรนำเลขคิวเมื่อ HOSxP ไม่ได้ตั้ง (opd_qs_clinic_doctor_prefix / clinic.queue_prefix)
    // เปิด/แก้ตาราง และตู้จองคิว เขียนได้เฉพาะฐานใน hosxp_direct.write_test_databases
    // ตั้งจากหน้าจอได้ที่แท็บ Slot นัด การ์ด "คลินิกของตู้" (ทับ clinic ตรงนี้ และ clinic/depcode ของ hosxp_visit)
    'hosxp_slot' => [
        'clinic' => '',
        'doctor_code' => '',       // ว่าง = ใช้รหัสคลินิก
        'tmpl_type' => 2,
        'prefix' => 'CK',
    ],

    // ค่าที่ใส่ในแถว HOSxP ตอนตู้ส่งใบนัดเข้า HOSxP (REST POST /api/v1/bookings/{id}/hosxp เขียน oapp + ckup_pre_visit +
    // ckup_pre_lab_head/order/order_service) เขียนได้เฉพาะฐานใน hosxp_direct.write_test_databases
    // clinic ต้องใส่ (oapp.clinic) · depcode/doctor ใส่ใน oapp, ckup_pre_visit และใบสั่ง Lab · staff = loginname ผู้บันทึก
    // service_type_id = ckup_service_type (1 ก่อนเข้างาน 2 ประจำปี 3 Walk-in) · hospital_department_id ของใบสั่ง Lab (ว่างได้)
    // เปิด visit อัตโนมัติตามเวลานัด (ขั้นที่ 1: visit + ใบ Lab ตามสิทธิ์) เฉพาะฐานใน hosxp_direct.write_test_databases
    // งานตั้งเวลา: php tools/open_visits.php ทุก 5 นาที · ovst_key เว้นว่าง ห้ามใช้กับฐานจริงจนทีม HOSxP ยืนยัน
    'open_visit' => [
        'enabled' => false,        // เปิดใช้งานอัตโนมัติ
        'lead_minutes' => 0,       // เปิดก่อนเวลานัดกี่นาที (0 = ตรงเวลา)
        'depcode' => null,         // แผนกถ้าใบนัดไม่มี ckup_pre_visit_depcode
        'doctor' => null,          // แพทย์ถ้าใบนัดไม่มี
        'spclty' => null,
        'hcode' => null,           // ว่าง = อ่านจาก opdconfig ของ HOSxP
        'ovstist' => '00',
        'staff' => 'kiosk',
        'close_day_at' => '20:00', // หลังเวลานี้ ยกเลิก visit ที่ระบบเปิดวันนี้และยังไม่มีอะไรเกิดขึ้น (คนไม่มา)
    ],
    'hosxp_visit' => [
        'clinic' => '',
        'depcode' => '',
        'doctor' => '',
        'staff' => 'kiosk',
        'service_type_id' => 2,
        'hospital_department_id' => null,
    ],

    // REST API v1 สำหรับโปรแกรมตู้ภายนอก (docs/rest-api.md) clients ว่าง = ปิด
    // สร้าง key: php tools/new_api_key.php <ชื่อเครื่อง> แล้วคัดลอกบรรทัดที่ได้มาใส่ใน clients (เก็บแค่ sha256 ของ key)
    // ips = IP ที่ใช้ key นี้ได้ (ว่าง = ทุกเครื่อง) · cors_origins ใช้เมื่อเรียกจากหน้าเว็บโดเมนอื่นเท่านั้น ('*' = ทุกที่)
    'rest_api' => [
        'clients' => [
            // 'kiosk-opd-1' => ['key_sha256' => '<sha256 ของ key>', 'ips' => ['192.168.1.50']],
        ],
        'cors_origins' => [],
        // 'direct' = REST อ่านผู้ป่วย/Package/ประวัติ Lab จากฐาน HOSxP ตรง (hosxp_direct) ฐานเดียวกับที่ส่งใบนัดเข้า
        // ใช้ทดสอบครบวงกับฐานทดสอบ · 'db' (ค่าตั้งต้น) = อ่านจากฐานใน db (ใช้งานจริงตาราง checkup_ อยู่ในฐาน HOSxP เดียวกัน)
        'hosxp_read' => 'db',
    ],

    // เช็กสิทธิ์ออนไลน์กับ สปสช. จากเซิร์ฟเวอร์นี้ (ตู้/โปรแกรมภายนอกไม่เรียกเอง) ตอนเสียบบัตรและตอนจอง
    // คำตอบต้องเป็นรูปแบบ {"status":"200","JsonContent":{maininscl, subinscl, hmain, service_list:[...]}}
    // เช็กไม่ได้ (ปิด / หมดเวลา / ตอบผิด) = ตู้แสดงรายการตามกฎ HOSxP พร้อมแจ้ง "ยังไม่ยืนยันกับ สปสช."
    // url: {cid} = เลขบัตร (ใช้กับ GET) · POST ส่ง {"<body_field>": "<เลขบัตร>"} · mode 'fake' = จำลอง ใช้ได้เฉพาะฐาน _dev/_test
    'nhso_check' => [
        'enabled' => false,
        'mode' => 'http',
        'url' => '',
        'method' => 'POST',
        'body_field' => 'pid',
        'headers' => [
            // 'Authorization: Bearer <token>',
        ],
        'timeout' => 5,
        'verify_ssl' => true,
    ],

    // เช็ก Package ของผู้ป่วยกับ สปสช. (แท็บ "เช็ก Package กับ สปสช.") ผ่าน API กรมธรรม์รายบุคคล PHR v2.5.6
    // ยิง benefit/getlist + quotaPP/getlist + servicePP/getlist (POST) พร้อม header Phr-Api-Key / KeyId ที่ สปสช. ออกให้
    // คีย์อยู่ที่นี่เท่านั้น ไม่ส่งให้เบราว์เซอร์ · mode 'fake' = จำลอง ใช้ได้เฉพาะฐานชื่อลงท้าย _dev / _test
    'nhso_phr' => [
        'enabled' => false,
        'mode' => 'http',
        'base_url' => 'https://tnhsoapi.nhso.go.th/m/v1/api/phr/', // Test Zone ตามคู่มือ
        'api_key' => '',   // Phr-Api-Key
        'key_id' => '',    // KeyId
        'timeout' => 25, // วินาทีต่อเส้น (สปสช. ช้าบางช่วง) รอเชื่อมต่อไม่เกิน 15
        'verify_ssl' => true,
    ],

    // บัญชีเจ้าหน้าที่ทดสอบ สร้างโดย tools/setup_db.php (เฉพาะฐาน _dev/_test)
    'dev_staff' => [
        'username' => 'admin',
        'password' => 'change-me-1234',
        'display_name' => 'ผู้ดูแลระบบ (ทดสอบ)',
    ],
];
