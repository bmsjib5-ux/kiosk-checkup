<?php
// เช็กสิทธิ์ สปสช. จากเซิร์ฟเวอร์ แล้วซ้อนกับกฎ HOSxP (ข้อมูลสมมติทั้งหมด ไม่ยิงเครือข่ายจริง: ใช้ NhsoCheck::$transport)

/** คำตอบปลอมรูปแบบเดียวกับบริการเช็กสิทธิ์ */
function nhsoReply(string $main, array $services, string $status = '200'): string
{
    $list = [];
    foreach ($services as $id => $end) {
        $list[] = ['class_id' => 'SSS', 'class_name' => 'กลุ่มปลอม', 'service_id' => $id, 'service_name' => 'บริการปลอม ' . $id,
            'service_status' => 'Active', 'start_date' => '13/02/2568', 'end_date' => $end];
    }
    return json_encode(['status' => $status, 'description' => $status === '200' ? 'Success' : 'ระบบปิดปรับปรุง', 'JsonContent' => [
        'pid' => '1100000000016', 'fname' => 'ชื่อปลอมสปสช', 'lname' => 'นามสกุลปลอมสปสช', 'birthdate' => '25190101',
        'age_year' => '50', 'sex' => 'ชาย', 'maininscl' => $main, 'maininscl_desc' => 'สิทธิ์ปลอม ' . $main,
        'subinscl' => 'S1', 'subinscl_desc' => 'ย่อยปลอม', 'hmain' => 'HA0000000', 'hmain_desc' => 'รพ.ปลอม',
        'service_list' => $list,
    ]], JSON_UNESCAPED_UNICODE);
}

/** เปิดเช็ก สปสช. ด้วย transport ปลอมระหว่าง $fn แล้วคืนค่าเดิม */
function withNhso(callable $transport, callable $fn)
{
    $ref = new ReflectionProperty(App::class, 'config');
    $ref->setAccessible(true);
    $cfg = App::config();
    $orig = $cfg['nhso_check'] ?? null;
    $cfg['nhso_check'] = ['enabled' => true, 'mode' => 'http', 'url' => 'http://nhso.example.test/right', 'method' => 'POST', 'body_field' => 'pid', 'timeout' => 2];
    $ref->setValue(null, $cfg);
    NhsoCheck::$transport = $transport;
    NhsoCheck::reset();
    try {
        return $fn();
    } finally {
        NhsoCheck::$transport = null;
        NhsoCheck::reset();
        $cfg['nhso_check'] = $orig;
        $ref->setValue(null, $cfg);
    }
}

/** จับคู่ PP334 -> CBC (lab 104) และ PP331 -> FBS (lab 101) */
function seedNhsoMap(): void
{
    resetNhso();
    NhsoServices::import(fakeNhsoResponse([svc('PP334', 'CBC'), svc('PP331', 'FBS')]), 'tester');
    NhsoServices::setMap('PP334', ['items' => [['type' => 2, 'code' => 104, 'name' => 'CBC']]], 'tester');
    NhsoServices::setMap('PP331', ['items' => [['type' => 2, 'code' => 101, 'name' => 'FBS']]], 'tester');
}

function byCode(array $items): array
{
    $out = [];
    foreach ($items as $i) {
        $out[$i['item_code']] = $i;
    }
    return $out;
}

test('สปสช.: parse เก็บเฉพาะสิทธิ์+รหัสบริการ แปลงวันที่ พ.ศ. และกรองที่ไม่ Active', function () {
    $raw = json_decode(nhsoReply('SSS', ['PP334' => '31/12/9999', 'PP335' => '30/09/2569']), true);
    $raw['JsonContent']['service_list'][] = ['service_id' => 'PP999', 'service_status' => 'Inactive', 'start_date' => '01/01/2568', 'end_date' => '31/12/9999'];
    $r = NhsoCheck::parse(json_encode($raw, JSON_UNESCAPED_UNICODE));
    ok($r['checked']);
    eq([$r['maininscl'], $r['subinscl'], $r['hmain']], ['SSS', 'S1', 'HA0000000']);
    eq($r['services'], ['PP334' => ['start' => '2025-02-13', 'end' => null], 'PP335' => ['start' => '2025-02-13', 'end' => '2026-09-30']]);
    $flat = json_encode($r, JSON_UNESCAPED_UNICODE);
    foreach (['1100000000016', 'ชื่อปลอมสปสช', 'นามสกุลปลอมสปสช', '25190101'] as $bad) {
        ok(strpos($flat, $bad) === false, "ห้ามเก็บ $bad");
    }
    eq(NhsoCheck::date('2026-10-01'), '2026-10-01');
    eq(NhsoCheck::date('31/02/2569'), null, 'วันที่ไม่มีจริง');
    eq(NhsoCheck::parse(nhsoReply('SSS', [], '500'))['reason'], 'NHSO_500');
    eq(NhsoCheck::parse('<html>')['reason'], 'BAD_RESPONSE');
    eq(NhsoCheck::parse('{"status":"200","JsonContent":{"pid":"1"}}')['reason'], 'NO_RIGHT');
});

