<?php
// เงื่อนไขระดับ Package (checkup_pkg_rule): ค่าตั้งต้นของรายการ Lab / Lab Group ที่ไม่มีเงื่อนไขของตัวเอง รายการแก้ทับได้
// ข้อมูลจำลอง: Package 1 รายการ 15 = Uric acid (lab 108) ไม่มีกฎของตัวเอง · รายการ 11-14 มีกฎของตัวเองแล้ว

function pkgRuleIn(array $over = []): array
{
    return array_merge(['package_id' => 1, 'package_name' => 'PKG01 ตรวจสุขภาพ 35–59 ปี (บัตรทอง)', 'right_group' => 'UC',
        'age_min' => 35, 'age_max' => 59, 'interval_month' => 12, 'claim_code' => 'PKG01-UC', 'effective_from' => '2026-10-01'], $over);
}

function pkgRuleCleanup(array $pkgIds, array $ruleIds = [], array $labItems = []): void
{
    foreach ($pkgIds as $id) {
        Db::exec('DELETE FROM checkup_pkg_rule WHERE pkg_rule_id = ?', [$id]);
    }
    foreach ($ruleIds as $id) {
        Db::exec('DELETE FROM checkup_rule WHERE rule_id = ?', [$id]);
    }
    foreach ($labItems as $item) {
        Db::exec('DELETE FROM checkup_rule_lab WHERE item_code = ?', [$item]);
    }
}

function pkgFreeCodes(string $hn, string $on = '2026-12-16'): array
{
    return array_column(Patients::evaluate(Patients::byHn($hn), $on)['free'], 'item_code');
}

test('Package rule: ไม่มีเงื่อนไข Package = กฎเท่าเดิม ไม่อ่าน HOSxP เพิ่ม', function () {
    $n = (int)Db::one('SELECT COUNT(*) AS n FROM checkup_rule')['n'];
    $rules = Rules::forEligibility();
    eq(count($rules), $n);
    ok(!array_filter($rules, function ($r) { return $r['rule_id'] < 0; }), 'ไม่ควรมีกฎติดลบ');
    eq(Rules::labMapOf($rules)[101], ['FBS']);
});

test('Package rule: ใช้กับรายการที่ยังไม่ตั้งเงื่อนไข (Uric acid) ตู้แสดงตามสิทธิ์/อายุ', function () {
    $pid = Rules::savePackageRule(pkgRuleIn(), 'admin');
    try {
        $syn = array_values(array_filter(Rules::forEligibility(), function ($r) { return isset($r['pkg_rule_id']); }));
        eq(count($syn), 1, 'รายการ 11-14 มีกฎของตัวเอง เหลือแค่รายการ 15');
        $r = $syn[0];
        eq([$r['rule_id'], $r['item_code'], $r['item_name'], $r['prog_detail_id'], $r['lab_codes'], $r['claim_code']],
           [-($pid * 1000000000 + 15), 'LAB108', 'Uric acid', 15, [108], 'PKG01-UC']);
        ok(in_array('LAB108', pkgFreeCodes('0012345'), true), 'UC อายุ 52 ได้ Uric acid');
        $s = [];
        $look = array_column(Kiosk::lookup('1100000000016', $s)['free'], null, 'item_code');
        eq([$look['LAB108']['package_id'], $look['LAB108']['package_name']], [1, 'PKG01 ตรวจสุขภาพ 35–59 ปี (บัตรทอง)'], 'ผล lookup บอก Package ของรายการจากเงื่อนไข Package');
        ok(!in_array('LAB108', pkgFreeCodes('0060034'), true), 'ประกันสังคมไม่ได้');
        ok(!in_array('LAB108', pkgFreeCodes('0071122'), true), 'UC อายุ 26 ไม่ได้');
        eq(Rules::labMapOf(Rules::forEligibility())[108], ['LAB108'], 'รายงานเคลม/ประวัติรอบตรวจรู้จัก lab 108');

        Rules::endPackageRule($pid, '2026-12-01', 'admin');
        ok(!in_array('LAB108', pkgFreeCodes('0012345'), true), 'เลิกใช้แล้วตู้ไม่แสดง');
        Rules::savePackageRule(pkgRuleIn(), 'admin', $pid);
        Rules::setPackageRuleActive($pid, false, 'admin');
        ok(!in_array('LAB108', pkgFreeCodes('0012345'), true), 'ซ่อนแล้วตู้ไม่แสดง');
    } finally {
        pkgRuleCleanup([$pid]);
    }
});

test('Package rule: รายการที่ตั้งเงื่อนไขเองแก้ทับ / ซ่อนเงื่อนไขของรายการแล้วกลับไปใช้ของ Package', function () {
    $pid = Rules::savePackageRule(pkgRuleIn(), 'admin');
    $own = Rules::save(['package_id' => 1, 'package_name' => 'PKG01', 'prog_detail_id' => 15, 'item_code' => 'URIC', 'item_name' => 'กรดยูริก',
        'right_group' => 'UC', 'age_min' => 50, 'interval_month' => 24, 'claim_code' => 'U1', 'effective_from' => '2026-10-01', 'lab_codes' => [108]], 'admin');
    try {
        ok(!array_filter(Rules::forEligibility(), function ($r) { return isset($r['pkg_rule_id']); }), 'รายการ 15 มีกฎของตัวเองแล้ว');
        ok(in_array('URIC', pkgFreeCodes('0012345'), true));
        Rules::setActive($own, false, 'admin');
        $free = array_column(Patients::evaluate(Patients::byHn('0012345'), '2026-12-16')['free'], null, 'item_code');
        ok(isset($free['URIC']['pkg_rule_id']), 'ซ่อนกฎของรายการ -> ใช้เงื่อนไข Package แทน');
        $syn = array_values(array_filter(Rules::forEligibility(), function ($r) { return isset($r['pkg_rule_id']); }));
        eq([$syn[0]['item_code'], $syn[0]['item_name']], ['URIC', 'Uric acid'], 'lab ชุดเดียวกันใช้รหัสรายการเดิม ไม่แสดงซ้ำที่ตู้');
    } finally {
        pkgRuleCleanup([$pid], [$own], ['URIC']);
    }
});

