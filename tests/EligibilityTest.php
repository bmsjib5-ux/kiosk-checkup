<?php
// ทดสอบฟังก์ชันตัดสินสิทธิ์ตัวเดียว (ไม่ใช้ฐานข้อมูล)

function rule(array $o = []): array
{
    return array_merge([
        'rule_id' => 1, 'item_code' => 'FBS', 'item_name' => 'FBS', 'right_group' => 'UC', 'sex' => null,
        'age_min' => 35, 'age_max' => 59, 'interval_month' => 36, 'need_fasting' => 1, 'prep_note' => null,
        'claim_code' => 'X', 'active' => 1, 'effective_from' => '2026-10-01', 'effective_to' => null, 'has_lab' => true,
    ], $o);
}

function pt(array $o = []): array
{
    return array_merge(['sex' => '1', 'birthday' => '1974-05-10', 'right_group' => 'UC'], $o);
}

test('อายุ: วันก่อนวันเกิด / วันเกิด', function () {
    eq(Eligibility::ageAt('1974-05-10', '2026-05-09'), 51);
    eq(Eligibility::ageAt('1974-05-10', '2026-05-10'), 52);
    eq(Eligibility::ageAt('2000-02-29', '2027-02-28'), 26);
});

test('บวกเดือนข้ามสิ้นเดือนปัดเป็นวันสิ้นเดือน', function () {
    eq(Eligibility::addMonths('2026-01-31', 1), '2026-02-28');
    eq(Eligibility::addMonths('2023-12-20', 36), '2026-12-20');
    eq(Eligibility::addMonths('2026-08-31', 6), '2027-02-28');
});

test('รอบตรวจ: ครบรอบพอดีผ่าน วันก่อนหน้าไม่ผ่าน', function () {
    $r = Eligibility::checkRule(rule(), pt(), '2026-12-20', '2023-12-20');
    eq($r['ok_interval'], true);
    eq($r['next_date'], '2026-12-20');
    $r = Eligibility::checkRule(rule(), pt(), '2026-12-19', '2023-12-20');
    eq($r['ok_interval'], false);
    $r = Eligibility::checkRule(rule(), pt(), '2026-12-19', null);
    eq($r['ok_interval'], true);
    eq($r['next_date'], null);
});

test('ขอบอายุ age_min / age_max และ age_max = NULL', function () {
    eq(Eligibility::checkRule(rule(), pt(['birthday' => '1967-01-10']), '2027-01-09', null)['ok_age'], true, 'อายุ 59');
    eq(Eligibility::checkRule(rule(), pt(['birthday' => '1967-01-10']), '2027-01-10', null)['ok_age'], false, 'อายุ 60');
    eq(Eligibility::checkRule(rule(['age_max' => null]), pt(['birthday' => '1920-01-01']), '2026-12-16', null)['ok_age'], true);
});

test('สิทธิ์ ALL ใช้ได้ทุกสิทธิ์ / สิทธิ์ไม่ตรงไม่ผ่าน', function () {
    eq(Eligibility::checkRule(rule(['right_group' => 'ALL']), pt(['right_group' => 'OTHER']), '2026-12-16', null)['ok_right'], true);
    eq(Eligibility::checkRule(rule(), pt(['right_group' => 'SSS']), '2026-12-16', null)['ok_right'], false);
});

test('เพศ: กฎหญิงกับผู้ชายไม่ผ่าน / NULL ผ่านทุกเพศ', function () {
    eq(Eligibility::checkRule(rule(['sex' => '2']), pt(), '2026-12-16', null)['ok_sex'], false);
    eq(Eligibility::checkRule(rule(['sex' => null]), pt(), '2026-12-16', null)['ok_sex'], true);
});

test('กฎที่ไม่ผูกรหัสเคลม ok_claim_code = false', function () {
    eq(Eligibility::checkRule(rule(['claim_code' => null]), pt(), '2026-12-16', null)['ok_claim_code'], false);
    eq(Eligibility::checkRule(rule(['claim_code' => '']), pt(), '2026-12-16', null)['ok_claim_code'], false);
});

test('candidates: สิทธิ์ตรงก่อน ALL, กรองช่วงวันที่และ active', function () {
    $rules = [
        rule(['rule_id' => 1, 'right_group' => 'ALL']),
        rule(['rule_id' => 2, 'right_group' => 'UC']),
        rule(['rule_id' => 3, 'right_group' => 'SSS']),
        rule(['rule_id' => 4, 'effective_to' => '2026-11-30']),
        rule(['rule_id' => 5, 'active' => 0]),
        rule(['rule_id' => 6, 'item_code' => 'CBC']),
    ];
    $ids = array_column(Eligibility::candidates($rules, 'FBS', 'UC', '2026-12-16'), 'rule_id');
    eq($ids, [2, 1, 3]);
});

