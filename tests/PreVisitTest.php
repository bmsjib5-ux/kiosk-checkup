<?php
// หน้าจอนัดตรวจสุขภาพของเจ้าหน้าที่: อ่านนัดจาก ckup_pre_ ของ HOSxP + จอง/ส่ง/ยกเลิก (ใช้ตัวช่วยจาก HosxpVisitTest.php)

/** ผลรวมราคาในใบ Lab ตามเลขใบ (อ่านตรงจาก mock เพื่อเทียบ) */
function pvSheetTotal(int $number): float
{
    return (float)Db::one('SELECT COALESCE(SUM(price), 0) AS t FROM ckup_pre_lab_order_service WHERE ckup_pre_lab_order_number = ?', [$number])['t'];
}

function pvRow(array $rows, int $preVisitId): ?array
{
    foreach ($rows as $r) {
        if ($r['pre_visit_id'] === $preVisitId) {
            return $r;
        }
    }
    return null;
}

test('อ่านนัดจาก ckup_pre_: ใบที่ส่งเข้า HOSxP โผล่ในวันนั้น พร้อมใบ Lab ยอดรวม สถานะ', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $id = visitBooking();
    try {
        $s = HosxpDirect::sendBooking($id, 'test');
        $row = pvRow(Hosxp::preVisits('2026-12-28'), $s['ckup_pre_visit_id']);
        ok($row !== null, 'มีนัดในวันนั้น');
        eq([$row['hn'], $row['time'], $row['status_id'], $row['status_name'], $row['prog_id'], $row['prog_list']], ['0012345', '08:00', 1, 'รอส่งตรวจ', 1, [1, 3]]);
        eq($row['oapp_id'], $s['oapp_id'], 'ฐานไม่มีช่อง oapp_id ใช้เลขนัดจากใบ Lab');
        $nums = array_column($s['lab_orders'], 'ckup_pre_lab_order_number');
        eq(array_column($row['sheets'], 'number'), $nums);
        eq(array_column($row['sheets'], 'form_name'), ['CHECKUP', 'CHECKUP-Chemistry', 'CHECKUP-Hematology']);
        $total = array_sum(array_map('pvSheetTotal', $nums));
        ok($total > 0);
        eq($row['total'], $total);
        eq(Hosxp::preVisits('2026-12-27'), [], 'วันอื่นไม่มี');
    } finally {
        visitCleanup($id);
    }
});

test('อ่านนัดจาก ckup_pre_: ฐานที่มีช่อง oapp_id ใช้ค่าจาก pre_visit', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $id = visitBooking();
    try {
        HosxpDirect::addPreVisitOappColumn();
        $s = HosxpDirect::sendBooking($id, 'test');
        // ใบ Lab ชี้นัดอื่น: ต้องเชื่อช่องของ pre_visit
        Db::exec('UPDATE ckup_pre_lab_head SET oapp_id = NULL WHERE ckup_pre_lab_order_number IN (' . implode(',', array_column($s['lab_orders'], 'ckup_pre_lab_order_number')) . ')');
        eq(pvRow(Hosxp::preVisits('2026-12-28'), $s['ckup_pre_visit_id'])['oapp_id'], $s['oapp_id']);
    } finally {
        visitCleanup($id);
        Db::exec('ALTER TABLE ckup_pre_visit DROP COLUMN oapp_id');
    }
});

test('รายละเอียดนัด: oapp + รายการในใบ Lab', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $id = visitBooking();
    try {
        $s = HosxpDirect::sendBooking($id, 'test');
        $d = Hosxp::preVisitDetail($s['ckup_pre_visit_id']);
        eq([$d['oapp']['oapp_id'], $d['oapp']['nexttime'], $d['oapp']['nexttime_end'], $d['oapp']['clinic']], [$s['oapp_id'], '08:00:00', '12:00:00', '045']);
        $chem = $d['sheets'][1];
        eq($chem['form_name'], 'CHECKUP-Chemistry');
        eq(count($chem['items']), 3, 'บริการ 3 รายการ (FBS, Lipid profile, Creatinine)');
        eq($chem['items'][1]['type'], 'PROFILE');
        eq(array_sum(array_column($chem['items'], 'price')), $chem['total']);
        eq(Hosxp::preVisitDetail(999999), null);
    } finally {
        visitCleanup($id);
    }
});

