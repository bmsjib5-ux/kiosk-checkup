<?php
// จับคู่รหัสบริการ สปสช. (service_list) กับ Lab / Lab Group / X-Ray ของ HOSxP
// JSON ทดสอบเป็นข้อมูลสมมติ (เลขบัตร/ชื่อไม่มีจริง) รูปแบบเดียวกับคำตอบของบริการเช็กสิทธิ์

function fakeNhsoResponse(array $services): string
{
    return json_encode(['status' => '200', 'description' => 'Success', 'JsonContent' => [
        'pid' => '1100000000016', 'fname' => 'ชื่อปลอม', 'lname' => 'นามสกุลปลอม', 'birthdate' => '25200101',
        'maininscl' => 'SSS', 'maininscl_desc' => 'สิทธิประกันสังคม',
        'service_list' => $services,
    ]], JSON_UNESCAPED_UNICODE);
}

function svc(string $id, string $name, string $class = 'SSS'): array
{
    return ['class_id' => $class, 'class_name' => 'กลุ่มทดสอบ ' . $class, 'service_id' => $id, 'service_name' => $name,
        'package_target_group' => 'ทั่วไป', 'package_type' => 'General', 'service_type' => 'ทั้งหมด',
        'service_status' => 'Active', 'start_date' => '13/02/2568', 'end_date' => '31/12/9999'];
}

function resetNhso(): void
{
    Db::exec('DELETE FROM checkup_nhso_service_map');
    Db::exec('DELETE FROM checkup_nhso_service');
    Db::exec('DELETE FROM checkup_nhso_service_class');
    Db::exec('DELETE FROM checkup_nhso_class');
}

/** รันเฉพาะไฟล์ข้อมูลพื้นฐานรหัสบริการ */
function runNhsoSeed(): void
{
    if (Db::isPg()) {
        Db::pdo()->exec(file_get_contents(__DIR__ . '/../database/pg/002_defaults_pg.sql'));
        return;
    }
    $sql = preg_replace('/^\s*--.*$/m', '', file_get_contents(__DIR__ . '/../database/017_nhso_service_group.sql'));
    foreach (array_filter(array_map('trim', preg_split('/;\s*(\r?\n|$)/', $sql))) as $stmt) {
        Db::pdo()->exec($stmt);
    }
}

test('สปสช.: ข้อมูลพื้นฐานตามไฟล์ 135 รหัส 152 แถวกลุ่ม · รันซ้ำไม่ทับชื่อ สถานะ การจับคู่', function () {
    resetNhso();
    Db::exec('DELETE FROM checkup_nhso_service_group');
    runNhsoSeed();
    eq([(int)Db::one('SELECT COUNT(*) n FROM checkup_nhso_service')['n'], (int)Db::one('SELECT COUNT(*) n FROM checkup_nhso_service_group')['n']], [135, 152]);
    Db::exec("UPDATE checkup_nhso_service SET service_name = 'แก้เอง', ignored = 1 WHERE service_id = 'PP019'");
    NhsoServices::setMap('BK432', ['items' => [['type' => 2, 'code' => 1, 'name' => 'FBS']]], 't');
    runNhsoSeed();
    $s = array_column(NhsoServices::all(), null, 'service_id');
    eq([$s['PP019']['service_name'], $s['PP019']['ignored'], count($s['BK432']['items'])], ['แก้เอง', true, 1]);
    eq(array_column($s['BK432']['groups'], 'no'), ['15', '33_KTB'], 'อยู่ได้หลายกลุ่ม');
    eq([$s['BK433']['groups'][0]['main'], $s['PP015']['groups'][0]['main'], $s['BK432']['class_ids']], ['CBC', 'ANC', []]);
    // นำเข้า JSON ภายหลัง: เติมกลุ่มสิทธิ์ กลุ่มบริการยังอยู่
    NhsoServices::import(fakeNhsoResponse([svc('BK432', 'FPG', 'AC')]), 't');
    $s = array_column(NhsoServices::all(), null, 'service_id');
    eq([$s['BK432']['class_ids'], count($s['BK432']['groups']), count($s['BK432']['items'])], [['AC'], 2, 1]);
    resetNhso();
});

