<?php
// สร้างไฟล์ SQL สำหรับฐาน PostgreSQL (ตาราง checkup_ + ค่าตั้งต้น) จาก database/pg/
//
//   php tools/pg_sql.php
//       เขียน database/pg/checkup_pg_setup.sql (ตาราง + ค่าตั้งต้น) ให้ผู้ดูแลฐานรันด้วย psql:
//       psql -h <host> -U <user> -d <ฐาน HOSxP> -f database/pg/checkup_pg_setup.sql
//
//   php tools/pg_sql.php --admin admin [--name "ผู้ดูแลระบบ"]
//       เพิ่มบัญชีผู้ดูแลคนแรก ถามรหัสผ่าน (หรืออ่านจากตัวแปร CHECKUP_ADMIN_PASSWORD) ใส่เป็น hash
//       ถ้ามีชื่อผู้ใช้นี้แล้วจะไม่เขียนทับ · ไฟล์ที่ได้มี hash รหัสผ่าน อย่าส่งต่อหรือเก็บใน repo
//
//   php tools/pg_sql.php --apply --db checkup_pg_test [--create] [--host 127.0.0.1] [--port 5432] [--user postgres]
//       รันกับฐานทันที ใช้ได้เฉพาะฐานทดสอบชื่อ checkup_..._dev / checkup_..._test (ฐาน HOSxP ให้ส่งไฟล์ให้ผู้ดูแลฐานรัน)
//       รหัสผ่านฐานอ่านจาก PGPASSWORD หรือ pgpass.conf ตามปกติของ PostgreSQL (ไม่รับทาง command line)
//
//   --full  รวมตารางของส่วนที่ปิดอยู่ด้วย (ตู้ นัด visit เคลม log) ใช้เมื่อตั้ง settings_only = false
//
//   --out <ไฟล์>  เขียนไฟล์ที่อื่นแทน database/pg/checkup_pg_setup.sql

date_default_timezone_set('Asia/Bangkok');
$root = dirname(__DIR__);
require $root . '/api/lib/Features.php';
$opt = ['out' => $root . '/database/pg/checkup_pg_setup.sql', 'host' => '127.0.0.1', 'port' => '5432', 'user' => 'postgres',
        'name' => 'ผู้ดูแลระบบ', 'admin' => null, 'db' => null, 'apply' => false, 'create' => false, 'full' => false];
for ($i = 1; $i < count($argv); $i++) {
    $a = $argv[$i];
    if (!preg_match('/^--([a-z]+)$/', $a, $m) || !array_key_exists($m[1], $opt)) {
        fail("ไม่รู้จักตัวเลือก $a (ดูวิธีใช้ที่หัวไฟล์ tools/pg_sql.php)");
    }
    if (is_bool($opt[$m[1]])) {
        $opt[$m[1]] = true;
    } else {
        if (!isset($argv[$i + 1])) {
            fail("$a ต้องมีค่า");
        }
        $opt[$m[1]] = $argv[++$i];
    }
}

function fail(string $msg): void
{
    fwrite(STDERR, "ผิดพลาด: $msg\n");
    exit(1);
}

function lit(string $s): string
{
    return "'" . str_replace("'", "''", $s) . "'";
}

// ---------- ประกอบ SQL ----------
$parts = [];
$parts[] = "-- CheckUP ตาราง checkup_ สำหรับ PostgreSQL สร้างจาก tools/pg_sql.php เมื่อ " . date('Y-m-d H:i') . "\n"
         . "-- รันซ้ำได้: ตารางและค่าตั้งต้นที่มีอยู่แล้วไม่ถูกเขียนทับ ไม่แตะตารางหลักของ HOSxP\n";
foreach (['001_checkup_pg.sql', '002_defaults_pg.sql'] as $f) {
    $sql = file_get_contents($root . '/database/pg/' . $f);
    if ($sql === false) {
        fail("อ่าน database/pg/$f ไม่ได้");
    }
    $parts[] = "-- ===== database/pg/$f =====\n" . ($opt['full'] ? $sql : Features::activeSql($sql));
}

