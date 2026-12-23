<?php
// ชุดทดสอบแบบไม่พึ่ง PHPUnit: php tests/run.php [ชื่อไฟล์ทดสอบ]
// ทดสอบที่ใช้ฐานข้อมูลจะใช้ฐาน checkup_test (สร้างด้วย php tools/setup_db.php checkup_test)

// ทดสอบกับ PostgreSQL: CHECKUP_DB_DRIVER=pgsql php tests/run.php (ฐาน checkup_pg_test สร้างด้วย tools/setup_db.php --pg)
// CHECKUP_TEST_DB=ชื่อฐาน ใช้ฐานทดสอบอื่นได้ (ต้องเป็นชื่อ checkup..._test เพราะเทสต์ลบ/แก้ตาราง)
$testDb = getenv('CHECKUP_TEST_DB') ?: (getenv('CHECKUP_DB_DRIVER') === 'pgsql' ? 'checkup_pg_test' : 'checkup_test');
if (!preg_match('/^checkup(_[a-z0-9]+)*_test$/', $testDb)) {
    fwrite(STDERR, "CHECKUP_TEST_DB ต้องเป็นชื่อ checkup..._test (ได้รับ '$testDb')\n");
    exit(1);
}
putenv('CHECKUP_DB_NAME=' . $testDb);
require __DIR__ . '/../api/bootstrap.php';

// ชุดทดสอบไม่เรียก สปสช. (config.php เครื่องพัฒนาอาจเปิดโหมดจำลองไว้) · NhsoCheckTest เปิดเองผ่าน withNhso()
(function () {
    $ref = new ReflectionProperty(App::class, 'config');
    $ref->setAccessible(true);
    $cfg = App::config();
    $cfg['nhso_check'] = ['enabled' => false];
    $cfg['settings_only'] = false; // ทดสอบทุกส่วน · โหมดตั้งค่าอย่างเดียวอยู่ใน SettingsOnlyTest
    $ref->setValue(null, $cfg);
})();

$GLOBALS['__tests'] = [];
$GLOBALS['__fail'] = 0;

function test(string $name, callable $fn): void
{
    $GLOBALS['__tests'][] = [$name, $fn];
}

function eq($actual, $expected, string $msg = ''): void
{
    if ($actual !== $expected) {
        throw new Exception(($msg ? "$msg: " : '') . 'ได้ ' . var_export($actual, true) . ' แต่ควรได้ ' . var_export($expected, true));
    }
}

function ok($cond, string $msg = 'เงื่อนไขไม่เป็นจริง'): void
{
    if (!$cond) {
        throw new Exception($msg);
    }
}

function throwsCode(callable $fn, string $code): ApiError
{
    try {
        $fn();
    } catch (ApiError $e) {
        eq($e->errCode, $code, 'รหัสข้อผิดพลาด');
        return $e;
    }
    throw new Exception("ควร throw $code");
}

require __DIR__ . '/slot_helpers.php'; // ตารางคิว HOSxP จำลอง (Slot นัด) ใช้หลายไฟล์

$only = $argv[1] ?? null;
foreach (glob(__DIR__ . '/*Test.php') as $file) {
    if ($only && stripos(basename($file), $only) === false) {
        continue;
    }
    require $file;
}

$pass = 0;
foreach ($GLOBALS['__tests'] as [$name, $fn]) {
    try {
        $fn();
        $pass++;
        echo "  ok   $name\n";
    } catch (Throwable $e) {
        $GLOBALS['__fail']++;
        echo "  FAIL $name\n       " . $e->getMessage() . "\n";
    }
}
$total = count($GLOBALS['__tests']);
echo "\n$pass/$total ผ่าน\n";
exit($GLOBALS['__fail'] ? 1 : 0);