test('สปสช.: applyNhso (pure) eligible / unmapped / unverified / not_eligible ตามวันที่', function () {
    $ev = ['age' => 50, 'free' => [['rule_id' => 1, 'item_code' => 'FBS'], ['rule_id' => 3, 'item_code' => 'CBC'], ['rule_id' => 5, 'item_code' => 'FIT']], 'notDue' => []];
    $map = ['FBS' => ['PP331'], 'CBC' => ['PP333', 'PP334']];
    $svc = ['PP334' => ['start' => '2025-02-13', 'end' => null], 'PP331' => ['start' => null, 'end' => '2026-12-31']];
    $r = Eligibility::applyNhso($ev, $map, $svc, '2026-12-20');
    eq(array_map(function ($x) { return $x['item_code'] . ':' . $x['nhso_status'] . ':' . $x['nhso_service_id']; }, $r['free']), ['FBS:eligible:PP331', 'CBC:eligible:PP334', 'FIT:unmapped:']);
    $r = Eligibility::applyNhso($ev, $map, $svc, '2027-01-05');
    eq(array_column($r['free'], 'item_code'), ['CBC', 'FIT'], 'PP331 หมดสิทธิ์ก่อนวันนัด');
    eq([$r['nhsoDenied'][0]['item_code'], $r['nhsoDenied'][0]['nhso_service_ids']], ['FBS', ['PP331']]);
    $r = Eligibility::applyNhso($ev, $map, null, '2026-12-20');
    eq(array_unique(array_column($r['free'], 'nhso_status')), ['unverified']);
    eq($r['nhsoDenied'], []);
});

test('สปสช.: lookup เซิร์ฟเวอร์เรียกเอง กรองรายการฟรี ไม่ส่งข้อมูลรายบุคคล', function () {
    seedNhsoMap();
    $sent = [];
    $out = withNhso(function ($url, $method, $headers, $body) use (&$sent) {
        $sent = [$url, $method, $body];
        return [200, nhsoReply('UCS', ['PP334' => '31/12/9999'])];
    }, function () {
        $s = [];
        $r = Kiosk::lookup('1100000000016', $s);
        return [$r, $s];
    });
    [$r, $session] = $out;
    eq($sent, ['http://nhso.example.test/right', 'POST', '{"pid":"1100000000016"}'], 'POST เลขบัตรใน body ไม่ใส่ใน url');
    eq([$r['patient']['right_source'], $r['patient']['nhso']['checked'], $r['patient']['nhso']['right_applied'], $r['patient']['nhso']['service_ids']], ['NHSO', true, true, ['PP334']]);
    $free = byCode($r['free']);
    eq([$free['CBC']['nhso_status'], $free['CBC']['nhso_service_id']], ['eligible', 'PP334']);
    eq($free['FIT']['nhso_status'], 'unmapped');
    ok(!isset($free['FBS']), 'FBS จับคู่ PP331 แต่ สปสช. ไม่ให้สิทธิ์ ต้องไม่ฟรี');
    eq(array_column($r['nhsoDenied'], 'item_code'), ['FBS']);
    ok(!in_array(1, $session['free_rule_ids'], true), 'session ต้องไม่มีกฎ FBS');
    $flat = json_encode([$r, $session], JSON_UNESCAPED_UNICODE);
    foreach (['1100000000016', 'ชื่อปลอมสปสช', '25190101'] as $bad) {
        ok(strpos($flat, $bad) === false, "ห้ามส่ง/เก็บ $bad");
    }
    resetNhso();
});