test('นัดล่วงหน้าของ HN', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $id = visitBooking();
    try {
        $s = HosxpDirect::sendBooking($id, 'test');
        $f = Hosxp::futurePreVisits('0012345', '2026-12-01');
        eq(array_column($f, 'pre_visit_id'), [$s['ckup_pre_visit_id']]);
        eq($f[0]['date'], '2026-12-28');
        eq(Hosxp::futurePreVisits('0012345', '2026-12-29'), []);
    } finally {
        visitCleanup($id);
    }
});

test('ป้ายตู้แสดงเฉพาะเมื่ออ่านฐานเดียวกับที่เขียน', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $id = visitBooking();
    try {
        $s = HosxpDirect::sendBooking($id, 'test');
        $k = PreVisit::kioskInfo('2026-12-28', '2026-12-28', getenv('CHECKUP_DB_NAME'));
        eq([$k['write_db'], $k['can_write'], $k['same_db']], [getenv('CHECKUP_DB_NAME'), true, true]);
        eq($k['kiosk_pre_visits'][$s['ckup_pre_visit_id']]['booking_id'], $id);
        foreach (['hos', null, ''] as $other) {
            $k = PreVisit::kioskInfo('2026-12-28', '2026-12-28', $other);
            eq([$k['same_db'], $k['kiosk_pre_visits']], [false, []], 'อ่านฐาน ' . var_export($other, true));
        }
        visitConfig([], []);
        eq(PreVisit::kioskInfo('2026-12-28', '2026-12-28', getenv('CHECKUP_DB_NAME'))['can_write'], false);
    } finally {
        visitConfig([], [getenv('CHECKUP_DB_NAME')]);
        visitCleanup($id);
    }
});

test('ใบนัดที่ยังไม่ส่งเข้า HOSxP', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $id = visitBooking();
    try {
        // ฐานทดสอบมีใบนัดตัวอย่างวันเดียวกันอยู่แล้ว: ดูเฉพาะใบที่สร้าง
        $mine = function () use ($id) {
            return array_values(array_filter(PreVisit::kioskInfo('2026-12-28', '2026-12-28', null)['unsent'], function ($u) use ($id) { return $u['booking_id'] === $id; }));
        };
        $u = $mine();
        eq([$u[0]['hn'], $u[0]['slot_period'], $u[0]['items_count']], ['0012345', '08:00-12:00', 7]);
        HosxpDirect::sendBooking($id, 'test');
        eq($mine(), [], 'ส่งแล้วไม่อยู่ในรายการ');
    } finally {
        visitCleanup($id);
    }
});

/** ทำงานกับ HN 0012345 โดยพักใบนัดค้างของข้อมูลตัวอย่างไว้ก่อน (กัน ALREADY_BOOKED) แล้วคืนสภาพ */
function pvWithFreeHn(callable $fn): void
{
    $held = array_map('intval', array_column(Db::all("SELECT booking_id FROM checkup_booking WHERE hn = '0012345' AND status = 'BOOKED'"), 'booking_id'));
    if ($held) {
        Db::exec("UPDATE checkup_booking SET status = 'HELD' WHERE booking_id IN (" . implode(',', $held) . ')');
    }
    $made = [];
    try {
        $fn(function (int $id) use (&$made) { $made[] = $id; });
    } finally {
        foreach ($made as $id) {
            visitCleanup($id);
        }
        if ($held) {
            Db::exec("UPDATE checkup_booking SET status = 'BOOKED' WHERE booking_id IN (" . implode(',', $held) . ')');
        }
    }
}

/** Slot ว่างแรกในช่วงที่จองได้ + rule_id ของรายการฟรีที่ผูก Package (ส่งเข้า HOSxP ได้) จากผล lookup */
function pvBookInput(array $look): array
{
    $slot = testFreeSlot('2099-01-01');
    $ids = array_values(array_map(function ($i) { return $i['rule_id']; }, array_filter($look['free'], function ($i) { return !empty($i['package_id']); })));
    ok($slot && $ids, 'ต้องมี Slot ว่างและรายการฟรี');
    return ['hn' => '0012345', 'date' => $slot['slot_date'], 'period' => $slot['slot_period'], 'ruleIds' => array_slice($ids, 0, 2)];
}

