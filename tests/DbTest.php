<?php
// ทดสอบการอ่าน HOSxP (ฐานจำลอง checkup_test), สิทธิ์ และรายงานเคลม
// อ้างอิงข้อมูลสมมติใน database/dev/901_seed.sql

function freeCodes(array $r): array { return array_column($r['free'], 'item_code'); }
function claimRow(array $rows, string $hn, string $date, string $item): array
{
    foreach ($rows as $r) {
        if ($r['hn'] === $hn && $r['service_date'] === $date && $r['item_code'] === $item) {
            return $r;
        }
    }
    throw new Exception("ไม่พบแถวเคลม $hn $date $item");
}

test('การเชื่อมต่อเป็น utf8 และภาษาไทยไม่ถูกเข้ารหัสซ้ำ (server BMS บังคับ tis620)', function () {
    if (Db::isPg()) {
        eq(Db::one('SHOW client_encoding')['client_encoding'], 'UTF8');
    } else {
        eq(Db::one('SELECT @@character_set_client c')['c'], 'utf8');
    }
    eq((int)Db::one("SELECT CHAR_LENGTH(fname) n FROM patient WHERE hn = '0012345'")['n'], 5, 'สมชาย = 5 ตัวอักษร');
    ok(json_encode(App::setting('location')) !== false, 'location ต้องเป็น UTF-8 ที่ถูกต้อง');
});

