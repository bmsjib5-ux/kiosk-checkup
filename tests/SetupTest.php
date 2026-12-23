<?php
// ตั้งค่าครั้งแรกจากหน้าเว็บ: เฉพาะเครื่องเซิร์ฟเวอร์ + เฉพาะตอนยังไม่มีตาราง/บัญชี

/** ปิดบัญชีเจ้าหน้าที่ทั้งหมดชั่วคราว (จำ id ไว้เปิดคืน) และตั้ง REMOTE_ADDR ระหว่าง $fn */
function withNoStaff(string $ip, callable $fn)
{
    $ids = array_map('intval', array_column(Db::all('SELECT staff_id FROM checkup_staff WHERE active = 1'), 'staff_id'));
    $oldIp = $_SERVER['REMOTE_ADDR'] ?? null;
    $_SERVER['REMOTE_ADDR'] = $ip;
    Db::exec('UPDATE checkup_staff SET active = 0');
    try {
        return $fn();
    } finally {
        Db::exec("DELETE FROM checkup_staff WHERE username = 'setupfirst'");
        foreach ($ids as $id) {
            Db::exec('UPDATE checkup_staff SET active = 1 WHERE staff_id = ?', [$id]);
        }
        if ($oldIp === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $oldIp;
        }
    }
}

test('ตั้งค่าครั้งแรก: มีบัญชีแล้ว = ปิด · เครื่องอื่น/ผ่าน proxy = ไม่ใช่เครื่องเซิร์ฟเวอร์', function () {
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $st = Setup::status();
    eq([$st['needed'], $st['step'], $st['local'], $st['db']], [false, null, true, getenv('CHECKUP_DB_NAME')]);
    throwsCode(function () { Setup::createTables(); }, 'SETUP_CLOSED');
    unset($_SERVER['REMOTE_ADDR']);
    eq(Setup::isLocal(['REMOTE_ADDR' => '::1']), true);
    eq(Setup::isLocal(['REMOTE_ADDR' => '10.91.114.5']), false);
    eq(Setup::isLocal(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '10.91.114.5']), false, 'ผ่าน proxy บนเครื่องเดียวกันไม่นับ');
    eq(Setup::isLocal([]), false);
});

test('ตั้งค่าครั้งแรก: ยังไม่มีบัญชี + เครื่องอื่น = SETUP_LOCAL_ONLY ไม่สร้างอะไร', function () {
    withNoStaff('10.91.114.5', function () {
        $st = Setup::status();
        eq([$st['needed'], $st['step'], $st['local']], [true, 'STAFF', false]);
        $s = [];
        throwsCode(function () use (&$s) { Setup::createStaff(['username' => 'setupfirst', 'password' => 'abcdefgh', 'password_confirm' => 'abcdefgh'], $s); }, 'SETUP_LOCAL_ONLY');
        throwsCode(function () { Setup::createTables(); }, 'SETUP_LOCAL_ONLY');
        eq(Db::one("SELECT staff_id FROM checkup_staff WHERE username = 'setupfirst'"), null);
        eq(isset($s['staff']), false);
    });
});

test('ตั้งค่าครั้งแรก: เครื่องเซิร์ฟเวอร์สร้างตาราง (ซ้ำได้) + บัญชีแรกแล้วล็อกอินให้ จากนั้นปิด', function () {
    withNoStaff('127.0.0.1', function () {
        $r = Setup::createTables();
        eq([$r['result']['created_tables'], $r['status']['step']], [[], 'STAFF'], 'ตารางมีครบแล้ว ไม่สร้างซ้ำ');
        $s = [];
        $e = throwsCode(function () use (&$s) { Setup::createStaff(['username' => 'a b', 'password' => 'short', 'password_confirm' => 'short'], $s); }, 'VALIDATION');
        eq(array_keys($e->extra['fields']), ['username', 'password']);
        throwsCode(function () use (&$s) { Setup::createStaff(['username' => 'setupfirst', 'password' => 'abcdefgh', 'password_confirm' => 'abcdefgX'], $s); }, 'VALIDATION');
        $u = Setup::createStaff(['username' => 'setupfirst', 'display_name' => 'ผู้ดูแล', 'password' => 'abcdefgh', 'password_confirm' => 'abcdefgh'], $s);
        eq([$u['username'], $u['display_name'], $u['source'], Auth::user($s)['username']], ['setupfirst', 'ผู้ดูแล', 'password', 'setupfirst']);
        $s2 = [];
        eq(Auth::login('setupfirst', 'abcdefgh', $s2)['username'], 'setupfirst', 'ล็อกอินด้วยรหัสที่ตั้งได้');
        eq(Setup::status()['needed'], false);
        throwsCode(function () use (&$s2) { Setup::createStaff(['username' => 'second', 'password' => 'abcdefgh', 'password_confirm' => 'abcdefgh'], $s2); }, 'SETUP_CLOSED');
        throwsCode(function () { Setup::createTables(); }, 'SETUP_CLOSED');
    });
});