test('จองจากหน้าเจ้าหน้าที่: จองแล้วส่งเข้า HOSxP ได้ใบ Lab และจดผู้ทำ', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    pvWithFreeHn(function ($made) {
        $r = PreVisit::book(pvBookInput(PreVisit::lookup(['hn' => '0012345'])), 'staff:test');
        $made($r['slip']['booking_id']);
        eq($r['hosxp_error'], null);
        ok($r['hosxp']['oapp_id'] > 0 && count($r['hosxp']['lab_orders']) > 0);
        eq(Db::one('SELECT created_by FROM checkup_hosxp_visit_write WHERE booking_id = ? AND deleted_at IS NULL', [$r['slip']['booking_id']])['created_by'], 'staff:test');
        eq((int)Db::one('SELECT oapp_id FROM checkup_booking WHERE booking_id = ?', [$r['slip']['booking_id']])['oapp_id'], $r['hosxp']['oapp_id']);
    });
});

test('จองแล้วส่งไม่สำเร็จ: ใบนัดยังอยู่ ส่งซ้ำได้', function () {
    visitConfig(['clinic' => ''], [getenv('CHECKUP_DB_NAME')]);
    pvWithFreeHn(function ($made) {
        $r = PreVisit::book(pvBookInput(PreVisit::lookup(['hn' => '0012345'])), 'staff:test');
        $id = $r['slip']['booking_id'];
        $made($id);
        eq([$r['hosxp'], $r['hosxp_error']['code']], [null, 'VISIT_CONFIG']);
        eq(Db::one('SELECT status FROM checkup_booking WHERE booking_id = ?', [$id])['status'], 'BOOKED');
        visitConfig([], [getenv('CHECKUP_DB_NAME')]);
        ok(PreVisit::send($id, 'staff:test')['oapp_id'] > 0, 'ส่งซ้ำได้');
    });
});

test('ยกเลิก: HOSxP เริ่มตรวจแล้วยกเลิกไม่ได้ ยังไม่เริ่มยกเลิกได้', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    pvWithFreeHn(function ($made) {
        $r = PreVisit::book(pvBookInput(PreVisit::lookup(['hn' => '0012345'])), 'staff:test');
        $id = $r['slip']['booking_id'];
        $made($id);
        $pv = $r['hosxp']['ckup_pre_visit_id'];
        $oapps = (int)Db::one('SELECT COUNT(*) n FROM oapp')['n'];
        foreach (['ckup_visit_status_type_id = 2', 'ckup_ovst_id = 55'] as $started) {
            Db::exec("UPDATE ckup_pre_visit SET $started WHERE ckup_pre_visit_id = ?", [$pv]);
            throwsCode(function () use ($id) { PreVisit::cancel($id, 'staff:test'); }, 'PRE_VISIT_STARTED');
            Db::exec('UPDATE ckup_pre_visit SET ckup_visit_status_type_id = 1, ckup_ovst_id = NULL WHERE ckup_pre_visit_id = ?', [$pv]);
        }
        $n = $r['hosxp']['lab_orders'][0]['ckup_pre_lab_order_number'];
        Db::exec("UPDATE ckup_pre_lab_head SET vn = '690101000001' WHERE ckup_pre_lab_order_number = ?", [$n]);
        throwsCode(function () use ($id) { PreVisit::cancel($id, 'staff:test'); }, 'PRE_VISIT_STARTED');
        Db::exec('UPDATE ckup_pre_lab_head SET vn = NULL WHERE ckup_pre_lab_order_number = ?', [$n]);
        eq((int)Db::one('SELECT COUNT(*) n FROM oapp')['n'], $oapps, 'ยังไม่ลบอะไร');

        $c = PreVisit::cancel($id, 'staff:test');
        eq([$c['cancelled'], $c['deleted']['oapp'], $c['deleted']['ckup_pre_visit']], [true, 1, 1]);
        eq(Db::one('SELECT status FROM checkup_booking WHERE booking_id = ?', [$id])['status'], 'CANCELLED');
    });
});

