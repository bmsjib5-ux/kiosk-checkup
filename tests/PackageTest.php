<?php
// ตั้งค่า Package: อ่าน ckup_prog/ckup_prog_detail (ตารางจำลองใน checkup_test) + ผูกเงื่อนไขสิทธิ์ต่อรายการ + แก้ Package ผ่านฐานตรง
// ชุดทดสอบชี้ hosxp_direct ไปที่ checkup_test (ดู App::config) จึงไม่แตะ hosxp4_test

test('Package: อ่านรายการพร้อมชื่อ ชนิด และ lab (Lab Group = lab ในกลุ่ม)', function () {
    $pk = [];
    foreach (Hosxp::packages() as $p) {
        $pk[$p['prog_id']] = $p;
    }
    eq(array_keys($pk), [1, 2, 3, 4]);
    eq($pk[1]['active'], true);
    $items = array_column($pk[1]['items'], null, 'detail_id');
    eq([$items[11]['type_name'], $items[11]['name'], array_column($items[11]['labs'], 'lab_items_code')], ['Lab', 'Glucose (FBS)', [101]]);
    eq([$items[12]['type_name'], array_column($items[12]['labs'], 'lab_items_code')], ['Lab Group', [102, 103]]);
    $x = array_column($pk[3]['items'], null, 'detail_id')[33];
    eq([$x['type_name'], $x['name'], $x['labs']], ['X-Ray', 'Chest PA (CXR)', []]);
    eq(array_column(Hosxp::searchPackageItems(3, 'LIPID'), 'code'), [10], 'ค้นหาไม่สนตัวพิมพ์');
    throwsCode(function () { Hosxp::searchPackageItems(9, 'x'); }, 'VALIDATION');
});

test('Package: lab ในกลุ่มนับจาก lab_items_sub_group_list ด้วย (ไม่ซ้ำ เรียงตามรหัส)', function () {
    // lab 199 กลุ่มหลักไม่ใช่กลุ่ม 10 แต่อยู่ใน Profile กลุ่ม 10 · 102 อยู่ทั้งสองทาง (ต้องไม่ซ้ำ)
    Db::exec("INSERT INTO lab_items (lab_items_code, lab_items_name, lab_items_sub_group_code) VALUES (199, 'Triglyceride', NULL)");
    Db::exec('INSERT INTO lab_items_sub_group_list (lab_items_sub_group_code, lab_items_code) VALUES (10, 199), (10, 102)');
    try {
        $g = Hosxp::labGroups([10]);
        eq(array_column($g[10]['labs'], 'lab_items_code'), [102, 103, 199]);
        eq(array_column($g[10]['labs'], 'lab_items_name'), ['Cholesterol', 'HDL-Cholesterol', 'Triglyceride']);
        $pk = array_column(Hosxp::packages(), null, 'prog_id');
        eq(array_column(array_column($pk[1]['items'], null, 'detail_id')[12]['labs'], 'lab_items_code'), [102, 103, 199], 'รายการ Lab Group ใน Package');
    } finally {
        Db::exec('DELETE FROM lab_items_sub_group_list WHERE lab_items_sub_group_code = 10 AND lab_items_code IN (102, 199)');
        Db::exec('DELETE FROM lab_items WHERE lab_items_code = 199');
    }
});

test('Package: กฎตัวอย่างผูกกับรายการใน Package / บันทึกเงื่อนไขใหม่พร้อม prog_detail_id', function () {
    $byId = array_column(Rules::all(), null, 'rule_id');
    eq($byId[1]['prog_detail_id'], 11);
    $in = ['package_id' => 3, 'package_name' => 'PKG03 ตรวจสุขภาพประกันสังคม 35+', 'prog_detail_id' => 33, 'item_code' => 'X1', 'item_name' => 'เอกซเรย์ปอด',
           'right_group' => 'SSS', 'age_min' => 15, 'interval_month' => 36, 'effective_from' => '2026-10-01', 'lab_codes' => []];
    $id = Rules::save($in, 'admin');
    try {
        eq(Rules::get($id)['prog_detail_id'], 33);
        Rules::save(array_merge($in, ['prog_detail_id' => '']), 'admin', $id);
        eq(Rules::get($id)['prog_detail_id'], null, 'ว่าง = ยกเลิกการผูก');
        throwsCode(function () use ($in) { Rules::save(array_merge($in, ['prog_detail_id' => 'x']), 'admin'); }, 'VALIDATION');
    } finally {
        Db::exec('DELETE FROM checkup_rule WHERE rule_id = ?', [$id]);
    }
});