test('สปสช.: parse ได้ทั้งคำตอบเต็ม / JsonContent / service_list / หลายคน', function () {
    $full = fakeNhsoResponse([svc('PP334', 'CBC'), svc('pp335', 'Cholesterol HDL')]);
    eq(array_column(NhsoServices::parse($full), 'service_id'), ['PP334', 'PP335'], 'รหัสเป็นตัวพิมพ์ใหญ่');
    $content = json_encode(json_decode($full, true)['JsonContent']);
    eq(count(NhsoServices::parse($content)), 2);
    eq(count(NhsoServices::parse(json_encode([svc('PP337', 'CXR')]))), 1);
    $many = '[' . fakeNhsoResponse([svc('PP334', 'CBC')]) . ',' . fakeNhsoResponse([svc('PP334', 'CBC ใหม่'), svc('BK356', 'ตรวจสุขภาพ')]) . ']';
    $rows = NhsoServices::parse("\xEF\xBB\xBF" . $many);
    eq(array_column($rows, 'service_id'), ['PP334', 'BK356'], 'รหัสซ้ำรวมเป็นแถวเดียว');
    eq($rows[0]['service_name'], 'CBC ใหม่', 'ซ้ำใช้ตัวท้าย');
});

test('สปสช.: parse ไม่เก็บข้อมูลรายบุคคล และปฏิเสธข้อมูลผิด', function () {
    $rows = NhsoServices::parse(fakeNhsoResponse([svc('PP334', 'CBC')]));
    $flat = json_encode($rows, JSON_UNESCAPED_UNICODE);
    foreach (['1100000000016', 'ชื่อปลอม', 'นามสกุลปลอม', '25200101', 'start_date', 'service_status'] as $bad) {
        ok(strpos($flat, $bad) === false, "ห้ามเก็บ $bad");
    }
    eq(array_keys($rows[0]), ['service_id', 'service_name', 'class_id', 'class_name', 'target_group', 'package_type', 'service_type']);
    throwsCode(function () { NhsoServices::parse(''); }, 'VALIDATION');
    throwsCode(function () { NhsoServices::parse('{not json'); }, 'VALIDATION');
    throwsCode(function () { NhsoServices::parse('{"status":"200","JsonContent":{"pid":"1"}}'); }, 'VALIDATION');
    throwsCode(function () { NhsoServices::parse('{"status":"500","description":"error","service_list":[{"service_id":"PP1","service_name":"x"}]}'); }, 'VALIDATION');
    throwsCode(function () { NhsoServices::parse(json_encode([svc('PP 1; DROP', 'x'), ['service_id' => 'PP2']])); }, 'VALIDATION');
});

test('สปสช.: import ใหม่/มีอยู่แล้ว ไม่ลบการจับคู่เดิม', function () {
    resetNhso();
    $r = NhsoServices::import(fakeNhsoResponse([svc('PP334', 'CBC'), svc('PP337', 'CXR')]), 'tester');
    eq([$r['total'], $r['new'], $r['existing']], [2, 2, 0]);
    NhsoServices::setMap('PP334', ['items' => [['type' => 2, 'code' => 104, 'name' => 'CBC']]], 'tester');
    $r = NhsoServices::import(fakeNhsoResponse([svc('PP334', 'CBC (ประกันสังคม)'), svc('PP342', 'Finger Rub')]), 'tester');
    eq([$r['total'], $r['new'], $r['existing'], $r['new_ids']], [2, 1, 1, ['PP342']]);
    $all = [];
    foreach (NhsoServices::all() as $s) {
        $all[$s['service_id']] = $s;
    }
    eq(array_keys($all), ['PP334', 'PP337', 'PP342']);
    eq($all['PP334']['service_name'], 'CBC (ประกันสังคม)', 'ชื่ออัปเดตตามไฟล์ล่าสุด');
    eq(count($all['PP334']['items']), 1, 'การจับคู่เดิมต้องอยู่');
});

