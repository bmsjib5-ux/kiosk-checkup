<?php
// ฉบับ PostgreSQL (database/pg/) ต้องมีตารางและคอลัมน์ครบเท่าฉบับ MySQL (database/0xx) · ไม่ต้องต่อฐาน PG

/** ตาราง => [คอลัมน์ => true] จาก CREATE TABLE และ ALTER TABLE ... ADD COLUMN */
function schemaColumns(array $files): array
{
    $out = [];
    foreach ($files as $f) {
        $sql = preg_replace('/--[^\n]*/', '', file_get_contents($f));
        preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+) \((.*?)\)\s*(?:ENGINE[^;]*)?;/s', $sql, $m, PREG_SET_ORDER);
        foreach ($m as [, $table, $body]) {
            foreach (preg_split('/\n/', $body) as $line) {
                $line = trim($line);
                if (preg_match('/^(\w+)\s+[A-Z]/', $line, $c) && !preg_match('/^(KEY|PRIMARY|UNIQUE|CHECK|CONSTRAINT)\b/', $line)) {
                    $out[$table][$c[1]] = true;
                }
            }
        }
        preg_match_all('/ALTER TABLE (\w+) ADD COLUMN IF NOT EXISTS (\w+)/', $sql, $m, PREG_SET_ORDER);
        foreach ($m as [, $table, $col]) {
            $out[$table][$col] = true;
        }
    }
    ksort($out);
    foreach ($out as &$cols) {
        ksort($cols);
    }
    return $out;
}

test('PG: ตารางและคอลัมน์ใน database/pg ตรงกับฉบับ MySQL', function () {
    $dir = __DIR__ . '/../database/';
    $my = schemaColumns(array_map(function ($f) use ($dir) { return $dir . $f; }, App::MYSQL_MIGRATIONS));
    $pg = schemaColumns([$dir . 'pg/001_checkup_pg.sql']);
    eq(array_keys($pg), array_keys($my), 'ชื่อตาราง');
    foreach ($my as $table => $cols) {
        eq(array_keys($pg[$table]), array_keys($cols), "คอลัมน์ของ $table");
    }
    ok(count($my) >= 16, 'อ่านตารางได้น้อยผิดปกติ');
});

test('PG: ทุกตาราง checkup_ ที่โค้ดใช้มีในสคริปต์ PG', function () {
    $pg = schemaColumns([__DIR__ . '/../database/pg/001_checkup_pg.sql']);
    $code = '';
    foreach (array_merge(glob(__DIR__ . '/../api/lib/*.php'), glob(__DIR__ . '/../api/routes/*.php')) as $f) {
        $code .= file_get_contents($f);
    }
    preg_match_all('/\b(?:FROM|JOIN|INTO|UPDATE)\s+(checkup_\w+)/i', $code, $m);
    foreach (array_unique($m[1]) as $t) {
        ok(isset($pg[$t]), "สคริปต์ PG ไม่มีตาราง $t");
    }
});

test('PG: ไฟล์ SQL มีเฉพาะ ASCII และอักษรไทย (ฐาน HOSxP แบบ WIN874)', function () {
    foreach (glob(__DIR__ . '/../database/pg/0*.sql') as $f) {
        foreach (explode("\n", file_get_contents($f)) as $i => $line) {
            ok(!preg_match('/[^\x00-\x7F\x{0E00}-\x{0E7F}]/u', $line), basename($f) . ' บรรทัด ' . ($i + 1) . ': ' . trim($line));
        }
    }
});

test('PG: ค่าตั้งต้นตรงกับฉบับ MySQL (checkup_setting / checkup_right_map)', function () {
    $keys = function (string $sql, string $table) {
        preg_match('/INSERT (?:IGNORE )?INTO ' . $table . ' .*?VALUES(.*?)(?:ON CONFLICT[^;]*)?;/s', $sql, $m);
        preg_match_all("/\\(\\s*'([^']*)'/", $m[1] ?? '', $k);
        return $k[1];
    };
    $my = file_get_contents(__DIR__ . '/../database/003_checkup_support.sql');
    $pg = file_get_contents(__DIR__ . '/../database/pg/002_defaults_pg.sql');
    foreach (['checkup_setting', 'checkup_right_map'] as $t) {
        $a = $keys($my, $t);
        ok(count($a) > 0, "อ่านค่าตั้งต้น $t ไม่ได้");
        eq($keys($pg, $t), $a, "ค่าตั้งต้น $t");
    }
});

test('PG: รหัสบริการ สปสช. พื้นฐานตรงกับฉบับ MySQL (database/017)', function () {
    $rows = function (string $file) {
        preg_match_all("/^  \\('.*'.*\\)/m", preg_replace('/^.*?(?=INSERT (?:IGNORE )?INTO checkup_nhso_service )/s', '', str_replace("\r", '', file_get_contents($file))), $m);
        return $m[0];
    };
    $my = array_merge($rows(__DIR__ . '/../database/017_nhso_service_group.sql'), $rows(__DIR__ . '/../database/019_nhso_class_seed.sql'));
    eq(count($my), 391, '017: 135 รหัส + 152 แถวกลุ่ม · 019: 6 รหัส + 6 กลุ่มสิทธิ์ + 92 คู่');
    eq($rows(__DIR__ . '/../database/pg/002_defaults_pg.sql'), $my);
});

test('PG: tools/pg_sql.php --apply ปฏิเสธฐาน HOSxP (เช่น hosxp4_test) โดยไม่ต่อฐาน', function () {
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../tools/pg_sql.php')
        . ' --apply --db hosxp4_test --out ' . escapeshellarg(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'checkup_pg_refuse.sql') . ' 2>&1', $out, $code);
    eq($code, 1, 'exit code');
    ok(strpos(implode("\n", $out), 'ใช้ได้เฉพาะฐานทดสอบของ CheckUP') !== false, implode("\n", $out));
});
