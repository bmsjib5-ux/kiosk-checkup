<?php
// สร้างฐานทดสอบใหม่ทั้งหมด (ลบฐานเดิมทิ้ง): php tools/setup_db.php checkup_dev
//   PostgreSQL: php tools/setup_db.php checkup_pg_test --pg
//   (host/port/user จาก CHECKUP_DB_HOST / _PORT / _USER ค่าตั้งต้น 127.0.0.1:5432 postgres
//    รหัสผ่านจาก PGPASSWORD หรือ pgpass.conf)
// ใช้ได้เฉพาะฐานที่ชื่อขึ้นต้น checkup และลงท้าย _dev หรือ _test
// (ลงท้าย _test อย่างเดียวไม่พอ: ฐาน HOSxP ทดสอบ เช่น hosxp4_test ก็ลงท้าย _test)

$args = array_slice($argv, 1);
$pgMode = in_array('--pg', $args, true) || getenv('CHECKUP_DB_DRIVER') === 'pgsql';
$args = array_values(array_diff($args, ['--pg']));
if ($pgMode) {
    putenv('CHECKUP_DB_DRIVER=pgsql');
}
require __DIR__ . '/../api/bootstrap.php';

$name = $args[0] ?? '';
if (!App::isCheckupTestDbName($name)) {
    fwrite(STDERR, "ปฏิเสธ: ชื่อฐานต้องขึ้นต้น checkup และลงท้าย _dev หรือ _test (ได้รับ '$name')\n");
    exit(1);
}

// ฐานทดสอบใช้ค่า db ใน config.php เสมอ ไม่ใช้ค่าจากหน้าจอ/move_to_hosxp (api/keys/checkup_db.json อาจชี้ฐาน HOSxP)
putenv('CHECKUP_DB_NAME=' . $name); App::reset();
$c = App::config()['db'];
$dir = __DIR__ . '/../database/';
$devFiles = ['dev/900_hosxp_mock.sql', 'dev/901_seed.sql'];

if ($pgMode) {
    $admin = Db::connect(array_merge($c, ['driver' => 'pgsql', 'name' => 'postgres']));
    $admin->exec("DROP DATABASE IF EXISTS \"$name\"");
    $admin->exec("CREATE DATABASE \"$name\" ENCODING 'UTF8' TEMPLATE template0");
    $admin = null;
    $root = Db::connect(array_merge($c, ['driver' => 'pgsql', 'name' => $name]));
    foreach (['pg/001_checkup_pg.sql', 'pg/002_defaults_pg.sql'] as $file) {
        $root->exec(file_get_contents($dir . $file));
        echo "รัน $file\n";
    }
    foreach ($devFiles as $file) {
        $root->exec(devSqlToPg(file_get_contents($dir . $file)));
        echo "รัน $file (แปลงเป็น PostgreSQL)\n";
    }
} else {
    $root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8', $c['host'], $c['port']), $c['user'], $c['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $root->exec('SET NAMES utf8'); // server BMS ข้าม charset handshake
    $root->exec("DROP DATABASE IF EXISTS `$name`");
    $root->exec("CREATE DATABASE `$name` CHARACTER SET utf8 COLLATE utf8_general_ci");
    $root->exec("USE `$name`");

    foreach (array_merge(App::MYSQL_MIGRATIONS, $devFiles) as $file) {
        $sql = file_get_contents($dir . $file);
        // ตัดบรรทัด comment ออกก่อน (บางบรรทัดมี ; อยู่ใน comment)
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        foreach (preg_split('/;\s*(\r?\n|$)/', $sql) as $stmt) {
            $stmt = trim($stmt);
            if ($stmt !== '') {
                $root->exec($stmt);
            }
        }
        echo "รัน $file\n";
    }
}