test('จอง/ส่ง/ยกเลิก: ฐานเขียนไม่ได้ ไม่อ่านไม่เขียน', function () {
    visitConfig([], []);
    try {
        throwsCode(function () { PreVisit::lookup(['hn' => '0012345']); }, 'WRITE_NOT_ALLOWED');
        throwsCode(function () { PreVisit::book(['hn' => '0012345', 'date' => '2026-12-28', 'period' => '08:00-09:00', 'ruleIds' => [1]], 'staff:test'); }, 'WRITE_NOT_ALLOWED');
        throwsCode(function () { PreVisit::send(1, 'staff:test'); }, 'WRITE_NOT_ALLOWED');
        throwsCode(function () { PreVisit::cancel(1, 'staff:test'); }, 'WRITE_NOT_ALLOWED');
    } finally {
        visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    }
});

test('lookup ด้วย HN ไม่ส่งเลขบัตรออกไป และบอกนัดที่มีใน HOSxP', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $id = visitBooking();
    try {
        HosxpDirect::sendBooking($id, 'test');
        $l = PreVisit::lookup(['hn' => '0012345']);
        eq($l['patient']['hn'], '0012345');
        ok(strpos(json_encode($l), '1100000000016') === false, 'ไม่มีเลขบัตร');
        eq(array_column($l['future_pre_visits'], 'date'), ['2026-12-28']);
        eq(count($l['window']), 2);
        throwsCode(function () { PreVisit::lookup(['hn' => '9999999']); }, 'NOT_FOUND');
        throwsCode(function () { PreVisit::lookup([]); }, 'BAD_REQUEST');
    } finally {
        visitCleanup($id);
    }
});

// ---------- จากการรีวิว (Important 3–6) ----------

test('จองแล้วส่งพังแบบไม่คาดคิด (ไม่ใช่ ApiError): ใบนัดยังอยู่ ได้ hosxp_error ไม่ใช่ 500', function () {
    visitConfig(['clinic' => ['x']], [getenv('CHECKUP_DB_NAME')]); // clinic เป็น array -> Array to string ใน visitSettings
    set_error_handler(function ($no, $msg) { throw new ErrorException($msg, 0, $no); });
    try {
        pvWithFreeHn(function ($made) {
            $r = PreVisit::book(pvBookInput(PreVisit::lookup(['hn' => '0012345'])), 'staff:test');
            $made($r['slip']['booking_id']);
            eq($r['hosxp'], null);
            eq($r['hosxp_error']['code'], 'HOSXP_SEND_FAILED');
            eq(Db::one('SELECT status FROM checkup_booking WHERE booking_id = ?', [$r['slip']['booking_id']])['status'], 'BOOKED');
        });
    } finally {
        restore_error_handler();
        visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    }
});

test('ยกเลิก: ใบเตรียมตรวจหายไปจาก HOSxP แล้ว (ลงทะเบียนไปแล้ว) ไม่ลบนัด oapp', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $id = visitBooking();
    try {
        $r = HosxpDirect::sendBooking($id, 'test');
        $row = Db::one('SELECT * FROM ckup_pre_visit WHERE ckup_pre_visit_id = ?', [$r['ckup_pre_visit_id']]);
        Db::exec('DELETE FROM ckup_pre_visit WHERE ckup_pre_visit_id = ?', [$r['ckup_pre_visit_id']]);
        try {
            throwsCode(function () use ($id) { PreVisit::cancel($id, 'staff:test'); }, 'PRE_VISIT_STARTED');
            eq((int)Db::one('SELECT COUNT(*) n FROM oapp WHERE oapp_id = ?', [$r['oapp_id']])['n'], 1, 'oapp ยังอยู่');
            eq(Db::one('SELECT status FROM checkup_booking WHERE booking_id = ?', [$id])['status'], 'BOOKED');
        } finally {
            Db::exec('INSERT INTO ckup_pre_visit (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
        }
    } finally {
        visitCleanup($id);
    }
});

