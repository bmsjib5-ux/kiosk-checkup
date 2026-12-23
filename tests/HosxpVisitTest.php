<?php
// ส่งใบนัดจากตู้เข้า HOSxP (oapp + ckup_pre_visit + ckup_pre_lab_head/order/order_service)
// ชุดทดสอบชี้ hosxp_direct ไปที่ checkup_test ซึ่งมีตาราง HOSxP จำลอง

require_once __DIR__ . '/visit_helpers.php';

test('ส่งใบนัดเข้า HOSxP: oapp + ckup_pre_visit + ใบ Lab แยกตามจุดบริการ แล้วลบคืนด้วยเลขที่จดไว้', function () {
    visitConfig();
    $id = visitBooking();
    try {
        $r = HosxpDirect::sendBooking($id, 'test');
        eq($r['database'], getenv('CHECKUP_DB_NAME'));

        $o = Db::one('SELECT hn, vn, nextdate, nexttime, nexttime_end, clinic, depcode, doctor, app_user, oapp_status_id, note, lab_list_text FROM oapp WHERE oapp_id = ?', [$r['oapp_id']]);
        eq([$o['hn'], $o['nextdate'], $o['nexttime'], $o['nexttime_end'], $o['clinic'], $o['depcode'], $o['doctor'], $o['app_user'], (int)$o['oapp_status_id']],
           ['0012345', '2026-12-28', '08:00:00', '12:00:00', '045', 'CHK', 'D01', 'kiosk', 1]);
        eq($o['vn'], Db::one("SELECT vn FROM ovst WHERE hn = '0012345' ORDER BY vstdate DESC, vn DESC LIMIT 1")['vn'], 'ผูก visit ล่าสุด');
        ok(strpos($o['note'], 'ใบนัด ' . $id) !== false);
        ok(strpos($o['lab_list_text'], 'Lipid profile') !== false);
        eq((int)Db::one('SELECT oapp_id FROM checkup_booking WHERE booking_id = ?', [$id])['oapp_id'], $r['oapp_id'], 'ใบนัดในระบบตู้จำ oapp_id');

        // ใบ Lab: ไม่มีจุดบริการ (Uric acid) / Chemistry / Hematology
        eq(array_column($r['lab_orders'], 'form_name'), ['CHECKUP', 'CHECKUP-Chemistry', 'CHECKUP-Hematology']);
        eq(array_column($r['lab_orders'], 'services'), [1, 3, 1]);
        eq(array_column($r['lab_orders'], 'orders'), [1, 4, 1], 'Lipid profile แตกเป็น Lab ย่อย 2 ตัว');
        eq(array_keys($r['id_methods']), ['oapp_id', 'ckup_pre_lab_order_number', 'ckup_pre_lab_order_service_id', 'ckup_pre_visit_id'], 'บอกวิธีได้เลขทุกช่อง');
        eq(array_unique(array_merge(array_values($r['id_methods']), array_column($r['lab_orders'], 'id_method'))), ['max+1']);
        $chem = $r['lab_orders'][1]['ckup_pre_lab_order_number'];
        $h = Db::one('SELECT hn, form_name, sub_group_list, oapp_id, nextdate, order_department, doctor_code, department, confirm_report FROM ckup_pre_lab_head WHERE ckup_pre_lab_order_number = ?', [$chem]);
        eq([$h['hn'], $h['sub_group_list'], (int)$h['oapp_id'], $h['nextdate'], $h['order_department'], $h['doctor_code'], $h['department'], $h['confirm_report']],
           ['0012345', '10', $r['oapp_id'], '2026-12-28', 'CHK', 'D01', 'OPD', 'N']);
        $sv = Db::all('SELECT lab_order_type, lab_code, price FROM ckup_pre_lab_order_service WHERE ckup_pre_lab_order_number = ? ORDER BY ckup_pre_lab_order_service_id', [$chem]);
        eq(array_map(function ($x) { return [$x['lab_order_type'], (int)$x['lab_code'], (float)$x['price']]; }, $sv),
           [['ITEM', 101, 40.0], ['PROFILE', 10, 140.0], ['ITEM', 105, 50.0]], 'ราคาจาก ckup_prog_detail');
        $od = Db::all('SELECT lab_items_code, lab_items_sub_group_code, order_type, confirm, lab_items_name_ref, lab_items_normal_value_ref FROM ckup_pre_lab_order WHERE ckup_pre_lab_order_number = ? ORDER BY lab_items_code', [$chem]);
        eq(array_map(function ($x) { return [(int)$x['lab_items_code'], $x['lab_items_sub_group_code'] === null ? null : (int)$x['lab_items_sub_group_code']]; }, $od),
           [[101, null], [102, 10], [103, 10], [105, null]]);
        eq([$od[0]['order_type'], $od[0]['confirm'], $od[0]['lab_items_name_ref'], $od[0]['lab_items_normal_value_ref']], ['A', 'N', 'Glucose (FBS)', '70 - 100']);

        $pv = Db::one('SELECT * FROM ckup_pre_visit WHERE ckup_pre_visit_id = ?', [$r['ckup_pre_visit_id']]);
        $nums = array_column($r['lab_orders'], 'ckup_pre_lab_order_number');
        eq([$pv['patient_hn'], $pv['pttype'], $pv['ckup_pre_visit_vstdate'], $pv['ckup_pre_visit_vsttime'], $pv['ckup_pre_visit_prog_list'], (int)$pv['ckup_pre_visit_prog_id']],
           ['0012345', '10', '2026-12-28', '08:00:00', '1,3', 1], 'CXR อยู่ Package 3');
        eq([(int)$pv['ckup_service_type_id'], (int)$pv['ckup_visit_status_type_id'], $pv['ckup_pre_visit_depcode'], $pv['ckup_pre_visit_doctor'], $pv['staff']],
           [2, 1, 'CHK', 'D01', 'kiosk']);
        eq([$pv['ckup_pre_lab_order_num_list'], (int)$pv['ckup_pre_lab_order_number']], [implode(',', $nums), end($nums)]);

        eq(array_column($r['skipped'], 'item_name'), ['ตรวจเสริม', 'CXR'], 'รายการเสริมและ X-Ray ไม่อยู่ในใบ Lab');

        throwsCode(function () use ($id) { HosxpDirect::sendBooking($id, 'test'); }, 'ALREADY_SENT');

        // ลบคืน: แถวที่เขียนหายครบ ใบนัดในระบบตู้ล้าง oapp_id แล้วส่งใหม่ได้
        $log = Db::one('SELECT id FROM checkup_hosxp_visit_write WHERE booking_id = ? AND deleted_at IS NULL', [$id]);
        $d = HosxpDirect::deleteVisitWrite((int)$log['id'], 'test');
        eq($d['deleted'], ['ckup_pre_lab_order_service' => 5, 'ckup_pre_lab_order' => 6, 'ckup_pre_lab_head' => 3, 'ckup_pre_visit' => 1, 'oapp' => 1]);
        $in = implode(',', $nums);
        eq((int)Db::one("SELECT COUNT(*) n FROM ckup_pre_lab_head WHERE ckup_pre_lab_order_number IN ($in)")['n'], 0);
        eq(Db::one('SELECT oapp_id FROM oapp WHERE oapp_id = ?', [$r['oapp_id']]), null);
        eq(Db::one('SELECT oapp_id FROM checkup_booking WHERE booking_id = ?', [$id])['oapp_id'], null);
        throwsCode(function () use ($log) { HosxpDirect::deleteVisitWrite((int)$log['id'], 'test'); }, 'NOT_FOUND');
        $again = HosxpDirect::sendBooking($id, 'test');
        ok(Db::one('SELECT oapp_id FROM oapp WHERE oapp_id = ?', [$again['oapp_id']]) !== null, 'ลบแล้วส่งใหม่ได้');
    } finally {
        visitCleanup($id);
    }
});

