<?php
// การ์ด "เชื่อมตู้เข้าระบบ" ในแท็บการเชื่อมต่อ: IP ปัจจุบันของเครื่อง + เส้น API สำหรับตู้

test('เชื่อมตู้: IP เฉพาะการ์ดที่ใช้งานอยู่ ไม่เอา loopback / 169.254 / IPv6 และการ์ดเสมือนอยู่ท้าย', function () {
    $r = ApiInfo::addresses([
        ['description' => 'Hyper-V Virtual Ethernet Adapter', 'up' => true, 'unicast' => [['address' => '172.23.192.1']]],
        ['description' => 'Fortinet SSL VPN Virtual Ethernet Adapter', 'up' => false, 'unicast' => [['address' => '10.9.9.9']]],
        ['description' => 'Realtek PCIe', 'up' => true, 'unicast' => [['address' => 'fe80::1'], ['address' => '10.91.114.179']]],
        ['description' => 'Realtek 2', 'up' => true, 'unicast' => [['address' => '169.254.1.1']]],
        ['description' => 'Software Loopback Interface 1', 'up' => true, 'unicast' => [['address' => '127.0.0.1']]],
    ]);
    eq($r, [
        ['ip' => '10.91.114.179', 'name' => 'Realtek PCIe', 'virtual' => false],
        ['ip' => '172.23.192.1', 'name' => 'Hyper-V Virtual Ethernet Adapter', 'virtual' => true],
    ]);
    eq(ApiInfo::addresses([]), []);
});

test('เชื่อมตู้: เซิร์ฟเวอร์ PHP ที่เปิดเฉพาะเครื่องนี้ = ตู้เครื่องอื่นต่อไม่ได้', function () {
    eq(ApiInfo::lanOpen('cli-server', '0.0.0.0'), true);
    eq(ApiInfo::lanOpen('cli-server', '10.91.114.179'), true);
    eq(ApiInfo::lanOpen('cli-server', 'localhost'), false);
    eq(ApiInfo::lanOpen('cli-server', '127.0.0.1'), false);
    eq(ApiInfo::lanOpen('cli-server', '[::1]'), false);
    eq(ApiInfo::lanOpen('apache2handler', 'localhost'), null, 'Apache: SERVER_NAME ไม่บอกว่าเปิดรับที่ไหน');
});

test('เชื่อมตู้: เส้น API มาจาก openapi-v1.json ครบทุกเส้น และตรงกับ route จริง', function () {
    $e = ApiInfo::endpoints();
    $have = array_map(function ($x) { return $x['method'] . ' ' . preg_replace('/\{\w+\}/', '#', $x['path']); }, $e);
    $src = file_get_contents(dirname(__DIR__) . '/api/routes/v1.php');
    preg_match_all("/route\('(GET|POST|PUT|DELETE)', '(v1\/[^']+)'/", $src, $m, PREG_SET_ORDER);
    $want = array_map(function ($x) { return $x[1] . ' /' . str_replace(['(\d+)', '\.'], ['#', '.'], $x[2]); }, $m);
    sort($have);
    sort($want);
    eq($have, $want);
    foreach ($e as $x) {
        ok($x['summary'] !== '', $x['path'] . ' ไม่มีคำอธิบาย');
        eq($x['key'], $x['path'] !== '/v1/openapi.json', $x['path']);
    }
});

test('เชื่อมตู้: ข้อมูลที่ส่งหน้าจอไม่มี key หรือ hash', function () {
    $j = json_encode(ApiInfo::info());
    ok(strpos($j, 'sha256') === false && !preg_match('/[0-9a-f]{64}/i', $j), 'มี hash ของ key หลุดออกไป');
});
