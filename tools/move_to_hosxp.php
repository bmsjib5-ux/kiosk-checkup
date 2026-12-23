<?php
// ย้ายตาราง checkup_ พร้อมข้อมูล จากฐานของระบบ (ค่า db ปัจจุบัน) ไปไว้ในฐาน HOSxP (hosxp_direct) ให้เหลือฐานเดียว (ผู้ใช้ขอ 23/12/2569)
//   php tools/move_to_hosxp.php           ซ้อม: ทำจริงใน transaction แล้วย้อนกลับ ไม่มีอะไรเปลี่ยน
//   php tools/move_to_hosxp.php --apply   ย้ายจริง เทียบทุกแถวก่อน commit
//   php tools/move_to_hosxp.php --switch  ให้ระบบใช้ฐาน HOSxP (หลัง --apply) · ย้อนกลับ: ลบ api/keys/checkup_db.json
// ปลายทาง: PostgreSQL ที่อยู่ใน write_test_databases เท่านั้น · ตาราง checkup_ ปลายทางที่มีข้อมูลอยู่แล้ว = หยุด ไม่ทับ · ฐานต้นทางไม่ถูกแก้หรือลบ
// ย้ายเฉพาะตารางของส่วนที่เปิดใช้ (Features) ตารางของส่วนที่ปิดยังอยู่ฐานเดิม
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../api/bootstrap.php';

function fail(string $m): void
{
    fwrite(STDERR, $m . "\n");
    exit(1);
}

$mode = $argv[1] ?? '';
if (!in_array($mode, ['', '--apply', '--switch'], true)) {
    fail('ใช้: php tools/move_to_hosxp.php [--apply|--switch]');
}
$src = App::config()['db'];
$d = HosxpDirect::config();
$dst = ['driver' => $d['driver'] === 'pgsql' ? 'pgsql' : 'mysql', 'host' => $d['host'], 'port' => (int)($d['port'] ?: 5432), 'name' => $d['name'], 'user' => HosxpDirect::secret((string)$d['user']), 'pass' => HosxpDirect::secret((string)$d['pass'])];
if ($dst['driver'] !== 'pgsql') {
    fail('รองรับปลายทาง PostgreSQL เท่านั้น (สร้างตารางใน MySQL ย้อนกลับไม่ได้)');
}
if (!HosxpDirect::writeAllowed(HosxpDirect::currentDatabase())) {
    fail('ฐาน ' . $dst['name'] . ' ไม่อยู่ใน write_test_databases');
}
if (($src['driver'] ?? 'mysql') === 'pgsql' && $src['host'] === $dst['host'] && $src['name'] === $dst['name']) {
    fail('ระบบใช้ฐาน ' . $dst['name'] . ' อยู่แล้ว');
}

if ($mode === '--switch') {
    DbSettings::change($dst, 'tools/move_to_hosxp');
    echo 'ระบบใช้ฐาน ' . Db::one('SELECT current_database() AS d')['d'] . " แล้ว\n";
    exit(0);
}

// คีย์ที่ใช้เรียงและเทียบแถว = คีย์หลักของตารางต้นทาง
$srcPdo = Db::connect($src);
$tables = array_column(Schema::checkupOnly()['tables'], 'table');
$norm = function (array $r): array { return array_map(function ($v) { return $v === null ? null : rtrim((string)$v); }, $r); };
$data = [];
foreach ($tables as $t) {
    $data[$t] = array_map($norm, $srcPdo->query("SELECT * FROM $t")->fetchAll());
}

// ให้ Db/Schema ชี้ปลายทางเฉพาะในโปรเซสนี้
$ref = new ReflectionProperty(App::class, 'config');
$ref->setAccessible(true);
$ref->setValue(null, array_merge(App::config(), ['db' => $dst]));
Db::reset();
$pdo = Db::pdo();
$pdo->beginTransaction();
$pdo->exec("SET LOCAL lock_timeout = '5s'");
try {
    $exists = array_filter($tables, function ($t) { return Db::one('SELECT to_regclass(?) AS r', ['public.' . $t])['r'] !== null; });
    foreach ($exists as $t) {
        $n = (int)Db::one("SELECT COUNT(*) AS n FROM $t")['n'];
        if ($n > 0) {
            throw new RuntimeException("ตาราง $t ใน {$dst['name']} มีข้อมูลอยู่แล้ว $n แถว ไม่ทับ");
        }
    }
    $u = Schema::upgrade();
    if ($u['errors'] || !$u['check']['checkup']['ok']) {
        throw new RuntimeException('สร้างตารางไม่ครบ: ' . implode(' · ', $u['errors']));
    }
    foreach ($tables as $t) {
        $pdo->exec("DELETE FROM $t"); // เฉพาะแถวตั้งต้นที่ migration เพิ่งใส่ (ตรวจแล้วว่าก่อนหน้านี้ว่าง) ใช้ข้อมูลจากฐานเดิมแทนทั้งหมด
        $st = null;
        foreach ($data[$t] as $r) {
            $st = $st ?? $pdo->prepare("INSERT INTO $t (" . implode(', ', array_keys($r)) . ') VALUES (' . implode(', ', array_fill(0, count($r), '?')) . ')');
            $st->execute(array_values($r));
        }
        // เลขรันต่อจากเลขเดิม
        foreach (Db::all("SELECT column_name AS c FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? AND is_identity = 'YES'", [$t]) as $c) {
            $pdo->query("SELECT setval(pg_get_serial_sequence('$t', '{$c['c']}'), COALESCE(MAX({$c['c']}), 0) + 1, false) FROM $t");
        }
        // เทียบทุกแถวทุกคอลัมน์
        $cols = $data[$t] ? implode(', ', array_keys($data[$t][0])) : '*';
        $got = array_map($norm, Db::all("SELECT $cols FROM $t"));
        $key = function (array $r): string { return json_encode(array_map(function ($v) { return is_string($v) && preg_match('/^-?\d+\.\d+$/', $v) ? (string)(float)$v : $v; }, array_values($r)), JSON_UNESCAPED_UNICODE); };
        $a = array_map($key, $data[$t]);
        $b = array_map($key, $got);
        sort($a);
        sort($b);
        if ($a !== $b) {
            $x = array_values(array_diff($a, $b))[0] ?? '';
            throw new RuntimeException("$t ข้อมูลไม่ตรงหลังย้าย" . ($t === 'checkup_staff' ? '' : ': ' . mb_substr($x, 0, 200)));
        }
        printf("%-30s %5d แถว ตรงกัน%s\n", $t, count($b), in_array($t, $exists, true) ? ' (ตารางมีอยู่แล้ว เดิมว่าง)' : '');
    }
    if ($mode === '--apply') {
        $pdo->commit();
        echo "ย้ายเสร็จ: {$src['name']} -> {$dst['name']} · ขั้นต่อไป --switch\n";
    } else {
        $pdo->rollBack();
        echo "ซ้อมผ่าน ย้อนกลับแล้ว ยังไม่มีอะไรเปลี่ยน (ย้ายจริง: --apply)\n";
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fail('หยุด ย้อนกลับแล้ว: ' . $e->getMessage());
}
