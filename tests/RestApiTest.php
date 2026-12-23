<?php
// REST API v1: ยืนยันตัวด้วย API key, CORS, และจองแบบไม่มี session (ใช้ Kiosk::bookFor ตัวเดียวกับตู้)

function restSettings(array $clients, array $cors = []): array
{
    return RestApi::settings(['rest_api' => ['clients' => $clients, 'cors_origins' => $cors]]);
}

test('REST: ไม่มี client = ปิด (API_DISABLED)', function () {
    throwsCode(function () { RestApi::authenticate(RestApi::settings([]), 'x', '127.0.0.1'); }, 'API_DISABLED');
});

test('REST: key ถูกได้ชื่อเครื่อง / ไม่มี key / key ผิด', function () {
    $s = restSettings(['kiosk-1' => ['key_sha256' => RestApi::hashKey('secret-1')]]);
    eq(RestApi::authenticate($s, 'secret-1', '10.0.0.5'), 'kiosk-1');
    throwsCode(function () use ($s) { RestApi::authenticate($s, '', '10.0.0.5'); }, 'UNAUTHORIZED');
    throwsCode(function () use ($s) { RestApi::authenticate($s, 'secret-2', '10.0.0.5'); }, 'UNAUTHORIZED');
});

test('REST: key ผูก IP ใช้จากเครื่องอื่นไม่ได้ / sha256 ผิดรูปแบบไม่ผ่าน', function () {
    $s = restSettings([
        'kiosk-1' => ['key_sha256' => strtoupper(RestApi::hashKey('secret-1')), 'ips' => ['10.0.0.5']],
        'broken' => ['key_sha256' => ''],
    ]);
    eq(RestApi::authenticate($s, 'secret-1', '10.0.0.5'), 'kiosk-1', 'ตัวพิมพ์ใหญ่ของ hash ต้องใช้ได้');
    throwsCode(function () use ($s) { RestApi::authenticate($s, 'secret-1', '10.0.0.6'); }, 'FORBIDDEN');
    throwsCode(function () use ($s) { RestApi::authenticate($s, '', '10.0.0.5'); }, 'UNAUTHORIZED');
});

test('REST: CORS เฉพาะ origin ที่อนุญาต', function () {
    $s = restSettings(['k' => ['key_sha256' => RestApi::hashKey('a')]], ['http://kiosk.local']);
    eq(RestApi::corsHeaders($s, 'http://kiosk.local')['Access-Control-Allow-Origin'], 'http://kiosk.local');
    eq(RestApi::corsHeaders($s, 'http://evil.example'), []);
    eq(RestApi::corsHeaders($s, ''), []);
    $any = restSettings([], ['*']);
    eq(RestApi::corsHeaders($any, 'http://x')['Access-Control-Allow-Origin'], '*');
    ok(strpos(RestApi::corsHeaders($any, 'http://x')['Access-Control-Allow-Headers'], 'X-API-Key') !== false, 'ต้องอนุญาต header X-API-Key');
});

test('REST: config ไม่มีผู้ป่วยตัวอย่าง และบอกช่วงวันที่จองได้', function () {
    $c = RestApi::config();
    ok(!array_key_exists('demo', $c) && !array_key_exists('card_reader_url', $c), 'ห้ามส่งค่าของหน้าเว็บตู้');
    [$from, $to] = Kiosk::window();
    eq($c['booking_from'], $from);
    eq($c['booking_to'], $to);
});

test('REST: lookup ผลเดียวกับตู้ ไม่ส่งเลขบัตร/วันเกิด', function () {
    $s = [];
    $kiosk = Kiosk::lookup('1100000000016', $s);
    $rest = RestApi::lookup(['cid' => '1100000000016']);
    eq($rest, $kiosk);
    ok(!isset($rest['patient']['cid']) && !isset($rest['patient']['birthday']), 'ห้ามส่งวันเกิด/เลขบัตร');
    throwsCode(function () { RestApi::lookup(['cid' => '1100000000017']); }, 'CID_INVALID');
    throwsCode(function () { RestApi::lookup([]); }, 'CID_INVALID');
    throwsCode(function () { RestApi::lookup(['cid' => ['x']]); }, 'BAD_REQUEST');
});

