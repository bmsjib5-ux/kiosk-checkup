<?php
// เช็ก Package กับ สปสช. ผ่าน API PHR (ข้อมูลสมมติทั้งหมด ไม่ยิงเครือข่ายจริง: ใช้ NhsoPhr::$transport)
// Package 3 ใน seed: 31 FBS (lab 101) · 32 CBC (lab 104) · 33 CXR (X-Ray 1) · ผู้ป่วย 0012345 เลขบัตร 1100000000016

/** คำตอบปลอมรูปแบบ PHR */
function phrOk(array $content): array
{
    return [200, json_encode(['status' => '200', 'description' => 'Success', 'JsonContent' => $content + [
        'pid' => '1100000000016', 'fname' => 'ชื่อปลอมPHR', 'lname' => 'สกุลปลอมPHR', 'birthdate' => '25170510',
    ]], JSON_UNESCAPED_UNICODE)];
}

function phrBenefit(array $active): array
{
    $list = [];
    foreach ($active as $sid => $end) {
        $list[] = ['class_id' => 'AC', 'class_name' => 'กลุ่มปลอม', 'service_id' => $sid, 'service_name' => 'บริการปลอม ' . $sid,
            'service_status' => 'Active', 'start_date' => '9/5/2565', 'end_date' => $end];
    }
    $list[] = ['class_id' => 'AC', 'service_id' => 'PP331', 'service_name' => 'FBS ปิดแล้ว', 'service_status' => 'Inactive'];
    return phrOk(['maininscl' => 'UCS', 'maininscl_desc' => 'สิทธิหลักประกันสุขภาพแห่งชาติ', 'subinscl' => '89', 'subinscl_desc' => 'ช่วงอายุ 12-59 ปี',
        'hmain' => '11210', 'hmain_desc' => 'รพ.ปลอม', 'hsub_desc' => 'รพ.สต.ปลอม', 'service_list' => $list]);
}

/** จับคู่ PP331 -> FBS (lab 101), PP334 -> CBC (lab 104), PP337 -> CXR (X-Ray 1) */
function phrSeedMap(): void
{
    foreach (['checkup_nhso_service_map', 'checkup_nhso_service', 'checkup_nhso_service_class', 'checkup_nhso_class'] as $t) {
        Db::exec("DELETE FROM $t");
    }
    $svc = function ($id, $name) {
        return ['class_id' => 'AC', 'class_name' => 'กลุ่มทดสอบ', 'service_id' => $id, 'service_name' => $name, 'service_status' => 'Active'];
    };
    NhsoServices::import(json_encode(['status' => '200', 'JsonContent' => ['maininscl' => 'UCS', 'service_list' => [
        $svc('PP331', 'คัดกรองเบาหวาน'), $svc('PP334', 'CBC'), $svc('PP337', 'เอกซเรย์ปอด')]]], JSON_UNESCAPED_UNICODE), 'tester');
    NhsoServices::setMap('PP331', ['items' => [['type' => 2, 'code' => 101, 'name' => 'FBS']]], 'tester');
    NhsoServices::setMap('PP334', ['items' => [['type' => 2, 'code' => 104, 'name' => 'CBC']]], 'tester');
    NhsoServices::setMap('PP337', ['items' => [['type' => 4, 'code' => 1, 'name' => 'CXR']]], 'tester');
}

/** เปิด nhso_phr (http + คีย์ปลอม) และ transport ปลอมระหว่าง $fn */
function withPhr(?callable $transport, callable $fn, array $over = [])
{
    $ref = new ReflectionProperty(App::class, 'config');
    $ref->setAccessible(true);
    $cfg = App::config();
    $orig = $cfg['nhso_phr'] ?? null;
    $cfg['nhso_phr'] = $over + ['enabled' => true, 'mode' => 'http', 'base_url' => 'https://phr.example.test/api/phr/', 'api_key' => 'key-x', 'key_id' => 'id-x', 'timeout' => 2];
    $ref->setValue(null, $cfg);
    NhsoPhr::$transport = $transport;
    try {
        return $fn();
    } finally {
        NhsoPhr::$transport = null;
        $cfg['nhso_phr'] = $orig;
        $ref->setValue(null, $cfg);
    }
}