test('ตั้งค่าครั้งแรก: ฐานที่ยังไม่มีตาราง checkup_ = step TABLES และสร้างบัญชีไม่ได้จนกว่าจะสร้างตาราง', function () {
    // ชี้ Db ไปฐานระบบของ MySQL (ไม่มีตาราง checkup_) ชั่วคราว ไม่เรียก createTables ในฐานนั้น
    $ref = new ReflectionProperty(Db::class, 'pdo');
    $ref->setAccessible(true);
    $orig = $ref->getValue();
    if (Db::isPg()) {
        return; // ชุด PG ไม่มีฐานที่ไม่มีตารางให้ยืม
    }
    $ref->setValue(null, Db::connect(array_merge(App::config()['db'], ['name' => 'mysql'])));
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    try {
        $st = Setup::status();
        eq([$st['needed'], $st['step']], [true, 'TABLES']);
        $s = [];
        throwsCode(function () use (&$s) { Setup::createStaff(['username' => 'setupfirst', 'password' => 'abcdefgh', 'password_confirm' => 'abcdefgh'], $s); }, 'SETUP_TABLES_FIRST');
    } finally {
        $ref->setValue(null, $orig);
        unset($_SERVER['REMOTE_ADDR']);
    }
});

/** ใช้โฟลเดอร์ชั่วคราวแทน api/keys ระหว่าง $fn แล้วคืนค่าฐานเดิม */
function withSetupDir(callable $fn)
{
    $dir = sys_get_temp_dir() . '/checkup_setup_' . bin2hex(random_bytes(4));
    mkdir($dir);
    DbSettings::$dir = $dir;
    App::reset();
    Db::reset();
    try {
        return $fn($dir);
    } finally {
        DbSettings::$dir = null;
        foreach (glob($dir . '/*') as $f) {
            unlink($f);
        }
        rmdir($dir);
        App::reset();
        Db::reset();
        unset($_SERVER['REMOTE_ADDR']);
    }
}

test('ตั้งค่าฐานจากหน้าตั้งค่าครั้งแรก: ต่อไม่ได้ = ขั้น DB · บันทึกเมื่อต่อได้เท่านั้น เข้ารหัส user/pass · ตั้งเสร็จแล้วปิดถาวร', function () {
    $good = App::config()['db'];
    withSetupDir(function ($dir) use ($good) {
        // ค่าฐานที่ต่อไม่ได้ (เหมือนลงเครื่องใหม่แล้วกรอกชื่อฐานผิด)
        file_put_contents($dir . '/checkup_db.json', json_encode(['driver' => $good['driver'] ?? 'mysql', 'host' => $good['host'], 'port' => $good['port'], 'name' => 'checkup_no_such_db_x', 'user' => $good['user'], 'pass' => $good['pass']]));
        file_put_contents($dir . '/checkup_db.key', base64_encode(random_bytes(32)));
        App::reset();
        Db::reset();
        eq([App::config()['db']['name'], App::config()['db']['source']], ['checkup_no_such_db_x', 'screen'], 'ไฟล์ทับค่า db ของ config.php');

        $_SERVER['REMOTE_ADDR'] = '10.91.114.5';
        $st = Setup::status();
        eq([$st['needed'], $st['step'], $st['local']], [true, 'DB', false]);
        throwsCode(function () use ($good) { Setup::saveDb($good); }, 'SETUP_LOCAL_ONLY');
        throwsCode(function () { Setup::dbForm(); }, 'SETUP_LOCAL_ONLY');

        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        throwsCode(function () { Setup::createTables(); }, 'DB_CONNECT');
        $f = Setup::dbForm();
        eq([$f['name'], $f['source'], isset($f['pass'])], ['checkup_no_such_db_x', 'screen', false], 'ฟอร์มไม่มีรหัสผ่าน');
        $before = file_get_contents($dir . '/checkup_db.json');
        $e = throwsCode(function () use ($good) { Setup::saveDb(['name' => 'checkup_no_such_db_y'] + $good + ['driver' => 'mysql']); }, 'DB_NOT_FOUND');
        eq(strpos($e->getMessage(), 'ยังไม่บันทึก') !== false, true);
        eq(file_get_contents($dir . '/checkup_db.json'), $before, 'ต่อไม่ได้ = ไม่บันทึก');
        throwsCode(function () use ($good) { Setup::saveDb(['host' => 'other-host', 'pass' => ''] + $good + ['driver' => 'mysql']); }, 'VALIDATION');

        // ค่าที่ถูก (รหัสว่าง = ใช้รหัสเดิม เครื่องเดิม)
        $in = ['driver' => $good['driver'] ?? 'mysql', 'host' => $good['host'], 'port' => (string)$good['port'], 'name' => $good['name'], 'user' => $good['user'], 'pass' => ''];
        $st = Setup::saveDb($in);
        eq([$st['error'], $st['needed'], $st['db'], $st['source']], [null, false, $good['name'], 'screen'], 'ต่อได้ + มีบัญชีแล้ว = เสร็จ');
        $saved = json_decode(file_get_contents($dir . '/checkup_db.json'), true);
        eq([strncmp($saved['user'], 'enc:v1:', 7), strncmp($saved['pass'], 'enc:v1:', 7)], [0, 0], 'user/pass เข้ารหัส');
        eq(strpos(json_encode($saved), (string)$good['user']), false);
        eq(is_file($dir . '/setup_done'), true);

        // ตั้งเสร็จแล้ว ฐานล่มทีหลัง = ไม่เปิดหน้าตั้งค่าให้เปลี่ยนฐาน
        file_put_contents($dir . '/checkup_db.json', json_encode(['driver' => $good['driver'] ?? 'mysql', 'host' => $good['host'], 'port' => $good['port'], 'name' => 'checkup_no_such_db_x', 'user' => $good['user'], 'pass' => $good['pass']]));
        App::reset();
        Db::reset();
        $st = Setup::status();
        eq([$st['needed'], $st['step'], $st['error'] !== null], [false, null, true]);
        throwsCode(function () use ($in) { Setup::saveDb($in); }, 'DB_CONNECT');
    });
});

