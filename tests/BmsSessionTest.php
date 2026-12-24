<?php
// ทดสอบการต่อ HOSxP ผ่าน BMS Session ด้วยตัวส่ง HTTP ปลอม (ไม่ยิงเครือข่ายจริง)

/** ตั้งตัวส่งปลอม คืน array ที่จดคำขอทั้งหมดไว้ */
function fakeBms(callable $respond): ArrayObject
{
    $log = new ArrayObject();
    BmsSession::$transport = function ($method, $url, $headers, $body) use ($respond, $log) {
        $req = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body === null ? null : json_decode($body, true)];
        $log[] = $req;
        return $respond($req);
    };
    return $log;
}

function pasteOk(array $user = []): string
{
    return json_encode(['MessageCode' => 200, 'result' => ['expired_second' => 3600, 'user_info' => array_merge([
        'name' => 'นางทดสอบ ระบบ', 'hospital_code' => '99999', 'doctor_code' => '0001', 'location' => 'โรงพยาบาลสมมติ',
        'bms_url' => 'https://99999-test.tunnel.hosxp.net', 'bms_session_code' => 'jwt-secret',
        'bms_database_type' => 'PostgreSQL', 'bms_database_name' => 'hosxp_demo',
    ], $user)]]);
}

function bmsConn(): array
{
    return ['url' => 'https://99999-test.tunnel.hosxp.net', 'token' => 'jwt-secret', 'marketplace_token' => '', 'until' => time() + 600];
}

function withBms(callable $fn): void
{
    BmsSession::$configOverride = ['hospital_code' => '99999'];
    try {
        $fn();
    } finally {
        BmsSession::$transport = null;
        BmsSession::$configOverride = [];
        Hosxp::useBms(null);
    }
}

test('BMS: ดึง session id จากลิงก์ HOSxP', function () {
    eq(BmsSession::extractSid('https://x.kube.bmscloud.in.th/?bms-session-id=DF06AB12-1111-2222-3333-444455556666&a=1'), 'DF06AB12-1111-2222-3333-444455556666');
    eq(BmsSession::extractSid(' df06ab12-1111-2222-3333-444455556666 '), 'df06ab12-1111-2222-3333-444455556666');
});

test('BMS: PasteJSON ตอบ HTML = ถูกบล็อก ไม่ใช่ session หมดอายุ / Key not found = หมดอายุ', function () {
    withBms(function () {
        fakeBms(function () { return [403, '<html>403 Forbidden</html>']; });
        throwsCode(function () { BmsSession::lookup('df06ab12-1111-2222-3333-444455556666'); }, 'BMS_UNREACHABLE');
        fakeBms(function () { return [200, json_encode(['MessageCode' => 500, 'Message' => 'Key not found'])]; });
        throwsCode(function () { BmsSession::lookup('df06ab12-1111-2222-3333-444455556666'); }, 'BMS_SESSION_EXPIRED');
        throwsCode(function () { BmsSession::lookup('ไม่ใช่ id'); }, 'BMS_SID_INVALID');
    });
});

test('BMS: ไม่ตั้งรหัส รพ. = เข้าได้ทุกสถานพยาบาล / ตั้งไว้ = เฉพาะรหัสในรายการ', function () {
    withBms(function () {
        $sid = 'df06ab12-1111-2222-3333-444455556666';
        fakeBms(function () { return [200, pasteOk(['hospital_code' => '12345'])]; });
        throwsCode(function () use ($sid) { BmsSession::lookup($sid); }, 'BMS_WRONG_HOSPITAL');
        foreach (['', '*', ' ', '99999,12345', '99999 12345'] as $allow) {
            BmsSession::$configOverride = ['hospital_code' => $allow];
            eq(BmsSession::lookup($sid)['hospital_code'], '12345', 'hospital_code = "' . $allow . '"');
        }
        BmsSession::$configOverride = ['hospital_code' => '99999,1234'];
        throwsCode(function () use ($sid) { BmsSession::lookup($sid); }, 'BMS_WRONG_HOSPITAL');
    });
});

test('BMS: ล็อกอินได้ เก็บ token ฝั่งเซิร์ฟเวอร์ ไม่ส่งให้หน้าเว็บ และหมดเวลาแล้วต้องล็อกอินใหม่', function () {
    withBms(function () {
        $log = fakeBms(function () { return [200, pasteOk()]; });
        $s = [];
        $u = Auth::loginBms('https://x/?bms-session-id=DF06AB12-1111-2222-3333-444455556666', 'mkt_1', $s);
        eq($u['source'], 'bms');
        eq($u['display_name'], 'นางทดสอบ ระบบ');
        eq($u['username'], 'HOSxP:0001');
        ok(strpos($log[0]['url'], 'code=DF06AB12-1111-2222-3333-444455556666') !== false);
        eq($s['bms']['token'], 'jwt-secret');
        $pub = Auth::bmsPublic($s);
        ok(!in_array('jwt-secret', $pub, true), 'ห้ามส่ง token');
        eq($pub['unmasked'], true);
        eq($pub['host'], '99999-test.tunnel.hosxp.net');
        $s['bms']['until'] = time() - 1;
        throwsCode(function () use (&$s) { Auth::user($s, true); }, 'BMS_SESSION_EXPIRED');
        eq(isset($s['staff']), false);
    });
});