function phrByName(array $items): array
{
    $out = [];
    foreach ($items as $i) {
        $out[$i['detail_id']] = $i;
    }
    return $out;
}

test('PHR: ยิง benefit + ประวัติรวม + quotaPP ต่อรหัส แล้วตัดสิน เบิกได้ / ยังไม่ถึงรอบ / ไม่มีสิทธิ์ ต่อรายการ', function () {
    phrSeedMap();
    $sent = [];
    $r = withPhr(function (array $reqs) use (&$sent) {
        $sent = $reqs;
        $out = [];
        foreach ($reqs as [$path, $body]) {
            $sid = $body['sid'] ?? '';
            if ($path === 'benefit/getlist') {
                $out[] = phrBenefit(['PP334' => null, 'PP337' => '31/12/9999']);
            } elseif ($path === 'quotaPP/getlist') {
                $out[] = phrOk(['quotaPP' => [['service_id' => $sid, 'quota_used' => $sid === 'PP334' ? '1' : '0', 'quota_balance' => $sid === 'PP334' ? '0' : '1',
                    'eligible_next_date' => $sid === 'PP334' ? '2027-10-01 00:00:00' : null, 'used' => 'Y']]]);
            } else {
                $out[] = phrOk(['service_list' => [
                    ['service_date' => '2026-03-01 00:00:00', 'h_codename' => 'รพ.เก่า', 'service_item' => 'PP334', 'service_item_name' => 'CBC'],
                    ['service_date' => '2026-06-15', 'h_codename' => 'รพ.ล่าสุด', 'service_item' => 'pp334', 'service_item_name' => 'CBC'],
                    ['service_date' => '2026-07-12', 'h_codename' => 'รพ.สต.', 'service_item' => 'BK434', 'service_item_name' => 'ไขมัน'],
                ]]);
            }
        }
        return $out;
    }, function () {
        return NhsoPhr::check(['q' => '1100000000016', 'prog_id' => 3, 'date' => '2026-12-21'], '2026-12-21');
    });
    eq(array_column($sent, 0), ['benefit/getlist', 'servicePP/getlist', 'quotaPP/getlist', 'quotaPP/getlist', 'quotaPP/getlist']);
    eq($sent[1][1], ['pid' => '1100000000016'], 'ประวัติไม่ส่ง sid = ได้ทั้งหมด');
    eq($sent[0][1], ['pid' => '1100000000016']);
    eq([$sent[2][1]['sid'], $sent[3][1]['sid'], $sent[4][1]['sid']], ['PP331', 'PP334', 'PP337'], 'รหัสเรียงและไม่ซ้ำ');
    $it = phrByName($r['items']);
    eq([$it[31]['status'], $it[32]['status'], $it[33]['status']], ['NOT_ENTITLED', 'WAIT', 'OK'], 'FBS ปิดแล้ว · CBC โควตาหมด · CXR เบิกได้');
    eq($r['summary'], ['OK' => 1, 'WAIT' => 1, 'NOT_ENTITLED' => 1, 'UNKNOWN' => 0, 'UNMAPPED' => 0]);
    $cbc = $it[32]['services'][0];
    eq([$cbc['quota']['used'], $cbc['quota']['balance'], $cbc['quota']['next_date']], [1, 0, '2027-10-01']);
    eq([$cbc['last']['date'], $cbc['last']['hname'], $cbc['times']], ['2026-06-15', 'รพ.ล่าสุด', 2], 'รับล่าสุด = วันที่ใหม่สุด');
    eq([$it[31]['services'][0]['last'], $it[31]['services'][0]['times']], [null, 0], 'รหัสอื่นไม่ปน');
    eq(array_column($r['history'], 'code'), ['BK434', 'PP334', 'PP334'], 'ประวัติทั้งหมด รวมรหัสที่ไม่อยู่ใน Package');
    eq([$r['right']['maininscl'], $r['right']['subinscl_name'], $r['package']['prog_id'], $r['patient']['hn']], ['UCS', 'ช่วงอายุ 12-59 ปี', 3, '0012345']);
    $json = json_encode($r, JSON_UNESCAPED_UNICODE);
    eq([strpos($json, '1100000000016'), strpos($json, 'ชื่อปลอมPHR'), strpos($json, '25170510')], [false, false, false], 'ไม่ส่งเลขบัตร/ชื่อ/วันเกิดจาก สปสช. กลับ');
});