test('Package: เพิ่ม/แก้ Package เพิ่มรายการ กันซ้ำ แล้วลบด้วย id + จดแถวเดิม', function () {
    $p = HosxpDirect::savePackage(['name' => 'PKG ทดสอบ · ระบบตู้', 'price' => '350', 'year' => '2570', 'active' => true], 'admin');
    $pid = $p['prog_id'];
    try {
        eq([$p['database'], $p['id_method']], [getenv('CHECKUP_DB_NAME'), 'max+1']);
        $row = Db::one('SELECT ckup_prog_name, ckup_prog_price, ckup_prog_year, ckup_prog_active FROM ckup_prog WHERE ckup_prog_id = ?', [$pid]);
        eq([$row['ckup_prog_name'], (float)$row['ckup_prog_price'], $row['ckup_prog_year'], $row['ckup_prog_active']], ['PKG ทดสอบ ระบบตู้', 350.0, '2570', 'Y']);
        HosxpDirect::savePackage(['name' => 'PKG ทดสอบ', 'price' => 0, 'year' => '', 'active' => false], 'admin', $pid);
        eq(Db::one('SELECT ckup_prog_active a FROM ckup_prog WHERE ckup_prog_id = ?', [$pid])['a'], 'N');
        throwsCode(function () { HosxpDirect::savePackage(['name' => '', 'year' => '70'], 'admin'); }, 'VALIDATION');
        throwsCode(function () { HosxpDirect::savePackage(['name' => 'x'], 'admin', 99999); }, 'NOT_FOUND');

        $it = HosxpDirect::addPackageItem($pid, ['service_id' => 1, 'type_id' => 3, 'items_code' => 10], 'admin');
        $d = Db::one('SELECT ckup_prog_detail_type_id t, ckup_prog_detail_items_code c, ckup_prog_detail_price pr, ckup_prog_detail_qty q FROM ckup_prog_detail WHERE ckup_prog_detail_id = ?', [$it['detail_id']]);
        eq([(int)$d['t'], (int)$d['c'], (float)$d['pr'], (float)$d['q']], [3, 10, 140.0, 1.0], 'ราคาเริ่มต้นจาก group_price');
        throwsCode(function () use ($pid) { HosxpDirect::addPackageItem($pid, ['service_id' => 1, 'type_id' => 3, 'items_code' => 10], 'admin'); }, 'DUPLICATE');
        throwsCode(function () use ($pid) { HosxpDirect::addPackageItem($pid, ['type_id' => 2, 'items_code' => 999], 'admin'); }, 'NOT_FOUND');
        throwsCode(function () use ($pid) { HosxpDirect::addPackageItem($pid, ['type_id' => 1, 'items_code' => 1], 'admin'); }, 'VALIDATION');
        $it2 = HosxpDirect::addPackageItem($pid, ['service_id' => 4, 'type_id' => 4, 'items_code' => 1, 'price' => '200'], 'admin');
        eq((float)Db::one('SELECT ckup_prog_detail_price p FROM ckup_prog_detail WHERE ckup_prog_detail_id = ?', [$it2['detail_id']])['p'], 200.0);

        throwsCode(function () use ($it) { HosxpDirect::removePackageItem(1, $it['detail_id'], 'admin'); }, 'NOT_FOUND'); // ลบได้เฉพาะรายการของ Package นั้น
        eq(HosxpDirect::removePackageItem($pid, $it['detail_id'], 'admin')['deleted'], 1);
        eq((int)Db::one('SELECT COUNT(*) n FROM ckup_prog_detail WHERE ckup_prog_detail_id = ?', [$it['detail_id']])['n'], 0);
        $log = Db::one("SELECT action, row_before FROM checkup_hosxp_pkg_write WHERE table_name = 'ckup_prog_detail' AND pk = ? AND action = 'delete'", [$it['detail_id']]);
        eq((int)json_decode($log['row_before'], true)['ckup_prog_detail_items_code'], 10);
    } finally {
        Db::exec('DELETE FROM ckup_prog_detail WHERE ckup_prog_id = ?', [$pid]);
        Db::exec('DELETE FROM ckup_prog_service WHERE ckup_prog_id = ?', [$pid]);
        Db::exec('DELETE FROM ckup_prog WHERE ckup_prog_id = ?', [$pid]);
        Db::exec('DELETE FROM checkup_hosxp_pkg_write');
    }
});