test('REST: slots ไม่ส่งเดือน = เดือนนี้ / เดือนผิด = BAD_REQUEST', function () {
    eq(RestApi::slots(''), Kiosk::slots(substr(App::today(), 0, 7)));
    throwsCode(function () { RestApi::slots('2027-13'); }, 'BAD_REQUEST');
});

test('REST: จองไม่มี session ใช้กติกาเดียวกับตู้', function () {
    Db::exec("DELETE FROM checkup_booking WHERE hn IN ('0012345', '0080456')");
    // รายการยังไม่ถึงรอบ / อายุครบ 60 ก่อนวันนัด / วันที่ผ่านมาแล้ว / ไม่มีรายการ / ไม่ส่งเลขบัตร
    throwsCode(function () { RestApi::book(['cid' => '1100000000016', 'ruleIds' => [2], 'date' => '2027-01-12', 'period' => '07:00-08:00']); }, 'ITEM_NOT_ELIGIBLE');
    throwsCode(function () { RestApi::book(['cid' => '1100000000059', 'ruleIds' => [3], 'date' => '2027-01-12', 'period' => '07:00-08:00']); }, 'ITEM_NOT_ELIGIBLE');
    throwsCode(function () { RestApi::book(['cid' => '1100000000016', 'ruleIds' => [3], 'date' => '2026-12-16', 'period' => '07:00-08:00']); }, 'BAD_DATE');
    throwsCode(function () { RestApi::book(['cid' => '1100000000016', 'ruleIds' => [], 'date' => '2027-01-12', 'period' => '07:00-08:00']); }, 'NO_ITEMS');
    throwsCode(function () { RestApi::book(['ruleIds' => [3], 'date' => '2027-01-12', 'period' => '07:00-08:00']); }, 'CID_INVALID');
    throwsCode(function () { RestApi::book(['cid' => '1100000000997', 'ruleIds' => [3], 'date' => '2027-01-12', 'period' => '07:00-08:00']); }, 'PATIENT_NOT_FOUND');
});

test('REST: จองสำเร็จได้ใบนัด lookup เห็นนัดเดิม จองซ้ำ = ALREADY_BOOKED', function () {
    Db::exec("DELETE FROM checkup_booking WHERE hn = '0012345'");
    $slot = testFreeSlot();
    $booked = function () use ($slot) {
        foreach (HosxpSlots::range($slot['slot_date'], $slot['slot_date']) as $s) {
            if ($s['period'] === $slot['slot_period']) {
                return $s['booked'];
            }
        }
        return -1;
    };
    $before = $booked();
    $slip = RestApi::book(['cid' => '1-1000-00000-01-6', 'ruleIds' => [1, 3], 'extraCodes' => ['HBA1C'], 'date' => $slot['slot_date'], 'period' => $slot['slot_period']]);
    eq($slip['hn'], '0012345');
    eq(count($slip['items']), 3);
    eq($booked(), $before + 1, 'ต้องนับคิว HOSxP ที่จองเพิ่ม');
    eq(RestApi::lookup(['cid' => '1100000000016'])['existing']['booking_id'], $slip['booking_id']);
    throwsCode(function () use ($slot) { RestApi::book(['cid' => '1100000000016', 'ruleIds' => [3], 'date' => $slot['slot_date'], 'period' => $slot['slot_period']]); }, 'ALREADY_BOOKED');
    Booking::cancel($slip['booking_id']);
});

test('REST: openapi-v1.json อ่านได้และมีทุก path', function () {
    $spec = json_decode(file_get_contents(__DIR__ . '/../api/openapi-v1.json'), true);
    ok(is_array($spec), 'JSON ต้องถูกต้อง');
    eq($spec['info']['version'], RestApi::VERSION);
    foreach (['/health', '/config', '/patients/lookup', '/slots', '/bookings', '/bookings/{booking_id}/hosxp', '/appointments', '/appointments/{oapp_id}', '/appointments/confirm', '/openapi.json'] as $p) {
        ok(isset($spec['paths'][$p]), "ไม่มี path $p");
    }
});

// ---------- audit log (checkup_api_log) ----------