test('Package rule: กฎของรายการมาก่อนค่าตั้งต้นจาก Package เมื่อสิทธิ์ตรงเท่ากัน', function () {
    $base = ['item_code' => 'X', 'active' => 1, 'effective_from' => '2026-01-01', 'effective_to' => null, 'right_group' => 'UC'];
    $c = Eligibility::candidates([
        $base + ['rule_id' => -1000000015, 'pkg_rule_id' => 1],
        $base + ['rule_id' => 50],
        array_merge($base, ['rule_id' => 3, 'right_group' => 'ALL']),
    ], 'X', 'UC', '2026-12-16');
    eq(array_column($c, 'rule_id'), [50, -1000000015, 3]);
});

test('Package rule: ตรวจค่า / ไม่พบ', function () {
    throwsCode(function () { Rules::savePackageRule(pkgRuleIn(['age_min' => 60, 'age_max' => 40]), 'admin'); }, 'VALIDATION');
    throwsCode(function () { Rules::savePackageRule(pkgRuleIn(['package_id' => '']), 'admin'); }, 'VALIDATION');
    throwsCode(function () { Rules::savePackageRule(pkgRuleIn(['sex' => '3']), 'admin'); }, 'VALIDATION');
    throwsCode(function () { Rules::savePackageRule(pkgRuleIn(), 'admin', 999999); }, 'NOT_FOUND');
    throwsCode(function () { Rules::endPackageRule(999999, '2026-12-01', 'admin'); }, 'NOT_FOUND');
    throwsCode(function () { Rules::setPackageRuleActive(999999, true, 'admin'); }, 'NOT_FOUND');
});

test('ช่องเพิ่ม: บันทึก/อ่านกลับ เกิดก่อน พ.ศ. วิธีนับรอบ กองทุน ช่องทางเคลม อัตราจ่าย อ้างอิง', function () {
    $id = Rules::savePackageRule(pkgRuleIn(['interval_kind' => 'F', 'interval_years' => 3, 'born_before_be' => 2535, 'payer_fund' => 'NHSO',
        'claim_system' => 'KTB', 'rate' => '250.5', 'source_note' => 'ประกาศ สปสช. 2569']), 'test');
    try {
        $r = Rules::getPackageRule($id);
        eq($r['interval_kind'], 'F');
        eq($r['interval_month'], 36);
        eq($r['born_before_be'], 2535);
        eq($r['payer_fund'], 'NHSO');
        eq($r['claim_system'], 'KTB');
        eq($r['rate'], 250.5);
        eq($r['source_note'], 'ประกาศ สปสช. 2569');
        $x = array_values(array_filter(Rules::forEligibility(), function ($q) use ($id) { return ($q['pkg_rule_id'] ?? 0) === $id; }));
        ok(count($x) > 0, 'กางเป็นกฎรายการ');
        eq($x[0]['interval_kind'], 'F');
        eq($x[0]['rate'], 250.5);
        Rules::savePackageRule(pkgRuleIn(['interval_kind' => 'O', 'interval_month' => '']), 'test', $id);
        eq(Rules::getPackageRule($id)['interval_month'], 0, 'ครั้งเดียว = 0');
        throwsCode(function () { Rules::savePackageRule(pkgRuleIn(['interval_kind' => 'X']), 'test'); }, 'VALIDATION');
        throwsCode(function () { Rules::savePackageRule(pkgRuleIn(['interval_kind' => 'F', 'interval_month' => 18]), 'test'); }, 'VALIDATION');
        throwsCode(function () { Rules::savePackageRule(pkgRuleIn(['rate' => '-1']), 'test'); }, 'VALIDATION');
        throwsCode(function () { Rules::savePackageRule(pkgRuleIn(['born_before_be' => 1990]), 'test'); }, 'VALIDATION');
    } finally {
        pkgRuleCleanup([$id]);
    }
});

test('Package rule: ลบเงื่อนไขทั้ง Package ได้ (ลบจริง) ตู้ไม่แสดงรายการนั้นอีก · ไม่มีเลขนี้ = NOT_FOUND', function () {
    $pid = Rules::savePackageRule(pkgRuleIn(), 'admin');
    try {
        ok(in_array('LAB108', pkgFreeCodes('0012345'), true), 'ก่อนลบตู้แสดง Uric acid');
        $old = Rules::deletePackageRule($pid, 'admin');
        eq([$old['pkg_rule_id'], $old['claim_code']], [$pid, 'PKG01-UC'], 'คืนแถวที่ลบ');
        eq(Rules::getPackageRule($pid), null, 'ไม่มีแถวในตารางแล้ว');
        ok(!in_array('LAB108', pkgFreeCodes('0012345'), true), 'ลบแล้วตู้ไม่แสดง');
        throwsCode(function () use ($pid) { Rules::deletePackageRule($pid, 'admin'); }, 'NOT_FOUND');
    } finally {
        pkgRuleCleanup([$pid]);
    }
});