test('Package: ค่าตั้งแบบหน้าจอ HOSxP จุดบริการ ห้องตรวจ ราคารายการรวม และจำนวน visit', function () {
    $pk = array_column(Hosxp::packages(), null, 'prog_id');
    $s = $pk[1]['settings'];
    eq([$s['check_order'], $s['split_lab_form'], $s['split_lab_option'], $s['split_detail'], $s['receive_charge'], $s['use_sex']], [true, true, 'SEV', true, false, false]);
    eq([$pk[2]['settings']['use_sex'], $pk[2]['settings']['sex_id']], [true, '2']);
    eq(array_column($pk[1]['services'], 'name'), ['Chemistry', 'Hematology']);
    eq([$pk[1]['services'][0]['linked'], $pk[1]['services'][0]['hl7'], $pk[1]['services'][0]['rooms'][0]['name']], [true, true, 'ห้องตรวจสุขภาพ (สมมติ)']);
    $items = array_column($pk[1]['items'], null, 'detail_id');
    eq([$items[11]['service_name'], $items[13]['service_name'], $items[15]['service_id']], ['Chemistry', 'Hematology', null]);
    eq([$pk[1]['items_total'], $pk[1]['items_unassigned']], [320.0, 1], 'แบบ HOSxP: ไม่นับรายการที่ไม่มีจุดบริการ (Uric acid 60)');
    eq([$pk[3]['visits'], $pk[1]['visits']], [2, 0], 'นับจาก ckup_ovst');
    $cat = array_column(Hosxp::serviceCatalog(), null, 'service_id');
    eq(array_map(function ($i) { return $i['type_id'] . ':' . $i['code']; }, $cat[1]['items']), ['2:101', '3:10', '2:105', '2:107', '2:108']);
    eq([$cat[5]['active'], $cat[5]['items']], [false, []]);
    eq(array_column(Hosxp::paidstList(), 'code'), ['01', '02', '03']);
});