function withRestClient(callable $fn)
{
    $cfg = App::config();
    $orig = $cfg['rest_api'] ?? null;
    $ref = new ReflectionProperty(App::class, 'config');
    $ref->setAccessible(true);
    $cfg['rest_api'] = ['clients' => ['test-kiosk' => ['key_sha256' => RestApi::hashKey('t-key'), 'ips' => ['10.9.9.9']]]];
    $ref->setValue(null, $cfg);
    try {
        return $fn();
    } finally {
        $cfg['rest_api'] = $orig;
        $ref->setValue(null, $cfg);
    }
}

function lastLog(): array
{
    return Db::one('SELECT * FROM checkup_api_log ORDER BY log_id DESC LIMIT 1');
}

function req(string $path, string $key = 't-key', string $ip = '10.9.9.9'): array
{
    return ['method' => 'POST', 'path' => $path, 'ip' => $ip, 'key' => $key];
}

test('audit: lookup บันทึกเครื่อง IP HN และผล ไม่เก็บเลขบัตร', function () {
    withRestClient(function () {
        $r = RestApi::handle(req('v1/patients/lookup'), true, 200, function () { return RestApi::lookup(['cid' => '1100000000016']); });
        eq($r['patient']['hn'], '0012345');
        $l = lastLog();
        eq([$l['client'], $l['ip'], $l['path'], (int)$l['status'], $l['error_code'], $l['hn']], ['test-kiosk', '10.9.9.9', 'v1/patients/lookup', 200, null, '0012345']);
        ok(strpos(json_encode($l), '1100000000016') === false, 'ห้ามเก็บเลขบัตร');
    });
});

test('audit: ข้อผิดพลาดบันทึก status/code และ HN ถ้าหาผู้ป่วยเจอแล้ว', function () {
    withRestClient(function () {
        throwsCode(function () { RestApi::handle(req('v1/patients/lookup'), true, 200, function () { return RestApi::lookup(['cid' => '1100000000997']); }); }, 'PATIENT_NOT_FOUND');
        $l = lastLog();
        eq([(int)$l['status'], $l['error_code'], $l['hn']], [404, 'PATIENT_NOT_FOUND', null]);
        throwsCode(function () { RestApi::handle(req('v1/bookings'), true, 201, function () { return RestApi::book(['cid' => '1100000000016', 'ruleIds' => [2], 'date' => '2027-01-12', 'period' => '07:00-08:00']); }); }, 'ITEM_NOT_ELIGIBLE');
        $l = lastLog();
        eq([(int)$l['status'], $l['error_code'], $l['hn']], [409, 'ITEM_NOT_ELIGIBLE', '0012345']);
    });
});

test('audit: จองสำเร็จบันทึก booking_id', function () {
    withRestClient(function () {
        Db::exec("DELETE FROM checkup_booking WHERE hn = '0012345'");
        $slot = testFreeSlot();
        $slip = RestApi::handle(req('v1/bookings'), true, 201, function () use ($slot) {
            return RestApi::book(['cid' => '1100000000016', 'ruleIds' => [3], 'date' => $slot['slot_date'], 'period' => $slot['slot_period']]);
        });
        $l = lastLog();
        eq([(int)$l['status'], $l['hn'], (int)$l['booking_id']], [201, '0012345', $slip['booking_id']]);
        Booking::cancel($slip['booking_id']);
    });
});

test('audit: key ผิด / IP ผิด บันทึกแบบไม่มีชื่อเครื่อง และไม่เรียก endpoint', function () {
    withRestClient(function () {
        $called = false;
        throwsCode(function () use (&$called) { RestApi::handle(req('v1/health', 'bad'), false, 200, function () use (&$called) { $called = true; }); }, 'UNAUTHORIZED');
        eq([lastLog()['client'], (int)lastLog()['status'], lastLog()['error_code']], [null, 401, 'UNAUTHORIZED']);
        throwsCode(function () use (&$called) { RestApi::handle(req('v1/patients/lookup', 't-key', '10.0.0.1'), true, 200, function () use (&$called) { $called = true; }); }, 'FORBIDDEN');
        eq([lastLog()['ip'], (int)lastLog()['status']], ['10.0.0.1', 403]);
        ok(!$called, 'key ไม่ผ่านต้องไม่เรียก endpoint');
    });
});

