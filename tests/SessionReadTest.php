<?php
// config hosxp_read = 'bms': หน้าเจ้าหน้าที่อ่าน HOSxP ผ่าน BMS Session เท่านั้น เขียนทางฐานตรงเมื่อเป็นฐานเดียวกัน · ทะเบียน

/** /api/sql ปลอมที่รันกับฐานทดสอบจริง (แปลง :p0 กลับเป็น ?) $over = [ส่วนของ SQL => fn($rows) หรือ null = ไม่ให้รัน] */
function sqlOverBms(array $over = []): ArrayObject
{
    return fakeBms(function ($req) use ($over) {
        $sql = $req['body']['sql'];
        $vals = array_column($req['body']['params'] ?? [], 'value');
        foreach ($over as $part => $fn) {
            if (strpos($sql, $part) !== false && $fn === null) {
                return [200, json_encode(['MessageCode' => 409, 'Message' => 'not allowed'])];
            }
        }
        try {
            $rows = Db::all(preg_replace('/:p\d+/', '?', $sql), $vals);
        } catch (PDOException $e) {
            return [200, json_encode(['MessageCode' => 409, 'Message' => 'sql error'])];
        }
        foreach ($over as $part => $fn) {
            if (strpos($sql, $part) !== false) {
                $rows = $fn($rows);
            }
        }
        return [200, json_encode(['MessageCode' => 200, 'data' => $rows])];
    });
}

/** ฐานตรง = ฐานทดสอบนี้ อนุญาตให้เขียน · โหมด session */
function withSessionMode(callable $fn): void
{
    $ref = new ReflectionProperty(App::class, 'config');
    $ref->setAccessible(true);
    $old = $ref->getValue();
    $cfg = App::config();
    $db = $cfg['db'];
    $cfg['hosxp_read'] = 'bms';
    $cfg['hosxp_direct'] = ['driver' => $db['driver'] ?? 'mysql', 'host' => $db['host'], 'port' => $db['port'] ?? null, 'name' => $db['name'],
        'user' => $db['user'], 'pass' => $db['pass'], 'write_test_databases' => [$db['name']], 'key_file' => ''];
    $ref->setValue(null, $cfg);
    HosxpDirect::reset();
    try {
        withBms($fn);
    } finally {
        HosxpDirect::useSession(false);
        $ref->setValue(null, $old);
        HosxpDirect::reset();
    }
}

function sessConn(): array
{
    return bmsConn() + ['db_type' => Db::isPg() ? 'PostgreSQL' : 'MySQL', 'db_name' => 'hosxp_demo'];
}

test('Session: ล็อกอินด้วยรหัสผ่าน = อ่าน/เขียน HOSxP ไม่ได้ ไม่แอบไปอ่านฐานอื่น · ตู้ยังอ่านฐานตรง', function () {
    withSessionMode(function () {
        Hosxp::useSessionOnly(null);
        eq([Hosxp::source(), Hosxp::directForced(), Hosxp::kioskDirect()], ['none', false, true]);
        throwsCode(function () { Hosxp::packages(); }, 'BMS_NEEDED');
        throwsCode(function () { HosxpDirect::readViaSession(); }, 'BMS_NEEDED');
        throwsCode(function () { HosxpDirect::assertSessionMatch(); }, 'BMS_NEEDED');
        eq(HosxpDirect::writeAllowed(App::config()['db']['name']), false);
    });
});

test('Session: ฐานเดียวกัน = Slot อ่านผ่าน session และเขียนได้', function () {
    withSessionMode(function () {
        $log = sqlOverBms();
        Hosxp::useSessionOnly(sessConn());
        eq(Hosxp::source(), 'bms');
        ok(count(Hosxp::packages()) > 0, 'Package');
        HosxpDirect::readViaSession();
        $before = count($log);
        $cat = HosxpSlots::catalog();
        eq([$cat['writable'], $cat['write_note']], [true, null]);
        ok(count($cat['periods']) > 0 && count($cat['clinics']) > 0, 'ช่วงเวลา/คลินิก');
        HosxpSlots::month(date('Y-m'));
        ok(count($log) > $before + 5, 'ต้องอ่านผ่าน /api/sql');
        HosxpDirect::assertSessionMatch();
    });
});