test('Package: บันทึกค่าตั้ง เลือกรายการจากจุดบริการ ผูก ckup_prog_service ครั้งเดียว', function () {
    $p = HosxpDirect::savePackage(['name' => 'PKG ค่าตั้ง', 'price' => '100', 'active' => true, 'settings' => [
        'check_order' => true, 'split_lab_form' => true, 'split_lab_option' => 'SEV', 'use_sex' => true, 'sex_id' => '1',
        'split_detail' => true, 'receive_charge' => true, 'use_paidst' => true, 'paidst' => '02', 'icode' => '3001196']], 'admin');
    $pid = $p['prog_id'];
    try {
        $r = Db::one('SELECT * FROM ckup_prog WHERE ckup_prog_id = ?', [$pid]);
        eq([$r['ckup_check_order'], $r['ckup_split_lab_form'], $r['ckup_split_lab_option'], $r['ckup_prog_use_sex'], $r['ckup_prog_sex_id'],
            $r['ckup_split_detail'], $r['ckup_receive_charge'], $r['ckup_prog_use_paidst'], $r['paidst'], $r['ckup_prog_icode']],
           ['Y', 'Y', 'SEV', 'Y', '1', 'Y', 'Y', 'Y', '02', '3001196']);
        // แก้โดยไม่ส่ง split_lab_option = คงค่าเดิม (ค่าที่ไม่รู้ความหมายไม่ถูกเขียนทับ)
        Db::exec("UPDATE ckup_prog SET ckup_split_lab_option = 'ROM' WHERE ckup_prog_id = ?", [$pid]);
        HosxpDirect::savePackage(['name' => 'PKG ค่าตั้ง', 'price' => '100', 'active' => true, 'settings' => ['use_sex' => false, 'sex_id' => '', 'use_paidst' => false, 'paidst' => '']], 'admin', $pid);
        $r = Db::one('SELECT ckup_split_lab_option o, ckup_prog_use_sex s, ckup_prog_sex_id x, paidst FROM ckup_prog WHERE ckup_prog_id = ?', [$pid]);
        eq([$r['o'], $r['s'], $r['x'], $r['paidst']], ['ROM', 'N', null, null]);
        throwsCode(function () use ($pid) { HosxpDirect::savePackage(['name' => 'x', 'settings' => ['use_sex' => true, 'sex_id' => '']], 'admin', $pid); }, 'VALIDATION');
        throwsCode(function () use ($pid) { HosxpDirect::savePackage(['name' => 'x', 'settings' => ['split_lab_option' => 'XYZ']], 'admin', $pid); }, 'VALIDATION');
        throwsCode(function () use ($pid) { HosxpDirect::savePackage(['name' => 'x', 'settings' => ['icode' => "3001'"]], 'admin', $pid); }, 'VALIDATION');

        throwsCode(function () use ($pid) { HosxpDirect::addPackageItem($pid, ['type_id' => 2, 'items_code' => 101], 'admin'); }, 'VALIDATION', 'ต้องเลือกจุดบริการ');
        throwsCode(function () use ($pid) { HosxpDirect::addPackageItem($pid, ['service_id' => 2, 'type_id' => 2, 'items_code' => 101], 'admin'); }, 'NOT_IN_SERVICE');
        throwsCode(function () use ($pid) { HosxpDirect::addPackageItem($pid, ['service_id' => 77, 'type_id' => 2, 'items_code' => 101], 'admin'); }, 'NOT_FOUND');
        $a = HosxpDirect::addPackageItem($pid, ['service_id' => 1, 'type_id' => 2, 'items_code' => 101, 'hl7' => false], 'admin');
        $b = HosxpDirect::addPackageItem($pid, ['service_id' => 1, 'type_id' => 2, 'items_code' => 105], 'admin');
        eq([$a['prog_service_id'] !== null, $b['prog_service_id']], [true, null], 'ผูกจุดบริการครั้งเดียว');
        $links = Db::all('SELECT ckup_service_id, ckup_mobile_link FROM ckup_prog_service WHERE ckup_prog_id = ?', [$pid]);
        eq([count($links), (int)$links[0]['ckup_service_id'], $links[0]['ckup_mobile_link']], [1, 1, 'N']);
        eq((int)Db::one('SELECT ckup_service_id s FROM ckup_prog_detail WHERE ckup_prog_detail_id = ?', [$a['detail_id']])['s'], 1);
        $pk = array_column(Hosxp::packages(), null, 'prog_id')[$pid];
        eq([$pk['items_total'], array_column($pk['services'], 'name')], [90.0, ['Chemistry']]);
        eq((int)Db::one("SELECT COUNT(*) n FROM checkup_hosxp_pkg_write WHERE table_name = 'ckup_prog_service' AND action = 'insert'")['n'], 1);
    } finally {
        Db::exec('DELETE FROM ckup_prog_detail WHERE ckup_prog_id = ?', [$pid]);
        Db::exec('DELETE FROM ckup_prog_service WHERE ckup_prog_id = ?', [$pid]);
        Db::exec('DELETE FROM ckup_prog WHERE ckup_prog_id = ?', [$pid]);
        Db::exec('DELETE FROM checkup_hosxp_pkg_write');
    }
});