test('ตารางที่ใช้ transaction เป็น InnoDB', function () {
    if (Db::isPg()) {
        return; // PostgreSQL ทุกตารางรองรับ transaction
    }
    foreach (['checkup_booking', 'checkup_rule', 'checkup_rule_lab'] as $t) {
        eq(Db::one('SELECT ENGINE e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])['e'], 'InnoDB', $t);
    }
});

test('หา ผู้ป่วยจากเลขบัตร / ไม่พบคืน null', function () {
    eq(Hosxp::findPatientsByCid('1100000000016')[0]['hn'], '0012345');
    eq(Hosxp::findPatientsByCid('1100000000997'), []);
});

test('ชื่อแบบปิดบัง', function () {
    eq(Patients::maskName('นาย', 'สมชาย', 'ใจดี'), 'นายสมชาย ใจ***');
});

test('สิทธิ์: UCS -> UC, ไม่มีรหัส -> OTHER', function () {
    eq(Rights::forHipdata('UCS')['right_group'], 'UC');
    eq(Rights::forHipdata(null)['right_group'], 'OTHER');
    eq(Rights::forHipdata('UCS')['source'], 'HOSXP');
});

test('ประวัติ lab นับเฉพาะ visit ตรวจสุขภาพ (FBS คลินิกเบาหวานไม่นับ)', function () {
    eq(Hosxp::lastCheckupLabDate('0012345', 'FBS', '2026-12-16'), null);
    eq(Hosxp::lastCheckupLabDate('0012345', 'LIPID', '2026-12-16'), '2026-01-12');
    eq(Hosxp::lastCheckupLabDate('0012345', 'LIPID', '2026-01-12'), null, 'ก่อนวันนั้นเท่านั้น');
});

test('ไม่ได้ตั้งแผนกตรวจสุขภาพ -> CONFIG error', function () {
    Db::exec("UPDATE checkup_setting SET v = '' WHERE k = 'checkup_departments'");
    try {
        throwsCode(function () { Hosxp::checkupDepartments(); }, 'CONFIG');
    } finally {
        Db::exec("UPDATE checkup_setting SET v = 'CHK' WHERE k = 'checkup_departments'");
    }
});

test('ตู้: ผู้ป่วย 1 (UC 52) ฟรี FBS CBC FIT, LIPID ยังไม่ครบรอบ, CR ไม่แสดง', function () {
    $p = Patients::byCid('1100000000016');
    $r = Patients::evaluate($p, '2026-12-16');
    eq(freeCodes($r), ['FBS', 'CBC', 'FIT']);
    eq(array_column($r['notDue'], 'item_code'), ['LIPID']);
});

test('ตู้: ผู้ป่วย 2 (UC 61) ได้ FBS จากกฎ 60+, FIT ยังไม่ครบรอบ', function () {
    $r = Patients::evaluate(Patients::byCid('1100000000024'), '2026-12-16');
    eq(freeCodes($r), ['FBS']);
    eq((int)$r['free'][0]['age_min'], 60);
    eq($r['notDue'][0]['next_date'], '2027-06-10');
});

test('ตู้: ผู้ป่วย 4 (UC 26) ไม่มีรายการฟรี', function () {
    $r = Patients::evaluate(Patients::byCid('1100000000041'), '2026-12-16');
    eq($r['free'], []);
});

test('เคลม: 6 จุดของ visit ตัวอย่าง', function () {
    $rows = Claims::check('2026-10-01', '2026-12-31');
    $fbs = claimRow($rows, '0100001', '2026-11-02', 'FBS');
    ok($fbs['pass'], 'FBS ควรผ่านทุกข้อ');
    eq(claimRow($rows, '0100001', '2026-11-02', 'CBC')['ok_interval'], false);
    eq(claimRow($rows, '0100001', '2026-11-02', 'CBC')['last_claimed'], '2026-02-10');
    eq(claimRow($rows, '0100001', '2026-11-02', 'CR')['ok_claim_code'], false);
    eq(claimRow($rows, '0100001', '2026-11-02', 'LIPID')['ok_result'], false);
    eq(claimRow($rows, '0071122', '2026-10-20', 'FBS')['ok_age'], false);
    eq(claimRow($rows, '0060034', '2026-12-01', 'LIPID')['ok_right'], false);
    foreach ($rows as $r) {
        ok($r['hn'] !== '0080456', 'visit คลินิกเบาหวานต้องไม่อยู่ในรายงาน');
    }
});

test('ตู้และรายงานเคลมตัดสินตรงกัน (ผู้ป่วย 7 ณ 2026-11-02)', function () {
    $p = Patients::byCid('1100000000075');
    $kiosk = Patients::evaluate($p, '2026-11-02');
    $rows = Claims::check('2026-11-02', '2026-11-02');
    foreach (['FBS', 'CBC'] as $item) {
        $inKioskFree = in_array($item, freeCodes($kiosk), true);
        $row = claimRow($rows, '0100001', '2026-11-02', $item);
        $claimOk = $row['ok_age'] && $row['ok_sex'] && $row['ok_right'] && $row['ok_interval'] && $row['ok_claim_code'];
        eq($inKioskFree, $claimOk, $item);
    }
});

test('ต่อฐาน checkup_ ไม่ได้ = บอกสาเหตุ (ไม่มีฐาน / รหัสผิด / ติดต่อเครื่องไม่ได้) ไม่บอกเครื่อง/ผู้ใช้', function () {
    $c = App::config()['db'];
    $try = function (array $over) use ($c) {
        $cfg = array_merge($c, $over);
        try {
            Db::connect($cfg);
        } catch (PDOException $e) {
            return Db::connectError($e, $cfg);
        }
        throw new Exception('ควรต่อไม่ได้');
    };
    $e = $try(['name' => 'checkup_no_such_db_x']);
    eq([$e->errCode, $e->status, strpos($e->getMessage(), "'checkup_no_such_db_x'") !== false], ['DB_NOT_FOUND', 503, true]);
    $e = $try(['user' => 'no_such_user_x', 'pass' => 'wrong']);
    eq($e->errCode, 'DB_LOGIN');
    eq(strpos($e->getMessage(), 'no_such_user_x'), false, 'ไม่ใส่ชื่อผู้ใช้ฐาน');
    $e = $try(['host' => '127.0.0.1', 'port' => 9]);
    eq($e->errCode, 'DB_UNREACHABLE');
    eq(strpos($e->getMessage(), '127.0.0.1'), false, 'ไม่ใส่เครื่อง');
    // ข้อความจาก PostgreSQL / driver ไม่มี
    $pg = ['driver' => 'pgsql', 'name' => 'checkup_x'];
    eq(Db::connectError(new PDOException('SQLSTATE[08006] [7] connection to server at "h" failed: FATAL:  database "checkup_x" does not exist'), $pg)->errCode, 'DB_NOT_FOUND');
    eq(Db::connectError(new PDOException('SQLSTATE[08006] [7] FATAL:  password authentication failed for user "u"'), $pg)->errCode, 'DB_LOGIN');
    eq(Db::connectError(new PDOException('SQLSTATE[08006] [7] connection to server at "h", port 5432 failed: Connection refused'), $pg)->errCode, 'DB_UNREACHABLE');
    eq(Db::connectError(new PDOException('could not find driver'), $pg)->errCode, 'DB_DRIVER');
    eq(Db::connectError(new PDOException('SQLSTATE[HY000] [9999] odd'), $c)->errCode, 'DB_CONNECT');
});

test('ตาราง checkup_ ยังไม่ได้สร้าง = DB_NO_TABLES บอกให้รัน init_db · ตารางอื่น/ข้อผิดพลาดอื่น = ไม่รู้จัก', function () {
    try {
        Db::one('SELECT 1 FROM checkup_no_such_table_x');
        throw new Exception('ควร error');
    } catch (PDOException $e) {
        $x = Db::explain($e);
    }
    eq([$x->errCode, $x->status, strpos($x->getMessage(), 'checkup_no_such_table_x') !== false, strpos($x->getMessage(), 'init_db.php') !== false], ['DB_NO_TABLES', 503, true, true]);
    $pg = Db::explain(new PDOException('SQLSTATE[42P01]: Undefined table: 7 ERROR:  relation "checkup_staff" does not exist'));
    eq($pg->errCode, 'DB_NO_TABLES');
    eq(Db::explain(new PDOException('SQLSTATE[42P01]: Undefined table: 7 ERROR:  relation "ovst" does not exist')), null, 'ตาราง HOSxP ไม่ใช่เรื่องของ init_db');
    eq(Db::explain(new RuntimeException("Table 'x.checkup_staff' doesn't exist")), null, 'เฉพาะ PDOException');
});

test('stack trace ใน log ไม่มีค่าอาร์กิวเมนต์ (รหัสผ่านที่พิมพ์ตอนล็อกอิน)', function () {
    $f = function (string $secret) { throw new RuntimeException('x'); };
    try {
        $f('pw-should-not-appear');
    } catch (RuntimeException $e) {
        eq(strpos((string)$e, 'pw-should-not-appear'), false);
    }
});