test('สปสช.: เช็กไม่ได้ = ใช้กฎ HOSxP (unverified) · รหัสสิทธิ์ไม่รู้จัก = ใช้สิทธิ์ HOSxP', function () {
    seedNhsoMap();
    $r = withNhso(function () { return [0, '']; }, function () { $s = []; return Kiosk::lookup('1100000000016', $s); });
    eq([$r['patient']['right_source'], $r['patient']['nhso']['checked'], $r['patient']['nhso']['reason']], ['HOSXP', false, 'UNREACHABLE']);
    eq(array_column($r['free'], 'item_code'), ['FBS', 'CBC', 'FIT'], 'รายการเท่าเดิมตามกฎ HOSxP');
    eq(array_unique(array_column($r['free'], 'nhso_status')), ['unverified']);
    $r = withNhso(function () { throw new RuntimeException('down'); }, function () { $s = []; return Kiosk::lookup('1100000000016', $s); });
    eq($r['patient']['nhso']['reason'], 'UNREACHABLE');
    $r = withNhso(function () { return [503, 'busy']; }, function () { $s = []; return Kiosk::lookup('1100000000016', $s); });
    eq($r['patient']['nhso']['reason'], 'HTTP_503');
    $r = withNhso(function () { return [200, nhsoReply('XYZ', ['PP334' => '31/12/9999', 'PP331' => '31/12/9999'])]; }, function () { $s = []; return Kiosk::lookup('1100000000016', $s); });
    eq([$r['patient']['right_group'], $r['patient']['right_source'], $r['patient']['nhso']['right_applied']], ['UC', 'HOSXP', false]);
    $r = withNhso(function () { return [200, nhsoReply('SSS', [])]; }, function () { $s = []; return Kiosk::lookup('1100000000016', $s); });
    eq([$r['patient']['right_group'], $r['patient']['right_source']], ['SSS', 'NHSO'], 'สิทธิ์จาก สปสช. ทับ HOSxP');
    eq(NhsoCheck::check('1100000000016')['reason'], 'DISABLED', 'ปิดอยู่ = ไม่เรียก');
    resetNhso();
});

test('สปสช.: REST จองเช็กใหม่ รายการที่ สปสช. ไม่ให้ = ITEM_NOT_ELIGIBLE · ใบนัดเก็บ nhso_service_id', function () {
    seedNhsoMap();
    Db::exec("DELETE FROM checkup_booking WHERE hn = '0012345'");
    $slot = testFreeSlot();
    $calls = 0;
    $slip = withNhso(function () use (&$calls) { $calls++; return [200, nhsoReply('UCS', ['PP334' => '31/12/9999'])]; }, function () use ($slot) {
        throwsCode(function () use ($slot) { RestApi::book(['cid' => '1100000000016', 'ruleIds' => [1, 3], 'date' => $slot['slot_date'], 'period' => $slot['slot_period']]); }, 'ITEM_NOT_ELIGIBLE');
        NhsoCheck::reset();
        return RestApi::book(['cid' => '1100000000016', 'ruleIds' => [3, 5], 'date' => $slot['slot_date'], 'period' => $slot['slot_period']]);
    });
    eq($calls, 2, 'เรียก สปสช. ครั้งเดียวต่อคำขอ');
    $items = byCode($slip['items']);
    eq([$items['CBC']['nhso_service_id'], $items['FIT']['nhso_status']], ['PP334', 'unmapped']);
    $stored = json_decode(Db::one('SELECT items FROM checkup_booking WHERE booking_id = ?', [$slip['booking_id']])['items'], true);
    eq(byCode($stored)['CBC']['nhso_service_id'], 'PP334', 'เก็บรหัสบริการไว้ใช้เคลม');
    Booking::cancel($slip['booking_id']);
    resetNhso();
});