test('PHR: ค้นด้วย HN ได้เลขบัตรจาก HOSxP · เช็กโควตาไม่ได้ = UNKNOWN · รายการที่ไม่ได้จับคู่ = UNMAPPED', function () {
    phrSeedMap();
    $pid = null;
    $r = withPhr(function (array $reqs) use (&$pid) {
        $pid = $reqs[0][1]['pid'];
        return array_map(function ($q) {
            return $q[0] === 'benefit/getlist' ? phrBenefit(['PP331' => null, 'PP334' => null]) : [500, 'oops'];
        }, $reqs);
    }, function () {
        return NhsoPhr::check(['q' => '0012345', 'prog_id' => 1, 'date' => '2026-12-21'], '2026-12-21');
    });
    eq($pid, '1100000000016', 'เลขบัตรจาก HN ส่งไป สปสช. (ไม่ส่งกลับเบราว์เซอร์)');
    $it = phrByName($r['items']);
    eq([$it[11]['status'], $it[13]['status'], $it[14]['status']], ['UNKNOWN', 'UNKNOWN', 'UNMAPPED']);
    eq($it[11]['services'][0]['history_error'] !== null, true, 'ประวัติเช็กไม่ได้ แจ้งเหตุ');
    eq($r['summary']['UNMAPPED'] >= 1, true);
});

test('PHR: สปสช. ไม่รับคีย์ / ยังไม่ใส่คีย์ / ข้อมูลผิด = แจ้งชัด ไม่ตอบผลครึ่ง ๆ', function () {
    phrSeedMap();
    $e = withPhr(function (array $reqs) {
        return array_fill(0, count($reqs), [401, '{"status":"401","description":"Unauthorized","JsonContent":"Unauthorized"}']);
    }, function () {
        return throwsCode(function () { NhsoPhr::check(['q' => '1100000000016', 'prog_id' => 3], '2026-12-21'); }, 'NHSO_401');
    });
    eq(strpos($e->getMessage(), 'คีย์') !== false, true);
    withPhr(null, function () {
        eq(NhsoPhr::status()['ready'], false);
        throwsCode(function () { NhsoPhr::check(['q' => '1100000000016', 'prog_id' => 3], '2026-12-21'); }, 'NHSO_PHR_OFF');
    }, ['api_key' => '']);
    withPhr(function () { throw new Exception('ไม่ควรยิง'); }, function () {
        throwsCode(function () { NhsoPhr::check(['q' => 'x y', 'prog_id' => 3], '2026-12-21'); }, 'VALIDATION');
        throwsCode(function () { NhsoPhr::check(['q' => '1100000000016', 'prog_id' => 3, 'date' => '2026-02-30'], '2026-12-21'); }, 'VALIDATION');
        throwsCode(function () { NhsoPhr::check(['q' => '0000000', 'prog_id' => 3], '2026-12-21'); }, 'NOT_FOUND');
    });
    $s = withPhr(null, function () { return NhsoPhr::status(); });
    eq([$s['ready'], $s['host'], isset($s['api_key']), isset($s['key_id'])], [true, 'phr.example.test', false, false], 'สถานะไม่ส่งคีย์');
});