test('ส่งใบนัดเข้า HOSxP: สมาชิกกลุ่ม Lab นับจาก lab_items_sub_group_list ด้วย (ไม่ซ้ำ ข้าม Lab ที่ปิด)', function () {
    visitConfig();
    Db::exec("INSERT INTO lab_items (lab_items_code, lab_items_name, lab_items_sub_group_code, active_status) VALUES (198, 'LDL (list)', NULL, 'Y'), (197, 'Old (list)', NULL, 'N')");
    Db::exec('INSERT INTO lab_items_sub_group_list (lab_items_sub_group_code, lab_items_code) VALUES (10, 198), (10, 197), (10, 102)');
    $id = visitBooking();
    try {
        $r = HosxpDirect::sendBooking($id, 'test');
        $chem = $r['lab_orders'][1]['ckup_pre_lab_order_number'];
        $od = Db::all('SELECT lab_items_code, lab_items_sub_group_code FROM ckup_pre_lab_order WHERE ckup_pre_lab_order_number = ? ORDER BY lab_items_code', [$chem]);
        eq(array_map(function ($x) { return [(int)$x['lab_items_code'], $x['lab_items_sub_group_code'] === null ? null : (int)$x['lab_items_sub_group_code']]; }, $od),
           [[101, null], [102, 10], [103, 10], [105, null], [198, 10]], '198 มาจาก list · 102 ไม่ซ้ำ · 197 ปิดใช้');
    } finally {
        visitCleanup($id);
        Db::exec('DELETE FROM lab_items_sub_group_list WHERE lab_items_sub_group_code = 10 AND lab_items_code IN (198, 197, 102)');
        Db::exec('DELETE FROM lab_items WHERE lab_items_code IN (198, 197)');
    }
});

