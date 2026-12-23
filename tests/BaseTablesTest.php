<?php
// เมนูตั้งค่า: สร้างตารางพื้นฐานพร้อมข้อมูลตัวเลือกการจับคู่ (BaseTables)

function baseRow(array $st, string $t): array { return array_column($st['tables'], null, 'table')[$t]; }

test('ตั้งค่า: แถวตั้งต้นอ่านจากไฟล์ได้ครบ และ MySQL ตรงกับ PostgreSQL', function () {
    $n = array_map('count', BaseTables::seeds());
    ksort($n);
    eq($n, ['checkup_nhso_class' => 6, 'checkup_nhso_service' => 141, 'checkup_nhso_service_class' => 92, 'checkup_nhso_service_group' => 152, 'checkup_right_map' => 5, 'checkup_setting' => 6]);
    $rows = function (array $files) {
        $out = [];
        foreach ($files as $f) {
            preg_match_all('/^INSERT (?:IGNORE )?INTO (checkup_nhso_\w+) \([^)]*\) VALUES\n(.*?)(?:;$|\nON CONFLICT)/ms', str_replace("\r", '', file_get_contents(__DIR__ . '/../database/' . $f)), $m, PREG_SET_ORDER);
            foreach ($m as $x) {
                $out[$x[1]] = array_merge($out[$x[1]] ?? [], array_map(function ($l) { return rtrim(trim($l), ','); }, explode("\n", $x[2])));
            }
        }
        return $out;
    };
    eq($rows(['pg/002_defaults_pg.sql']), $rows(['017_nhso_service_group.sql', '019_nhso_class_seed.sql']), 'ข้อมูลตัวเลือกสองฉบับ');
});

test('ตั้งค่า: ฐานที่ยังไม่มีตารางตัวเลือก สร้างครบพร้อมข้อมูล · แถวที่แก้ไว้ไม่ทับ · รันซ้ำไม่เปลี่ยน', function () {
    $opt = ['checkup_nhso_service', 'checkup_nhso_service_group', 'checkup_nhso_class', 'checkup_nhso_service_class', 'checkup_nhso_service_map'];
    foreach ($opt as $t) {
        Db::exec("ALTER TABLE $t RENAME TO zz_$t");
    }
    $name = Db::one("SELECT right_name FROM checkup_right_map WHERE hipdata_code = 'SSS'")['right_name'];
    try {
        Db::exec("UPDATE checkup_right_map SET right_name = 'แก้เอง' WHERE hipdata_code = 'SSS'");
        $st = BaseTables::status();
        eq([$st['ok'], baseRow($st, 'checkup_nhso_service')['status'], baseRow($st, 'checkup_nhso_service')['rows'], baseRow($st, 'checkup_nhso_service')['seed_missing']], [false, 'missing', null, 141]);
        $r = BaseTables::create();
        eq($r['errors'], []);
        sort($opt);
        $made = $r['created_tables'];
        sort($made);
        eq($made, $opt);
        eq($r['status']['ok'], true);
        eq(baseRow($r['status'], 'checkup_nhso_service_class')['rows'], 92);
        eq(baseRow($r['status'], 'checkup_nhso_service_map')['rows'], 0, 'การจับคู่ของแต่ละ รพ. ไม่ใส่ให้');
        eq(Db::one("SELECT right_name FROM checkup_right_map WHERE hipdata_code = 'SSS'")['right_name'], 'แก้เอง');
        eq(array_column(NhsoServices::classes(), 'count', 'class_id'), ['AB' => 6, 'AC' => 8, 'GNP' => 20, 'MDA' => 7, 'RDA' => 46, 'SSS' => 5]);
        Db::exec("DELETE FROM checkup_nhso_class WHERE class_id = 'AC'");
        $st = BaseTables::status();
        eq([$st['ok'], baseRow($st, 'checkup_nhso_class')['seed_missing']], [false, 1], 'ตารางครบแต่ตัวเลือกขาดต้องบอก');
        eq(BaseTables::create()['added_rows'], [['table' => 'checkup_nhso_class', 'label' => 'กลุ่มสิทธิ์ สปสช. (AB, AC, SSS ...)', 'rows' => 1]]);
        $again = BaseTables::create();
        eq([$again['created_tables'], $again['added_columns'], $again['added_rows']], [[], [], []]);
    } finally {
        Db::exec('UPDATE checkup_right_map SET right_name = ? WHERE hipdata_code = ?', [$name, 'SSS']);
        foreach ($opt as $t) {
            Db::exec("DROP TABLE IF EXISTS $t");
            Db::exec("ALTER TABLE zz_$t RENAME TO $t");
        }
    }
});
