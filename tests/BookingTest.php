<?php
// ทดสอบการจอง / ยกเลิก (transaction) และขั้นตอนตู้ (ใช้ฐาน checkup_test)

// T_DATE / resetTestSlot / bookedCount / anItem อยู่ใน slot_helpers.php (ตารางคิว HOSxP จำลอง)

test('จองจนเต็ม: capacity 2 จองได้ 2 คน คนที่ 3 ได้ SLOT_FULL', function () {
    resetTestSlot(2);
    Booking::book('T00001', 'UC', anItem(), T_DATE, T_PERIOD);
    Booking::book('T00002', 'UC', anItem(), T_DATE, T_PERIOD);
    throwsCode(function () { Booking::book('T00003', 'UC', anItem(), T_DATE, T_PERIOD); }, 'SLOT_FULL');
    eq(bookedCount(), 2);
    eq((int)Db::one("SELECT COUNT(*) c FROM checkup_booking WHERE slot_date = ? AND status = 'BOOKED'", [T_DATE])['c'], 2);
});

test('HN เดิมมีนัดค้าง จองซ้ำได้ ALREADY_BOOKED', function () {
    resetTestSlot(5);
    Booking::book('T00001', 'UC', anItem(), T_DATE, T_PERIOD);
    throwsCode(function () { Booking::book('T00001', 'UC', anItem(), T_DATE, T_PERIOD); }, 'ALREADY_BOOKED');
    eq(bookedCount(), 1);
});

test('ปิดรับแล้วจองไม่ได้', function () {
    resetTestSlot(5);
    Slots::closeDay(T_DATE, true);
    throwsCode(function () { Booking::book('T00001', 'UC', anItem(), T_DATE, T_PERIOD); }, 'SLOT_FULL');
});

test('ยกเลิกแล้วคืนที่ และจองใหม่ได้ ยกเลิกซ้ำไม่ลดซ้ำ', function () {
    resetTestSlot(1);
    $b = Booking::book('T00001', 'UC', anItem(), T_DATE, T_PERIOD);
    ok(Booking::cancel($b['booking_id']));
    eq(bookedCount(), 0);
    ok(!Booking::cancel($b['booking_id']), 'ยกเลิกซ้ำต้องไม่สำเร็จ');
    eq(bookedCount(), 0);
    Booking::book('T00002', 'UC', anItem(), T_DATE, T_PERIOD);
    eq(bookedCount(), 1);
});

test('ตู้: เลขบัตร checksum ผิด / ไม่พบผู้ป่วย', function () {
    $s = [];
    throwsCode(function () use (&$s) { Kiosk::lookup('1100000000017', $s); }, 'CID_INVALID');
    throwsCode(function () use (&$s) { Kiosk::lookup('1100000000997', $s); }, 'PATIENT_NOT_FOUND');
});

test('ตู้: lookup ไม่ส่งเลขบัตร/วันเกิดกลับ และเก็บ hn ใน session', function () {
    $s = [];
    $r = Kiosk::lookup('1100000000016', $s);
    eq($s['hn'], '0012345');
    ok(!isset($r['patient']['birthday']) && !isset($r['patient']['cid']), 'ห้ามส่งวันเกิด/เลขบัตร');
    eq($r['patient']['name'], 'นายสมชาย ใจ***');
    eq(array_column($r['free'], 'item_code'), ['FBS', 'CBC', 'FIT']);
    // ทุกรายการบอก Package ของ HOSxP (ตรงกับที่บันทึกไว้กับกฎ) ให้ตู้จัดกลุ่มแสดงได้
    $pkg = [];
    foreach (Db::all('SELECT rule_id, package_id, package_name FROM checkup_rule') as $x) {
        $pkg[(int)$x['rule_id']] = [(int)$x['package_id'], $x['package_name']];
    }
    foreach (array_merge($r['free'], $r['notDue']) as $it) {
        eq([$it['package_id'], $it['package_name']], $pkg[$it['rule_id']], 'Package ของ ' . $it['item_code']);
        ok($it['package_name'] !== null && $it['package_name'] !== '', 'ต้องมีชื่อ Package: ' . $it['item_code']);
    }
});