/** แปลงสคริปต์ทดสอบใน database/dev (ตาราง HOSxP จำลอง + ข้อมูลสมมติ) จาก MySQL เป็น PostgreSQL ใช้กับไฟล์ dev เท่านั้น */
function devSqlToPg(string $sql): string
{
    $sql = preg_replace('/--[^\n]*/', '', $sql); // ไฟล์ dev ไม่มี -- ในข้อความ ตัด comment ท้ายบรรทัดได้
    $sql = preg_replace('/^\s*(UNIQUE\s+)?KEY\s+\w+\s*\([^)]*\),?[ \t]*$/mi', '', $sql);
    $sql = preg_replace('/,(\s*\n)+\)/', "\n)", $sql);
    $sql = preg_replace('/\)\s*(ENGINE=\w+\s*)?DEFAULT CHARSET=\w+\s*;/i', ');', $sql);
    $sql = preg_replace('/\bDATETIME\b/i', 'TIMESTAMP(0)', $sql);
    return preg_replace('/\bTINYINT(\(\d+\))?/i', 'SMALLINT', $sql);
}

// ---------- บัญชีเจ้าหน้าที่ทดสอบ ----------
$staff = App::config()['dev_staff'];
$st = $root->prepare('INSERT INTO checkup_staff (username, password_hash, display_name) VALUES (?, ?, ?)');
$st->execute([$staff['username'], password_hash($staff['password'], PASSWORD_DEFAULT), $staff['display_name']]);

// ---------- Slot นัด = ตารางคิว HOSxP จำลอง: จ.–ศ. ตั้งแต่พรุ่งนี้ ถึงสิ้นเดือนสุดท้ายที่ตู้เลือกได้ ----------
// ช่วง 08/09/10 น. ช่วงละ 10 คิว (Online 3 · นัดหมาย 5 · Walkin 2) ใต้ doctor_code ตาม hosxp_slot ของ config
$qs = HosxpSlots::settings();
$template = [1 => ['08:00:00', 3599], 2 => ['09:00:00', 3599], 3 => ['10:00:00', 3599]];
$types = [3 => 3, 2 => 5, 1 => 2]; // เรียงตาม queue_priority_id
$today = new DateTimeImmutable(App::today());
$start = $today->modify('+1 day');
$end = $today->modify('first day of this month')->modify('+' . App::config()['booking_months'] . ' months')->modify('-1 day');
$holidays = $root->query('SELECT holiday_date FROM holiday')->fetchAll(PDO::FETCH_COLUMN);
$root->exec("INSERT INTO opd_qs_limit_type (opd_qs_limit_type_id, opd_qs_limit_type_name) VALUES (1, 'ผู้ป่วยนัด Online 3 / ผู้ป่วยนัดหมาย 5 / ผู้ป่วย Walkin 2 = 10')");
foreach ($types as $t => $n) {
    $root->exec("INSERT INTO opd_qs_limit (opd_qs_limit_id, opd_qs_limit_type_id, opd_queue_slot_type_id, limit_qty) VALUES ($t, 1, $t, $n)");
}
$insSched = $root->prepare('INSERT INTO opd_queue_schedule (opd_queue_schedule_id, schedule_date, doctor_code, opd_queue_slot_id, opd_qs_limit_type_id, opd_qs_schedule_tmpl_type_id, slot_count, confirm_count, available_count, clinic_code) VALUES (?, ?, ?, ?, 1, ?, 10, 0, 10, ?)');
$insQ = $root->prepare("INSERT INTO opd_qs_slot (opd_qs_slot_id, schedule_date, opd_queue_schedule_id, doctor_code, queue_slot_number, queue_slot_number_int, start_time, finish_time, time_second, slot_busy, slot_register, call_status, opd_queue_slot_type_id, opd_qs_schedule_tmpl_type_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 359, 'N', 'N', 'N', ?, ?)");
$insSum = $root->prepare('INSERT INTO opd_qs_slot_summary (opd_qs_slot_summary_id, schedule_date, doctor_code, interval_summary_text, total_limit, day_name, opd_qs_schedule_tmpl_type_id) VALUES (?, ?, ?, ?, 30, ?, ?)');
$sid = $qid = $sumId = 0;
$dowTh = ['อาทิตย์', 'จันทร์', 'อังคาร', 'พุธ', 'พฤหัสบดี', 'ศุกร์', 'เสาร์'];
for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
    $dow = (int)$d->format('N');
    $iso = $d->format('Y-m-d');
    if ($dow >= 6 || in_array($iso, $holidays, true)) {
        continue;
    }
    $no = 0;
    foreach ($template as $gid => [$t0, $span]) {
        $insSched->execute([++$sid, $iso, $qs['doctor_code'], $gid, $qs['tmpl_type'], $qs['clinic']]);
        $base = strtotime('2000-01-01 ' . $t0) + 1;
        $i = 0;
        foreach ($types as $t => $n) {
            for ($k = 0; $k < $n; $k++, $i++) {
                $no++;
                $insQ->execute([++$qid, $iso, $sid, $qs['doctor_code'], 'CK' . str_pad((string)$no, 3, '0', STR_PAD_LEFT), $no,
                    date('H:i:s', $base + $i * 359), date('H:i:s', $base + $i * 359 + 358), $t, $qs['tmpl_type']]);
            }
        }
    }
    $insSum->execute([++$sumId, $iso, $qs['doctor_code'], '08:00 - 08:59, 09:00 - 09:59, 10:00 - 10:59', $dowTh[(int)$d->format('w')], $qs['tmpl_type']]);
}