// ---------- log การเช็ก (1 ครั้ง = 1 แถว JSON ใน checkup_api_log ผู้ใช้ขอ 22/12/2569) ----------

/** คำตอบปลอมชุดเดียวกันทุกเส้น (มีข้อมูลส่วนตัวปน เพื่อเช็กว่าไม่ลง log) */
function phrLogTransport(array $reqs): array
{
    return array_map(function ($r) {
        if ($r[0] === 'benefit/getlist') {
            return phrBenefit(['PP331' => null, 'PP334' => null, 'PP337' => null, 'PP999' => null]);
        }
        if ($r[0] === 'quotaPP/getlist') {
            return phrOk(['quotaPP' => [['service_id' => $r[1]['sid'], 'quota_used' => '0', 'quota_balance' => '1', 'used' => 'Y', 'remark' => 'เลข 1100000000016']]]);
        }
        return phrOk(['service_list' => [['service_item' => 'PP331', 'service_date' => '2026-03-01 00:00:00', 'h_codename' => 'รพ.ปลอม', 'hn_number' => 'HN-ลับ', 'ช่องใหม่' => 'ข้อมูลลับ']]]);
    }, $reqs);
}

test('PHR log: เช็กสำเร็จ = 1 แถว มี JSON คำขอ/ผล/ทุกเส้นที่ยิง สปสช. ไม่มีเลขบัตร ชื่อ วันเกิด หรือคีย์', function () {
    phrSeedMap();
    $from = (int)(Db::one('SELECT MAX(log_id) AS m FROM checkup_api_log')['m'] ?? 0);
    $r = withPhr('phrLogTransport', function () {
        return NhsoPhr::checkLogged(['q' => '1-1000-00000-01-6', 'prog_id' => 3, 'date' => '2026-12-21'], 'somying', '10.0.0.5', '2026-12-21');
    });
    eq($r['summary']['OK'], 3, 'ผลที่ส่งหน้าจอเหมือนเดิม');
    $raw = Db::all('SELECT * FROM checkup_api_log WHERE log_id > ?', [$from]);
    eq(count($raw), 1);
    eq([$raw[0]['client'], $raw[0]['ip'], $raw[0]['hn'], (int)$raw[0]['status'], $raw[0]['error_code']], ['somying', '10.0.0.5', '0012345', 200, null]);
    $txt = $raw[0]['request_json'] . $raw[0]['response_json'];
    foreach (['1100000000016', '1-1000-00000-01-6', 'ชื่อปลอมPHR', 'สกุลปลอมPHR', '25170510', 'HN-ลับ', 'ข้อมูลลับ', 'key-x', 'id-x'] as $bad) {
        eq(strpos($txt, $bad), false, 'ห้ามมีใน log: ' . $bad);
    }
    $l = NhsoPhr::logGet((int)$raw[0]['log_id']);
    eq([$l['info']['prog_id'], $l['info']['date'], $l['info']['calls'], $l['info']['summary']['OK']], [3, '2026-12-21', 5, 3]);
    eq($l['request']['body']['prog_id'], 3);
    eq([$l['response']['ok'], $l['response']['data']['patient']], [true, ['hn' => '0012345']]);
    eq(array_column($l['calls'], 'path'), ['benefit/getlist', 'servicePP/getlist', 'quotaPP/getlist', 'quotaPP/getlist', 'quotaPP/getlist']);
    eq([$l['calls'][2]['request']['sid'], $l['calls'][1]['http']], ['PP331', 200]);
    $b = $l['calls'][0]['response']['JsonContent'];
    eq([$b['maininscl'], array_column($b['service_list'], 'service_id'), $b['service_list_total']], ['UCS', ['PP331', 'PP334', 'PP337', 'PP331'], 5], 'benefit เก็บเฉพาะรหัสใน Package');
    $day = substr($raw[0]['created_at'], 0, 10);
    eq(NhsoPhr::logList($day, '0012345')[0]['log_id'], (int)$raw[0]['log_id']);
    eq(NhsoPhr::logList($day, '9999999'), []);
    eq(in_array((int)$raw[0]['log_id'], array_column(RestApi::logList($day), 'log_id'), true), false, 'ไม่ปนกับแท็บ Log REST API');
});