test('Session: คนละเครื่องแต่ชื่อฐานเดียวกัน / คนละชื่อ = เขียนไม่ได้ทุกเส้น', function () {
    $name = App::config()['db']['name'];
    foreach ([['i', 'other-server:3306', 'คนละเครื่อง'], ['d', 'ktb_demo', 'ktb_demo']] as [$col, $val, $say]) {
        withSessionMode(function () use ($name, $col, $val, $say) {
            sqlOverBms([' AS i' => function ($rows) use ($col, $val) { $rows[0][$col] = $val; return $rows; }]);
            Hosxp::useSessionOnly(sessConn());
            eq(HosxpDirect::writeAllowed($name), false);
            ok(strpos((string)HosxpDirect::writeBlock(), $say) !== false, (string)HosxpDirect::writeBlock());
            throwsCode(function () { HosxpDirect::assertSessionMatch(); }, 'SESSION_DB_MISMATCH');
            throwsCode(function () { HosxpDirect::savePackage(['name' => 'x'], 't'); }, 'WRITE_NOT_ALLOWED');
        });
    }
});

test('Session: คนละฐานกับเครื่องนี้ = บันทึกค่าตั้งไม่ได้ทุกโหมด · ฐานเดียวกัน/ฐานสำเนา/ล็อกอินด้วยรหัสผ่าน = ได้', function () {
    foreach (['bms', '', 'direct'] as $mode) {
        withSessionMode(function () use ($mode) {
            $ref = new ReflectionProperty(App::class, 'config');
            $ref->setAccessible(true);
            $ref->setValue(null, array_merge(App::config(), ['hosxp_read' => $mode]));
            $use = function () use ($mode) { $mode === 'bms' ? Hosxp::useSessionOnly(sessConn()) : HosxpDirect::useSession(false); };
            $set = function ($k, $v) { return function ($rows) use ($k, $v) { $rows[0][$k] = $v; return $rows; }; };
            sqlOverBms();
            $use();
            eq(HosxpDirect::foreignSession(sessConn()), null, "$mode ฐานเดียวกัน");
            eq(HosxpDirect::foreignSession(null), null, "$mode ล็อกอินด้วยรหัสผ่าน");
            sqlOverBms([' AS i' => $set('i', 'replica:3306')]);
            $use();
            eq(HosxpDirect::foreignSession(sessConn()), null, "$mode ชื่อฐานและข้อมูลตรงกัน (อ่านจากเครื่องสำเนา)");
            sqlOverBms([' AS i' => $set('i', 'other:3306'), 'FROM ckup_prog_detail' => $set('n', 999999)]);
            $use();
            ok(strpos((string)HosxpDirect::foreignSession(sessConn()), 'คนละฐาน') !== false, "$mode ชื่อเดียวกันแต่คนละข้อมูล");
            sqlOverBms([' AS i' => $set('d', 'ktb_demo')]);
            $use();
            ok(strpos((string)HosxpDirect::foreignSession(sessConn()), 'ktb_demo') !== false, "$mode คนละชื่อ");
            if ($mode !== 'bms') { // ห้ามทิ้งสถานะ session ไว้ให้ส่วนอื่นของคำขอ
                eq(HosxpDirect::writeAllowed(App::config()['db']['name']), true);
            }
            fakeBms(function () { return [401, '{"MessageCode":401}']; });
            $use();
            throwsCode(function () { HosxpDirect::foreignSession(sessConn()); }, 'BMS_SESSION_EXPIRED');
        });
    }
});

test('Session: ต่อฐานของเครื่องนี้ไม่ได้ = ไม่ให้บันทึก · ยังไม่ได้ตั้งฐานตรง = ไม่มีฐานให้เทียบ ใช้ได้ตามเดิม', function () {
    withSessionMode(function () {
        sqlOverBms();
        $ref = new ReflectionProperty(App::class, 'config');
        $ref->setAccessible(true);
        $cfg = App::config();
        foreach ([['name', 'checkup_no_such_test', false], ['host', '', true]] as [$k, $v, $free]) {
            $c = $cfg;
            $c['hosxp_direct'][$k] = $v;
            $ref->setValue(null, $c);
            HosxpDirect::reset();
            Hosxp::useSessionOnly(sessConn());
            eq(HosxpDirect::foreignSession(sessConn()) === null, $free, $k);
        }
    });
});

