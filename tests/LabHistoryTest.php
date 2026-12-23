<?php
// ทดสอบการเช็กประวัติตรวจใน HOSxP: ทั่วไป = ปีงบเดียวกัน · คลินิกพิเศษ = N เดือน (ข้อมูลสมมติใน 901_seed.sql)

function histRule(array $o = []): array
{
    return array_merge([
        'rule_id' => 1, 'item_code' => 'FBS', 'item_name' => 'FBS', 'package_id' => 1, 'package_name' => 'P', 'right_group' => 'UC', 'sex' => null,
        'age_min' => 35, 'age_max' => null, 'interval_month' => 1, 'interval_kind' => 'M', 'claim_code' => 'X', 'active' => 1,
        'effective_from' => '2020-01-01', 'effective_to' => null, 'has_lab' => true,
    ], $o);
}

function histPatient(): array
{
    return ['sex' => '1', 'birthday' => '1970-01-01', 'right_group' => 'UC'];
}

/** แถวรายงานเคลมของ HN/รายการในวันเดียว */
function histClaim(string $hn, string $date, string $item): array
{
    foreach (Claims::check($date, $date) as $r) {
        if ($r['hn'] === $hn && $r['item_code'] === $item) {
            return $r;
        }
    }
    throw new Exception("ไม่พบแถวเคลม $hn $date $item");
}

/** ตั้งค่าชั่วคราวแล้วคืนค่าเดิม */
function withHistory(array $set, callable $fn): void
{
    $keys = ['history_check', 'history_special_months', 'history_clinics'];
    $old = [];
    foreach ($keys as $k) {
        $old[$k] = Db::one('SELECT v FROM checkup_setting WHERE k = ?', [$k])['v'] ?? null;
    }
    $put = function (string $k, ?string $v) {
        Db::exec('DELETE FROM checkup_setting WHERE k = ?', [$k]);
        if ($v !== null) {
            Db::exec('INSERT INTO checkup_setting (k, v) VALUES (?, ?)', [$k, $v]);
        }
    };
    try {
        foreach ($set as $k => $v) {
            $put($k, $v);
        }
        $fn();
    } finally {
        foreach ($old as $k => $v) {
            $put($k, $v);
        }
    }
}

test('ประวัติ: ทั่วไปตรวจแล้วในปีงบเดียวกัน = ไม่ฟรี ถึง 1 ต.ค. ปีงบถัดไป', function () {
    $h = ['last' => '2026-10-01', 'months' => null];
    $c = Eligibility::checkRule(histRule(), histPatient(), '2027-09-30', null, $h);
    eq([$c['ok_interval'], $c['next_date'], $c['last_date'], $c['reason']], [false, '2027-10-01', '2026-10-01', 'FISCAL_YEAR']);
    ok(Eligibility::checkRule(histRule(), histPatient(), '2027-10-01', null, $h)['ok_interval'], 'ปีงบใหม่');
    ok(Eligibility::checkRule(histRule(), histPatient(), '2026-10-01', null, ['last' => '2026-09-30', 'months' => null])['ok_interval'], 'ตรวจวันสุดท้ายของปีงบก่อน');
});

test('ประวัติ: คลินิกพิเศษตรวจแล้วภายใน 3 เดือน = ไม่ฟรี ข้ามปีงบก็นับ', function () {
    $h = ['last' => '2026-08-31', 'months' => 3];
    $c = Eligibility::checkRule(histRule(), histPatient(), '2026-11-29', null, $h);
    eq([$c['ok_interval'], $c['next_date'], $c['reason']], [false, '2026-11-30', 'RECENT_MONTHS']);
    $c = Eligibility::checkRule(histRule(), histPatient(), '2026-11-30', null, $h);
    eq([$c['ok_interval'], $c['reason']], [true, null], 'ครบ 3 เดือน (ปลายเดือน) แม้ปีงบเดียวกับที่ตรวจล่าสุดก็ใช้เกณฑ์เดือน');
});