test('สปสช.: จับคู่หลายรายการ แทนชุดเดิม / ไม่เกี่ยวกับตู้', function () {
    resetNhso();
    NhsoServices::import(fakeNhsoResponse([svc('PP335', 'Cholesterol HDL'), svc('PP138', 'วัคซีน', 'GNP')]), 'tester');
    $s = NhsoServices::setMap('pp335', ['items' => [
        ['type' => 2, 'code' => 102, 'name' => 'Cholesterol'],
        ['type' => 2, 'code' => '103', 'name' => 'HDL-Cholesterol'],
        ['type' => 2, 'code' => 102, 'name' => 'Cholesterol'], // ซ้ำ = แถวเดียว
    ]], 'tester');
    eq(array_column($s['items'], 'code'), [102, 103]);
    eq($s['items'][0]['type_name'], 'Lab');
    $s = NhsoServices::setMap('PP335', ['items' => [['type' => 3, 'code' => 10, 'name' => 'Lipid profile']]], 'tester');
    eq(array_column($s['items'], 'code'), [10], 'บันทึกใหม่แทนชุดเดิม');
    $s = NhsoServices::setMap('PP138', ['ignored' => true, 'items' => []], 'tester');
    ok($s['ignored'] && !$s['items'], 'ไม่เกี่ยวกับตู้');
    eq(NhsoServices::itemsFor(['pp335', 'PP138', 'XX']), ['PP335' => [['type' => 3, 'code' => 10, 'name' => 'Lipid profile']]]);
});

test('สปสช.: setMap ตรวจข้อมูล', function () {
    resetNhso();
    NhsoServices::import(fakeNhsoResponse([svc('PP337', 'CXR')]), 'tester');
    throwsCode(function () { NhsoServices::setMap('PP999', ['items' => []], 't'); }, 'NOT_FOUND');
    throwsCode(function () { NhsoServices::setMap('PP337', ['items' => [['type' => 9, 'code' => 5, 'name' => 'x']]], 't'); }, 'VALIDATION');
    throwsCode(function () { NhsoServices::setMap('PP337', ['items' => [['type' => 4, 'code' => 'abc', 'name' => 'x']]], 't'); }, 'VALIDATION');
    throwsCode(function () { NhsoServices::setMap('PP337', ['items' => [['type' => 4, 'code' => 0, 'name' => 'x']]], 't'); }, 'VALIDATION');
    throwsCode(function () { NhsoServices::setMap('PP337', ['items' => [['type' => 4, 'code' => 1, 'name' => '']]], 't'); }, 'VALIDATION');
    throwsCode(function () { NhsoServices::setMap('PP337', ['items' => ['x']], 't'); }, 'VALIDATION');
    throwsCode(function () { NhsoServices::setMap('PP337', ['ignored' => true, 'items' => [['type' => 4, 'code' => 1, 'name' => 'CXR']]], 't'); }, 'VALIDATION');
    $s = NhsoServices::setMap('PP337', ['items' => [['type' => 4, 'code' => 1, 'name' => 'Chest PA (CXR)']]], 't');
    eq([$s['items'][0]['type_name'], $s['items'][0]['code']], ['X-Ray', 1]);
    resetNhso();
});