test('pickRule: คนอายุ 61 ได้กฎ FBS 60+ เมื่อมีสองช่วงอายุ', function () {
    $c = [rule(['rule_id' => 1]), rule(['rule_id' => 8, 'age_min' => 60, 'age_max' => null, 'interval_month' => 12])];
    $p = pt(['birthday' => '1965-08-02']);
    eq(Eligibility::pickRule($c, $p, '2026-12-16')['rule_id'], 8);
    eq(Eligibility::pickRule([rule()], pt(['right_group' => 'SSS']), '2026-12-16'), null);
});

test('evaluate: แยก free / notDue และซ่อนกฎที่ไม่ผูก lab หรือรหัสเคลม', function () {
    $rules = [
        rule(['rule_id' => 1, 'item_code' => 'FBS']),
        rule(['rule_id' => 2, 'item_code' => 'LIPID', 'interval_month' => 60]),
        rule(['rule_id' => 4, 'item_code' => 'CR', 'claim_code' => null]),
        rule(['rule_id' => 9, 'item_code' => 'XRAY', 'has_lab' => false]),
    ];
    $last = function (string $item) { return $item === 'LIPID' ? '2026-01-12' : null; };
    $r = Eligibility::evaluate(pt(), '2026-12-16', $rules, $last);
    eq($r['age'], 52);
    eq(array_column($r['free'], 'rule_id'), [1]);
    eq(array_column($r['notDue'], 'rule_id'), [2]);
    eq($r['notDue'][0]['last_date'], '2026-01-12');
    eq($r['notDue'][0]['next_date'], '2031-01-12');
});

test('evaluate: อายุเกิน 59 ไม่เห็นกฎบัตรทอง 35–59', function () {
    $r = Eligibility::evaluate(pt(['birthday' => '1960-01-01']), '2026-12-16', [rule()], function () { return null; });
    eq($r['free'], []);
    eq($r['notDue'], []);
});

test('รอบตรวจแบบปีงบประมาณ (F): ปีงบถัดไปเริ่ม 1 ต.ค.', function () {
    $r = rule(['interval_kind' => 'F', 'interval_month' => 12]);
    eq(Eligibility::fiscalYear('2026-09-30'), 2026);
    eq(Eligibility::fiscalYear('2026-10-01'), 2027);
    $c = Eligibility::checkRule($r, pt(), '2026-09-30', '2026-03-01');
    eq($c['ok_interval'], false, 'ปีงบเดียวกัน');
    eq($c['next_date'], '2026-10-01');
    eq(Eligibility::checkRule($r, pt(), '2026-10-01', '2026-03-01')['ok_interval'], true, 'ขึ้นปีงบใหม่');
    $r3 = rule(['interval_kind' => 'F', 'interval_month' => 36]);
    eq(Eligibility::checkRule($r3, pt(), '2028-09-30', '2025-11-01')['next_date'], '2028-10-01', 'ทุก 3 ปีงบ: ตรวจปีงบ 2026 -> ได้อีกปีงบ 2029');
});

test('ตรวจได้ครั้งเดียว (O): เคยตรวจแล้วไม่ผ่าน ไม่เคยตรวจผ่าน', function () {
    $r = rule(['interval_kind' => 'O', 'interval_month' => 0]);
    $c = Eligibility::checkRule($r, pt(), '2026-12-16', '2010-01-01');
    eq($c['ok_interval'], false);
    eq($c['next_date'], null);
    eq(Eligibility::checkRule($r, pt(), '2026-12-16', null)['ok_interval'], true);
});

test('เกิดก่อน พ.ศ.: 2535 = เกิด พ.ศ. 2534 หรือก่อนนั้น / ไม่มีวันเกิดไม่ผ่าน', function () {
    $r = rule(['born_before_be' => 2535, 'age_min' => 0, 'age_max' => null]);
    eq(Eligibility::checkRule($r, pt(['birthday' => '1991-12-31']), '2026-12-16', null)['ok_age'], true, 'พ.ศ. 2534');
    eq(Eligibility::checkRule($r, pt(['birthday' => '1992-01-01']), '2026-12-16', null)['ok_age'], false, 'พ.ศ. 2535');
    eq(Eligibility::checkRule($r, pt(['birthday' => null]), '2026-12-16', null)['ok_age'], false);
});
