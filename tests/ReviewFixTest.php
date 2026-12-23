<?php
// ทดสอบจากผล review รอบสุดท้าย (ฐาน checkup_test)

test('review I1: สคริปต์ production 001 ไม่ใส่กฎตัวอย่าง (รหัสเคลม [รหัส]) ลง checkup_rule', function () {
    $sql = file_get_contents(__DIR__ . '/../database/001_checkup_tables.sql');
    ok(stripos($sql, 'INSERT INTO checkup_rule') === false, '001 ยังมี INSERT INTO checkup_rule');
    $seed = file_get_contents(__DIR__ . '/../database/dev/901_seed.sql');
    ok(stripos($seed, "'PKG01") !== false, 'กฎตัวอย่างต้องย้ายไปอยู่ใน dev/901_seed.sql');
});

test('review I2: ไม่มี config.php -> CONFIG ไม่ถอยไปใช้ config.example.php', function () {
    throwsCode(function () { App::readConfig(__DIR__ . '/no-such-config.php'); }, 'CONFIG');
    $ex = require __DIR__ . '/../api/config.example.php';
    eq($ex['demo_mode'], false, 'config.example demo_mode');
    eq($ex['demo_today'], null, 'config.example demo_today');
});

test('review I2: demo_mode ใช้ได้เฉพาะฐาน _dev/_test (กันเลขบัตรจริงขึ้นจอตู้)', function () {
    eq(App::demoAllowed(['demo_mode' => true, 'db' => ['name' => 'hosxp']]), false);
    eq(App::demoAllowed(['demo_mode' => true, 'db' => ['name' => 'checkup_dev']]), true);
    eq(App::demoAllowed(['demo_mode' => false, 'db' => ['name' => 'checkup_dev']]), false);
});

function reviewPatient(string $hn, string $cid, ?string $birthday): void
{
    Db::exec('DELETE FROM patient WHERE hn = ?', [$hn]);
    Db::exec("INSERT INTO patient (hn, cid, pname, fname, lname, birthday, sex, pttype, death) VALUES (?, ?, 'นาย', 'ทดสอบ', 'รีวิว', ?, '1', '10', 'N')", [$hn, $cid, $birthday]);
}

test('review I3: ไม่มีวันเกิด -> ตู้ได้ BIRTHDAY_MISSING / รายงานเคลมไม่ล่มทั้งช่วง', function () {
    reviewPatient('R000001', '1100000000890', null);
    $s = [];
    throwsCode(function () use (&$s) { Kiosk::lookup('1100000000890', $s); }, 'BIRTHDAY_MISSING');

    Db::exec("DELETE FROM ovst WHERE vn = 'R690105000001'");
    Db::exec('DELETE FROM lab_head WHERE lab_order_number = 99001');
    Db::exec('DELETE FROM lab_order WHERE lab_order_number = 99001');
    Db::exec("INSERT INTO ovst (vn, hn, vstdate, vsttime, pttype, main_dep) VALUES ('R690105000001', 'R000001', '2027-01-05', '08:00:00', '10', 'CHK')");
    Db::exec("INSERT INTO lab_head (lab_order_number, vn, hn, order_date, report_date, confirm_report, department) VALUES (99001, 'R690105000001', 'R000001', '2027-01-05', '2027-01-05', 'Y', 'OPD')");
    Db::exec("INSERT INTO lab_order (lab_order_number, lab_items_code, lab_order_result, confirm) VALUES (99001, 101, '100', 'Y')");
    $rows = array_values(array_filter(Claims::check('2027-01-01', '2027-01-31'), function ($r) { return $r['hn'] === 'R000001'; }));
    eq(count($rows), 1);
    eq($rows[0]['ok_age'], false);
    eq($rows[0]['pass'], false);

    Db::exec("DELETE FROM ovst WHERE vn = 'R690105000001'");
    Db::exec('DELETE FROM lab_head WHERE lab_order_number = 99001');
    Db::exec('DELETE FROM lab_order WHERE lab_order_number = 99001');
    Db::exec('DELETE FROM patient WHERE hn = ?', ['R000001']);
});

test('review I4: เลขบัตรเดียวมีหลาย HN -> DUPLICATE_HN (ส่งให้เจ้าหน้าที่)', function () {
    reviewPatient('R000002', '1100000000903', '1970-01-01');
    reviewPatient('R000003', '1100000000903', '1970-01-01');
    $s = [];
    throwsCode(function () use (&$s) { Kiosk::lookup('1100000000903', $s); }, 'DUPLICATE_HN');
    eq(isset($s['hn']), false, 'ห้ามเปิด session ให้คนที่มีหลาย HN');
    Db::exec("DELETE FROM patient WHERE hn IN ('R000002', 'R000003')");
});
