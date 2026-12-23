<?php
// ตั้งค่าฐาน HOSxP ตรงจากหน้าจอ (แท็บการเชื่อมต่อ): เก็บแยกใน api/keys/hosxp_direct.json ทับค่าใน config.php
// ชุดทดสอบเขียนไฟล์ลงโฟลเดอร์ชั่วคราว ไม่แตะ api/keys จริง

/** โฟลเดอร์ชั่วคราวสำหรับไฟล์ค่าตั้ง + คีย์ แล้วคืนค่าเดิมเมื่อจบ */
function withDirectFile(callable $fn): void
{
    $dir = sys_get_temp_dir() . '/ckdirect_' . bin2hex(random_bytes(4));
    mkdir($dir);
    DirectSettings::$file = $dir . '/hosxp_direct.json';
    HosxpDirect::reset();
    try {
        $fn($dir);
    } finally {
        DirectSettings::$file = null;
        HosxpDirect::reset();
        foreach (glob($dir . '/*') as $f) {
            unlink($f);
        }
        rmdir($dir);
    }
}

/** ค่าที่เจ้าหน้าที่กรอก = ฐานทดสอบเดียวกับที่ชุดทดสอบใช้ */
function directForm(array $o = []): array
{
    $c = App::config()['hosxp_direct'];
    return array_merge(['driver' => $c['driver'] ?? 'mysql', 'host' => $c['host'], 'port' => (string)($c['port'] ?? ''),
        'name' => $c['name'], 'user' => (string)$c['user'], 'pass' => (string)($c['pass'] ?? '')], $o);
}

test('ค่าจากหน้าจอ: ไม่มีไฟล์ = ใช้ config.php', function () {
    withDirectFile(function () {
        eq(DirectSettings::override(), null);
        eq(HosxpDirect::info()['source'], 'config');
        eq(HosxpDirect::config()['name'], getenv('CHECKUP_DB_NAME'));
    });
    eq(DirectSettings::path(), '', 'ชุดทดสอบไม่อ่านไฟล์ค่าตั้งจริง');
});

test('ค่าจากหน้าจอ: บันทึกแล้วใช้แทน config.php · user/pass เข้ารหัส · write list มาจาก config เท่านั้น', function () {
    withDirectFile(function ($dir) {
        $before = HosxpDirect::config()['write_test_databases'];
        $r = DirectSettings::save(directForm([
            'write_test_databases' => ['hos'], 'key_file' => '/etc/passwd']), 'admin');
        eq($r['connected'], true, $r['error'] ?? '');
        eq($r['source'], 'screen');
        $raw = file_get_contents($dir . '/hosxp_direct.json');
        $j = json_decode($raw, true);
        ok(strpos($j['user'], 'enc:v1:') === 0, 'user ต้องเข้ารหัส');
        ok(strpos($j['pass'], 'enc:v1:') === 0, 'pass ต้องเข้ารหัส');
        ok(!isset($j['write_test_databases']), 'ห้ามเก็บ write list ในไฟล์จากหน้าจอ');
        eq($j['updated_by'], 'admin');
        ok(is_file($dir . '/hosxp_direct.key'), 'สร้างคีย์อัตโนมัติ');
        eq(HosxpDirect::config()['write_test_databases'], $before, 'write list ยังมาจาก config.php');
        eq(HosxpDirect::config()['key_file'], $dir . '/hosxp_direct.key');
        eq(HosxpDirect::secret(HosxpDirect::config()['user']), directForm()['user']);
        eq(HosxpDirect::info()['database'], getenv('CHECKUP_DB_NAME'));
    });
});

test('ค่าจากหน้าจอ: ไม่ส่งรหัสผ่านกลับเบราว์เซอร์ · เว้นรหัสว่าง = ใช้รหัสเดิม', function () {
    withDirectFile(function () {
        $f = DirectSettings::form();
        ok(!array_key_exists('pass', $f), 'form ห้ามมี pass');
        eq($f['user'], directForm()['user']);
        eq($f['source'], 'config');
        $r = DirectSettings::save(directForm(['pass' => '']), 'admin');
        eq($r['connected'], true, $r['error'] ?? '');
        eq(HosxpDirect::secret(HosxpDirect::config()['pass']), (string)(App::config()['hosxp_direct']['pass'] ?? ''));
        $f = DirectSettings::form();
        ok(!array_key_exists('pass', $f));
        eq($f['source'], 'screen');
        eq($f['has_pass'], directForm()['pass'] !== '');
    });
});