test('สปสช.: ตู้จองใช้ผลเช็กจาก session ไม่เรียกซ้ำ', function () {
    seedNhsoMap();
    Db::exec("DELETE FROM checkup_booking WHERE hn = '0012345'");
    $slot = testFreeSlot();
    $calls = 0;
    $slip = withNhso(function () use (&$calls) { $calls++; return [200, nhsoReply('UCS', ['PP334' => '31/12/9999'])]; }, function () use ($slot) {
        $s = [];
        Kiosk::lookup('1100000000016', $s);
        NhsoCheck::reset();
        throwsCode(function () use (&$s, $slot) { $copy = $s; Kiosk::book($copy, ['ruleIds' => [1], 'date' => $slot['slot_date'], 'period' => $slot['slot_period']]); }, 'ITEM_NOT_ELIGIBLE');
        return Kiosk::book($s, ['ruleIds' => [3], 'date' => $slot['slot_date'], 'period' => $slot['slot_period']]);
    });
    eq($calls, 1);
    eq($slip['items'][0]['nhso_service_id'], 'PP334');
    Booking::cancel($slip['booking_id']);
    resetNhso();
});

test('สปสช.: สถานะสำหรับหน้าเจ้าหน้าที่ไม่แสดง header/token', function () {
    $st = withNhso(function () { return [200, '']; }, function () { return NhsoCheck::status(); });
    eq([$st['enabled'], $st['ready'], $st['host'], $st['method']], [true, true, 'nhso.example.test', 'POST']);
    ok(!isset($st['headers']) && !isset($st['url']));
});

test('กลุ่มสิทธิ์ สปสช.: นำเข้าเติมตาราง · รหัสเดียวหลายกลุ่ม · ชื่อที่ตั้งเองไม่ถูกทับ · ปิดใช้', function () {
    resetNhso();
    NhsoServices::import(fakeNhsoResponse([svc('BK356', 'ตรวจสุขภาพ', 'AC'), svc('PP334', 'CBC')]), 'tester');
    NhsoServices::import(fakeNhsoResponse([svc('BK356', 'ตรวจสุขภาพ', 'AB')]), 'tester');
    eq(array_column(NhsoServices::classes(), 'count', 'class_id'), ['AB' => 1, 'AC' => 1, 'SSS' => 1]);
    $bk = array_values(array_filter(NhsoServices::all(), function ($s) { return $s['service_id'] === 'BK356'; }))[0];
    eq($bk['class_ids'], ['AB', 'AC'], 'รหัสเดียวอยู่ได้หลายกลุ่ม');
    eq(array_column(RestApi::nhsoServices('AC')['services'], 'service_id'), ['BK356']);
    eq(RestApi::nhsoServices('AC')['services'][0]['class_ids'], ['AB', 'AC']);
    $c = NhsoServices::saveClass(['class_id' => 'ac', 'class_name' => 'อายุ 25-59 (แก้เอง)'], 'tester');
    eq([$c['class_id'], $c['source']], ['AC', 'manual']);
    NhsoServices::import(fakeNhsoResponse([svc('BK356', 'ตรวจสุขภาพ', 'AC')]), 'tester');
    $by = array_column(NhsoServices::classes(true), 'class_name', 'class_id');
    eq($by['AC'], 'อายุ 25-59 (แก้เอง)', 'นำเข้าไฟล์ไม่ทับชื่อที่ตั้งเอง');
    eq($by['SSS'], 'กลุ่มทดสอบ SSS');
    $c = NhsoServices::saveClass(['class_id' => 'XYZ', 'class_name' => 'กลุ่มที่เพิ่มเอง', 'active' => true], 'tester');
    eq($c['count'], 0, 'กลุ่มที่ยังไม่มีรหัสบริการก็เป็นตัวเลือกได้');
    eq(RestApi::nhsoServices('XYZ')['count'], 0);
    NhsoServices::saveClass(['class_id' => 'XYZ', 'class_name' => 'กลุ่มที่เพิ่มเอง', 'active' => false], 'tester');
    ok(!in_array('XYZ', array_column(NhsoServices::classes(), 'class_id'), true), 'ปิดใช้ = ไม่แสดงเป็นตัวเลือก');
    throwsCode(function () { RestApi::nhsoServices('XYZ'); }, 'CLASS_NOT_FOUND');
    throwsCode(function () { NhsoServices::saveClass(['class_id' => 'A B', 'class_name' => 'x'], 't'); }, 'VALIDATION');
    throwsCode(function () { NhsoServices::saveClass(['class_id' => 'AB', 'class_name' => ''], 't'); }, 'VALIDATION');
    resetNhso();
});