test('Package: เลือกหลายรายการ (เช็คบ็อกซ์) เขียนใน transaction เดียว ผิดรายการเดียว = ไม่เพิ่มเลย', function () {
    $p = HosxpDirect::savePackage(['name' => 'PKG หลายรายการ', 'price' => '0', 'active' => true], 'admin');
    $pid = $p['prog_id'];
    $count = function () use ($pid) { return (int)Db::one('SELECT COUNT(*) n FROM ckup_prog_detail WHERE ckup_prog_id = ?', [$pid])['n']; };
    try {
        // รายการที่ 3 ไม่อยู่ในแคตตาล็อกของจุดบริการ -> ไม่เพิ่มอะไรเลย ทั้งรายการและการผูกจุดบริการ
        try {
            HosxpDirect::addPackageItems($pid, ['items' => [
                ['service_id' => 1, 'type_id' => 2, 'items_code' => 101], ['service_id' => 2, 'type_id' => 2, 'items_code' => 104],
                ['service_id' => 2, 'type_id' => 2, 'items_code' => 105]]], 'admin');
            throw new Exception('ควรผิด');
        } catch (ApiError $e) {
            eq([$e->errCode, $e->extra['index']], ['NOT_IN_SERVICE', 2]);
            ok(strpos($e->getMessage(), 'รายการที่ 3') === 0, 'บอกลำดับรายการที่ผิด');
        }
        eq([$count(), (int)Db::one('SELECT COUNT(*) n FROM ckup_prog_service WHERE ckup_prog_id = ?', [$pid])['n']], [0, 0]);
        throwsCode(function () use ($pid) { HosxpDirect::addPackageItems($pid, ['items' => [
            ['service_id' => 1, 'type_id' => 2, 'items_code' => 101], ['service_id' => 1, 'type_id' => 2, 'items_code' => 101]]], 'admin'); }, 'DUPLICATE');
        throwsCode(function () use ($pid) { HosxpDirect::addPackageItems($pid, ['items' => []], 'admin'); }, 'VALIDATION');
        throwsCode(function () use ($pid) { HosxpDirect::addPackageItems($pid, ['items' => [['service_id' => 1, 'type_id' => 2, 'items_code' => 101, 'price' => '-1']]], 'admin'); }, 'VALIDATION');

        $r = HosxpDirect::addPackageItems($pid, ['hl7' => false, 'items' => [
            ['service_id' => 1, 'type_id' => 2, 'items_code' => 101, 'price' => '35'], ['service_id' => 1, 'type_id' => 3, 'items_code' => 10],
            ['service_id' => 2, 'type_id' => 2, 'items_code' => 104]]], 'admin');
        eq([$r['added'], count($r['prog_service_ids']), $count()], [3, 2, 3], 'จุดบริการ 2 จุดผูกจุดละครั้ง');
        $pr = array_column(Db::all('SELECT ckup_prog_detail_items_code c, ckup_prog_detail_price p, ckup_service_id s FROM ckup_prog_detail WHERE ckup_prog_id = ?', [$pid]), null, 'c');
        eq([(float)$pr[101]['p'], (float)$pr[10]['p'], (int)$pr[104]['s']], [35.0, 140.0, 2]);
        eq(array_column(Db::all('SELECT ckup_mobile_link m FROM ckup_prog_service WHERE ckup_prog_id = ?', [$pid]), 'm'), ['N', 'N']);
        throwsCode(function () use ($pid) { HosxpDirect::addPackageItems($pid, ['items' => [['service_id' => 1, 'type_id' => 2, 'items_code' => 105], ['service_id' => 1, 'type_id' => 2, 'items_code' => 101]]], 'admin'); }, 'DUPLICATE');
        eq($count(), 3, 'มีรายการซ้ำของเดิม = ไม่เพิ่ม 105 ด้วย');
    } finally {
        Db::exec('DELETE FROM ckup_prog_detail WHERE ckup_prog_id = ?', [$pid]);
        Db::exec('DELETE FROM ckup_prog_service WHERE ckup_prog_id = ?', [$pid]);
        Db::exec('DELETE FROM ckup_prog WHERE ckup_prog_id = ?', [$pid]);
        Db::exec('DELETE FROM checkup_hosxp_pkg_write');
    }
});

test('Package: ฐานที่ไม่อยู่ในรายชื่อทดสอบ แก้ Package ไม่ได้', function () {
    $prop = new ReflectionProperty('App', 'config');
    $prop->setAccessible(true);
    $saved = App::config();
    $cfg = $saved;
    $cfg['hosxp_direct']['write_test_databases'] = ['other_test'];
    $prop->setValue(null, $cfg);
    try {
        throwsCode(function () { HosxpDirect::savePackage(['name' => 'x'], 'admin'); }, 'WRITE_NOT_ALLOWED');
        throwsCode(function () { HosxpDirect::addPackageItem(1, ['type_id' => 2, 'items_code' => 101], 'admin'); }, 'WRITE_NOT_ALLOWED');
        throwsCode(function () { HosxpDirect::removePackageItem(1, 11, 'admin'); }, 'WRITE_NOT_ALLOWED');
    } finally {
        $prop->setValue(null, $saved);
    }
    eq((int)Db::one('SELECT COUNT(*) n FROM ckup_prog_detail WHERE ckup_prog_detail_id = 11')['n'], 1);
});