test('BMS: /api/sql ใช้ POST + Bearer + parameter binding (วันที่เป็น date) + marketplace-token', function () {
    withBms(function () {
        $log = fakeBms(function () { return [200, json_encode(['MessageCode' => 200, 'data' => [['hn' => '1', 'fname' => '[MASKED]']]])]; });
        $c = bmsConn();
        $c['marketplace_token'] = 'mkt_1';
        $rows = BmsSession::query($c, 'SELECT hn, fname FROM patient WHERE hn = ? AND birthday < ? AND x IN (?, ?)', ['0012345', '2026-01-01', 5, 6]);
        eq($rows, [['hn' => '1', 'fname' => '']], '[MASKED] กลายเป็นค่าว่าง');
        $r = $log[0];
        eq($r['method'], 'POST');
        eq($r['url'], 'https://99999-test.tunnel.hosxp.net/api/sql');
        ok(in_array('Authorization: Bearer jwt-secret', $r['headers'], true));
        eq($r['body']['sql'], 'SELECT hn, fname FROM patient WHERE hn = :p0 AND birthday < :p1 AND x IN (:p2, :p3)');
        eq($r['body']['params']['p0'], ['value' => '0012345', 'value_type' => 'string']);
        eq($r['body']['params']['p1'], ['value' => '2026-01-01', 'value_type' => 'date']);
        eq($r['body']['params']['p2'], ['value' => 5, 'value_type' => 'integer']);
        eq($r['body']['marketplace-token'], 'mkt_1');
    });
});

test('BMS: 401 = session หมดอายุ, MessageCode อื่น = HOSXP_QUERY, HTML = BMS_UNREACHABLE', function () {
    withBms(function () {
        fakeBms(function () { return [401, json_encode(['MessageCode' => 401, 'Message' => 'Unauthorized'])]; });
        throwsCode(function () { BmsSession::query(bmsConn(), 'SELECT 1'); }, 'BMS_SESSION_EXPIRED');
        fakeBms(function () { return [409, json_encode(['MessageCode' => 409, 'Message' => 'relation "x" does not exist'])]; });
        throwsCode(function () { BmsSession::query(bmsConn(), 'SELECT 1 FROM x'); }, 'HOSXP_QUERY');
        fakeBms(function () { return [0, '']; });
        throwsCode(function () { BmsSession::query(bmsConn(), 'SELECT 1'); }, 'BMS_UNREACHABLE');
    });
});

test('BMS: วันที่ ISO แบบ UTC แปลงเป็นวันที่เวลาไทย', function () {
    eq(Hosxp::dateOnly('2026-01-11T17:00:00.000Z'), '2026-01-12');
    eq(Hosxp::dateOnly('2026-01-12'), '2026-01-12');
    eq(Hosxp::dateOnly('2026-01-12 00:00:00'), '2026-01-12');
    eq(Hosxp::dateOnly(null), null);
});

test('BMS: Hosxp อ่านผ่าน session ไม่ JOIN ตาราง checkup_ และไม่ใช้ DISTINCT', function () {
    withBms(function () {
        $log = fakeBms(function ($req) {
            if (strpos($req['body']['sql'], 'MAX(h.order_date)') !== false) {
                return [200, json_encode(['MessageCode' => 200, 'data' => [['d' => '2026-01-11T17:00:00.000Z']]])];
            }
            return [200, json_encode(['MessageCode' => 200, 'data' => []])];
        });
        Hosxp::useBms(bmsConn());
        eq(Hosxp::source(), 'bms');
        eq(Hosxp::lastCheckupLabDate('0012345', 'LIPID', '2026-12-16'), '2026-01-12');
        Claims::check('2026-01-15', '2026-03-10');
        eq(count($log), 1 + 3, 'รายงานเคลมผ่าน session อ่านทีละเดือน (ม.ค. ก.พ. มี.ค.)');
        eq($log[1]['body']['params']['p0']['value'], '2026-01-15');
        eq($log[3]['body']['params']['p1']['value'], '2026-03-10');
        foreach ($log as $r) {
            ok(stripos($r['body']['sql'], 'checkup_') === false, 'ห้ามอ้างตาราง checkup_ ทาง session: ' . $r['body']['sql']);
            ok(stripos($r['body']['sql'], 'DISTINCT') === false, 'ห้าม DISTINCT');
        }
        Hosxp::useBms(null);
        eq(Hosxp::source(), 'db');
        eq(Hosxp::lastCheckupLabDate('0012345', 'LIPID', '2026-12-16'), '2026-01-12', 'ทางฐานตรงยังได้ผลเท่าเดิม');
    });
});