test('ลบแบบกันเริ่มตรวจ: เช็กในธุรกรรมเดียวกับการลบ เริ่มตรวจแล้วไม่ลบอะไร', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $id = visitBooking();
    try {
        $r = HosxpDirect::sendBooking($id, 'test');
        $log = (int)Db::one('SELECT id FROM checkup_hosxp_visit_write WHERE booking_id = ? AND deleted_at IS NULL', [$id])['id'];
        Db::exec('UPDATE ckup_pre_visit SET ckup_visit_status_type_id = 2 WHERE ckup_pre_visit_id = ?', [$r['ckup_pre_visit_id']]);
        throwsCode(function () use ($log) { HosxpDirect::deleteVisitWrite($log, 'test', true); }, 'PRE_VISIT_STARTED');
        eq((int)Db::one('SELECT COUNT(*) n FROM ckup_pre_lab_order WHERE ckup_pre_lab_order_number = ?', [$r['lab_orders'][0]['ckup_pre_lab_order_number']])['n'] > 0, true, 'ใบ Lab ยังอยู่');
        eq(Db::one('SELECT deleted_at FROM checkup_hosxp_visit_write WHERE id = ?', [$log])['deleted_at'], null);
        Db::exec('UPDATE ckup_pre_visit SET ckup_visit_status_type_id = 1 WHERE ckup_pre_visit_id = ?', [$r['ckup_pre_visit_id']]);
    } finally {
        visitCleanup($id);
    }
});

test('ยกเลิก: ส่งไว้คนละฐานกับที่ต่ออยู่ หรือมี oapp_id แต่ไม่มีบันทึกการส่ง ไม่ยกเลิก', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $id = visitBooking();
    try {
        HosxpDirect::sendBooking($id, 'test');
        Db::exec("UPDATE checkup_hosxp_visit_write SET db_name = 'other_test' WHERE booking_id = ? AND deleted_at IS NULL", [$id]);
        throwsCode(function () use ($id) { PreVisit::cancel($id, 'staff:test'); }, 'WRITE_NOT_ALLOWED');
        eq(Db::one('SELECT status FROM checkup_booking WHERE booking_id = ?', [$id])['status'], 'BOOKED');
    } finally {
        Db::exec("UPDATE checkup_hosxp_visit_write SET db_name = ? WHERE booking_id = ? AND deleted_at IS NULL", [getenv('CHECKUP_DB_NAME'), $id]);
        visitCleanup($id);
    }
    $id = visitBooking();
    try {
        Db::exec('UPDATE checkup_booking SET oapp_id = 999999 WHERE booking_id = ?', [$id]);
        throwsCode(function () use ($id) { PreVisit::cancel($id, 'staff:test'); }, 'HOSXP_UNLOGGED');
        eq(Db::one('SELECT status FROM checkup_booking WHERE booking_id = ?', [$id])['status'], 'BOOKED');
    } finally {
        visitCleanup($id);
    }
});

test('ใบนัดที่ยกเลิกจากแท็บ Slot แล้ว แต่ยังอยู่ใน HOSxP: แสดงว่ายกเลิกแล้ว และลบออกจาก HOSxP ได้', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $id = visitBooking();
    try {
        $r = HosxpDirect::sendBooking($id, 'test');
        Booking::cancel($id);
        $k = PreVisit::kioskInfo('2026-12-28', '2026-12-28', getenv('CHECKUP_DB_NAME'));
        eq($k['kiosk_pre_visits'][$r['ckup_pre_visit_id']]['cancelled'], true);
        $c = PreVisit::cancel($id, 'staff:test');
        eq([$c['cancelled'], $c['deleted']['oapp']], [false, 1]);
        throwsCode(function () use ($id) { PreVisit::cancel($id, 'staff:test'); }, 'NOT_FOUND');
    } finally {
        visitCleanup($id);
    }
});