test('สปสช.: ถามรหัสบริการตามกลุ่มสิทธิ์ (REST v1 nhso/services)', function () {
    resetNhso();
    NhsoServices::import(fakeNhsoResponse([svc('PP334', 'CBC'), svc('PP337', 'CXR'), svc('BK356', 'ตรวจสุขภาพ', 'AC'), svc('PP138', 'วัคซีน', 'GNP')]), 'tester');
    NhsoServices::setMap('PP334', ['items' => [['type' => 2, 'code' => 104, 'name' => 'CBC']]], 'tester');
    NhsoServices::setMap('PP138', ['ignored' => true], 'tester');
    eq(array_column(RestApi::nhsoClasses()['classes'], 'count', 'class_id'), ['AC' => 1, 'GNP' => 1, 'SSS' => 2]);
    $r = RestApi::nhsoServices('sss');
    eq([$r['count'], array_column($r['services'], 'service_id'), $r['classes'][0]['class_id']], [2, ['PP334', 'PP337'], 'SSS']);
    eq($r['services'][0]['items'], [['type' => 2, 'type_name' => 'Lab', 'code' => 104, 'name' => 'CBC']]);
    eq($r['services'][1]['items'], [], 'ยังไม่จับคู่ = ว่าง');
    ok(!isset($r['services'][0]['updated_by']) && !isset($r['services'][0]['first_seen']), 'ไม่ส่งข้อมูลภายใน');
    eq(array_column(RestApi::nhsoServices('SSS, GNP')['services'], 'service_id'), ['PP138', 'PP334', 'PP337']);
    eq(RestApi::nhsoServices(['GNP'])['services'][0]['ignored'], true);
    throwsCode(function () { RestApi::nhsoServices(''); }, 'BAD_REQUEST');
    throwsCode(function () { RestApi::nhsoServices(['x' => ['y']]); }, 'BAD_REQUEST');
    throwsCode(function () { RestApi::nhsoServices('SSS;DROP'); }, 'BAD_REQUEST');
    try {
        RestApi::nhsoServices('SSS,XYZ');
        throw new Exception('ควร throw CLASS_NOT_FOUND');
    } catch (ApiError $e) {
        eq([$e->errCode, $e->status, $e->extra['missing']], ['CLASS_NOT_FOUND', 404, ['XYZ']]);
        eq(array_column($e->extra['classes'], 'class_id'), ['AC', 'GNP', 'SSS']);
    }
    $spec = json_decode(file_get_contents(__DIR__ . '/../api/openapi-v1.json'), true);
    ok(isset($spec['paths']['/nhso/services']['get'], $spec['paths']['/nhso/services']['post'], $spec['paths']['/nhso/classes']));
    resetNhso();
});

test('สปสช.: ถาม Package + รายการของ HOSxP ตามกลุ่มสิทธิ์ (REST v1 nhso/packages)', function () {
    resetNhso();
    NhsoServices::import(fakeNhsoResponse([svc('PP334', 'CBC'), svc('PP335', 'Cholesterol HDL'), svc('PP337', 'CXR'), svc('PP342', 'Finger Rub'),
        svc('BK356', 'ตรวจสุขภาพ', 'AC'), svc('PP138', 'วัคซีน', 'GNP')]), 'tester');
    NhsoServices::setMap('PP334', ['items' => [['type' => 2, 'code' => 104, 'name' => 'CBC']]], 'tester');
    NhsoServices::setMap('PP335', ['items' => [['type' => 3, 'code' => 10, 'name' => 'Lipid profile']]], 'tester');
    NhsoServices::setMap('PP337', ['items' => [['type' => 4, 'code' => 1, 'name' => 'Chest PA (CXR)']]], 'tester');
    NhsoServices::setMap('BK356', ['items' => [['type' => 2, 'code' => 102, 'name' => 'Cholesterol']]], 'tester'); // lab ในกลุ่ม 10
    NhsoServices::setMap('PP138', ['ignored' => true], 'tester');
    $pid = 0;
    try {
        // ข้อมูลจำลอง: Package 1 = 11 FBS, 12 Lipid (กลุ่ม 10 = lab 102,103), 13 CBC, 14 Cr, 15 Uric · Package 3 = 31 FBS, 32 CBC, 33 CXR · Package 4 = FBS
        $r = RestApi::nhsoPackages('SSS');
        eq(array_column($r['packages'], 'package_id'), [1, 3], 'Package ที่มีรายการของกลุ่ม SSS');
        eq(array_column($r['packages'][0]['items'], 'detail_id'), [12, 13]);
        eq($r['packages'][0]['item_count'], 5);
        eq(array_column($r['packages'][0]['items'], 'service_ids'), [['PP335'], ['PP334']]);
        eq(array_column($r['packages'][1]['items'], 'detail_id'), [32, 33], 'X-Ray ตรงด้วยรหัส');
        eq($r['packages'][1]['items'][1]['via'], ['map']);
        eq($r['packages'][0]['package_name'], 'PKG01 ตรวจสุขภาพ 35–59 ปี (บัตรทอง)');
        eq($r['unmapped_service_ids'], ['PP342']);
        ok(!array_key_exists('service_ids_not_in_package', $r), 'ไม่ส่ง service_ids_not_in_package');

        $ac = RestApi::nhsoPackages(['ac']);
        eq(array_column($ac['packages'], 'package_id'), [1]);
        eq([$ac['packages'][0]['items'][0]['detail_id'], $ac['packages'][0]['items'][0]['service_ids']], [12, ['BK356']], 'lab เดี่ยวตรงกับ Lab Group ที่มี lab นั้น');

        // เงื่อนไข Package ที่ตั้งกลุ่ม AC: รายการที่ไม่มีกฎของตัวเอง (15 Uric) ตรงด้วย package_rule
        $pid = Rules::savePackageRule(['package_id' => 1, 'package_name' => 'PKG01 ตรวจสุขภาพ 35–59 ปี (บัตรทอง)', 'right_group' => 'UC',
            'nhso_class_id' => 'AC', 'age_min' => 35, 'age_max' => 59, 'interval_month' => 12, 'claim_code' => 'PKG01-AC', 'effective_from' => '2026-10-01'], 'admin');
        $ac = RestApi::nhsoPackages('AC');
        $byDetail = array_column($ac['packages'][0]['items'], null, 'detail_id');
        eq(array_keys($byDetail), [12, 15]);
        eq([$byDetail[15]['via'], $byDetail[15]['service_ids'], $byDetail[15]['rule_ids']], [['package_rule'], [], [-($pid * 1000000000 + 15)]]);
        Rules::endPackageRule($pid, '2026-12-01', 'admin');
        eq(array_column(RestApi::nhsoPackages('AC')['packages'][0]['items'], 'detail_id'), [12], 'เงื่อนไขที่เลิกใช้แล้วไม่นับ');

        eq(RestApi::nhsoPackages('GNP')['packages'], [], 'รหัสที่ไม่เกี่ยวกับตู้ไม่มีรายการ');
        throwsCode(function () { RestApi::nhsoPackages(''); }, 'BAD_REQUEST');
        throwsCode(function () { RestApi::nhsoPackages('XYZ'); }, 'CLASS_NOT_FOUND');
        $spec = json_decode(file_get_contents(__DIR__ . '/../api/openapi-v1.json'), true);
        ok(isset($spec['paths']['/nhso/packages']['get'], $spec['paths']['/nhso/packages']['post']), 'openapi มี /nhso/packages');
    } finally {
        if ($pid) {
            Db::exec('DELETE FROM checkup_pkg_rule WHERE pkg_rule_id = ?', [$pid]);
        }
        resetNhso();
    }
});