test('PHR log: เช็กไม่สำเร็จก็ลง log พร้อมเหตุ · เลขบัตรพิมพ์ขาดไม่หลุด · เขียน log ไม่ได้ก็ยังเช็กได้', function () {
    phrSeedMap();
    $last = function () { return NhsoPhr::logGet((int)Db::one('SELECT MAX(log_id) AS m FROM checkup_api_log')['m']); };
    withPhr(function (array $reqs) { return array_fill(0, count($reqs), [0, '', 8001, 'Operation timed out']); }, function () {
        throwsCode(function () { NhsoPhr::checkLogged(['q' => '0012345', 'prog_id' => 3], 'somying', '10.0.0.5', '2026-12-21'); }, 'NHSO_UNREACHABLE');
    });
    $l = $last();
    eq([$l['status'], $l['error_code'], $l['hn'], $l['calls'][0]['http'], $l['calls'][0]['ms'], $l['calls'][0]['error']], [502, 'NHSO_UNREACHABLE', '0012345', 0, 8001, 'Operation timed out']);
    withPhr(function () { throw new Exception('ไม่ควรยิง'); }, function () {
        throwsCode(function () { NhsoPhr::checkLogged(['q' => '110000000001', 'prog_id' => 3], 'somying', '10.0.0.5', '2026-12-21'); }, 'NOT_FOUND');
    });
    $l = $last();
    eq([$l['status'], $l['hn'], $l['calls']], [404, null, []]);
    eq(strpos(json_encode($l), '110000000001'), false, 'เลข 12 หลักที่พิมพ์ขาดไม่ลง log');
    throwsCode(function () { NhsoPhr::logGet(0); }, 'NOT_FOUND');

    Db::exec(Db::isPg() ? 'ALTER TABLE checkup_api_log RENAME TO checkup_api_log_off' : 'RENAME TABLE checkup_api_log TO checkup_api_log_off');
    try {
        $r = withPhr('phrLogTransport', function () {
            return NhsoPhr::checkLogged(['q' => '0012345', 'prog_id' => 3, 'date' => '2026-12-21'], 'somying', '10.0.0.5', '2026-12-21');
        });
        eq($r['summary']['OK'], 3);
    } finally {
        Db::exec(Db::isPg() ? 'ALTER TABLE checkup_api_log_off RENAME TO checkup_api_log' : 'RENAME TABLE checkup_api_log_off TO checkup_api_log');
    }
});

