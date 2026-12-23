<?php
// ทดสอบการแก้ minor จาก review รอบสุดท้าย (ฐาน checkup_test)

function secondConnection(): PDO
{
    return Db::connect(App::config()['db']);
}

test('minor 1: HN เดียวกันจองพร้อมกัน -> คนที่สองรอ lock แล้วได้ BUSY ไม่จองซ้ำ', function () {
    resetTestSlot(5);
    Db::exec("DELETE FROM checkup_booking WHERE hn = 'T00009'");
    $other = secondConnection();
    $lockSql = Db::isPg() ? 'SELECT pg_try_advisory_lock(hashtext(?))' : 'SELECT GET_LOCK(?, 0)';
    $st = $other->prepare($lockSql);
    $st->execute([Booking::lockName('T00009')]);
    $old = Booking::$lockTimeout;
    Booking::$lockTimeout = 1;
    try {
        throwsCode(function () { Booking::book('T00009', 'UC', anItem(), T_DATE, T_PERIOD); }, 'BUSY');
    } finally {
        Booking::$lockTimeout = $old;
        $other->prepare(Db::isPg() ? 'SELECT pg_advisory_unlock(hashtext(?))' : 'SELECT RELEASE_LOCK(?)')->execute([Booking::lockName('T00009')]);
    }
    eq((int)Db::one("SELECT COUNT(*) AS n FROM checkup_booking WHERE hn = 'T00009'")['n'], 0);
    Booking::book('T00009', 'UC', anItem(), T_DATE, T_PERIOD); // ปล่อย lock แล้วจองได้
    eq((int)Db::one("SELECT COUNT(*) AS n FROM checkup_booking WHERE hn = 'T00009'")['n'], 1);
    if (Db::isPg()) {
        $other2 = secondConnection();
        $st = $other2->prepare('SELECT pg_try_advisory_lock(hashtext(?)) AS f');
        $st->execute([Booking::lockName('T00009')]);
        eq($st->fetchColumn(), true, 'ต้องคืน lock หลังจอง');
        $other2 = null;
    } else {
        $free = Db::one('SELECT IS_FREE_LOCK(?) AS f', [Booking::lockName('T00009')]);
        eq((int)$free['f'], 1, 'ต้องคืน lock หลังจอง');
    }
});

test('minor 3: ตารางใน 001 ระบุ DEFAULT CHARSET=utf8 ทุกตาราง (ฐาน HOSxP เป็น tis620)', function () {
    $sql = file_get_contents(__DIR__ . '/../database/001_checkup_tables.sql');
    preg_match_all('/CREATE TABLE[^;]+;/s', $sql, $m);
    ok(count($m[0]) >= 2);
    foreach ($m[0] as $t) {
        ok(strpos($t, 'DEFAULT CHARSET=utf8') !== false, 'ขาด DEFAULT CHARSET=utf8: ' . strtok($t, '('));
    }
});

test('minor 4: รายงานเคลมใช้จำนวนคิวรีคงที่ ไม่ขึ้นกับจำนวนแถว', function () {
    Db::$queries = 0;
    $rows = Claims::check('2025-01-01', '2026-12-31');
    ok(count($rows) >= 5, 'ข้อมูลทดสอบควรมีหลายแถว');
    // อ่าน checkup_rule_lab แยกจากฐาน HOSxP (ทาง BMS Session JOIN ข้ามฐานไม่ได้) จึงเพิ่มมา 1-2 คิวรี แต่ยังคงที่
    ok(Db::$queries <= 11, /* 8 + ค่าตั้ง/ผลตรวจ/ทะเบียนคลินิกของการเช็กประวัติ (LabHistory) */ 'ใช้ ' . Db::$queries . ' คิวรี');
});

test('minor 5: ค่าที่ไม่ใช่ข้อความ -> BAD_REQUEST / VALIDATION ไม่ใช่ PHP warning', function () {
    throwsCode(function () { App::str(['cid' => ['x']], 'cid'); }, 'BAD_REQUEST');
    eq(App::str([], 'cid'), '');
    eq(App::str(['n' => 5], 'n'), '5');
    throwsCode(function () {
        Rules::save(['package_id' => 1, 'package_name' => ['x'], 'item_code' => 'FBS', 'item_name' => 'x', 'right_group' => 'UC',
            'age_min' => 1, 'interval_month' => 12, 'effective_from' => '2027-01-01'], 'tester');
    }, 'VALIDATION');
});

test('minor 6: บันทึกกฎพร้อม lab ในคำขอเดียว lab ผิด = ไม่บันทึกอะไรเลย / บันทึกผู้แก้ lab', function () {
    $before = (int)Db::one('SELECT COUNT(*) AS n FROM checkup_rule')['n'];
    $in = ['package_id' => 9, 'package_name' => 'PKG09 ทดสอบ', 'item_code' => 'TST_LAB', 'item_name' => 'ทดสอบ', 'right_group' => 'UC',
        'age_min' => 1, 'interval_month' => 12, 'claim_code' => 'T1', 'effective_from' => '2027-01-01', 'lab_codes' => [999999]];
    throwsCode(function () use ($in) { Rules::save($in, 'tester'); }, 'VALIDATION');
    eq((int)Db::one('SELECT COUNT(*) AS n FROM checkup_rule')['n'], $before, 'lab ผิดต้องไม่สร้างกฎ');
    $in['lab_codes'] = [101];
    $id = Rules::save($in, 'tester');
    $m = Db::one("SELECT lab_items_code, updated_by FROM checkup_rule_lab WHERE item_code = 'TST_LAB'");
    eq((int)$m['lab_items_code'], 101);
    eq($m['updated_by'], 'tester');
    Db::exec("DELETE FROM checkup_rule_lab WHERE item_code = 'TST_LAB'");
    Db::exec('DELETE FROM checkup_rule WHERE rule_id = ?', [$id]);
});