// ---------- จับคู่อัตโนมัติ (ผู้ใช้ขอ 23/12/2569) ----------
function autoMapRun(array $ids, array $items): array
{
    $services = array_map(function ($id) { return ['service_id' => $id, 'service_name' => is_int($id) ? '' : 'บริการ ' . $id, 'ignored' => false, 'items' => []]; }, $ids);
    $cat = array_map(function ($i) { return ['type' => $i[0], 'code' => $i[1], 'name' => $i[2], 'in_package' => !empty($i[3])]; }, $items);
    $out = [];
    foreach (NhsoAutoMap::suggest($services, ['items' => $cat]) as $k => $rows) {
        foreach ($rows as $r) {
            $out[$r['service_id']] = [$k, array_column($r['items'], 'code')];
        }
    }
    return $out;
}

test('Map อัตโนมัติ: ชื่อตรงติ๊กให้ · ครบทุกตัวจึงนับ · กำกวม/ปัสสาวะ/ไม่พบ ไม่ติ๊ก', function () {
    $r = autoMapRun(['BK433', 'BK436', 'PP006', 'BK434', 'BK435', 'PP176', 'PP177', 'PP337', 'PP049', 'BK356'], [
        [2, 1, 'CBC'], [3, 32, 'CBC '], [2, 5, 'SGOT (AST)'], [2, 6, 'S.G.P.T'], [2, 7, 'VDRL'],
        [2, 8, 'Cholesterol'], [2, 9, 'HDL-Cholesterol'], [2, 10, 'Creatinine (Urine)'],
        [2, 11, 'HBsAg'], [2, 12, 'HBs Ag'], [2, 13, 'Anti-HCV'], [2, 14, 'Anti HCV', true],
        [4, 20, 'CHEST (PA)'], [4, 21, 'CXR'], [4, 22, 'CHEST LATERAL'],
    ]);
    eq($r['BK433'], ['sure', [32]]);            // Lab Group ก่อน Lab
    eq($r['BK436'], ['sure', [5, 6]]);
    eq($r['PP006'], ['near', [7]]);             // ขาด HIV = ให้เลือกเอง
    eq($r['BK434'], ['sure', [8, 9]]);          // ไม่มี Lipid profile ใช้ Cholesterol + HDL
    eq($r['BK435'], ['none', []]);              // creatinine ในปัสสาวะไม่ใช่ตัวนี้
    eq($r['PP176'], ['near', [11, 12]]);        // ชื่อซ้ำสองรายการ
    eq($r['PP177'], ['sure', [14]]);            // ชื่อซ้ำ เอาตัวที่ใช้ใน Package
    eq($r['PP337'], ['sure', [20, 21]]);
    eq([$r['PP049'][0], $r['BK356'][0]], ['none', 'none']);
});