// ---------- เมนูทดสอบ Package (ผู้ใช้ขอ 23/12/2569) ----------
test('PHR: รายชื่อ Package บอกรหัส สปสช. ที่จับคู่แล้วต่อรายการ', function () {
    phrSeedMap();
    $list = array_column(NhsoPhr::packageList(), null, 'prog_id');
    $p = $list[3];
    eq([$p['mapped'], count($p['items'])], [3, 3]);
    eq(array_map(function ($i) { return array_column($i['services'], 'service_id'); }, $p['items']), [['PP331'], ['PP334'], ['PP337']]);
    ok($list[1]['mapped'] < count($list[1]['items']), 'รายการที่ไม่ได้จับคู่ไม่นับ');
    // ตัวเลือกบนหน้าจอ = Package ที่ตั้งเงื่อนไขทั้ง Package และยังใช้อยู่ (ผู้ใช้ขอ 23/12/2569)
    $on = function () { return array_values(array_column(array_filter(NhsoPhr::packageList(), function ($x) { return $x['has_pkg_rule']; }), 'prog_id')); };
    eq($on(), []);
    $id = Rules::savePackageRule(['package_id' => 3, 'package_name' => 'PKG03', 'right_group' => 'UC', 'age_min' => 35, 'interval_month' => 12, 'effective_from' => '2026-10-01', 'claim_code' => 'C1'], 'admin');
    try {
        eq($on(), [3]);
        Rules::setPackageRuleActive($id, false, 'admin');
        eq($on(), [], 'ซ่อนแล้ว');
        Rules::setPackageRuleActive($id, true, 'admin');
        Db::exec('UPDATE checkup_pkg_rule SET effective_to = ? WHERE pkg_rule_id = ?', [date('Y-m-d', strtotime(App::today() . ' -1 day')), $id]);
        eq($on(), [], 'สิ้นสุดแล้ว');
    } finally {
        Db::exec('DELETE FROM checkup_pkg_rule WHERE pkg_rule_id = ?', [$id]);
    }
    Db::exec('DELETE FROM checkup_nhso_service_map');
    eq(array_sum(array_column(NhsoPhr::packageList(), 'mapped')), 0, 'ไม่มีการจับคู่ = 0 ทุก Package');
});

test('PHR: หน้าจอได้ทุกเส้นที่ยิง สปสช. ทั้งตอนสำเร็จและไม่สำเร็จ โดยไม่มีข้อมูลส่วนตัว', function () {
    phrSeedMap();
    $r = withPhr('phrLogTransport', function () {
        return NhsoPhr::checkLogged(['q' => '1100000000016', 'prog_id' => 3, 'date' => '2026-12-21'], 'somying', '10.0.0.5', '2026-12-21');
    });
    eq(array_column($r['calls'], 'path'), ['benefit/getlist', 'servicePP/getlist', 'quotaPP/getlist', 'quotaPP/getlist', 'quotaPP/getlist']);
    $txt = json_encode($r['calls'], JSON_UNESCAPED_UNICODE);
    foreach (['1100000000016', 'ชื่อปลอมPHR', 'สกุลปลอมPHR', '25170510', 'HN-ลับ', 'ข้อมูลลับ', 'key-x', 'id-x'] as $bad) {
        eq(strpos($txt, $bad), false, 'ห้ามส่งไปหน้าจอ: ' . $bad);
    }
    withPhr(function (array $reqs) { return array_fill(0, count($reqs), [0, '', 8001, 'Operation timed out']); }, function () {
        try {
            NhsoPhr::checkLogged(['q' => '0012345', 'prog_id' => 3], 'somying', '10.0.0.5', '2026-12-21');
            throw new Exception('ต้องไม่สำเร็จ');
        } catch (ApiError $e) {
            eq([$e->errCode, count($e->extra['calls']), $e->extra['calls'][0]['error']], ['NHSO_UNREACHABLE', 5, 'Operation timed out']);
            eq(strpos(json_encode($e->extra), '1100000000016'), false);
        }
    });
});

// ---------- สปสช. ช้า/ต่อไม่ติด (ผู้ใช้ขอ 23/12/2569): ลองซ้ำ 1 ครั้งเฉพาะเส้นที่ต่อไม่ติด ----------

