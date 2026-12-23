<?php
// ตรวจโครงสร้างตาราง (แท็บการเชื่อมต่อ) และปุ่มสร้าง/อัปเดตตาราง checkup_

test('โครงสร้าง: ฐานทดสอบมีตาราง checkup_ และตาราง HOSxP ที่ระบบอ่านครบ', function () {
    $r = Schema::check();
    eq($r['checkup']['ok'], true, 'checkup_ ครบ');
    ok(count($r['checkup']['tables']) >= 16, 'จำนวนตาราง checkup_');
    eq($r['hosxp']['ok'], true, 'HOSxP จำลองครบ ' . json_encode(array_filter($r['hosxp']['tables'], function ($t) { return $t['status'] !== 'ok'; })));
    ok(count($r['hosxp']['tables']) >= 15, 'จำนวนตาราง HOSxP');
});

test('โครงสร้าง: ไฟล์ migration ทุกไฟล์แตะเฉพาะตาราง checkup_', function () {
    foreach (array_merge(App::MYSQL_MIGRATIONS, ['pg/001_checkup_pg.sql', 'pg/002_defaults_pg.sql']) as $f) {
        Schema::assertCheckupOnly(file_get_contents(__DIR__ . '/../database/' . $f), $f);
    }
    $threw = false;
    try {
        Schema::assertCheckupOnly("CREATE TABLE IF NOT EXISTS checkup_x (a INT);\nALTER TABLE oapp ADD COLUMN x INT;", 'x.sql');
    } catch (ApiError $e) {
        $threw = $e->errCode === 'SCHEMA_UNSAFE';
    }
    ok($threw, 'ต้องปฏิเสธไฟล์ที่แก้ตาราง HOSxP');
});

test('โครงสร้าง: ตารางหาย/คอลัมน์หาย -> ตรวจเจอ แล้วปุ่มอัปเดตสร้างคืนได้ ข้อมูลเดิมอยู่ครบ', function () {
    $db = (string)Db::one(Db::isPg() ? 'SELECT current_database() AS d' : 'SELECT DATABASE() AS d')['d'];
    if (!App::isCheckupTestDbName($db)) {
        throw new Exception("ทดสอบนี้ลบตาราง ใช้ได้เฉพาะฐานทดสอบ (ต่ออยู่กับ $db)");
    }
    $rules = (int)Db::one('SELECT COUNT(*) n FROM checkup_rule')['n'];
    Db::exec('DROP TABLE checkup_api_log');
    Db::exec('ALTER TABLE checkup_rule DROP COLUMN source_note');
    Db::exec('ALTER TABLE checkup_rule DROP COLUMN updated_by'); // มีใน CREATE TABLE ของ 001 เท่านั้น migration ไม่เติมให้
    $r = Schema::check()['checkup'];
    eq($r['ok'], false);
    $by = array_column($r['tables'], null, 'table');
    eq($by['checkup_api_log']['status'], 'missing');
    eq($by['checkup_rule']['status'], 'columns');
    $miss = $by['checkup_rule']['missing'];
    sort($miss);
    eq($miss, ['source_note', 'updated_by']);

    $u = Schema::upgrade();
    eq($u['errors'], []);
    eq($u['created_tables'], ['checkup_api_log']);
    $added = $u['added_columns'];
    sort($added);
    eq($added, ['checkup_rule.source_note', 'checkup_rule.updated_by'], 'รายงานทั้งคอลัมน์ที่ migration เติมและที่เพิ่มจากนิยามในไฟล์');
    eq($u['check']['checkup']['ok'], true);
    eq((int)Db::one('SELECT COUNT(*) n FROM checkup_rule')['n'], $rules, 'ข้อมูลกฎเดิมต้องอยู่ครบ');
    eq(Schema::upgrade()['added_columns'], [], 'รันซ้ำไม่มีอะไรเปลี่ยน');
});