test('ตั้งค่าฐานจากหน้าจอ: ไฟล์คีย์หาย = แจ้งให้ลบไฟล์แล้วตั้งใหม่ · ชุดทดสอบไม่อ่านไฟล์ใน api/keys', function () {
    eq(DbSettings::dir(), '', 'CHECKUP_DB_NAME = ไม่ใช้ไฟล์');
    withSetupDir(function ($dir) {
        file_put_contents($dir . '/checkup_db.json', json_encode(['driver' => 'mysql', 'host' => 'h', 'port' => 3306, 'name' => 'x', 'user' => 'enc:v1:AAAA', 'pass' => 'enc:v1:AAAA']));
        throwsCode(function () { DbSettings::apply([]); }, 'DB_SETTINGS');
    });
});

test('เปลี่ยนฐานระบบตู้จากแท็บการเชื่อมต่อ: ทดสอบก่อน · ฐานว่างต้องยืนยัน · รหัสว่างใช้ได้เฉพาะเครื่องเดิม · ล้างกลับ config', function () {
    $good = App::config()['db'];
    $in = ['driver' => $good['driver'] ?? 'mysql', 'host' => $good['host'], 'port' => (string)$good['port'], 'name' => $good['name'], 'user' => $good['user'], 'pass' => (string)$good['pass']];
    throwsCode(function () use ($in) { DbSettings::probe($in); }, 'DB_SETTINGS_OFF');
    withSetupDir(function ($dir) use ($good, $in) {
        $file = $dir . '/checkup_db.json';
        $p = DbSettings::probe($in);
        eq([$p['connected'], $p['state'], $p['error']], [true, 'READY', null]);
        $p = DbSettings::probe(['name' => 'checkup_no_such_db_z'] + $in);
        eq([$p['connected'], $p['state'], strpos($p['error'], 'checkup_no_such_db_z') !== false, strpos($p['error'], 'config.php')], [false, null, true, false]);
        throwsCode(function () use ($in) { DbSettings::probe(['host' => 'other-host', 'pass' => ''] + $in); }, 'VALIDATION');
        eq(is_file($file), false, 'ทดสอบ = ไม่บันทึก');

        // ฐานที่ไม่มีตาราง checkup_ (ฐานระบบของเซิร์ฟเวอร์) ต้องยืนยันก่อน
        $empty = ['name' => Db::isPg() ? 'postgres' : 'mysql'] + $in;
        eq(DbSettings::probe($empty)['state'], 'NO_TABLES');
        throwsCode(function () use ($empty) { DbSettings::change($empty, 'admin'); }, 'DB_NOT_READY');
        eq(is_file($file), false, 'ไม่ยืนยัน = ไม่บันทึก');

        eq(DbSettings::change($in, 'admin'), 'READY');
        $f = DbSettings::form();
        eq([$f['source'], $f['name'], $f['updated_by'], isset($f['pass'])], ['screen', $good['name'], 'admin', false]);
        eq(DbSettings::change(['allow_empty' => true] + $empty, 'admin'), 'NO_TABLES');
        eq(App::config()['db']['name'], $empty['name']);

        throwsCode(function () use ($good) { DbSettings::clear('admin', false, ['name' => 'checkup_no_such_db_z'] + $good); }, 'DB_NOT_FOUND');
        eq(is_file($file), true, 'ฐานใน config.php ต่อไม่ได้ = ไม่ล้าง');
        eq(DbSettings::clear('admin', false, $good), 'READY');
        eq([is_file($file), DbSettings::clear('admin', false, $good)], [false, null]);
    });
});

test('ยืนยันรหัสผ่าน: staff_id ตรงแต่ชื่อไม่ตรง (เปลี่ยนฐานแล้ว) = ไม่ผ่าน', function () {
    $r = Db::one('SELECT staff_id, username FROM checkup_staff WHERE active = 1');
    throwsCode(function () use ($r) { Auth::confirmPassword(['staff_id' => $r['staff_id'], 'username' => $r['username'] . 'x', 'source' => 'password'], 'x'); }, 'BAD_PASSWORD');
});