test('ประวัติ: ต้องผ่านทั้งรอบของกฎและประวัติ วันที่ตรวจได้อีก = วันหลังกว่า', function () {
    $rule = histRule(['interval_month' => 12]);
    // รอบ 12 เดือนยังไม่ครบ แม้ประวัติ 3 เดือนผ่านแล้ว
    $c = Eligibility::checkRule($rule, histPatient(), '2026-12-16', '2026-01-12', ['last' => '2026-01-12', 'months' => 3]);
    eq([$c['ok_interval'], $c['next_date'], $c['last_date'], $c['reason']], [false, '2027-01-12', '2026-01-12', 'ROUND']);
    // ไม่ผ่านทั้งคู่: ปีงบ (1 ต.ค. 2570) ช้ากว่ารอบ (12 ม.ค. 2570)
    $c = Eligibility::checkRule($rule, histPatient(), '2026-12-16', '2026-01-12', ['last' => '2026-11-01', 'months' => null]);
    eq([$c['next_date'], $c['last_date'], $c['reason']], ['2027-10-01', '2026-11-01', 'FISCAL_YEAR']);
    // ตรวจได้ครั้งเดียว: ไม่มีวันถัดไป แม้ประวัติจะมี
    $c = Eligibility::checkRule(histRule(['interval_kind' => 'O']), histPatient(), '2026-12-16', '2026-01-12', ['last' => '2026-11-01', 'months' => null]);
    eq([$c['ok_interval'], $c['next_date'], $c['reason']], [false, null, 'ROUND']);
    // ปิดการเช็ก / ไม่เคยตรวจ = เหมือนเดิม
    ok(Eligibility::checkRule($rule, histPatient(), '2026-12-16', null, null)['ok_interval']);
    ok(Eligibility::checkRule($rule, histPatient(), '2026-12-16', null, ['last' => null, 'months' => 3])['ok_interval']);
});

test('ค่าตั้ง: ไม่มีแถวใน checkup_setting = ค่าที่ตกลงไว้ · บันทึกแล้วอ่านกลับได้ · ตรวจค่าที่ส่งมา', function () {
    withHistory(['history_check' => null, 'history_special_months' => null, 'history_clinics' => null], function () {
        eq(LabHistory::settings(), ['enabled' => true, 'months' => 3, 'clinics' => []]);
        $s = LabHistory::save(['enabled' => false, 'months' => 6, 'clinics' => ['002', '001', '001']], 'test');
        eq($s, ['enabled' => false, 'months' => 6, 'clinics' => ['001', '002']]);
        eq(LabHistory::settings(), $s);
        throwsCode(function () { LabHistory::save(['enabled' => true, 'months' => 0], 'test'); }, 'VALIDATION');
        throwsCode(function () { LabHistory::save(['enabled' => true, 'months' => 25], 'test'); }, 'VALIDATION');
        throwsCode(function () { LabHistory::save(['enabled' => true, 'months' => 3, 'clinics' => ["0'1"]], 'test'); }, 'VALIDATION');
        eq(LabHistory::settings(), $s, 'ค่าผิดต้องไม่ทับของเดิม');
    });
});

test('HOSxP: คลินิกพิเศษนับเฉพาะคลินิก chronic = Y ที่ยังไม่จำหน่าย/เสียชีวิต และลงทะเบียนแล้ว ณ วันนั้น', function () {
    $sp = function (array $clinics = [], string $on = '2026-12-16') { $r = Hosxp::specialClinicHns(['0080456', '0045821', '0060034', '0012345', '0090789', '0100001'], $clinics); $o = [];
        foreach ($r as $hn => $m) { if (LabHistory::isSpecial($m, $on)) { $o[] = (string)$hn; } } sort($o); return $o; };
    // 0080456 เบาหวาน สถานะว่าง · 0045821 ความดัน ยังรักษา · 0060034 จำหน่าย · 0090789 เสียชีวิต · 0012345 อยู่คลินิกทั่วไป
    eq($sp(), ['0045821', '0080456']);
    eq($sp([], '2020-01-01'), [], 'ก่อนวันลงทะเบียน');
    eq($sp(['045']), ['0012345'], 'เจ้าหน้าที่เลือกคลินิกเอง');
});

test('HOSxP: เคยตรวจ = ยืนยันแล้วและมีผล ทุกแผนก (แถวผลว่าง/ยังไม่ยืนยันไม่นับ)', function () {
    $map = [101 => ['FBS'], 102 => ['LIPID'], 103 => ['LIPID']];
    $d = Hosxp::labHistoryDates(['0080456', '0100001', '0060034'], '2026-10-01', '2026-12-31', $map);
    eq($d['0080456']['FBS'], ['2026-11-15'], 'คลินิกเบาหวานก็นับ');
    eq($d['0100001'], ['FBS' => ['2026-11-02'], 'LIPID' => ['2026-11-02']]);
    $d = Hosxp::labHistoryDates(['0100001'], '2026-10-01', '2026-12-31', [103 => ['LIPID']]);
    eq($d, [], '103 ยังไม่ยืนยัน');
    Db::exec("UPDATE lab_order SET lab_order_result = ' ' WHERE lab_order_number = 5009 AND lab_items_code = 101");
    try {
        eq(Hosxp::labHistoryDates(['0080456'], '2026-10-01', '2026-12-31', $map), [], 'ผลว่าง');
    } finally {
        Db::exec("UPDATE lab_order SET lab_order_result = '140' WHERE lab_order_number = 5009 AND lab_items_code = 101");
    }
});