test('Session: ทุกเส้นที่ไม่ใช่ GET ของเจ้าหน้าที่กันคนละฐาน ยกเว้นเส้นที่อ่านอย่างเดียว', function () {
    $src = file_get_contents(__DIR__ . '/../api/routes/staff.php');
    preg_match_all("/route\\('(POST|PUT|DELETE)', '([^']+)', function[^\\n]*\\{(.*?)\\n\\}\\);/s", $src, $m, PREG_SET_ORDER);
    ok(count($m) > 40, 'จำนวนเส้น');
    $read = [];
    foreach ($m as [, , $path, $body]) {
        if (preg_match('#^staff/(login|login-bms|logout|setup/.*)$#', $path)) {
            continue;
        }
        if (strpos($body, 'staff(true)') !== false) {
            $read[] = $path;
        } else {
            ok(preg_match('/\\b(staff|hosxpWriter)\\(\\)/', $body) === 1, $path);
        }
    }
    sort($read);
    eq($read, ['staff/connection/test-read', 'staff/nhso-phr/check', 'staff/pre-visits/lookup', 'staff/rules/preview']);
});

test('Session: ถามตัวระบุเครื่องไม่ได้ = เทียบชื่อฐานกับเนื้อหาตารางที่จะเขียน', function () {
    withSessionMode(function () {
        sqlOverBms([' AS i' => null]);
        Hosxp::useSessionOnly(sessConn());
        eq(HosxpDirect::writeBlock(), null);
        sqlOverBms([' AS i' => null, 'FROM opd_queue_schedule' => function ($rows) { $rows[0]['n'] = 999999; return $rows; }]);
        Hosxp::useSessionOnly(sessConn());
        throwsCode(function () { HosxpDirect::assertSessionMatch(); }, 'SESSION_DB_MISMATCH');
    });
});

test('เมนูตั้งค่า: บอกฐาน HOSxP ที่อ่านอยู่ และบันทึกได้หรือไม่เพราะอะไร', function () {
    $name = App::config()['db']['name'];
    withSessionMode(function () use ($name) {
        Hosxp::useSessionOnly(null);
        $o = HosxpDirect::overview(null);
        eq([$o['read'], $o['database'], $o['can_write'], $o['error']], ['none', null, false, null]);
        sqlOverBms();
        Hosxp::useSessionOnly(sessConn());
        $o = HosxpDirect::overview(sessConn());
        eq([$o['read'], $o['database'], $o['can_write'], $o['write_note']], ['bms', $name, true, null], 'ชื่อฐานถามจาก session จริง ไม่ใช่ชื่อใน PasteJSON');
        ok(strpos(json_encode($o), (string)sessConn()['token']) === false, 'ไม่ส่ง token');
        sqlOverBms([' AS i' => function ($rows) { $rows[0]['d'] = 'ktb_demo'; return $rows; }]);
        Hosxp::useSessionOnly(sessConn());
        $o = HosxpDirect::overview(sessConn());
        eq([$o['database'], $o['can_write']], ['ktb_demo', false]);
        ok(strpos($o['write_note'], 'ktb_demo') !== false, 'บอกเหตุผล');
    });
});

test('Session: หมดอายุระหว่างเทียบฐาน = ให้ล็อกอินใหม่ ไม่ใช่บอกว่าคนละฐาน', function () {
    withSessionMode(function () {
        fakeBms(function () { return [401, '{"MessageCode":401}']; });
        Hosxp::useSessionOnly(sessConn());
        throwsCode(function () { HosxpDirect::assertSessionMatch(); }, 'BMS_SESSION_EXPIRED');
    });
});