test('Map อัตโนมัติ: รหัสฝากครรภ์/ธาลัสซีเมียต้องไม่ได้ CBC · รหัสใหม่เสนอจากคำในชื่อ ไม่ติ๊ก', function () {
    $r = autoMapRun(['PP015', 'PP213', 'PP381'], [[3, 32, 'CBC'], [2, 40, 'DCIP'], [2, 7, 'VDRL'], [2, 8, 'Anti HIV'], [3, 9, 'Hb Typing']]);
    foreach ($r as $id => [$k, $codes]) {
        eq([$k, in_array(32, $codes, true)], ['sure', false], $id);
    }
    $new = NhsoAutoMap::suggest([['service_id' => 'ZZ1', 'service_name' => 'ตรวจ Ferritin test', 'ignored' => false, 'items' => []]],
        ['items' => [['type' => 2, 'code' => 70, 'name' => 'Ferritin', 'in_package' => false], ['type' => 2, 'code' => 71, 'name' => 'Other test', 'in_package' => false]]]);
    eq([count($new['sure']), array_column($new['near'][0]['items'], 'code')], [0, [70]]);
});

test('Map อัตโนมัติ: อ่าน HOSxP แล้วเสนอเฉพาะรหัสว่าง · บันทึกไม่ทับของเดิม ผิดแถวเดียวไม่บันทึกเลย', function () {
    resetNhso();
    NhsoServices::import(fakeNhsoResponse([svc('BK433', 'CBC'), svc('PP334', 'CBC (ประกันสังคม)'), svc('PP172', 'CBC เด็ก'), svc('PP337', 'Chest X-ray')]), 'admin');
    NhsoServices::setMap('PP334', ['items' => [['type' => 2, 'code' => 105, 'name' => 'Creatinine']]], 'admin');
    NhsoServices::setMap('PP172', ['ignored' => true], 'admin');
    $p = NhsoAutoMap::preview();
    eq(array_column($p['sure'], 'service_id'), ['BK433', 'PP337']);
    eq(array_map(function ($i) { return [$i['type'], $i['code']]; }, $p['sure'][0]['items']), [[2, 104]]);
    eq(NhsoServices::itemsFor(['BK433']), [], 'ดูอย่างเดียวต้องไม่บันทึก');
    $cbc = [['type' => 2, 'code' => 104, 'name' => 'CBC']];
    throwsCode(function () use ($cbc) { NhsoAutoMap::save(['maps' => [['service_id' => 'BK433', 'items' => $cbc], ['service_id' => 'NOPE', 'items' => $cbc]]], 'somying'); }, 'NOT_FOUND');
    throwsCode(function () { NhsoAutoMap::save(['maps' => [['service_id' => 'BK433', 'items' => []]]], 'somying'); }, 'VALIDATION');
    throwsCode(function () { NhsoAutoMap::save([], 'somying'); }, 'VALIDATION');
    eq(NhsoServices::itemsFor(['BK433']), []);
    $r = NhsoAutoMap::save(['maps' => [['service_id' => 'bk433', 'items' => $cbc], ['service_id' => 'PP334', 'items' => $cbc], ['service_id' => 'PP172', 'items' => $cbc]]], 'somying');
    eq($r, ['saved' => ['BK433'], 'skipped' => ['PP334', 'PP172']]);
    eq([NhsoServices::itemsFor(['BK433'])['BK433'][0]['code'], NhsoServices::itemsFor(['PP334'])['PP334'][0]['code']], [104, 105]);
    eq(array_column(NhsoAutoMap::preview()['sure'], 'service_id'), ['PP337']);
});