if ($opt['admin'] !== null) {
    $user = trim($opt['admin']);
    if (!preg_match('/^[A-Za-z0-9_.@-]{1,50}$/', $user)) {
        fail('ชื่อผู้ใช้ใช้ได้เฉพาะ A-Z a-z 0-9 _ . @ - ยาวไม่เกิน 50 ตัว');
    }
    $name = trim($opt['name']);
    if ($name === '' || mb_strlen($name) > 100) {
        fail('--name ต้องไม่ว่างและยาวไม่เกิน 100 ตัว');
    }
    $pass = getenv('CHECKUP_ADMIN_PASSWORD');
    if ($pass === false || $pass === '') {
        fwrite(STDOUT, "รหัสผ่านของ $user (อย่างน้อย 8 ตัว): ");
        $pass = rtrim((string)fgets(STDIN), "\r\n");
    }
    if (strlen($pass) < 8) {
        fail('รหัสผ่านต้องยาวอย่างน้อย 8 ตัว');
    }
    $parts[] = "-- ===== บัญชีผู้ดูแลคนแรก (ไม่เขียนทับถ้ามีชื่อนี้แล้ว) =====\n"
             . 'INSERT INTO checkup_staff (username, password_hash, display_name) VALUES ('
             . lit($user) . ', ' . lit(password_hash($pass, PASSWORD_DEFAULT)) . ', ' . lit($name) . ")\n"
             . "ON CONFLICT (username) DO NOTHING;\n";
}
$all = implode("\n", $parts);

// ฐาน HOSxP บางแห่งเป็น WIN874: อักษรนอก ASCII/ไทย (เช่น จุดกลาง ขีดยาว ลูกศร) ทำให้ทั้งสคริปต์ล้ม
foreach (explode("\n", $all) as $no => $line) {
    if (preg_match('/[^\x00-\x7F\x{0E00}-\x{0E7F}]/u', $line, $bad)) {
        fail(sprintf('บรรทัด %d มีอักษรที่ฐาน WIN874 รับไม่ได้ (U+%04X): %s', $no + 1, mb_ord($bad[0]), trim($line)));
    }
}

if (file_put_contents($opt['out'], $all) === false) {
    fail('เขียนไฟล์ ' . $opt['out'] . ' ไม่ได้');
}
echo 'เขียนไฟล์ ' . $opt['out'] . ($opt['admin'] !== null ? ' (มี hash รหัสผ่าน อย่าส่งต่อ)' : '') . "\n";

// ---------- รันกับฐานทดสอบ ----------
if (!$opt['apply']) {
    exit(0);
}
$db = (string)$opt['db'];
// ต้องขึ้นต้น checkup_ ด้วย: ชื่อลงท้าย _test อย่างเดียวไม่พอ (ฐาน HOSxP ทดสอบ เช่น hosxp4_test ก็ลงท้าย _test)
if (!preg_match('/^checkup(_[a-z0-9]+)*_(dev|test)$/', $db)) {
    fail("--apply ใช้ได้เฉพาะฐานทดสอบของ CheckUP ที่ชื่อ checkup_..._dev หรือ checkup_..._test (ได้รับ '$db') ฐาน HOSxP ให้ส่งไฟล์ให้ผู้ดูแลฐานรันด้วย psql");
}
if (!extension_loaded('pdo_pgsql')) {
    fail('PHP ไม่มี pdo_pgsql');
}
$pdoOpts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$dsn = function (string $name) use ($opt) {
    return sprintf('pgsql:host=%s;port=%d;dbname=%s', $opt['host'], (int)$opt['port'], $name);
};
try {
    if ($opt['create']) {
        $admin = new PDO($dsn('postgres'), $opt['user'], null, $pdoOpts);
        $st = $admin->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
        $st->execute([$db]);
        if (!$st->fetchColumn()) {
            $admin->exec("CREATE DATABASE \"$db\" ENCODING 'UTF8' TEMPLATE template0");
            echo "สร้างฐาน $db\n";
        }
        $admin = null;
    }
    $pdo = new PDO($dsn($db), $opt['user'], null, $pdoOpts);
    $pdo->exec($all); // หลายคำสั่งในครั้งเดียว (รวม function plpgsql) ผ่าน simple query
    $n = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name LIKE 'checkup\\_%'")->fetchColumn();
    echo "รันกับฐาน $db เสร็จ: มีตาราง checkup_ $n ตาราง\n";
} catch (PDOException $e) {
    fail($e->getMessage());
}