test('ส่งใบนัดเข้า HOSxP: ฐานที่ไม่อนุญาต / ค่าตั้งไม่ครบ / ใบนัดยกเลิก / ไม่มีรายการใน Package', function () {
    $id = visitBooking();
    $cancelled = visitBooking('CANCELLED');
    $extraOnly = visitBooking('BOOKED', [['item_code' => 'EXTRA1', 'item_name' => 'ตรวจเสริม', 'free' => false]]);
    $before = (int)Db::one('SELECT COUNT(*) n FROM oapp')['n'];
    try {
        visitConfig([], []);
        throwsCode(function () use ($id) { HosxpDirect::sendBooking($id, 'test'); }, 'WRITE_NOT_ALLOWED');
        visitConfig(['clinic' => ''], [getenv('CHECKUP_DB_NAME')]);
        throwsCode(function () use ($id) { HosxpDirect::sendBooking($id, 'test'); }, 'VISIT_CONFIG');
        visitConfig();
        throwsCode(function () use ($cancelled) { HosxpDirect::sendBooking($cancelled, 'test'); }, 'BOOKING_NOT_ACTIVE');
        throwsCode(function () use ($extraOnly) { HosxpDirect::sendBooking($extraOnly, 'test'); }, 'NOTHING_TO_SEND');
        throwsCode(function () { HosxpDirect::sendBooking(999999, 'test'); }, 'BOOKING_NOT_FOUND');
        eq((int)Db::one('SELECT COUNT(*) n FROM oapp')['n'], $before, 'ไม่มีแถวค้างจากคำขอที่ไม่ผ่าน');
    } finally {
        visitConfig(['clinic' => '045'], [getenv('CHECKUP_DB_NAME')]);
        foreach ([$id, $cancelled, $extraOnly] as $b) {
            visitCleanup($b);
        }
    }
});

test('REST ส่งใบนัดเข้า HOSxP: ต้องเป็นเลขบัตรของเจ้าของใบนัด', function () {
    visitConfig();
    $id = visitBooking();
    try {
        // 1100000000024 = HN 0045821 ไม่ใช่เจ้าของใบนัด
        throwsCode(function () use ($id) { RestApi::sendToHosxp($id, ['cid' => '1100000000024'], 'test-kiosk'); }, 'BOOKING_NOT_FOUND');
        throwsCode(function () use ($id) { RestApi::sendToHosxp($id, ['cid' => '123'], 'test-kiosk'); }, 'CID_INVALID');
        $r = RestApi::sendToHosxp($id, ['cid' => '1100000000016'], 'test-kiosk');
        eq($r['booking_id'], $id);
        eq(count($r['lab_orders']), 3);
        eq(Db::one('SELECT created_by FROM checkup_hosxp_visit_write WHERE booking_id = ? AND deleted_at IS NULL', [$id])['created_by'], 'api:test-kiosk');
    } finally {
        visitCleanup($id);
    }
});

test('ส่งใบนัดเข้า HOSxP: รายการผูก Package อื่นใน HOSxP ฐานนี้ ไม่เขียนเลย', function () {
    visitConfig();
    // กฎอ่านจากอีกฐาน: ใบนัดจำ Package 9 แต่ ckup_prog_detail 11 ในฐานนี้เป็นของ Package 1
    $id = visitBooking('BOOKED', [['rule_id' => -(7 * 1000000000 + 11), 'item_code' => 'FBS', 'item_name' => 'FBS', 'free' => true, 'package_id' => 9]]);
    $before = (int)Db::one('SELECT COUNT(*) n FROM oapp')['n'];
    try {
        throwsCode(function () use ($id) { HosxpDirect::sendBooking($id, 'test'); }, 'PACKAGE_MISMATCH');
        eq((int)Db::one('SELECT COUNT(*) n FROM oapp')['n'], $before);
    } finally {
        visitCleanup($id);
    }
});

test('ส่งใบนัดเข้า HOSxP: ฐานที่เพิ่มช่อง ckup_pre_visit.oapp_id ได้เลขนัดคู่กัน และเติมให้ชุดเก่าได้', function () {
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $old = visitBooking();
    $new = null;
    try {
        $a = HosxpDirect::sendBooking($old, 'test');   // ฐานยังไม่มีช่อง: ข้ามไปเงียบ ๆ
        $r = HosxpDirect::addPreVisitOappColumn();
        eq([$r['column_added'], $r['filled']], [true, 1], 'เพิ่มช่องแล้วเติมเลขนัดให้ชุดที่ส่งไว้');
        eq((int)Db::one('SELECT oapp_id FROM ckup_pre_visit WHERE ckup_pre_visit_id = ?', [$a['ckup_pre_visit_id']])['oapp_id'], $a['oapp_id']);
        eq(HosxpDirect::addPreVisitOappColumn()['column_added'], false, 'รันซ้ำได้');

        $new = visitBooking();
        Db::exec("UPDATE checkup_booking SET slot_date = '2026-12-29' WHERE booking_id = ?", [$new]);
        $b = HosxpDirect::sendBooking($new, 'test');
        eq((int)Db::one('SELECT oapp_id FROM ckup_pre_visit WHERE ckup_pre_visit_id = ?', [$b['ckup_pre_visit_id']])['oapp_id'], $b['oapp_id'], 'ส่งใหม่ใส่เลขนัดเอง');
    } finally {
        visitCleanup($old);
        if ($new) visitCleanup($new);
        Db::exec('ALTER TABLE ckup_pre_visit DROP COLUMN oapp_id');
    }
});