test('ทะเบียนนัด: อ่าน ckup_pre_visit ตามช่วงวันนัด แบ่งก้อนครบ เรียงตามวันเวลา ไม่ส่งเลขบัตร/วันเกิด · ชื่อถูกปิดบัง = ว่าง', function () {
    $hns = array_column(Db::all('SELECT hn FROM patient ORDER BY hn LIMIT 3'), 'hn');
    $prog = Db::one('SELECT ckup_prog_id, ckup_prog_name FROM ckup_prog ORDER BY ckup_prog_id LIMIT 1');
    $rows = [[990001, $hns[0], '2031-03-02', '09:00', $prog['ckup_prog_id'], 1], [990002, $hns[1], '2031-03-02', '08:00', null, 4],
        [990003, $hns[2], '2031-03-01', '10:00', null, 1], [990004, $hns[0], '2031-04-01', '08:00', null, 1]];
    try {
        foreach ($rows as $r) {
            Db::exec('INSERT INTO ckup_pre_visit (ckup_pre_visit_id, patient_hn, ckup_pre_visit_vstdate, ckup_pre_visit_vsttime, ckup_pre_visit_prog_id, ckup_visit_status_type_id) VALUES (?, ?, ?, ?, ?, ?)', $r);
        }
        foreach ([1, 2, 3, 1000] as $page) {
            eq(array_column(Hosxp::registry('2031-03-01', '2031-03-31', $page), 'pre_visit_id'), [990003, 990002, 990001], 'ก้อนละ ' . $page);
        }
        $list = Hosxp::registry('2031-03-01', '2031-03-31');
        eq(array_column($list, 'status_name'), ['รอส่งตรวจ', 'รายงานผล', 'รอส่งตรวจ']);
        eq([$list[2]['prog_name'], $list[2]['date'], $list[2]['time_from'], $list[2]['oapp_date'], $list[2]['confirmed']], [$prog['ckup_prog_name'], '2031-03-02', '09:00', null, null]);
        ok($list[2]['name'] !== '', 'ชื่อ');
        foreach (['cid', 'birthday'] as $k) {
            ok(!array_key_exists($k, $list[0]), $k);
        }
        withSessionMode(function () {
            sqlOverBms(['FROM patient' => function ($rows) { return array_map(function ($r) { return array_merge($r, array_fill_keys(array_intersect(['pname', 'fname', 'lname'], array_keys($r)), '[MASKED]')); }, $rows); }]);
            Hosxp::useSessionOnly(sessConn());
            $l = Hosxp::registry('2031-03-01', '2031-03-31');
            eq([count($l), $l[0]['name']], [3, '']);
        });
    } finally {
        Db::exec('DELETE FROM ckup_pre_visit WHERE ckup_pre_visit_id BETWEEN 990001 AND 990004');
    }
});

test('Session: ทดสอบ Package กับ สปสช. ด้วยเลขบัตรได้ · HN ที่ session ปิดบังเลขบัตร = บอกให้ใส่เลขบัตร ไม่ไปอ่านฐานตรงแทน', function () {
    phrSeedMap();
    withSessionMode(function () {
        $log = sqlOverBms(['SELECT cid FROM patient' => function ($rows) { return array_map(function () { return ['cid' => '[MASKED]']; }, $rows); }]);
        Hosxp::useSessionOnly(sessConn());
        $sent = 0;
        withPhr(function (array $reqs) use (&$sent) { $sent++; return phrLogTransport($reqs); }, function () use (&$sent, $log) {
            try {
                NhsoPhr::check(['q' => '0012345', 'prog_id' => 3], '2026-12-21');
                throw new Exception('ต้องไม่สำเร็จ');
            } catch (ApiError $e) {
                eq([$e->errCode, strpos($e->getMessage(), 'BMS Session') !== false, $sent], ['NO_CID', true, 0]);
            }
            $r = NhsoPhr::check(['q' => '1100000000016', 'prog_id' => 3, 'date' => '2026-12-21'], '2026-12-21');
            eq([$r['summary']['OK'], $r['patient'], $r['patient_skipped'], $r['appointments'], $r['package']['from'], $sent], [3, null, true, [], 'select', 1]);
            $r = NhsoPhr::check(['q' => '1-1000-00000-01-6', 'nhso_only' => true, 'date' => '2026-12-21'], '2026-12-21');
            eq([$r['package'], $r['patient_skipped'], $r['no_appointment'], count($r['services']) > 0], [null, true, false, true]);
            $before = [$sent, count($log)];
            throwsCode(function () { NhsoPhr::check(['q' => '1100000000016'], '2026-12-21'); }, 'PACKAGE_REQUIRED');
            eq([$sent, count($log)], $before, 'ไม่ได้เลือก Package = ไม่อ่าน ไม่ยิง');
            // BMS Session ตอบ 403 SENSITIVE_BLOCKED เมื่อค้นด้วยเลขบัตร (ผู้ใช้แจ้ง 23/12/2569)
            $sent2 = json_encode(array_column($log->getArrayCopy(), 'body'));
            eq([strpos($sent2, '1100000000016'), preg_match('/cid\s*=/', $sent2)], [false, 0], 'เลขบัตรต้องไม่ไปถึง /api/sql');
        });
    });
});
