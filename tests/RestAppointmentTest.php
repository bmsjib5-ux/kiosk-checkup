<?php
// รายการใน seed: 11 FBS, 12 Lipid (กลุ่ม), 13 CBC, 14 Creatinine ของ Package 1 · 33 CXR ของ Package 3
// REST v1.7.0: ตู้ภายนอกส่งนัดเข้า HOSxP ด้วย JSON (ไม่ผ่าน booking) ใช้ HOSxP จำลองใน checkup_test

require_once __DIR__ . '/visit_helpers.php';

function apptIn(array $o = []): array
{
    return array_merge(['cid' => '1100000000016', 'date' => '2026-12-28', 'time_from' => '08:00', 'time_to' => '12:00', 'items' => [11, 12, 13, 14, 33]], $o);
}
function apptCleanup(): void
{
    foreach (Db::all("SELECT id FROM checkup_hosxp_visit_write WHERE source = 'REST_DIRECT' AND deleted_at IS NULL") as $r) {
        HosxpDirect::deleteVisitWrite((int)$r['id'], 'test');
    }
}

test('appointments: ส่งได้ ใบ Lab ตาม Package X-Ray อยู่ใน skipped จดแถว REST_DIRECT', function () {
    visitConfig();
    try {
        $r = RestApi::appointment(apptIn(['ref' => 'K-1']), 'test-kiosk');
        eq([$r['hn'], $r['date'], $r['time_from'], $r['time_to']], ['0012345', '2026-12-28', '08:00', '12:00']);
        eq(count($r['lab_orders']), 2, 'Chemistry + Hematology');
        eq(array_column($r['skipped'], 'item_name'), ['Chest PA (CXR)']);
        // v1.7.1: บอกวิธีได้เลขของทุกช่อง (ฐานจำลองไม่มี get_serialnumber = max+1 ทุกช่อง)
        eq($r['id_methods'], ['oapp_id' => 'max+1', 'ckup_pre_lab_order_number' => 'max+1', 'ckup_pre_lab_order_service_id' => 'max+1', 'ckup_pre_visit_id' => 'max+1']);
        eq(array_column($r['lab_orders'], 'id_method'), ['max+1', 'max+1']);
        eq($r['id_method'], 'max+1', 'id_method เดิม = ของ oapp_id');
        $o = Db::one('SELECT nextdate, nexttime, nexttime_end, note FROM oapp WHERE oapp_id = ?', [$r['oapp_id']]);
        eq([$o['nextdate'], $o['nexttime'], $o['nexttime_end']], ['2026-12-28', '08:00:00', '12:00:00']);
        ok(strpos($o['note'], 'ตู้ภายนอก test-kiosk อ้างอิง K-1') !== false);
        $l = Db::one('SELECT booking_id, source, client, ref, appt_date, created_by FROM checkup_hosxp_visit_write WHERE oapp_id = ? AND deleted_at IS NULL', [$r['oapp_id']]);
        eq([$l['booking_id'], $l['source'], $l['client'], $l['ref'], $l['appt_date'], $l['created_by']],
           [null, 'REST_DIRECT', 'test-kiosk', 'K-1', '2026-12-28', 'api:test-kiosk']);
        ok(!isset($r['cid']) && strpos(json_encode($r), '1100000000016') === false, 'ไม่มีเลขบัตรในคำตอบ');
    } finally { apptCleanup(); }
});
test('appointments: รหัสไม่อยู่ใน Package / Package ปิด = ITEM_NOT_IN_PACKAGE ไม่เขียนเลย', function () {
    visitConfig();
    $before = (int)Db::one('SELECT COUNT(*) n FROM oapp')['n'];
    throwsCode(function () { RestApi::appointment(apptIn(['items' => [11, 999999]]), 'test-kiosk'); }, 'ITEM_NOT_IN_PACKAGE');
    Db::exec("UPDATE ckup_prog SET ckup_prog_active = 'N' WHERE ckup_prog_id = 1");
    try {
        throwsCode(function () { RestApi::appointment(apptIn(), 'test-kiosk'); }, 'ITEM_NOT_IN_PACKAGE');
    } finally { Db::exec("UPDATE ckup_prog SET ckup_prog_active = 'Y' WHERE ckup_prog_id = 1"); }
    eq((int)Db::one('SELECT COUNT(*) n FROM oapp')['n'], $before);
});
test('appointments: ตรวจรูปแบบคำขอ', function () {
    visitConfig();
    throwsCode(function () { RestApi::appointment(apptIn(['items' => []]), 'k'); }, 'BAD_REQUEST');
    throwsCode(function () { RestApi::appointment(apptIn(['items' => ['FBS']]), 'k'); }, 'BAD_REQUEST');
    throwsCode(function () { RestApi::appointment(apptIn(['ref' => 'มี ช่องว่าง']), 'k'); }, 'BAD_REQUEST');
    throwsCode(function () { RestApi::appointment(apptIn(['date' => date('Y-m-d', strtotime(App::today() . ' -1 day'))]), 'k'); }, 'BAD_DATE');
    throwsCode(function () { RestApi::appointment(apptIn(['time_from' => '12:00', 'time_to' => '08:00']), 'k'); }, 'BAD_DATE');
    throwsCode(function () { RestApi::appointment(apptIn(['time_from' => '8 โมง']), 'k'); }, 'BAD_DATE');
    throwsCode(function () { RestApi::appointment(apptIn(['cid' => '123']), 'k'); }, 'CID_INVALID');
    throwsCode(function () { RestApi::appointment(apptIn(['items' => [33]]), 'k'); }, 'NOTHING_TO_SEND');
});
test('appointments: ref เดิม = ALREADY_SENT เลขเดิม · วันเดียวกันไม่มี ref = DUPLICATE_APPOINTMENT · รหัสซ้ำใน items ไม่สั่งซ้ำ', function () {
    visitConfig();
    try {
        $r = RestApi::appointment(apptIn(['ref' => 'K-2', 'items' => [11, 11, 13]]), 'test-kiosk');
        eq((int)Db::one('SELECT COUNT(*) n FROM ckup_pre_lab_order_service s JOIN ckup_pre_lab_head h ON h.ckup_pre_lab_order_number = s.ckup_pre_lab_order_number WHERE h.oapp_id = ?', [$r['oapp_id']])['n'], 2);
        $e = throwsCode(function () { RestApi::appointment(apptIn(['ref' => 'K-2']), 'test-kiosk'); }, 'ALREADY_SENT');
        eq($e->extra['oapp_id'], $r['oapp_id']);
        throwsCode(function () { RestApi::appointment(apptIn(), 'test-kiosk'); }, 'DUPLICATE_APPOINTMENT');
    } finally { apptCleanup(); }
});
test('appointments: ยกเลิกได้เฉพาะของ client นี้ + เจ้าของ + ยังไม่เริ่มตรวจ · นัดจากทาง booking ยกเลิกทางนี้ไม่ได้', function () {
    visitConfig();
    $bid = visitBooking();
    try {
        $r = RestApi::appointment(apptIn(['date' => '2026-12-29']), 'test-kiosk');
        throwsCode(function () use ($r) { RestApi::cancelAppointment($r['oapp_id'], ['cid' => '1100000000016'], 'other-kiosk'); }, 'APPOINTMENT_NOT_FOUND');
        throwsCode(function () use ($r) { RestApi::cancelAppointment($r['oapp_id'], ['cid' => '1100000000024'], 'test-kiosk'); }, 'APPOINTMENT_NOT_FOUND');
        $sent = HosxpDirect::sendBooking($bid, 'test');
        throwsCode(function () use ($sent) { RestApi::cancelAppointment($sent['oapp_id'], ['cid' => '1100000000016'], 'test-kiosk'); }, 'APPOINTMENT_NOT_FOUND');
        Db::exec('UPDATE ckup_pre_visit SET ckup_visit_status_type_id = 2 WHERE ckup_pre_visit_id = ?', [$r['ckup_pre_visit_id']]);
        throwsCode(function () use ($r) { RestApi::cancelAppointment($r['oapp_id'], ['cid' => '1100000000016'], 'test-kiosk'); }, 'VISIT_STARTED');
        Db::exec('UPDATE ckup_pre_visit SET ckup_visit_status_type_id = 1 WHERE ckup_pre_visit_id = ?', [$r['ckup_pre_visit_id']]);
        $c = RestApi::cancelAppointment($r['oapp_id'], ['cid' => '1100000000016'], 'test-kiosk');
        eq([$c['oapp_id'], $c['booking_id'], $c['deleted']['oapp']], [$r['oapp_id'], null, 1]);
        eq((int)Db::one('SELECT COUNT(*) n FROM oapp WHERE oapp_id = ?', [$r['oapp_id']])['n'], 0);
        throwsCode(function () use ($r) { RestApi::cancelAppointment($r['oapp_id'], ['cid' => '1100000000016'], 'test-kiosk'); }, 'APPOINTMENT_NOT_FOUND');
    } finally { apptCleanup(); visitCleanup($bid); }
});
test('appointments: ฐานที่ไม่อนุญาตเขียน = WRITE_NOT_ALLOWED', function () {
    visitConfig([], ['other_db']);
    try {
        throwsCode(function () { RestApi::appointment(apptIn(), 'k'); }, 'WRITE_NOT_ALLOWED');
    } finally { visitConfig([], [getenv('CHECKUP_DB_NAME')]); }
});
test('REST: CORS อนุญาต DELETE', function () {
    eq(RestApi::corsHeaders(['cors_origins' => ['*']], 'http://x')['Access-Control-Allow-Methods'], 'GET, POST, DELETE, OPTIONS');
});