test('ตู้: ผู้ป่วยเบาหวานตรวจ FBS ที่คลินิกเมื่อเดือนก่อน = ยังไม่ครบรอบ · ปิดการเช็ก = ฟรีตามเดิม', function () {
    $p = Patients::byHn('0080456');
    $fbs = function (string $on) use ($p) {
        $r = Patients::evaluate($p, $on);
        $nd = array_column($r['notDue'], null, 'item_code')['FBS'] ?? null;
        return [in_array('FBS', array_column($r['free'], 'item_code'), true), $nd ? [$nd['last_date'], $nd['next_date'], $nd['reason'], $nd['reason_text']] : null];
    };
    eq($fbs('2026-12-16'), [false, ['2026-11-15', '2027-02-15', 'RECENT_MONTHS', 'ตรวจไปแล้วภายใน 3 เดือน']]);
    eq($fbs('2027-02-15'), [true, null]);
    withHistory(['history_clinics' => '045'], function () use ($fbs) {
        eq($fbs('2026-12-16')[1], ['2026-11-15', '2027-10-01', 'FISCAL_YEAR', 'ตรวจไปแล้วในปีงบประมาณนี้'], 'ไม่อยู่คลินิกที่เลือก = เกณฑ์ปีงบ');
    });
    withHistory(['history_check' => '0'], function () use ($fbs) {
        eq($fbs('2026-12-16'), [true, null]);
    });
});

test('REST/ตู้: notDue มี reason และ reason_text แต่ไม่บอกว่าเป็นคลินิกอะไร', function () {
    $s = [];
    $p = Patients::byHn('0080456');
    $r = Kiosk::lookupPatient($p, $s);
    foreach ($r['notDue'] as $it) {
        ok(isset($it['reason'], $it['reason_text']), 'ต้องมีเหตุผล');
        ok(strpos($it['reason_text'], 'คลินิก') === false);
    }
    ok(in_array('FBS', array_column($r['notDue'], 'item_code'), true));
});

test('เคลม: ใช้ประวัติชุดเดียวกับตู้ (ทุกแผนก)', function () {
    // 0100001 มา 2026-11-02 (ตรวจสุขภาพ) เพิ่มผล FBS จากแผนกอื่นในปีงบเดียวกันก่อนหน้านั้น
    Db::exec("INSERT INTO ovst (vn, hn, vstdate, vsttime, pttype, main_dep) VALUES ('691015080001', '0100001', '2026-10-15', '08:00:00', '10', 'DM1')");
    Db::exec("INSERT INTO lab_head (lab_order_number, vn, hn, order_date, report_date, confirm_report, department) VALUES (5990, '691015080001', '0100001', '2026-10-15', '2026-10-15', 'Y', 'OPD')");
    Db::exec("INSERT INTO lab_order (lab_order_number, lab_items_code, lab_order_result, confirm) VALUES (5990, 101, '99', 'Y')");
    try {
        $row = histClaim('0100001', '2026-11-02', 'FBS');
        eq([$row['ok_interval'], $row['pass'], $row['last_claimed'], $row['reason']], [false, false, '2026-10-15', 'FISCAL_YEAR']);
        $kiosk = Patients::evaluate(Patients::byHn('0100001'), '2026-11-02');
        ok(in_array('FBS', array_column($kiosk['notDue'], 'item_code'), true), 'ตู้ตัดสินเหมือนกัน');
        withHistory(['history_check' => '0'], function () {
            ok(histClaim('0100001', '2026-11-02', 'FBS')['pass']);
        });
    } finally {
        Db::exec('DELETE FROM lab_order WHERE lab_order_number = 5990');
        Db::exec('DELETE FROM lab_head WHERE lab_order_number = 5990');
        Db::exec("DELETE FROM ovst WHERE vn = '691015080001'");
    }
});