// ---------- ชนิด "ค่าบริการ" จาก nondrugitems (ผู้ใช้ขอ 23/12/2569) ----------
test('Map ค่าบริการ: ค้นจาก nondrugitems ด้วยชื่อ/ต้นรหัส · ไม่แสดงที่ปิดใช้', function () {
    $ins = "INSERT INTO nondrugitems (icode, name, income) VALUES (?, ?, '09')";
    try {
        Db::exec($ins, ['3990001', 'EKG 12 LEAD ทดสอบ']);
        Db::exec($ins, ['3990002', '[N] EKG เก่า ทดสอบ']);
        Db::exec($ins, ['X99', 'EKG รหัสไม่ใช่ตัวเลข ทดสอบ']);
        $c = array_column(Hosxp::searchPackageItems(1, 'ekg'), 'code');
        sort($c);
        eq($c, [3990001, 3990002], 'ฐานไม่มีช่อง istatus');
        Db::exec('ALTER TABLE nondrugitems ADD COLUMN istatus CHAR(1) NULL');
        Db::exec("UPDATE nondrugitems SET istatus = 'N' WHERE icode = '3990002'");
        eq(Hosxp::searchPackageItems(1, 'ekg'), [['code' => 3990001, 'name' => 'EKG 12 LEAD ทดสอบ']]);
        eq(array_column(Hosxp::searchPackageItems(1, '39900'), 'code'), [3990001]);
        eq(Hosxp::searchPackageItems(1, ' '), []);
    } finally {
        try { Db::exec('ALTER TABLE nondrugitems DROP COLUMN istatus'); } catch (Throwable $e) { }
        Db::exec("DELETE FROM nondrugitems WHERE icode IN ('3990001', '3990002', 'X99')");
    }
});

test('Map ค่าบริการ: บันทึกได้ · ทดสอบ Package และรายชื่อ Package ตามกลุ่ม ตรงด้วย icode · Lab ไม่ปนกัน', function () {
    resetNhso();
    NhsoServices::import(fakeNhsoResponse([svc('BK438', 'ตรวจคลื่นไฟฟ้าหัวใจ (EKG)', 'AC')]), 'admin');
    $s = NhsoServices::setMap('BK438', ['items' => [['type' => 1, 'code' => 3990001, 'name' => 'EKG 12 LEAD']]], 'admin');
    eq([$s['items'][0]['type'], $s['items'][0]['type_name'], $s['items'][0]['code']], [1, 'ค่าบริการ', 3990001]);
    Db::exec("INSERT INTO nondrugitems (icode, name, income) VALUES ('3990001', 'EKG 12 LEAD', '09')");
    Db::exec("INSERT INTO ckup_prog_detail (ckup_prog_detail_id, ckup_prog_id, ckup_prog_detail_type_id, nondrug_icode) VALUES (99001, 3, 1, '3990001'), (99002, 3, 1, '3990009')");
    try {
        $p = array_column(NhsoPhr::packageList(), null, 'prog_id')[3];
        $ekg = array_values(array_filter($p['items'], function ($i) { return $i['type_name'] === 'ค่าบริการ'; }));
        eq([$p['mapped'], count($ekg), $ekg[0]['name'], array_column($ekg[0]['services'], 'service_id'), $ekg[1]['services']], [1, 2, 'EKG 12 LEAD', ['BK438'], []]);
        $ac = NhsoServices::packagesByClass('AC');
        eq(array_map(function ($i) { return [$i['detail_id'], $i['type_name'], $i['service_ids']]; }, array_column($ac['packages'], null, 'package_id')[3]['items']), [[99001, 'ค่าบริการ', ['BK438']]]);
        eq(NhsoServices::servicesByItem(['X' => [3990001]]), [], 'กฎสิทธิ์ของ Lab ไม่ใช้ค่าบริการ');
    } finally {
        Db::exec('DELETE FROM ckup_prog_detail WHERE ckup_prog_detail_id IN (99001, 99002)');
        Db::exec("DELETE FROM nondrugitems WHERE icode = '3990001'");
        resetNhso();
    }
});