test('PHR ลองซ้ำ: เฉพาะเส้นที่ต่อไม่ติด 1 ครั้ง · รอบสองสำเร็จ = ได้ผลปกติ', function () {
    phrSeedMap();
    $rounds = [];
    $good = function (array $reqs) {
        return array_map(function ($q) {
            $c = $q[0] === 'benefit/getlist' ? ['service_list' => [['service_id' => 'PP331', 'service_status' => 'Active'], ['service_id' => 'PP334', 'service_status' => 'Active'], ['service_id' => 'PP337', 'service_status' => 'Active']]] : 'ไม่พบข้อมูล';
            return [200, json_encode(['status' => '200', 'JsonContent' => $c]), 5, null, true];
        }, $reqs);
    };
    $r = withPhr(function (array $reqs) use (&$rounds, $good) {
        $rounds[] = array_column($reqs, 0);
        $out = $good($reqs);
        if (count($rounds) === 1) {
            $out[0] = [0, '', 15000, 'SSL connection timeout', false];
            $out[3] = [0, '', 15000, 'Connection timed out', false];
            $out[4] = [0, '', 25000, 'Operation timed out', true]; // ต่อติดแล้วแต่ไม่ตอบ = ไม่ลองซ้ำ
        }
        return $out;
    }, function () { return NhsoPhr::checkLogged(['q' => '0012345', 'prog_id' => 3], 'somying', '10.0.0.5', '2026-12-21'); });
    eq([count($rounds), $rounds[1]], [2, ['benefit/getlist', 'quotaPP/getlist']]);
    eq(array_column($r['calls'], 'http'), [200, 200, 200, 200, 0], 'เรียงตามคำขอเดิม');
    eq(array_column($r['calls'], 'tries'), [2, 1, 1, 2, 1]);
});

test('PHR ลองซ้ำ: ต่อไม่ติดทั้งสองรอบ = NHSO_UNREACHABLE บอกว่าลองแล้ว 2 ครั้ง · ตอบช้าแยกข้อความ', function () {
    phrSeedMap();
    $n = 0;
    $msg = function (array $row) use (&$n) {
        $n = 0;
        return withPhr(function (array $reqs) use (&$n, $row) { $n++; return array_fill(0, count($reqs), $row); }, function () {
            try {
                NhsoPhr::check(['q' => '0012345', 'prog_id' => 3], '2026-12-21');
            } catch (ApiError $e) {
                return $e->errCode . ' ' . $e->getMessage();
            }
            return 'ไม่มีข้อผิดพลาด';
        });
    };
    $m = $msg([0, '', 15000, 'SSL connection timeout', false]);
    eq([$n, strpos($m, 'NHSO_UNREACHABLE ต่อเซิร์ฟเวอร์ สปสช. ไม่ติด (ลองแล้ว 2 ครั้ง)')], [2, 0], $m);
    $m = $msg([0, '', 25000, 'Operation timed out', true]);
    eq([$n, strpos($m, 'NHSO_UNREACHABLE เซิร์ฟเวอร์ สปสช. ไม่ตอบภายในเวลาที่รอ')], [1, 0], $m);
    $m = $msg([401, '', 5, null, true]);
    eq([$n, strpos($m, 'NHSO_401 ')], [1, 0], 'คีย์ผิดไม่ลองซ้ำ');
});

test('PHR ลองซ้ำ: curl จริงกับพอร์ตที่ไม่มีใครเปิด', function () {
    phrSeedMap();
    withPhr(null, function () {
        try {
            NhsoPhr::checkLogged(['q' => '0012345', 'prog_id' => 3], 'somying', '10.0.0.5', '2026-12-21');
            throw new Exception('ต้องไม่สำเร็จ');
        } catch (ApiError $e) {
            eq([$e->errCode, array_column($e->extra['calls'], 'tries')], ['NHSO_UNREACHABLE', [2, 2, 2, 2, 2]]);
        }
    }, ['base_url' => 'http://127.0.0.1:1/']);
});