test('kioskInfo: นัดจากตู้ภายนอกมีป้าย source/client', function () {
    visitConfig();
    try {
        $r = RestApi::appointment(apptIn(['ref' => 'K-9']), 'test-kiosk');
        $k = PreVisit::kioskInfo('2026-12-28', '2026-12-28', HosxpDirect::currentDatabase());
        $m = $k['kiosk_pre_visits'][$r['ckup_pre_visit_id']] ?? null;
        ok($m !== null, 'มีแถวของนัดจากตู้ภายนอก');
        eq([$m['source'], $m['client'], $m['ref'], $m['booking_id'], $m['cancelled']], ['REST_DIRECT', 'test-kiosk', 'K-9', null, false]);
    } finally { apptCleanup(); }
});

// ---------- แก้ตามผลรีวิว ----------
test('appointments: หมายเหตุนัดมีแค่ ASCII+ไทย และไม่เกิน 250 ตัว (ref ยาว + note ยาว)', function () {
    visitConfig();
    try {
        $r = RestApi::appointment(apptIn(['ref' => str_repeat('R', 64), 'note' => str_repeat('ข้อความยาว ', 40)]), 'test-kiosk');
        $n = Db::one('SELECT note FROM oapp WHERE oapp_id = ?', [$r['oapp_id']])['note'];
        ok(!preg_match('/[^\x20-\x7E\x{0E01}-\x{0E5B}]/u', $n), 'มีอักขระนอก ASCII/ไทย: ' . $n);
        ok(mb_strlen($n) <= 250, 'ยาว ' . mb_strlen($n));
    } finally { apptCleanup(); }
});
test('appointments: ref เดิมแต่คนละผู้ป่วย/คนละวัน = REF_CONFLICT ไม่ใช่ ALREADY_SENT', function () {
    visitConfig();
    try {
        RestApi::appointment(apptIn(['ref' => 'K-3']), 'test-kiosk');
        throwsCode(function () { RestApi::appointment(apptIn(['ref' => 'K-3', 'cid' => '1100000000024']), 'test-kiosk'); }, 'REF_CONFLICT');
        throwsCode(function () { RestApi::appointment(apptIn(['ref' => 'K-3', 'date' => '2026-12-29']), 'test-kiosk'); }, 'REF_CONFLICT');
        throwsCode(function () { RestApi::appointment(apptIn(['ref' => 'K-3']), 'test-kiosk'); }, 'ALREADY_SENT');
    } finally { apptCleanup(); }
});
test('appointments: Lab เดียวกันจากสอง Package สั่งครั้งเดียว แจ้งใน skipped', function () {
    visitConfig();
    try {
        // 11 FBS (Package 1) กับ 31 FBS (Package 3) = lab 101 เดียวกัน · 13 CBC กับ 32 CBC = lab 104
        $r = RestApi::appointment(apptIn(['items' => [11, 31, 13, 32]]), 'test-kiosk');
        eq((int)Db::one('SELECT COUNT(*) n FROM ckup_pre_lab_order_service s JOIN ckup_pre_lab_head h ON h.ckup_pre_lab_order_number = s.ckup_pre_lab_order_number WHERE h.oapp_id = ?', [$r['oapp_id']])['n'], 2);
        eq(count(array_filter($r['skipped'], function ($s) { return strpos($s['reason'], 'ซ้ำ') !== false; })), 2);
    } finally { apptCleanup(); }
});
test('ส่งเข้า HOSxP: ยังไม่รัน migration 015 = หยุดก่อนเขียน HOSxP (SCHEMA_OUTDATED)', function () {
    visitConfig();
    $id = visitBooking();
    $before = (int)Db::one('SELECT COUNT(*) n FROM oapp')['n'];
    Db::exec('ALTER TABLE checkup_hosxp_visit_write CHANGE source source_hidden VARCHAR(12) NOT NULL DEFAULT \'BOOKING\''); // เปลี่ยนชื่อชั่วคราว ค่าเดิมไม่หาย
    try {
        throwsCode(function () use ($id) { HosxpDirect::sendBooking($id, 'test'); }, 'SCHEMA_OUTDATED');
        throwsCode(function () { RestApi::appointment(apptIn(), 'test-kiosk'); }, 'SCHEMA_OUTDATED');
        eq((int)Db::one('SELECT COUNT(*) n FROM oapp')['n'], $before, 'ไม่เขียน HOSxP');
    } finally {
        Db::exec("ALTER TABLE checkup_hosxp_visit_write CHANGE source_hidden source VARCHAR(12) NOT NULL DEFAULT 'BOOKING'");
        visitCleanup($id);
    }
});