test('ค่าจากหน้าจอ: ต่อไม่ได้ = ไม่บันทึก · ทดสอบไม่เปลี่ยนการเชื่อมต่อที่ใช้อยู่', function () {
    withDirectFile(function ($dir) {
        $bad = directForm(['host' => '127.0.0.1', 'port' => '1', 'pass' => 'x']);
        $p = DirectSettings::probe($bad);
        eq($p['connected'], false);
        ok(($p['error'] ?? '') !== '');
        eq(HosxpDirect::info()['connected'], true, 'ทดสอบค่าใหม่แล้วการเชื่อมต่อเดิมยังใช้ได้');
        throwsCode(function () use ($bad) { DirectSettings::save($bad, 'admin'); }, 'DIRECT_TEST_FAILED');
        ok(!is_file($dir . '/hosxp_direct.json'), 'ต่อไม่ได้ต้องไม่เขียนไฟล์');
    });
});

test('ค่าจากหน้าจอ: เว้นรหัสผ่านว่างแต่เปลี่ยนเครื่อง = ต้องใส่รหัสใหม่ (ไม่ส่งรหัสเดิมไปเครื่องอื่น)', function () {
    withDirectFile(function () {
        foreach ([['host' => '10.9.9.9'], ['port' => '3307'], ['driver' => 'pgsql']] as $chg) {
            $e = throwsCode(function () use ($chg) { DirectSettings::probe(directForm(array_merge(['pass' => ''], $chg))); }, 'VALIDATION');
            eq(array_keys($e->extra['fields']), ['pass'], json_encode($chg));
        }
    });
});

test('ค่าจากหน้าจอ: ตรวจค่าที่กรอก', function () {
    $e = throwsCode(function () {
        DirectSettings::clean(['driver' => 'oracle', 'host' => 'a b;', 'port' => '70000', 'name' => "x'--", 'user' => '', 'pass' => '']);
    }, 'VALIDATION');
    eq(array_keys($e->extra['fields']), ['driver', 'host', 'port', 'name', 'user']);
    $c = DirectSettings::clean(['driver' => 'pgsql', 'host' => ' 10.0.0.5 ', 'port' => '', 'name' => 'hosxp_pcu', 'user' => 'sa', 'pass' => 'x']);
    eq([$c['driver'], $c['host'], $c['port'], $c['name']], ['pgsql', '10.0.0.5', null, 'hosxp_pcu']);
});

test('ค่าจากหน้าจอ: กลับไปใช้ config.php', function () {
    withDirectFile(function ($dir) {
        DirectSettings::save(directForm(), 'admin');
        eq(DirectSettings::clear('admin'), true);
        ok(!is_file($dir . '/hosxp_direct.json'));
        eq(HosxpDirect::info()['source'], 'config');
        eq(DirectSettings::clear('admin'), false, 'ไม่มีไฟล์ = ไม่มีอะไรให้ลบ');
    });
});

test('ค่าจากหน้าจอ: ต้องใส่รหัสผ่านเจ้าหน้าที่ของตัวเองซ้ำ · บัญชี BMS Session ตั้งไม่ได้', function () {
    $pw = 'pw-' . bin2hex(random_bytes(3));
    Db::exec('DELETE FROM checkup_staff WHERE username = ?', ['dsettest']);
    Db::exec('INSERT INTO checkup_staff (username, password_hash, display_name) VALUES (?, ?, ?)', ['dsettest', password_hash($pw, PASSWORD_DEFAULT), 'ทดสอบ']);
    try {
        $u = ['staff_id' => (int)Db::one('SELECT staff_id FROM checkup_staff WHERE username = ?', ['dsettest'])['staff_id'], 'username' => 'dsettest', 'source' => 'password'];
        Auth::confirmPassword($u, $pw);
        throwsCode(function () use ($u) { Auth::confirmPassword($u, 'wrong'); }, 'BAD_PASSWORD');
        throwsCode(function () { Auth::confirmPassword(['staff_id' => null, 'username' => 'HOSxP:x', 'source' => 'bms'], 'x'); }, 'NEED_PASSWORD_LOGIN');
    } finally {
        Db::exec('DELETE FROM checkup_staff WHERE username = ?', ['dsettest']);
    }
});