// ---------- เช็กกับ สปสช. อย่างเดียว ไม่ใช้ Package (ผู้ใช้ขอ 22/12/2569) ----------
test('PHR ไม่ใช้ Package: แสดงทุกบริการที่มีสิทธิ์ + โควตาต่อรหัส + ประวัติรวม · log ระบุว่าเช็ก สปสช. อย่างเดียว', function () {
    phrSeedMap();
    $sent = [];
    $tp = function (array $reqs) use (&$sent) {
        $sent = array_merge($sent, $reqs);
        return array_map(function ($r) {
            [$path, $body] = $r;
            if ($path === 'benefit/getlist') {
                return phrBenefit(['PP334' => null, 'PP500' => null, 'PP501' => null, 'PP502' => '1/1/2566']);
            }
            if ($path === 'servicePP/getlist') {
                return phrOk(['service_list' => [
                    ['service_date' => '2026-01-05 00:00:00', 'h_codename' => 'รพ.เก่า', 'service_item' => 'BK1', 'service_item_name' => 'บริการเก่า'],
                    ['service_date' => '2026-05-05 00:00:00', 'hname' => 'รพ.ใหม่', 'service_item' => 'PP500', 'service_item_name' => 'บริการใหม่']]]);
            }
            return $body['sid'] === 'PP501' ? [500, 'oops'] : phrOk(['quotaPP' => [['service_id' => $body['sid'], 'quota_used' => '1',
                'quota_balance' => $body['sid'] === 'PP334' ? '0' : '2', 'used' => 'Y']]]);
        }, $reqs);
    };
    $r = withPhr($tp, function () {
        return NhsoPhr::checkLogged(['q' => '0012345', 'nhso_only' => true, 'date' => '2026-12-21'], 'somying', '10.0.0.5', '2026-12-21');
    });
    eq(array_map(function ($x) { return $x[0] . ' ' . ($x[1]['sid'] ?? '-'); }, $sent),
        ['benefit/getlist -', 'servicePP/getlist -', 'quotaPP/getlist PP334', 'quotaPP/getlist PP500', 'quotaPP/getlist PP501'], 'หมดอายุ/ปิดแล้วไม่ถามโควตา');
    eq([$r['package'], $r['items'], $r['no_appointment']], [null, [], false]);
    eq(array_map(function ($s) { return $s['service_id'] . ' ' . $s['status']; }, $r['services']), ['PP334 WAIT', 'PP500 OK', 'PP501 UNKNOWN']);
    eq([$r['services'][1]['name'], $r['services'][1]['class_name'], $r['services'][1]['quota']['balance']], ['บริการปลอม PP500', 'กลุ่มปลอม', 2]);
    eq(array_column($r['history'], 'item'), ['บริการใหม่', 'บริการเก่า'], 'ใหม่สุดก่อน');
    eq([$r['services'][0]['last'], $r['services'][1]['last']['date']], [null, '2026-05-05'], 'จับคู่ประวัติกับบริการด้วยรหัส');
    eq([$r['summary']['OK'], $r['summary']['WAIT'], $r['summary']['UNKNOWN'], $r['right']['maininscl']], [1, 1, 1, 'UCS']);
    $l = NhsoPhr::logGet((int)Db::one('SELECT MAX(log_id) AS m FROM checkup_api_log')['m']);
    eq([$l['info']['scope'], $l['info']['package'], $l['info']['calls'], $l['request']['body']['nhso_only'], $l['status']], ['nhso', null, 5, true, 200]);
    eq(strpos(json_encode($l, JSON_UNESCAPED_UNICODE), '1100000000016'), false);
});

test('PHR ไม่เลือก Package และไม่มีนัด = เช็กกับ สปสช. อย่างเดียวให้เอง · สปสช. ไม่ตอบ = แจ้งเหตุ ไม่ยิงต่อ', function () {
    phrSeedMap();
    $r = withPhr('phrLogTransport', function () {
        return NhsoPhr::check(['q' => '9999999999994', 'date' => '2026-12-21'], '2026-12-21');
    });
    eq([$r['no_appointment'], $r['package'], $r['patient'], count($r['services'])], [true, null, null, 4]);
    $n = 0;
    withPhr(function (array $reqs) use (&$n) { $n += count($reqs); return array_fill(0, count($reqs), [0, '']); }, function () {
        throwsCode(function () { NhsoPhr::check(['q' => '0012345', 'nhso_only' => true], '2026-12-21'); }, 'NHSO_UNREACHABLE');
    });
    eq($n, 2);
});