test('อ่านนัดเป็นช่วงวันที่: เรียงตามวัน มีชื่อสิทธิ์ วันนัดและช่วงเวลานัดจาก oapp', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $a = visitBooking();
    $b = visitBooking();
    try {
        $sa = HosxpDirect::sendBooking($a, 'test');
        Db::exec("UPDATE checkup_booking SET slot_date = '2026-12-29' WHERE booking_id = ?", [$b]);
        $sb = HosxpDirect::sendBooking($b, 'test');
        $rows = Hosxp::preVisits('2026-12-28', '2026-12-29');
        $mine = array_values(array_filter($rows, function ($r) use ($sa, $sb) { return in_array($r['pre_visit_id'], [$sa['ckup_pre_visit_id'], $sb['ckup_pre_visit_id']], true); }));
        eq(array_column($mine, 'date'), ['2026-12-28', '2026-12-29'], 'เรียงตามวัน');
        $r = $mine[0];
        eq([$r['pttype'], $r['pttype_name'], $r['appt_date'], $r['time_from'], $r['time_to']], ['10', 'บัตรทอง (UC)', '2026-12-28', '08:00', '12:00']);
        eq(pvRow(Hosxp::preVisits('2026-12-29'), $sb['ckup_pre_visit_id'])['appt_date'], '2026-12-29', 'วันเดียว (ไม่ส่ง to) ยังใช้ได้');
        eq(pvRow(Hosxp::preVisits('2026-12-29', '2026-12-30'), $sa['ckup_pre_visit_id']), null, 'นอกช่วงไม่มา');
        $k = PreVisit::kioskInfo('2026-12-28', '2026-12-29', getenv('CHECKUP_DB_NAME'));
        ok(isset($k['kiosk_pre_visits'][$sa['ckup_pre_visit_id']], $k['kiosk_pre_visits'][$sb['ckup_pre_visit_id']]), 'ป้ายตู้ครบทั้งช่วง');
    } finally {
        visitCleanup($a);
        visitCleanup($b);
    }
});

test('ใบนัดที่ยังไม่ส่งเข้า HOSxP ในช่วงวันที่ มีวันที่ของใบนัด', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $id = visitBooking();
    try {
        Db::exec("UPDATE checkup_booking SET slot_date = '2026-12-30' WHERE booking_id = ?", [$id]);
        $find = function ($from, $to) use ($id) {
            return array_values(array_filter(PreVisit::kioskInfo($from, $to, null)['unsent'], function ($u) use ($id) { return $u['booking_id'] === $id; }));
        };
        eq($find('2026-12-28', '2026-12-30')[0]['slot_date'], '2026-12-30');
        eq($find('2026-12-28', '2026-12-29'), []);
    } finally {
        visitCleanup($id);
    }
});

test('กรองนัดตามวันที่ลงทะเบียน (ckup_pre_visit_add_date) ไม่ใช่วันนัด + ป้ายตู้ผูกด้วยเลขนัด', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $a = visitBooking();
    try {
        $s = HosxpDirect::sendBooking($a, 'test');
        $pv = $s['ckup_pre_visit_id'];
        Db::exec("UPDATE ckup_pre_visit SET ckup_pre_visit_add_date = '2026-12-10' WHERE ckup_pre_visit_id = ?", [$pv]);
        $r = pvRow(Hosxp::preVisits('2026-12-10', null, 'reg'), $pv);
        eq([$r['reg_date'], $r['appt_date']], ['2026-12-10', '2026-12-28'], 'วันลงทะเบียนกับวันนัดแยกกัน');
        eq(pvRow(Hosxp::preVisits('2026-12-10'), $pv), null, 'ตามวันนัด (ตั้งต้น) วันที่ 10 ไม่มา');
        eq(pvRow(Hosxp::preVisits('2026-12-28', null, 'reg'), $pv), null, 'ตามวันลงทะเบียน วันนัดไม่มา');
        eq(pvRow(Hosxp::preVisits('2026-12-28'), $pv)['reg_date'], '2026-12-10');
        $k = PreVisit::kioskInfo('2026-12-10', '2026-12-10', getenv('CHECKUP_DB_NAME'), 'reg', [$pv]);
        ok(isset($k['kiosk_pre_visits'][$pv]), 'ป้ายตู้มาแม้วันนัดอยู่นอกช่วง');
        eq(PreVisit::kioskInfo('2026-12-10', '2026-12-10', getenv('CHECKUP_DB_NAME'), 'reg', [])['kiosk_pre_visits'], [], 'ไม่มีเลขนัด = ไม่มีป้าย');
    } finally {
        visitCleanup($a);
    }
});
