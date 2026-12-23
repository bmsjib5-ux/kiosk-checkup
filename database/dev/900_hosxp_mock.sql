-- ตาราง HOSxP จำลอง (ย่อ) สำหรับเครื่องพัฒนาเท่านั้น ห้ามรันบนฐาน HOSxP จริง
-- ชื่อตาราง/คอลัมน์/ชนิดตรงกับ HOSxP v3 (hosv3) เฉพาะคอลัมน์ที่ระบบ CheckUP อ่าน

CREATE TABLE IF NOT EXISTS patient (
  hn       VARCHAR(9)   NOT NULL PRIMARY KEY,
  cid      VARCHAR(13)  NULL,
  pname    VARCHAR(25)  NULL,
  fname    VARCHAR(100) NULL,
  lname    VARCHAR(100) NULL,
  birthday DATE         NULL,
  sex      CHAR(1)      NULL,
  pttype   CHAR(2)      NULL,
  death    CHAR(1)      NULL,
  KEY ix_cid (cid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS pttype (
  pttype       CHAR(2)      NOT NULL PRIMARY KEY,
  name         VARCHAR(250) NULL,
  isuse        CHAR(1)      NULL,
  hipdata_code VARCHAR(6)   NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS ovst (
  vn       VARCHAR(13) NOT NULL PRIMARY KEY,
  hn       VARCHAR(9)  NOT NULL,
  vstdate  DATE        NOT NULL,
  vsttime  TIME        NULL,
  pttype   CHAR(2)     NULL,
  main_dep CHAR(3)     NULL,
  hos_guid     VARCHAR(38) NULL,
  doctor       VARCHAR(7)  NULL,
  oqueue       INT         NULL,
  ovstist      CHAR(2)     NULL,
  spclty       CHAR(2)     NULL,
  hcode        VARCHAR(5)  NULL,
  cur_dep      CHAR(3)     NULL,
  cur_dep_busy CHAR(1)     NULL,
  cur_dep_time TIME        NULL,
  visit_type   CHAR(1)     NULL,
  staff        VARCHAR(25) NULL,
  ovst_key     VARCHAR(50) NULL,
  KEY ix_hn (hn),
  KEY ix_vstdate (vstdate)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS lab_items (
  lab_items_code           INT           NOT NULL PRIMARY KEY,
  lab_items_name           VARCHAR(250)  NULL,
  lab_items_sub_group_code INT           NULL,   -- กลุ่ม Lab (Lab Group / Profile)
  service_price            DECIMAL(12,2) NULL,
  icode                    VARCHAR(7)    NULL,
  lab_items_normal_value   VARCHAR(200)  NULL,
  lab_items_group          INT           NULL,
  specimen_code            INT           NULL,   -- ชนิดสิ่งส่งตรวจ
  active_status            CHAR(1)       NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS lab_head (
  lab_order_number INT         NOT NULL PRIMARY KEY,
  vn               VARCHAR(13) NULL,
  hn               VARCHAR(9)  NULL,
  order_date       DATE        NULL,
  report_date      DATE        NULL,
  confirm_report   CHAR(1)     NULL,
  department       VARCHAR(5)  NULL,
  doctor_code            VARCHAR(7)   NULL,
  order_time             TIME         NULL,
  form_name              VARCHAR(200) NULL,
  sub_group_list         VARCHAR(200) NULL,
  order_department       VARCHAR(3)   NULL,
  hospital_department_id INT          NULL,
  order_staff            VARCHAR(25)  NULL,
  receive_date           DATE         NULL,
  KEY ix_vn (vn),
  KEY ix_hn (hn)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS lab_order (
  lab_order_number INT          NOT NULL,
  lab_items_code   INT          NOT NULL,
  lab_order_result VARCHAR(250) NULL,
  confirm          CHAR(1)      NULL,
  lab_items_sub_group_code INT          NULL,
  lab_items_name_ref       VARCHAR(150) NULL,
  order_type               CHAR(1)      NULL,
  staff_lock_result        CHAR(1)      NULL,
  hos_guid                 VARCHAR(38)  NULL,
  PRIMARY KEY (lab_order_number, lab_items_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS holiday (
  holiday_date DATE         NOT NULL PRIMARY KEY,
  day_name     VARCHAR(250) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ตารางนัดและรหัสที่ใช้ทดสอบบันทึกนัด (แท็บ "การเชื่อมต่อ") เฉพาะคอลัมน์ที่ใช้
CREATE TABLE IF NOT EXISTS oapp (
  oapp_id        INT          NOT NULL PRIMARY KEY,
  hn             VARCHAR(9)   NOT NULL,
  vn             VARCHAR(13)  NOT NULL,
  vstdate        DATE         NULL,
  nextdate       DATE         NOT NULL,
  nexttime       TIME         NULL,
  clinic         CHAR(3)      NOT NULL,
  depcode        CHAR(3)      NULL,
  doctor         VARCHAR(15)  NULL,
  note           VARCHAR(250) NULL,
  app_cause      VARCHAR(250) NULL,
  app_user       VARCHAR(30)  NULL,
  oapp_status_id INT          NULL,
  nexttime_end   TIME         NULL,
  lab_list_text  TEXT         NULL,
  entry_date     DATE         NULL,
  entry_time     TIME         NULL,
  oapp_confirm_type_id  INT          NULL,  -- ยืนยันนัด: oapp_confirm_type 1 ยืนยันแล้ว 2 รอยืนยัน
  oapp_confirm_datetime DATETIME     NULL,
  oapp_confirm_method   VARCHAR(15)  NULL,
  oapp_confirm_note     VARCHAR(150) NULL,
  opd_qs_slot_id        INT          NULL,  -- คิวใน opd_qs_slot ที่นัดนี้จอง (ตารางคิว HOSxP)
  opd_queue_slot_id     INT          NULL,
  KEY ix_hn (hn)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS clinic (
  clinic        CHAR(3)      NOT NULL PRIMARY KEY,
  name          VARCHAR(150) NULL,
  active_status CHAR(1)      NULL,
  queue_prefix  VARCHAR(5)   NULL,
  chronic       CHAR(1)      NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ทะเบียนคลินิกพิเศษ (เช็กประวัติตรวจ: ผู้ป่วยคลินิกโรคเรื้อรังใช้เกณฑ์เดือนแทนปีงบ)
CREATE TABLE IF NOT EXISTS clinicmember (
  clinicmember_id         INT         NOT NULL PRIMARY KEY,
  hn                      VARCHAR(9)  NOT NULL,
  clinic                  CHAR(3)     NOT NULL,
  regdate                 DATE        NULL,
  dchdate                 DATE        NULL,
  discharge               CHAR(1)     NULL,
  clinic_member_status_id INT         NULL,
  KEY ix_hn (hn)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS kskdepartment (
  depcode        CHAR(3)      NOT NULL PRIMARY KEY,
  department     VARCHAR(150) NULL,
  depcode_active CHAR(1)      NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS officer (
  officer_id          INT         NOT NULL PRIMARY KEY,
  officer_login_name  VARCHAR(30) NULL,
  officer_name        VARCHAR(150) NULL,
  officer_doctor_code VARCHAR(15) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------- Package ตรวจสุขภาพ (ทะเบียนเวชศาสตร์ป้องกันฯ ของ HOSxP) ----------
CREATE TABLE IF NOT EXISTS lab_items_sub_group (
  lab_items_sub_group_code INT           NOT NULL PRIMARY KEY,
  lab_items_sub_group_name VARCHAR(150)  NULL,
  group_price              DECIMAL(12,2) NULL,
  group_icode              VARCHAR(7)    NULL,
  specimen_code            INT           NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- สมาชิกกลุ่ม Lab (Profile) อีกทางหนึ่ง: lab ที่กลุ่มหลักใน lab_items เป็นกลุ่มอื่นก็อยู่ใน Profile นี้ได้
CREATE TABLE IF NOT EXISTS lab_items_sub_group_list (
  lab_items_sub_group_code INT          NOT NULL,
  lab_items_code           INT          NOT NULL,
  hos_guid                 VARCHAR(38)  NULL,
  id                       INT          NULL,
  PRIMARY KEY (lab_items_sub_group_code, lab_items_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS xray_items (
  xray_items_code INT           NOT NULL PRIMARY KEY,
  xray_items_name VARCHAR(150)  NULL,
  service_price   DECIMAL(12,2) NULL,
  icode           VARCHAR(7)    NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS ckup_prog (
  ckup_prog_id     INT           NOT NULL PRIMARY KEY,
  ckup_prog_name   VARCHAR(250)  NULL,
  ckup_prog_price  DECIMAL(12,3) NULL,
  ckup_prog_icode  VARCHAR(7)    NULL,
  ckup_prog_date   DATE          NULL,
  ckup_prog_year   VARCHAR(4)    NULL,
  ckup_prog_active CHAR(1)       NULL,
  last_update      DATETIME      NULL,
  -- ค่าตั้งของ Package ในหน้าจอ HOSxP (THOSxPCheckUpProgramEntryForm)
  ckup_prog_income      CHAR(3)  NULL,
  ckup_split_lab_form   CHAR(1)  NULL,   -- Y = แยกใบ Lab เมื่อในรายการตรวจมี Lab
  ckup_split_detail     CHAR(1)  NULL,   -- Y = แยกรายการค่าใช้จ่ายตามรายการ
  ckup_check_order      CHAR(1)  NULL,   -- Y = ตรวจสอบ Order ก่อนสั่ง
  ckup_split_lab_option CHAR(3)  NULL,   -- SEV = แยกตามบริการตรวจ
  ckup_receive_charge   CHAR(1)  NULL,   -- Y = คิดเงินเมื่อรับ Lab/X-Ray, N = เมื่อสั่ง
  ckup_prog_use_sex     CHAR(1)  NULL,   -- Y = ตรวจสอบเพศผู้รับบริการก่อนสั่ง
  ckup_prog_sex_id      CHAR(1)  NULL,   -- เพศที่สั่งได้ 1 ชาย 2 หญิง
  paidst                CHAR(2)  NULL,   -- ประเภทการชำระเงิน
  ckup_prog_use_paidst  CHAR(1)  NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS ckup_prog_detail_type (
  ckup_prog_detail_type_id   INT         NOT NULL PRIMARY KEY,
  ckup_prog_detail_type_name VARCHAR(50) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- items_code ตามประเภท: 2 Lab = lab_items_code, 3 Lab Group = lab_items_sub_group_code, 4 X-Ray = xray_items_code
CREATE TABLE IF NOT EXISTS ckup_prog_detail (
  ckup_prog_detail_id         INT           NOT NULL PRIMARY KEY,
  ckup_prog_id                INT           NULL,
  ckup_prog_detail_type_id    INT           NULL,
  ckup_prog_detail_qty        DECIMAL(12,3) NULL,
  last_update                 DATETIME      NULL,
  nondrug_icode               VARCHAR(7)    NULL,
  ckup_prog_detail_price      DECIMAL(12,3) NULL,
  ckup_prog_detail_unit       VARCHAR(20)   NULL,
  ckup_prog_detail_items_code INT           NULL,
  ckup_service_id             INT           NULL,   -- จุดบริการของรายการ
  item_link_code              VARCHAR(250)  NULL,   -- รหัสเชื่อมโยง
  KEY ix_prog (ckup_prog_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- จุดบริการตรวจ (Chemistry / Hematology ...) + แคตตาล็อกรายการ + ห้องตรวจ + จุดบริการที่ Package ใช้
CREATE TABLE IF NOT EXISTS ckup_service (
  ckup_service_id     INT          NOT NULL PRIMARY KEY,
  ckup_service_name   VARCHAR(250) NULL,
  ckup_service_active CHAR(1)      NULL,
  staff               VARCHAR(150) NULL,
  last_update         DATETIME     NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS ckup_service_detail (
  ckup_service_detail_id   INT        NOT NULL PRIMARY KEY,
  nondrug_icode            VARCHAR(7) NULL,
  ckup_service_id          INT        NULL,
  ckup_prog_detail_type_id INT        NULL,
  ckup_service_items_code  INT        NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS ckup_room_service (
  ckup_room_service_id INT     NOT NULL PRIMARY KEY,
  ckup_service_id      INT     NULL,
  depcode              CHAR(3) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS ckup_prog_service (
  ckup_prog_service_id INT     NOT NULL PRIMARY KEY,
  ckup_service_id      INT     NULL,
  ckup_prog_id         INT     NULL,
  ckup_mobile_link     CHAR(1) NULL      -- หน้าจอ HOSxP: ส่ง HL7
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- นัดตรวจสุขภาพล่วงหน้า (หน้าจอ HOSxP ลงทะเบียนตรวจสุขภาพล่วงหน้า) + ใบสั่ง Lab ล่วงหน้า แยกใบตามจุดบริการ
-- REST POST /api/v1/bookings/{id}/hosxp เขียนตารางเหล่านี้ (เฉพาะฐานทดสอบ)
CREATE TABLE IF NOT EXISTS ckup_pre_visit (
  ckup_pre_visit_id           INT          NOT NULL PRIMARY KEY,
  ckup_pre_visit_vstdate      DATE         NULL,
  ckup_pre_visit_vsttime      TIME         NULL,
  ckup_pre_visit_prog_list    VARCHAR(255) NULL,
  pttype                      CHAR(3)      NULL,
  patient_hn                  VARCHAR(13)  NULL,
  last_update                 DATETIME     NULL,
  staff                       VARCHAR(255) NULL,
  ckup_service_type_id        INT          NULL,
  ckup_visit_status_type_id   INT          NULL,
  ckup_pre_visit_prog_id      INT          NULL,
  ckup_pre_visit_add_date     DATE         NULL,
  ckup_pre_visit_depcode      CHAR(3)      NULL,
  ckup_pre_visit_doctor       VARCHAR(6)   NULL,
  ckup_pre_visit_note         VARCHAR(255) NULL,
  ckup_pre_lab_order_number   INT          NULL,
  ckup_ovst_id                INT          NULL,
  ckup_pre_lab_order_num_list VARCHAR(250) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- สถานะนัดตรวจสุขภาพ (1 รอตรวจ 2 กำลังตรวจ 3 รอผล 4 รายงานผล) หน้าเจ้าหน้าที่แท็บนัดตรวจสุขภาพอ่าน
CREATE TABLE IF NOT EXISTS ckup_visit_status_type (
  ckup_visit_status_type_id   INT          NOT NULL PRIMARY KEY,
  ckup_visit_status_type_name VARCHAR(150) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS ckup_pre_lab_head (
  ckup_pre_lab_order_number INT          NOT NULL PRIMARY KEY,
  doctor_code               VARCHAR(7)   NULL,
  vn                        VARCHAR(12)  NULL,
  hn                        VARCHAR(9)   NULL,
  order_date                DATE         NULL,
  order_time                TIME         NULL,
  confirm_report            CHAR(1)      NULL,
  department                VARCHAR(5)   NULL,
  form_name                 VARCHAR(200) NULL,
  sub_group_list            VARCHAR(200) NULL,
  oapp_id                   INT          NULL,
  nextdate                  DATE         NULL,
  order_department          VARCHAR(3)   NULL,
  hospital_department_id    INT          NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS ckup_pre_lab_order (
  ckup_pre_lab_order_number  INT          NOT NULL,
  lab_items_code             INT          NOT NULL,
  confirm                    CHAR(1)      NULL,
  staff                      VARCHAR(50)  NULL,
  lab_items_sub_group_code   INT          NULL,
  order_type                 CHAR(1)      NULL,
  lab_items_name_ref         VARCHAR(150) NULL,
  lab_items_normal_value_ref VARCHAR(200) NULL,
  PRIMARY KEY (ckup_pre_lab_order_number, lab_items_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS ckup_pre_lab_order_service (
  ckup_pre_lab_order_service_id INT           NOT NULL PRIMARY KEY,
  ckup_pre_lab_order_number     INT           NOT NULL,
  lab_order_type                VARCHAR(15)   NULL,
  lab_code                      INT           NULL,
  lab_name                      VARCHAR(250)  NULL,
  price                         DECIMAL(12,3) NULL,
  icode                         VARCHAR(7)    NULL,
  vn                            VARCHAR(12)   NULL,
  department                    CHAR(3)       NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS ckup_ovst (
  ckup_ovst_id INT         NOT NULL PRIMARY KEY,
  vn           VARCHAR(13) NULL,
  patient_hn   VARCHAR(9)  NULL,
  vstdate      DATE        NULL,
  ckup_prog_id INT         NULL,
  pttype                    CHAR(3)      NULL,
  ckup_service_type_id      INT          NULL,
  ckup_visit_status_type_id INT          NULL,
  last_update               DATETIME     NULL,
  staff                     VARCHAR(255) NULL,
  lab_order_number          INT          NULL,
  lab_order_number_list     VARCHAR(250) NULL,
  xray_xn_list              VARCHAR(250) NULL,
  ckup_patient_comp_id      INT          NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ตารางที่การเปิด visit อัตโนมัติเขียน/อ่าน (เฉพาะคอลัมน์ที่ใช้)
CREATE TABLE IF NOT EXISTS vn_stat (
  vn      VARCHAR(13) NOT NULL PRIMARY KEY,
  hn      VARCHAR(9)  NULL,
  sex     CHAR(1)     NULL,
  age_y   INT         NULL,
  age_m   INT         NULL,
  age_d   INT         NULL,
  aid     VARCHAR(6)  NULL,
  moopart VARCHAR(3)  NULL,
  vstdate DATE        NULL,
  hcode   VARCHAR(5)  NULL,
  pttype  CHAR(2)     NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS ovst_seq (
  vn                     VARCHAR(13) NOT NULL PRIMARY KEY,
  seq_id                 INT         NULL,
  update_datetime        DATETIME    NULL,
  last_check_datetime    DATETIME    NULL,
  hospital_department_id INT         NULL,
  register_depcode       VARCHAR(3)  NULL,
  finance_status_flag    INT         NULL,
  has_arrear             CHAR(1)     NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS visit_pttype (
  vn              VARCHAR(13) NOT NULL,
  pttype          CHAR(2)     NOT NULL,
  staff           VARCHAR(25) NULL,
  pttype_number   INT         NULL,
  update_datetime DATETIME    NULL,
  PRIMARY KEY (vn, pttype)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ใช้เช็คว่า visit มีอะไรเกิดขึ้นแล้วหรือยัง (ก่อนยกเลิก)
CREATE TABLE IF NOT EXISTS ovstdiag (
  vn    VARCHAR(13) NOT NULL,
  icd10 VARCHAR(7)  NULL,
  KEY ix_vn (vn)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS opdscreen (
  vn VARCHAR(13) NOT NULL PRIMARY KEY
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ค่าใช้จ่าย (เปิด visit ลงรายการ Lab ตามสิทธิ์) เฉพาะคอลัมน์ที่ใช้
CREATE TABLE IF NOT EXISTS opitemrece (
  hos_guid       VARCHAR(38)   NOT NULL PRIMARY KEY,
  vn             VARCHAR(13)   NULL,
  hn             VARCHAR(9)    NULL,
  icode          VARCHAR(7)    NULL,
  qty            INT           NULL,
  unitprice      DECIMAL(12,3) NULL,
  sum_price      DECIMAL(15,3) NULL,
  discount       DECIMAL(15,3) NULL,
  vstdate        DATE          NULL,
  vsttime        TIME          NULL,
  rxdate         DATE          NULL,
  rxtime         TIME          NULL,
  doctor         VARCHAR(10)   NULL,
  dep_code       CHAR(3)       NULL,
  finance_number VARCHAR(7)    NULL,
  sub_type       CHAR(1)       NULL,
  pttype         CHAR(2)       NULL,
  income         CHAR(2)       NULL,
  paidst         CHAR(2)       NULL,
  staff          VARCHAR(25)   NULL,
  item_no        INT           NULL,
  last_modified  DATETIME      NULL,
  KEY ix_vn (vn)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- รายการสั่ง Lab ระดับชุดตรวจ/รายการเดี่ยว (opi_guid = opitemrece.hos_guid)
CREATE TABLE IF NOT EXISTS lab_order_service (
  lab_order_service_id INT           NOT NULL PRIMARY KEY,
  lab_order_number     INT           NOT NULL,
  lab_order_type       VARCHAR(15)   NOT NULL,
  lab_code             INT           NOT NULL,
  lab_name             VARCHAR(250)  NULL,
  price                DECIMAL(15,3) NULL,
  opi_guid             VARCHAR(38)   NULL,
  icode                VARCHAR(7)    NULL,
  vn                   VARCHAR(13)   NULL,
  department           CHAR(3)       NULL,
  specimen_code        INT           NULL,
  KEY ix_los_number (lab_order_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS nondrugitems (
  icode  VARCHAR(7)   NOT NULL PRIMARY KEY,
  name   VARCHAR(200) NULL,
  income CHAR(2)      NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS paidst (
  paidst CHAR(2)      NOT NULL PRIMARY KEY,
  name   VARCHAR(100) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ตารางคิวนัด (แท็บ Slot นัด อ่าน/เขียนแบบเดียวกับ slot-admin) เฉพาะคอลัมน์ที่ใช้ · ชื่อ/ชนิดตาม hosxp4_test
CREATE TABLE IF NOT EXISTS opd_queue_slot (
  opd_queue_slot_id          INT          NOT NULL PRIMARY KEY,
  opd_queue_slot_name        VARCHAR(200) NOT NULL,
  opd_queue_slot_start_time  TIME         NULL,
  opd_queue_slot_finish_time TIME         NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS opd_queue_slot_type (
  opd_queue_slot_type_id   INT          NOT NULL PRIMARY KEY,
  opd_queue_slot_type_name VARCHAR(200) NOT NULL,
  time_minute              INT          NULL,
  queue_priority_id        INT          NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS opd_qs_limit_type (
  opd_qs_limit_type_id   INT          NOT NULL PRIMARY KEY,
  opd_qs_limit_type_name VARCHAR(200) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS opd_qs_limit (
  opd_qs_limit_id        INT NOT NULL PRIMARY KEY,
  opd_queue_slot_type_id INT NOT NULL,
  limit_qty              INT NOT NULL,
  opd_qs_limit_type_id   INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS opd_queue_schedule (
  opd_queue_schedule_id        INT          NOT NULL PRIMARY KEY,
  schedule_date                DATE         NOT NULL,
  doctor_code                  VARCHAR(20)  NOT NULL,
  opd_queue_slot_id            INT          NOT NULL,
  opd_qs_limit_type_id         INT          NOT NULL,
  opd_qs_schedule_tmpl_type_id INT          NULL,
  slot_count                   INT          NULL,
  confirm_count                INT          NULL,
  available_count              INT          NULL,
  description_name             VARCHAR(200) NULL,
  clinic_code                  VARCHAR(10)  NULL,
  ref_clinic_name              VARCHAR(100) NULL,
  update_datetime              DATETIME     NULL,
  KEY ix_qs_sched_day (schedule_date, doctor_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS opd_qs_slot (
  opd_qs_slot_id               INT          NOT NULL PRIMARY KEY,
  schedule_date                DATE         NOT NULL,
  opd_queue_schedule_id        INT          NOT NULL,
  doctor_code                  VARCHAR(20)  NOT NULL,
  queue_slot_number            VARCHAR(50)  NULL,
  start_time                   TIME         NOT NULL,
  finish_time                  TIME         NOT NULL,
  time_second                  INT          NULL,
  slot_key                     VARCHAR(200) NULL,
  slot_busy                    CHAR(1)      NULL,
  opd_queue_slot_type_id       INT          NULL,
  ref_key                      VARCHAR(25)  NULL,
  slot_register                CHAR(1)      NULL,
  vn                           VARCHAR(12)  NULL,
  call_status                  CHAR(1)      NULL,
  queue_slot_number_int        INT          NULL,
  update_datetime              DATETIME     NULL,
  queue_datetime               DATETIME     NULL,
  opd_qs_schedule_tmpl_type_id INT          NULL,
  KEY ix_qs_slot_sched (opd_queue_schedule_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS opd_qs_slot_summary (
  opd_qs_slot_summary_id       INT         NOT NULL PRIMARY KEY,
  schedule_date                DATE        NOT NULL,
  doctor_code                  VARCHAR(20) NOT NULL,
  interval_summary_text        TEXT        NULL,
  total_limit                  INT         NULL,
  day_name                     VARCHAR(50) NULL,
  opd_qs_schedule_tmpl_type_id INT         NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS opd_qs_clinic_doctor_prefix (
  opd_qs_clinic_doctor_prefix_id INT         NOT NULL PRIMARY KEY,
  clinic                         VARCHAR(3)  NOT NULL,
  doctor_code                    VARCHAR(15) NOT NULL,
  queue_prefix                   VARCHAR(5)  NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
