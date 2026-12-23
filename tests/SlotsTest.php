<?php
// ทดสอบ Slot นัด = ตารางคิวของ HOSxP (opd_queue_schedule / opd_qs_slot / opd_qs_slot_summary จำลองใน checkup_test)

function qsRows(string $sql, array $p = []): array { return Db::all($sql, $p); }

test('เปิดตารางคิว: ข้ามวันหยุด HOSxP ข้ามวันที่ไม่ได้เลือก ไม่ทับของเดิม และจดทุกแถว', function () {
    foreach (['2027-03-29', '2027-03-30', '2027-03-31', '2027-04-01', '2027-04-02'] as $d) {
        qsReset($d);
    }
    Db::exec(Db::insertIgnore('holiday', ['holiday_date', 'day_name']), ['2027-03-31', 'ทดสอบ']);
    $r = HosxpSlots::create('2027-03-29', '2027-04-04', [1, 2, 3, 4, 5], [
        ['slot_id' => 1, 'limits' => [1 => 2, 2 => 3, 3 => 1]],
        ['slot_id' => 2, 'limits' => [2 => 4]],
    ], 'test');
    eq([$r['schedules'], $r['queues']], [8, 40], '4 วันทำการ x 2 ช่วง · (6 + 4) x 4 วัน');
    eq($r['skipped_holidays'], ['2027-03-31']);
    eq($r['prefix'], 'CK', 'ใช้ hosxp_slot.prefix เมื่อ HOSxP ไม่ได้ตั้ง');
    $doc = HosxpSlots::settings()['doctor_code'];
    // ชั้นที่ 1: ใบเปิดตรวจ · ชั้นที่ 2: คิว · ชั้นที่ 3: สรุป 1 แถวต่อวัน ต่อช่วงเวลาด้วย ', '
    $h = Db::one('SELECT slot_count, available_count, clinic_code, opd_qs_schedule_tmpl_type_id FROM opd_queue_schedule WHERE schedule_date = ? AND doctor_code = ? AND opd_queue_slot_id = 1', ['2027-03-29', $doc]);
    eq([(int)$h['slot_count'], (int)$h['available_count'], (int)$h['opd_qs_schedule_tmpl_type_id']], [6, 6, 2]);
    $q = qsRows("SELECT queue_slot_number, queue_slot_number_int, start_time, finish_time, opd_queue_slot_type_id, slot_register FROM opd_qs_slot
                  WHERE schedule_date = '2027-03-29' AND doctor_code = ? ORDER BY queue_slot_number_int", [$doc]);
    eq(array_column($q, 'queue_slot_number'), ['CK001', 'CK002', 'CK003', 'CK004', 'CK005', 'CK006', 'CK007', 'CK008', 'CK009', 'CK010'], 'เลขคิวเดินต่อทั้งวัน');
    eq(array_map('intval', array_column(array_slice($q, 0, 6), 'opd_queue_slot_type_id')), [3, 2, 2, 2, 1, 1], 'Online (priority 1) ได้เวลาต้นช่วงก่อน');
    eq([substr($q[0]['start_time'], 0, 8), substr($q[0]['finish_time'], 0, 8), substr($q[1]['start_time'], 0, 8)], ['08:00:01', '08:09:59', '08:10:00'], 'ช่วง 3599 วิ / 6 คิว = ก้าวละ 599 วิ');
    eq(array_unique(array_column($q, 'slot_register')), ['N']);
    $sum = qsRows("SELECT interval_summary_text, total_limit, day_name FROM opd_qs_slot_summary WHERE schedule_date = '2027-03-29' AND doctor_code = ?", [$doc]);
    eq(count($sum), 1, 'วันละแถวเดียว');
    eq([$sum[0]['interval_summary_text'], (int)$sum[0]['total_limit'], $sum[0]['day_name']], ['08:00 - 08:59, 09:00 - 09:59', 10, 'จันทร์']);
    eq((int)Db::one("SELECT COUNT(*) AS n FROM checkup_hosxp_qs_write WHERE schedule_date = '2027-03-29' AND action = 'INSERT' AND table_name = 'opd_qs_slot'")['n'], 10, 'จดเลขทุกคิว');
    // ซ้ำ = ข้ามของเดิม · เพิ่มช่วงใหม่ในวันที่มีแล้ว = ต่อเลขคิว + ต่อข้อความสรุป
    $again = HosxpSlots::create('2027-03-29', '2027-03-29', [1], [['slot_id' => 1, 'limits' => [2 => 9]], ['slot_id' => 3, 'limits' => [2 => 2]]], 'test');
    eq([$again['schedules'], $again['queues'], $again['skipped_existing']], [1, 2, ['2027-03-29 08:00-08:59']]);
    eq(array_column(qsRows("SELECT queue_slot_number FROM opd_qs_slot WHERE schedule_date = '2027-03-29' AND doctor_code = ? AND queue_slot_number_int > 10 ORDER BY 1", [$doc]), 'queue_slot_number'), ['CK011', 'CK012']);
    $sum = Db::one("SELECT interval_summary_text, total_limit FROM opd_qs_slot_summary WHERE schedule_date = '2027-03-29' AND doctor_code = ?", [$doc]);
    eq([$sum['interval_summary_text'], (int)$sum['total_limit']], ['08:00 - 08:59, 09:00 - 09:59, 10:00 - 10:59', 12]);
    // ชุดโควตาเดิมใช้ซ้ำ (นัดหมาย 4 = ชุดเดียวกันทุกวัน)
    eq(count(array_unique(array_column(qsRows("SELECT opd_qs_limit_type_id FROM opd_queue_schedule WHERE doctor_code = ? AND opd_queue_slot_id = 2 AND schedule_date BETWEEN '2027-03-29' AND '2027-04-02'", [$doc]), 'opd_qs_limit_type_id'))), 1);
    // ตู้อ่านได้รูปเดียวกับเดิม
    $m = array_values(array_filter(Slots::month('2027-03'), function ($s) { return $s['date'] === '2027-03-29'; }));
    eq(array_map(function ($s) { return [$s['period'], $s['capacity'], $s['left'], $s['ours']]; }, $m), [['08:00-08:59', 6, 6, true], ['09:00-09:59', 4, 4, true], ['10:00-10:59', 2, 2, true]]);
    Db::exec("DELETE FROM holiday WHERE holiday_date = '2027-03-31'");
});

test('เปิดตารางคิว: ข้อมูลผิด -> VALIDATION · ฐานนอกรายชื่อ -> WRITE_NOT_ALLOWED', function () {
    throwsCode(function () { HosxpSlots::create('2027-03-29', '2027-03-30', [1], [['slot_id' => 999, 'limits' => [2 => 5]]], 't'); }, 'VALIDATION');
    throwsCode(function () { HosxpSlots::create('2026-12-01', '2026-12-30', [1], [['slot_id' => 1, 'limits' => [2 => 5]]], 't'); }, 'VALIDATION');
    throwsCode(function () { HosxpSlots::create('2027-03-29', '2027-03-30', [1], [['slot_id' => 1, 'limits' => [2 => 0]]], 't'); }, 'VALIDATION');
    throwsCode(function () { HosxpSlots::create('2027-03-29', '2027-03-30', [1], [['slot_id' => 1, 'limits' => [9 => 2]]], 't'); }, 'VALIDATION');
    throwsCode(function () { HosxpSlots::create('2027-03-29', '2027-03-30', [], [['slot_id' => 1, 'limits' => [2 => 2]]], 't'); }, 'VALIDATION');
    visitConfigWriteDbs(['other_test'], function () {
        throwsCode(function () { HosxpSlots::create('2027-05-03', '2027-05-03', [1], [['slot_id' => 1, 'limits' => [2 => 2]]], 't'); }, 'WRITE_NOT_ALLOWED');
        throwsCode(function () { resetTestSlotNoCreate(); Booking::book('T00001', 'UC', anItem(), T_DATE, T_PERIOD); }, 'WRITE_NOT_ALLOWED');
    });
});

test('จอง: คิวที่ priority สูงก่อน · จดเลขคิวในใบนัด · ยกเลิกคืนคิว', function () {
    qsReset(T_DATE);
    qsMake(T_DATE, 1, [1 => 1, 3 => 1]);
    $b = Booking::book('T00001', 'UC', anItem(), T_DATE, T_PERIOD);
    $q = Db::one('SELECT opd_queue_slot_type_id, slot_register, ref_key FROM opd_qs_slot WHERE opd_qs_slot_id = ?', [(int)$b['qs_slot_id']]);
    eq([(int)$q['opd_queue_slot_type_id'], $q['slot_register'], $q['ref_key']], [3, 'Y', 'CKBK:' . $b['booking_id']], 'คิว Online ก่อน Walkin');
    eq($b['qs_db'], getenv('CHECKUP_DB_NAME'));
    $m = array_values(array_filter(HosxpSlots::range(T_DATE, T_DATE), function ($s) { return $s['period'] === T_PERIOD; }))[0];
    eq([$m['capacity'], $m['booked'], $m['left'], $m['kiosk'], $m['pending']], [2, 1, 1, 1, 1]);
    ok(Booking::cancel($b['booking_id']));
    $q = Db::one('SELECT slot_register, ref_key FROM opd_qs_slot WHERE opd_qs_slot_id = ?', [(int)$b['qs_slot_id']]);
    eq([$q['slot_register'], $q['ref_key']], ['N', null], 'ยกเลิกแล้วคืนคิว');
});

test('จอง: คิวที่ HOSxP จองไว้แล้ว / คนไข้มาแล้ว ไม่นับเป็นที่ว่าง', function () {
    resetTestSlot(2);
    $doc = HosxpSlots::settings()['doctor_code'];
    $ids = array_column(qsRows('SELECT opd_qs_slot_id FROM opd_qs_slot WHERE schedule_date = ? AND doctor_code = ? ORDER BY queue_slot_number_int', [T_DATE, $doc]), 'opd_qs_slot_id');
    Db::exec("UPDATE opd_qs_slot SET slot_register = 'Y', ref_key = 'OAPP:1' WHERE opd_qs_slot_id = ?", [$ids[0]]);
    Db::exec("UPDATE opd_qs_slot SET vn = '700101080001' WHERE opd_qs_slot_id = ?", [$ids[1]]);
    throwsCode(function () { Booking::book('T00001', 'UC', anItem(), T_DATE, T_PERIOD); }, 'SLOT_FULL');
    eq((int)Db::one("SELECT COUNT(*) AS n FROM checkup_booking WHERE hn = 'T00001'")['n'], 0, 'ใบนัดถูกย้อนทิ้ง');
    ok(!HosxpSlots::release((int)$ids[0], 1, null), 'คืนคิวที่ไม่ใช่ของใบนัดนี้ไม่ได้');
});

test('แก้ตาราง: เพิ่ม/ลดคิว (ลดได้เฉพาะคิวว่างที่หน้านี้สร้าง) และลบทั้งตาราง', function () {
    resetTestSlot(3);
    $doc = HosxpSlots::settings()['doctor_code'];
    $sid = (int)Db::one('SELECT opd_queue_schedule_id FROM opd_queue_schedule WHERE schedule_date = ? AND doctor_code = ?', [T_DATE, $doc])['opd_queue_schedule_id'];
    eq(HosxpSlots::addQueues($sid, 3, 2, 'test'), ['added' => 2]);
    $h = Db::one('SELECT slot_count, available_count FROM opd_queue_schedule WHERE opd_queue_schedule_id = ?', [$sid]);
    eq([(int)$h['slot_count'], (int)$h['available_count']], [5, 5]);
    eq((int)Db::one('SELECT total_limit FROM opd_qs_slot_summary WHERE schedule_date = ? AND doctor_code = ?', [T_DATE, $doc])['total_limit'], 5);
    eq(array_column(qsRows('SELECT queue_slot_number FROM opd_qs_slot WHERE opd_queue_schedule_id = ? ORDER BY queue_slot_number_int', [$sid]), 'queue_slot_number'), ['CK001', 'CK002', 'CK003', 'CK004', 'CK005']);
    eq((int)Db::one("SELECT COUNT(*) AS n FROM checkup_hosxp_qs_write WHERE table_name = 'opd_queue_schedule' AND pk = ? AND action = 'UPDATE'", [$sid])['n'], 1, 'จดค่าเดิมก่อนแก้');

    $b = Booking::book('T00001', 'UC', anItem(), T_DATE, T_PERIOD); // Online มาก่อน = CK004
    eq(Db::one('SELECT queue_slot_number FROM opd_qs_slot WHERE opd_qs_slot_id = ?', [(int)$b['qs_slot_id']])['queue_slot_number'], 'CK004');
    throwsCode(function () use ($sid) { HosxpSlots::removeQueues($sid, null, 5, 'test'); }, 'VALIDATION');
    throwsCode(function () use ($sid) { HosxpSlots::removeQueues($sid, 3, 2, 'test'); }, 'VALIDATION');
    eq(HosxpSlots::removeQueues($sid, 2, 2, 'test'), ['removed' => 2]);
    eq(array_column(qsRows('SELECT queue_slot_number FROM opd_qs_slot WHERE opd_queue_schedule_id = ? ORDER BY queue_slot_number_int', [$sid]), 'queue_slot_number'), ['CK001', 'CK004', 'CK005'], 'ลดจากเลขคิวท้ายสุดของประเภทที่เลือก');
    eq((int)Db::one('SELECT slot_count FROM opd_queue_schedule WHERE opd_queue_schedule_id = ?', [$sid])['slot_count'], 3);
    throwsCode(function () use ($sid) { HosxpSlots::deleteSchedule($sid, 'test'); }, 'SLOT_IN_USE');
    // คิวที่ HOSxP สร้างเอง (ไม่ได้จด) ลดจากหน้านี้ไม่ได้
    Db::exec("UPDATE checkup_hosxp_qs_write SET deleted_at = '2027-01-01 00:00:00' WHERE table_name = 'opd_qs_slot' AND schedule_date = ?", [T_DATE]);
    throwsCode(function () use ($sid) { HosxpSlots::removeQueues($sid, null, 1, 'test'); }, 'VALIDATION');
    Db::exec("UPDATE checkup_hosxp_qs_write SET deleted_at = NULL WHERE table_name = 'opd_qs_slot' AND schedule_date = ? AND deleted_by IS NULL", [T_DATE]);

    ok(Booking::cancel($b['booking_id']));
    eq(HosxpSlots::deleteSchedule($sid, 'test'), ['removed' => 3]);
    eq((int)Db::one('SELECT COUNT(*) AS n FROM opd_qs_slot WHERE schedule_date = ? AND doctor_code = ?', [T_DATE, $doc])['n'], 0);
    eq(Db::one('SELECT opd_queue_schedule_id FROM opd_queue_schedule WHERE opd_queue_schedule_id = ?', [$sid]), null);
    eq(Db::one('SELECT opd_qs_slot_summary_id FROM opd_qs_slot_summary WHERE schedule_date = ? AND doctor_code = ?', [T_DATE, $doc]), null, 'แถวสรุปที่หน้านี้สร้างลบด้วยเมื่อไม่เหลือตาราง');
    eq((int)Db::one("SELECT COUNT(*) AS n FROM checkup_hosxp_qs_write WHERE schedule_date = ? AND action = 'INSERT' AND table_name IN ('opd_qs_slot', 'opd_queue_schedule') AND deleted_at IS NULL", [T_DATE])['n'], 0);
    eq((int)Db::one("SELECT COUNT(*) AS n FROM checkup_hosxp_qs_write WHERE schedule_date = ? AND table_name IN ('opd_queue_schedule', 'opd_qs_slot_summary') AND deleted_at IS NULL", [T_DATE])['n'], 0, 'แถวจดการแก้ของแถวที่ลบแล้วถูกปิดด้วย');
    throwsCode(function () use ($sid) { HosxpSlots::deleteSchedule($sid, 'test'); }, 'NOT_FOUND');
});

test('ปิดรับ: รายช่วง / ทั้งวัน บอกจำนวนนัดค้าง เปิดทั้งวันล้างการปิดรายช่วง', function () {
    resetTestSlot(5);
    Booking::book('T00001', 'UC', anItem(), T_DATE, T_PERIOD);
    Slots::setClosed(T_DATE, T_PERIOD, true, 'test');
    throwsCode(function () { Booking::book('T00002', 'UC', anItem(), T_DATE, T_PERIOD); }, 'SLOT_FULL');
    eq(HosxpSlots::range(T_DATE, T_DATE)[0]['closed'], true);
    Slots::setClosed(T_DATE, T_PERIOD, false, 'test');
    eq(Slots::closeDay(T_DATE, true)['pending'], 1);
    eq(Slots::month('2027-03')[array_search(T_DATE, array_column(Slots::month('2027-03'), 'date'))]['closed'], true);
    Slots::closeDay(T_DATE, false);
    Booking::book('T00002', 'UC', anItem(), T_DATE, T_PERIOD);
    eq(bookedCount(), 2);
});

/** เปลี่ยนรายชื่อฐานที่เขียนได้ชั่วคราว */
function visitConfigWriteDbs(array $dbs, callable $fn): void
{
    $ref = new ReflectionProperty(App::class, 'config');
    $ref->setAccessible(true);
    $old = App::config();
    $cfg = $old;
    $cfg['hosxp_direct']['write_test_databases'] = $dbs;
    $ref->setValue(null, $cfg);
    try {
        $fn();
    } finally {
        $ref->setValue(null, $old);
    }
}

function resetTestSlotNoCreate(): void
{
    Db::exec("DELETE FROM checkup_booking WHERE hn LIKE 'T%'");
}

test('เลือกคลินิก: ดู/เปิดตารางของคลินิกอื่น ตู้ยังจองคลินิกของตู้ · แพทย์ = คลินิก:แพทย์', function () {
    $kioskDoc = HosxpSlots::kioskSettings()['doctor_code'];
    $clean = function () {
        foreach (['001', '001:D01'] as $d) {
            foreach (['opd_qs_slot', 'opd_queue_schedule', 'opd_qs_slot_summary'] as $t) {
                Db::exec("DELETE FROM $t WHERE schedule_date = ? AND doctor_code = ?", [T_DATE, $d]);
            }
        }
    };
    try {
        resetTestSlot(1);
        $clean();
        Db::exec("UPDATE clinic SET queue_prefix = 'AM' WHERE clinic = '001'");
        throwsCode(function () { HosxpSlots::useClinic('999'); }, 'NOT_FOUND');
        throwsCode(function () { HosxpSlots::useClinic("0'1"); }, 'VALIDATION');
        HosxpSlots::useClinic('001');
        $s = HosxpSlots::settings();
        eq([$s['clinic'], $s['doctor_code'], $s['tmpl_type'], $s['kiosk']], ['001', '001', 2, false]);
        eq(HosxpSlots::range(T_DATE, T_DATE), [], 'คลินิกอื่นไม่เห็นตารางของคลินิกตู้');
        $r = qsMake(T_DATE, 1, [2 => 2]);
        eq([$r['schedules'], $r['queues'], $r['prefix']], [1, 2, 'AM']);
        $h = Db::one('SELECT clinic_code, opd_qs_schedule_tmpl_type_id FROM opd_queue_schedule WHERE schedule_date = ? AND doctor_code = ?', [T_DATE, '001']);
        eq([$h['clinic_code'], (int)$h['opd_qs_schedule_tmpl_type_id']], ['001', 2]);
        Slots::setClosed(T_DATE, T_PERIOD, true, 'test');
        eq(array_column(HosxpSlots::range(T_DATE, T_DATE), 'closed'), [false], 'ปิดรับจากตู้ไม่เกี่ยวกับคลินิกอื่น');
        Slots::setClosed(T_DATE, T_PERIOD, false, 'test');
        $cat = HosxpSlots::catalog();
        eq([$cat['kiosk_clinic'], count(array_filter($cat['clinics'], function ($c) { return $c['code'] === '001' && !$c['kiosk']; }))], [HosxpSlots::kioskSettings()['clinic'], 1]);
        // ตู้จองคลินิกของตู้เสมอ แม้คำขอนี้เลือกคลินิกอื่นอยู่
        $b = Booking::book('T00001', 'UC', anItem(), T_DATE, T_PERIOD);
        eq(Db::one('SELECT doctor_code FROM opd_qs_slot WHERE opd_qs_slot_id = ?', [(int)$b['qs_slot_id']])['doctor_code'], $kioskDoc);
        eq((int)Db::one("SELECT COUNT(*) AS n FROM opd_qs_slot WHERE schedule_date = ? AND doctor_code = '001' AND slot_register = 'Y'", [T_DATE])['n'], 0);
        // แพทย์
        HosxpSlots::useClinic('001', 'D01');
        eq([HosxpSlots::settings()['doctor_code'], HosxpSlots::settings()['tmpl_type']], ['001:D01', 3]);
        qsMake(T_DATE, 2, [2 => 1]);
        eq(array_column(HosxpSlots::doctors('001'), 'code'), ['D01'], 'แพทย์ที่เคยมีตารางในคลินิก');
        eq(count(HosxpSlots::range(T_DATE, T_DATE)), 1);
        $sid = (int)Db::one('SELECT opd_queue_schedule_id FROM opd_queue_schedule WHERE schedule_date = ? AND doctor_code = ?', [T_DATE, '001'])['opd_queue_schedule_id'];
        throwsCode(function () use ($sid) { HosxpSlots::deleteSchedule($sid, 'test'); }, 'NOT_FOUND', 'ตารางของคลินิกอื่นแก้จากคลินิกที่เลือกไม่ได้');
        HosxpSlots::useClinic('001');
        eq(HosxpSlots::deleteSchedule($sid, 'test'), ['removed' => 2]);
        HosxpSlots::useClinic('');
        eq(HosxpSlots::settings()['doctor_code'], $kioskDoc, 'ว่าง = คลินิกของตู้');
    } finally {
        HosxpSlots::useClinic(null);
        $clean();
        Db::exec("UPDATE clinic SET queue_prefix = NULL WHERE clinic = '001'");
    }
});

test('เปิด/ปิดจองคิวผ่านแอปของคลินิก = clinic.use_app_qs_slot จดค่าเดิม · ฐานไม่มีช่อง/เขียนไม่ได้ = ไม่แตะ', function () {
    $has = function () {
        try {
            Db::all('SELECT use_app_qs_slot FROM clinic WHERE 1 = 0');
            return true;
        } catch (PDOException $e) {
            return false;
        }
    };
    if ($has()) {
        Db::exec('ALTER TABLE clinic DROP COLUMN use_app_qs_slot');
    }
    throwsCode(function () { HosxpSlots::setClinicAppQs('001', true, 'test'); }, 'NO_COLUMN');
    eq(array_column(array_filter(HosxpSlots::clinics(), function ($c) { return $c['code'] === '001'; }), 'app_qs'), [null]);
    Db::exec('ALTER TABLE clinic ADD COLUMN use_app_qs_slot CHAR(1) NULL');
    try {
        Db::exec("DELETE FROM checkup_hosxp_qs_write WHERE table_name = 'clinic'");
        eq(HosxpSlots::setClinicAppQs('001', true, 'test'), ['clinic' => '001', 'app_qs' => true]);
        eq(Db::one("SELECT use_app_qs_slot FROM clinic WHERE clinic = '001'")['use_app_qs_slot'], 'Y');
        eq(array_column(array_filter(HosxpSlots::clinics(), function ($c) { return $c['code'] === '001'; }), 'app_qs'), [true]);
        HosxpSlots::setClinicAppQs('001', false, 'test');
        eq(Db::one("SELECT use_app_qs_slot FROM clinic WHERE clinic = '001'")['use_app_qs_slot'], 'N');
        $log = Db::all("SELECT pk, pk_text, action, row_before FROM checkup_hosxp_qs_write WHERE table_name = 'clinic' ORDER BY id");
        eq(array_column($log, 'pk_text'), ['001', '001']);
        eq([json_decode($log[0]['row_before'], true), json_decode($log[1]['row_before'], true)], [['clinic' => '001', 'use_app_qs_slot' => null], ['clinic' => '001', 'use_app_qs_slot' => 'Y']], 'จดค่าเดิมไว้คืนได้');
        throwsCode(function () { HosxpSlots::setClinicAppQs('999', true, 'test'); }, 'NOT_FOUND');
        visitConfigWriteDbs([], function () {
            throwsCode(function () { HosxpSlots::setClinicAppQs('001', true, 'test'); }, 'WRITE_NOT_ALLOWED');
        });
        eq(Db::one("SELECT use_app_qs_slot FROM clinic WHERE clinic = '001'")['use_app_qs_slot'], 'N');
    } finally {
        Db::exec('ALTER TABLE clinic DROP COLUMN use_app_qs_slot');
        Db::exec("DELETE FROM checkup_hosxp_qs_write WHERE table_name = 'clinic'");
    }
});

test('อักษรนำเลขคิว: ตั้งจากแท็บ Slot นัดได้เมื่อ HOSxP ไม่ได้ตั้ง แยกตามคลินิก ไม่แก้ HOSxP', function () {
    $clean = function () {
        foreach (['opd_qs_slot', 'opd_queue_schedule', 'opd_qs_slot_summary'] as $t) {
            Db::exec("DELETE FROM $t WHERE schedule_date = ? AND doctor_code = '001'", [T_DATE]);
        }
        Db::exec("DELETE FROM checkup_setting WHERE k LIKE 'slot_prefix:%'");
        Db::exec("UPDATE clinic SET queue_prefix = NULL WHERE clinic = '001'");
    };
    $clean();
    try {
        HosxpSlots::useClinic('001');
        $c = HosxpSlots::catalog();
        eq([$c['prefix'], $c['prefix_source']], [null, null]);
        $e = throwsCode(function () { qsMake(T_DATE, 1, [2 => 2]); }, 'NO_QUEUE_PREFIX');
        ok(strpos($e->getMessage(), 'เลขคิวขึ้นต้นด้วย') !== false, 'บอกว่าต้องตั้งที่ไหน');
        foreach (['H1', 'ABCDEF', 'ก'] as $bad) {
            throwsCode(function () use ($bad) { HosxpSlots::setPrefix($bad, 'test'); }, 'VALIDATION');
        }
        eq(HosxpSlots::setPrefix(' hc ', 'test'), ['prefix' => 'HC', 'source' => 'screen']);
        eq(qsMake(T_DATE, 1, [2 => 2])['prefix'], 'HC');
        eq(array_column(qsRows("SELECT queue_slot_number FROM opd_qs_slot WHERE schedule_date = ? AND doctor_code = '001' ORDER BY queue_slot_number_int", [T_DATE]), 'queue_slot_number'), ['HC001', 'HC002']);
        eq(Db::one("SELECT queue_prefix FROM clinic WHERE clinic = '001'")['queue_prefix'], null, 'ไม่แก้ HOSxP');
        eq(HosxpSlots::setPrefix('', 'test'), ['prefix' => 'HC', 'source' => 'queues'], 'ล้างแล้วใช้อักษรของคิวเดิม');
        Db::exec("UPDATE clinic SET queue_prefix = 'AM' WHERE clinic = '001'");
        throwsCode(function () { HosxpSlots::setPrefix('HC', 'test'); }, 'PREFIX_IN_HOSXP');
        HosxpSlots::useClinic('');
        eq(HosxpSlots::catalog()['prefix'], 'CK', 'คลินิกของตู้ไม่เปลี่ยน');
    } finally {
        HosxpSlots::useClinic(null);
        $clean();
    }
});

test('คลินิกของตู้ตั้งจากแท็บ Slot นัด: ทับ config.php ทั้งตารางคิวและใบนัด · แยกตามฐาน HOSxP · ล้าง = กลับไปใช้ config', function () {
    $before = HosxpSlots::kioskSettings();
    $visit = HosxpDirect::visitSettings();
    $clean = function () { Db::exec("DELETE FROM checkup_setting WHERE k LIKE 'kiosk_clinic:%'"); };
    $clean();
    try {
        eq(HosxpSlots::kioskInfo()['source'], 'config');
        foreach ([['999', 'CHK', 'NOT_FOUND'], ["0'1", 'CHK', 'VALIDATION'], ['001', 'ZZZ', 'NOT_FOUND'], ['001', "C'", 'VALIDATION']] as $x) {
            throwsCode(function () use ($x) { HosxpSlots::setKioskClinic($x[0], $x[1], 'test'); }, $x[2]);
        }
        eq(HosxpSlots::kioskSettings(), $before, 'ค่าผิด = ไม่บันทึก');
        // ฐาน HOSxP อื่นที่ใช้ฐานระบบร่วมกัน ไม่กระทบฐานนี้
        Db::exec('INSERT INTO checkup_setting (k, v) VALUES (?, ?)', ['kiosk_clinic:other_db', '{"clinic":"010","depcode":""}']);
        eq(HosxpSlots::kioskSettings(), $before, 'ค่าของฐานอื่นไม่ใช้กับฐานนี้');

        $r = HosxpSlots::setKioskClinic(' 001 ', 'CHK', 'test');
        eq([$r['clinic'], $r['depcode'], $r['source']], ['001', 'CHK', 'screen']);
        $s = HosxpSlots::kioskSettings();
        eq([$s['clinic'], $s['doctor_code'], $s['tmpl_type'], $s['kiosk']], ['001', '001', 2, true]);
        $v = HosxpDirect::visitSettings();
        eq([$v['clinic'], $v['depcode'], $v['staff']], ['001', 'CHK', $visit['staff']], 'ใบนัดใช้คลินิกเดียวกับตารางคิว ค่าอื่นตาม config');
        $c = HosxpSlots::catalog();
        eq([$c['kiosk_clinic'], $c['kiosk']['source']], ['001', 'screen']);
        ok(in_array('CHK', array_column($c['kiosk']['departments'], 'code'), true), 'มีรายการแผนกให้เลือก');

        // ตู้เห็นและจองตารางของคลินิกใหม่
        Db::exec("UPDATE clinic SET queue_prefix = 'AM' WHERE clinic = '001'");
        qsMake(T_DATE, 1, [2 => 2]);
        resetTestSlotNoCreate(); // ล้างใบนัดค้างของผู้ป่วยทดสอบ
        $b = Booking::book('T00001', 'UC', anItem(), T_DATE, T_PERIOD);
        eq(Db::one('SELECT doctor_code FROM opd_qs_slot WHERE opd_qs_slot_id = ?', [(int)$b['qs_slot_id']])['doctor_code'], '001');

        eq(HosxpSlots::setKioskClinic('001', '', 'test')['depcode'], '', 'แผนกว่างได้');
        eq(HosxpDirect::visitSettings()['depcode'], '');
        eq(HosxpSlots::setKioskClinic('', '', 'test')['source'], 'config');
        eq([HosxpSlots::kioskSettings(), HosxpDirect::visitSettings()], [$before, $visit], 'ล้างแล้วกลับไปใช้ config');
    } finally {
        $clean();
        foreach (['opd_qs_slot', 'opd_queue_schedule', 'opd_qs_slot_summary'] as $t) {
            Db::exec("DELETE FROM $t WHERE schedule_date = ? AND doctor_code = '001'", [T_DATE]);
        }
        Db::exec("DELETE FROM checkup_booking WHERE hn = 'T00001' AND slot_date = ?", [T_DATE]);
        Db::exec("UPDATE clinic SET queue_prefix = NULL WHERE clinic = '001'");
    }
});

test('ยังไม่ได้ตั้งคลินิกของตู้เลย: เปิดหน้าตั้งได้ และตั้งจากหน้าจอแล้วใช้ได้ทันที', function () {
    $ref = new ReflectionProperty(App::class, 'config');
    $ref->setAccessible(true);
    $cfg = App::config();
    $empty = $cfg;
    $empty['hosxp_slot'] = ['clinic' => '', 'doctor_code' => ''];
    $empty['hosxp_visit'] = [];
    $ref->setValue(null, $empty);
    try {
        throwsCode(function () { HosxpSlots::kioskSettings(); }, 'SLOT_NOT_CONFIGURED');
        $i = HosxpSlots::kioskInfo();
        eq([$i['clinic'], $i['source']], ['', null]);
        ok(in_array('001', array_column($i['clinics'], 'code'), true), 'มีรายการคลินิกให้เลือก');
        HosxpSlots::setKioskClinic('001', 'CHK', 'test');
        eq([HosxpSlots::kioskSettings()['clinic'], HosxpDirect::visitSettings()['clinic']], ['001', '001']);
    } finally {
        Db::exec("DELETE FROM checkup_setting WHERE k LIKE 'kiosk_clinic:%'");
        $ref->setValue(null, $cfg);
    }
});