// รายการในใบนัดตัวอย่างมี Package ของกฎ เหมือนใบนัดที่จองผ่านตู้/REST (ตั้งแต่ v1.4.0)
$pkgOf = function (int $ruleId) use ($root): array {
    $st = $root->prepare('SELECT package_id, package_name FROM checkup_rule WHERE rule_id = ?');
    $st->execute([$ruleId]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['package_id' => null, 'package_name' => null];
    return ['package_id' => $r['package_id'] === null ? null : (int)$r['package_id'], 'package_name' => $r['package_name']];
};

// ผู้ป่วยสมมติคนที่ 6 มีนัดอยู่แล้ว (สาธิตการ์ด "คุณมีนัดอยู่แล้ว") จองคิวแรกของวันที่ 3
$q = $root->query("SELECT q.opd_qs_slot_id, q.schedule_date FROM opd_qs_slot q WHERE q.opd_queue_schedule_id = 7 ORDER BY q.queue_slot_number_int LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($q) {
    $items = json_encode([['rule_id' => 6, 'item_code' => 'FBS', 'item_name' => 'ระดับน้ำตาลในเลือด (FBS)'] + $pkgOf(6) + ['free' => true, 'need_fasting' => 1, 'prep_note' => 'งดน้ำงดอาหาร 8 ชั่วโมง']], JSON_UNESCAPED_UNICODE);
    $root->prepare("INSERT INTO checkup_booking (hn, slot_date, slot_period, right_group, items, status, qs_slot_id, qs_db) VALUES ('0090789', ?, '08:00-08:59', 'SSS', ?, 'BOOKED', ?, ?)")
        ->execute([$q['schedule_date'], $items, $q['opd_qs_slot_id'], $name]);
    $bid = (int)$root->query('SELECT MAX(booking_id) FROM checkup_booking')->fetchColumn();
    $root->prepare("UPDATE opd_qs_slot SET slot_register = 'Y', ref_key = ? WHERE opd_qs_slot_id = ?")->execute(['CKBK:' . $bid, $q['opd_qs_slot_id']]);
}

// PG: แถวตัวอย่างใส่ id เอง ต้องเลื่อนตัวนับ IDENTITY ให้เลยค่าสูงสุด ไม่งั้นแถวใหม่ชนคีย์
if ($pgMode) {
    $ids = $root->query("SELECT table_name, column_name FROM information_schema.columns
                          WHERE table_schema = current_schema() AND is_identity = 'YES'")->fetchAll(PDO::FETCH_NUM);
    foreach ($ids as [$t, $col]) {
        $root->query("SELECT setval(pg_get_serial_sequence('$t', '$col'), COALESCE(MAX($col), 0) + 1, false) FROM $t");
    }
}

$n = $root->query('SELECT COUNT(*) FROM opd_queue_schedule')->fetchColumn();
$b = $root->query('SELECT COUNT(*) FROM checkup_booking')->fetchColumn();
echo "สร้างฐาน $name เสร็จ: ตารางคิว HOSxP จำลอง $n ช่วง (doctor_code {$qs['doctor_code']}), ใบนัดตัวอย่าง $b รายการ\n";