test('กลุ่มสิทธิ์ สปสช.: เงื่อนไข class_id ของกฎ (pure + ตู้) · เช็กไม่ได้ = ผ่าน', function () {
    $rule = ['item_code' => 'X', 'right_group' => 'ALL', 'sex' => null, 'age_min' => 0, 'age_max' => null, 'interval_month' => 12, 'claim_code' => 'C', 'nhso_class_id' => 'AC'];
    $p = ['sex' => '1', 'birthday' => '1980-01-01', 'right_group' => 'UC'];
    ok(Eligibility::checkRule($rule, $p, '2026-12-20', null)['ok_class'], 'ไม่รู้กลุ่ม (รายงานเคลม) = ผ่าน');
    ok(Eligibility::checkRule($rule, $p + ['nhso_classes' => null], '2026-12-20', null)['ok_class']);
    ok(!Eligibility::checkRule($rule, $p + ['nhso_classes' => ['SSS']], '2026-12-20', null)['ok_class']);
    ok(Eligibility::checkRule($rule, $p + ['nhso_classes' => ['AB', 'AC']], '2026-12-20', null)['ok_class']);
    ok(Eligibility::checkRule(['nhso_class_id' => null] + $rule, $p + ['nhso_classes' => []], '2026-12-20', null)['ok_class'], 'ว่าง = ไม่จำกัด');

    // ตู้: กฎ CBC (rule 3) ต้องอยู่กลุ่ม AC
    resetNhso();
    Db::exec("UPDATE checkup_rule SET nhso_class_id = 'AC' WHERE rule_id = 3");
    try {
        $reply = function (array $classes) {
            $list = array_map(function ($c) { return ['class_id' => $c, 'class_name' => 'กลุ่ม ' . $c, 'service_id' => 'S' . $c, 'service_name' => 'x', 'service_status' => 'Active', 'start_date' => '01/01/2568', 'end_date' => '31/12/9999']; }, $classes);
            return json_encode(['status' => '200', 'JsonContent' => ['maininscl' => 'UCS', 'service_list' => $list]]);
        };
        $free = function ($transport) { return withNhso($transport, function () { $s = []; return array_column(Kiosk::lookup('1100000000016', $s)['free'], 'item_code'); }); };
        eq($free(function () use ($reply) { return [200, $reply(['SSS'])]; }), ['FBS', 'FIT'], 'ไม่อยู่กลุ่ม AC = CBC ไม่ฟรี');
        eq($free(function () use ($reply) { return [200, $reply(['GNP', 'AC'])]; }), ['FBS', 'CBC', 'FIT']);
        eq($free(function () { return [0, '']; }), ['FBS', 'CBC', 'FIT'], 'เช็ก สปสช. ไม่ได้ = ใช้กฎ HOSxP');
        $r = withNhso(function () use ($reply) { return [200, $reply(['AC'])]; }, function () { $s = []; return Kiosk::lookup('1100000000016', $s); });
        eq($r['patient']['nhso']['class_ids'], ['AC']);
        eq(NhsoCheck::parse($reply(['SSS', 'AC']))['classes'], ['AC', 'SSS']);
    } finally {
        Db::exec('UPDATE checkup_rule SET nhso_class_id = NULL WHERE rule_id = 3');
    }
    // บันทึกกฎ: class_id ต้องมีในตาราง
    $in = ['package_id' => 1, 'package_name' => 'ทดสอบ', 'right_group' => 'ALL', 'age_min' => 0, 'interval_kind' => 'O', 'effective_from' => '2026-12-01', 'nhso_class_id' => 'zzz'];
    throwsCode(function () use ($in) { Rules::savePackageRule($in, 'tester'); }, 'VALIDATION');
    NhsoServices::saveClass(['class_id' => 'ZZZ', 'class_name' => 'กลุ่มทดสอบ'], 'tester');
    $id = Rules::savePackageRule(['active' => 0] + $in, 'tester');
    eq(Db::one('SELECT nhso_class_id FROM checkup_pkg_rule WHERE pkg_rule_id = ?', [$id])['nhso_class_id'], 'ZZZ');
    Db::exec('DELETE FROM checkup_pkg_rule WHERE pkg_rule_id = ?', [$id]);
    resetNhso();
});