test('ตู้: session หมดอายุ -> SESSION_EXPIRED', function () {
    $s = [];
    Kiosk::lookup('1100000000016', $s);
    $s['at'] = time() - 3600;
    throwsCode(function () use (&$s) { Kiosk::book($s, ['ruleIds' => [3], 'extraCodes' => [], 'date' => '2027-01-12', 'period' => '07:00-08:00']); }, 'SESSION_EXPIRED');
    $empty = [];
    throwsCode(function () use (&$empty) { Kiosk::book($empty, ['ruleIds' => [3], 'date' => '2027-01-12', 'period' => '07:00-08:00']); }, 'SESSION_EXPIRED');
});

test('ตู้: อายุครบ 60 ก่อนวันนัด CBC (35–59) -> ITEM_NOT_ELIGIBLE', function () {
    Db::exec("DELETE FROM checkup_booking WHERE hn = '0080456'");
    $s = [];
    $r = Kiosk::lookup('1100000000059', $s);
    ok(in_array('CBC', array_column($r['free'], 'item_code'), true), 'วันนี้ต้องได้ CBC');
    try {
        Kiosk::book($s, ['ruleIds' => [3], 'extraCodes' => [], 'date' => '2027-01-12', 'period' => '07:00-08:00']);
        throw new Exception('ควร throw ITEM_NOT_ELIGIBLE');
    } catch (ApiError $e) {
        eq($e->errCode, 'ITEM_NOT_ELIGIBLE');
        eq($e->extra['items'], ['ความสมบูรณ์ของเม็ดเลือด (CBC)']);
    }
});

test('ตู้: เลือกรายการยังไม่ครบรอบไม่ได้ / วันที่ผ่านมาแล้วไม่ได้', function () {
    $s = [];
    Kiosk::lookup('1100000000016', $s);
    throwsCode(function () use (&$s) { Kiosk::book($s, ['ruleIds' => [2], 'date' => '2027-01-12', 'period' => '07:00-08:00']); }, 'ITEM_NOT_ELIGIBLE');
    throwsCode(function () use (&$s) { Kiosk::book($s, ['ruleIds' => [3], 'date' => '2026-12-16', 'period' => '07:00-08:00']); }, 'BAD_DATE');
    throwsCode(function () use (&$s) { Kiosk::book($s, ['ruleIds' => [], 'extraCodes' => [], 'date' => '2027-01-12', 'period' => '07:00-08:00']); }, 'NO_ITEMS');
});

test('ตู้: จองสำเร็จได้ใบนัด และ lookup ครั้งต่อไปเห็นนัดเดิม', function () {
    Db::exec("DELETE FROM checkup_booking WHERE hn = '0012345'");
    $s = [];
    Kiosk::lookup('1100000000016', $s);
    $slot = testFreeSlot();
    $slip = Kiosk::book($s, ['ruleIds' => [1, 3], 'extraCodes' => ['HBA1C'], 'date' => $slot['slot_date'], 'period' => $slot['slot_period']]);
    eq($slip['hn'], '0012345');
    eq(count($slip['items']), 3);
    $fbs = Db::one('SELECT package_id, package_name FROM checkup_rule WHERE rule_id = 1');
    eq([$slip['items'][0]['package_id'], $slip['items'][0]['package_name']], [(int)$fbs['package_id'], $fbs['package_name']], 'ใบนัดมี Package ของรายการฟรี');
    eq([$slip['items'][2]['package_id'], $slip['items'][2]['package_name']], [null, null], 'รายการเสริมไม่มี Package');
    ok(in_array('งดน้ำงดอาหาร 8 ชั่วโมง', $slip['prep'], true), 'คำแนะนำมาจาก prep_note ของกฎ');
    eq($s, [], 'จองแล้วล้าง session');
    $s2 = [];
    $again = Kiosk::lookup('1100000000016', $s2);
    eq($again['existing']['booking_id'], $slip['booking_id']);
    throwsCode(function () use (&$s2, $slot) { Kiosk::book($s2, ['ruleIds' => [3], 'date' => $slot['slot_date'], 'period' => $slot['slot_period']]); }, 'ALREADY_BOOKED');
    Booking::cancel($slip['booking_id']);
});
