<?php
// โหมดตั้งค่าอย่างเดียว (Features): ปิด API ตู้และส่วนนัด/visit/เคลม เหลือการตั้งค่า + Slot นัด โดยไม่ใช้ตารางของส่วนที่ปิด

/** รัน $fn ในโหมดตั้งค่าอย่างเดียว โดยย้ายตารางของส่วนที่ปิดออกจริง แล้วคืนที่เดิม */
function settingsOnlyRun(callable $fn): void
{
    $ref = new ReflectionProperty(App::class, 'config');
    $ref->setAccessible(true);
    $old = App::config();
    $moved = [];
    try {
        foreach (Features::OFF_TABLES as $t) {
            Db::exec("ALTER TABLE $t RENAME TO zz_$t");
            $moved[] = $t;
        }
        $ref->setValue(null, array_merge($old, ['settings_only' => true]));
        $fn();
    } finally {
        $ref->setValue(null, $old);
        foreach ($moved as $t) {
            Db::exec("DROP TABLE IF EXISTS $t"); // ถ้าโค้ดสร้างขึ้นมาผิด เทสต์ฟ้องแล้วต้องคืนของเดิมได้
            Db::exec("ALTER TABLE zz_$t RENAME TO $t");
        }
    }
}

test('ตั้งค่าอย่างเดียว: เส้น API ตู้/นัด/เคลม/log ปิด · เส้นตั้งค่าและ Slot นัดเปิด', function () {
    foreach (['kiosk/config', 'kiosk/lookup', 'kiosk/book', 'v1/health', 'v1/openapi.json', 'v1/patients/lookup', 'v1/appointments', 'v1/appointments/12', 'v1/bookings/5/hosxp',
        'staff/dashboard', 'staff/pre-visits', 'staff/pre-visits/open-visits/run', 'staff/bookings', 'staff/bookings/3/cancel', 'staff/claims', 'staff/claims.csv',
        'staff/api-log', 'staff/api-log/clients', 'staff/nhso-phr/log', 'staff/nhso-phr/log/3', 'staff/direct/visit-writes/4/delete',
        'staff/slots/2027-03-15/close', 'staff/slots/2027-03-15/08:00-08:59'] as $p) {
        ok(Features::closedPath($p), "$p ต้องปิด");
    }
    foreach (['staff/me', 'staff/login', 'staff/setup', 'staff/packages', 'staff/direct/packages/3/items', 'staff/direct/config', 'staff/db/config', 'staff/rules', 'staff/rules/preview',
        'staff/pkg-rules/2', 'staff/nhso-services', 'staff/nhso-classes', 'staff/nhso-phr', 'staff/nhso-phr/check', 'staff/labs', 'staff/history-check', 'staff/connection', 'staff/schema/upgrade', 'staff/base-tables',
        'staff/slots', 'staff/slots/generate', 'staff/slots/kiosk', 'staff/slots/prefix', 'staff/slots/schedules/7/queues', 'staff/slots/clinics/160/app-qs'] as $p) {
        ok(!Features::closedPath($p), "$p ต้องเปิด");
    }
});

test('ตั้งค่าอย่างเดียว: ไฟล์สร้างตารางเหลือ 13 ตาราง ทั้ง MySQL และ PostgreSQL', function () {
    foreach ([App::MYSQL_MIGRATIONS, ['pg/001_checkup_pg.sql', 'pg/002_defaults_pg.sql']] as $files) {
        $names = [];
        foreach ($files as $f) {
            $sql = preg_replace('/--[^\n]*/', '', Features::activeSql(file_get_contents(__DIR__ . '/../database/' . $f)));
            foreach (Features::OFF_TABLES as $t) {
                ok(!preg_match('/\b' . $t . '\b/', $sql), "$f ยังแตะ $t");
            }
            preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+)/', $sql, $m);
            $names = array_merge($names, $m[1]);
        }
        eq(count($names), 13, implode(',', $names));
    }
});

test('ตั้งค่าอย่างเดียว: ไม่มีตารางของส่วนที่ปิด ตรวจโครงสร้างผ่าน อัปเดตไม่สร้างคืน และ Slot นัดทำงานครบ', function () {
    qsReset(T_DATE);
    settingsOnlyRun(function () {
        throwsCode(function () { Features::guard('v1/slots'); }, 'FEATURE_CLOSED');
        Features::guard('staff/slots');
        eq(Features::closedTabs(), ['dash', 'pre', 'claims', 'apilog', 'conn']);
        $r = Schema::check()['checkup'];
        eq([$r['ok'], count($r['tables'])], [true, 13]);
        $u = Schema::upgrade();
        eq([$u['errors'], $u['created_tables']], [[], []]);
        foreach (Features::OFF_TABLES as $t) {
            throws_missing($t);
        }
        // เปิดตาราง → อ่าน → เพิ่ม → ลด → ลบ
        eq(qsMake(T_DATE, 1, [2 => 3])['queues'], 3);
        $day = function () { return array_values(array_filter(Slots::month(substr(T_DATE, 0, 7)), function ($s) { return $s['date'] === T_DATE; })); };
        $s = $day()[0];
        eq([$s['capacity'], $s['left'], $s['closed'], $s['pending'], $s['ours']], [3, 3, false, 0, true]);
        eq(HosxpSlots::addQueues($s['schedule_id'], 2, 2, 'test')['added'], 2);
        eq(HosxpSlots::removeQueues($s['schedule_id'], 2, 1, 'test')['removed'], 1);
        eq($day()[0]['capacity'], 4);
        HosxpSlots::deleteSchedule($s['schedule_id'], 'test');
        eq($day(), []);
        // ตั้งค่า Package ยังอ่านได้
        ok(count(Rules::all()) > 0);
        ok(is_array(NhsoServices::all()));
        // ทดสอบ Package กับ สปสช. ใช้ได้โดยไม่มีตาราง log
        phrSeedMap();
        $r = withPhr('phrLogTransport', function () {
            return NhsoPhr::checkLogged(['q' => '0012345', 'prog_id' => 3, 'date' => '2026-12-21'], 'somying', '10.0.0.5', '2026-12-21');
        });
        eq([$r['summary']['OK'], count($r['calls'])], [3, 5]);
    });
    eq(Features::closedTabs(), [], 'เปิดทุกส่วน = ไม่ซ่อนแท็บ');
    eq(Schema::check()['checkup']['ok'], true, 'คืนตารางครบหลังทดสอบ');
});

function throws_missing(string $table): void
{
    try {
        Db::one("SELECT 1 FROM $table WHERE 1 = 0");
    } catch (PDOException $e) {
        return;
    }
    throw new Exception("$table ต้องไม่ถูกสร้าง");
}