test('audit: health/config/slots ที่ key ผ่านไม่บันทึก', function () {
    withRestClient(function () {
        $before = lastLog()['log_id'];
        RestApi::handle(req('v1/health'), false, 200, function ($c) { return RestApi::health($c); });
        eq(lastLog()['log_id'], $before);
    });
});

test('audit: เขียนบันทึกไม่ได้ = ไม่ตอบข้อมูลผู้ป่วย (AUDIT_LOG)', function () {
    withRestClient(function () {
        Db::exec(Db::isPg() ? 'ALTER TABLE checkup_api_log RENAME TO checkup_api_log_off' : 'RENAME TABLE checkup_api_log TO checkup_api_log_off');
        try {
            $called = false;
            throwsCode(function () use (&$called) { RestApi::handle(req('v1/patients/lookup'), true, 200, function () use (&$called) { $called = true; }); }, 'AUDIT_LOG');
            ok(!$called, 'ต้องไม่อ่านข้อมูลผู้ป่วย');
        } finally {
            Db::exec(Db::isPg() ? 'ALTER TABLE checkup_api_log_off RENAME TO checkup_api_log' : 'RENAME TABLE checkup_api_log_off TO checkup_api_log');
        }
    });
});

test('audit: logList กรองวันที่และ HN ใหม่สุดก่อน', function () {
    withRestClient(function () {
        RestApi::handle(req('v1/patients/lookup'), true, 200, function () { return RestApi::lookup(['cid' => '1100000000016']); });
        $rows = RestApi::logList(date('Y-m-d'), '0012345');
        ok(count($rows) >= 1, 'ต้องเจอแถวของวันนี้');
        eq($rows[0]['hn'], '0012345');
        ok($rows[0]['log_id'] >= ($rows[count($rows) - 1]['log_id']), 'ใหม่สุดก่อน');
        eq(RestApi::logList('2000-01-01'), []);
        eq(RestApi::clientsPublic(), [['name' => 'test-kiosk', 'ips' => ['10.9.9.9']]]);
    });
});

test('audit JSON: เก็บคำขอ/คำตอบให้คลิกดู ปิดเลขบัตรทุกที่ และมีชื่อ Package', function () {
    withRestClient(function () {
        $req = req('v1/patients/lookup') + ['body' => json_encode(['cid' => '1100000000016', 'note' => 'บัตร 1100000000016'])];
        RestApi::handle($req, true, 200, function () { return RestApi::lookup(['cid' => '1100000000016']); });
        $raw = Db::one('SELECT request_json, response_json FROM checkup_api_log ORDER BY log_id DESC LIMIT 1');
        ok(strpos($raw['request_json'] . $raw['response_json'], '1100000000016') === false, 'ห้ามมีเลขบัตรใน JSON');
        $l = RestApi::logGet((int)lastLog()['log_id']);
        eq($l['request']['body']['cid'], '[ซ่อนเลขบัตร]');
        eq($l['request']['body']['note'], 'บัตร [ซ่อนเลขบัตร]');
        eq($l['response']['ok'], true);
        eq($l['response']['data']['patient']['hn'], '0012345');
        ok(($l['response']['data']['free'][0]['package_name'] ?? '') !== '', 'คำตอบมีชื่อ Package');
        $list = RestApi::logList(substr($l['created_at'], 0, 10), '0012345');
        eq($list[0]['has_json'], true);
    });
});

test('audit JSON: คำขอที่ผิดเก็บ error ที่ตอบไป · logGet ไม่พบ = 404', function () {
    withRestClient(function () {
        throwsCode(function () {
            RestApi::handle(req('v1/patients/lookup') + ['body' => '{"cid":"123"}'], true, 200, function () { return RestApi::lookup(['cid' => '123']); });
        }, 'CID_INVALID');
        $l = RestApi::logGet((int)lastLog()['log_id']);
        eq([$l['response']['ok'], $l['response']['error']['code']], [false, 'CID_INVALID']);
        ok($l['response']['error']['message'] !== '', 'มีข้อความ error');
    });
    throwsCode(function () { RestApi::logGet(999999999); }, 'NOT_FOUND');
});
