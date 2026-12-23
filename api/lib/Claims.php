<?php
// รายงานตรวจเงื่อนไขเคลม lab ตรวจสุขภาพ 6 จุด
// ใช้ Eligibility::checkRule / pickRule ตัวเดียวกับตู้ (ตัวเลขตรงกันเสมอ)

class Claims
{
    public static function check(string $from, string $to): array
    {
        $rules = Rules::forEligibility();
        $map = Rules::labMapOf($rules); // รวมรายการที่ได้เงื่อนไขจาก Package
        $rows = Hosxp::checkupLabRows($from, $to, $map);
        // ประวัติ lab ตรวจสุขภาพของทุก HN ในรายงาน อ่านครั้งเดียว (ไม่ยิงคิวรีต่อแถว)
        $history = Hosxp::checkupLabDates(array_column($rows, 'hn'), $to, $map);
        $labHistory = LabHistory::load(array_column($rows, 'hn'), $from, $to, $map); // ผลตรวจทุกแผนก (null = ปิดการเช็ก)
        $out = [];
        foreach ($rows as $row) {
            $right = Rights::forHipdata($row['hipdata_code']);
            $patient = ['hn' => $row['hn'], 'sex' => (string)$row['sex'], 'birthday' => $row['birthday'], 'right_group' => $right['right_group']];
            $date = $row['service_date'];
            $cands = Eligibility::candidates($rules, $row['item_code'], $right['right_group'], $date);
            if (!$cands) {
                continue; // ไม่มีกฎที่มีผล ณ วันนั้น = ไม่ใช่รายการตรวจสุขภาพ
            }
            // กฎที่ผ่านอายุ/เพศ/สิทธิ์/รหัสเคลม ถ้าไม่มี ใช้กฎแรกในลำดับเพื่อรายงานข้อที่ไม่ผ่าน
            $rule = Eligibility::pickRule($cands, $patient, $date) ?? $cands[0];
            $last = null; // ครั้งล่าสุดก่อนวันรับบริการ (เหมือน Hosxp::lastCheckupLabDate)
            foreach ($history[$row['hn']][$row['item_code']] ?? [] as $d) {
                if ($d < $date) {
                    $last = $d;
                }
            }
            $c = Eligibility::checkRule($rule, $patient, $date, $last, LabHistory::of($labHistory, $row['hn'], $row['item_code'], $date));
            $okResult = (int)$row['all_confirmed'] === 1;
            $out[] = [
                'vn' => $row['vn'],
                'hn' => $row['hn'],
                'patient_name' => trim($row['pname'] . $row['fname'] . ' ' . $row['lname']),
                'service_date' => $date,
                'item_code' => $row['item_code'],
                'item_name' => $rule['item_name'],
                'rule_id' => $rule['rule_id'],
                'package_name' => $rule['package_name'],
                'claim_code' => $rule['claim_code'],
                'right_group' => $right['right_group'],
                'age' => $c['age'],
                'ok_age' => $c['ok_age'],
                'ok_sex' => $c['ok_sex'],
                'ok_right' => $c['ok_right'],
                'ok_interval' => $c['ok_interval'],
                'ok_claim_code' => $c['ok_claim_code'],
                'ok_result' => $okResult,
                'last_claimed' => $c['last_date'],
                'reason' => $c['reason'],
                'reason_text' => $c['reason_text'],
                'pass' => $c['ok_age'] && $c['ok_sex'] && $c['ok_right'] && $c['ok_interval'] && $c['ok_claim_code'] && $okResult,
            ];
        }
        return $out;
    }
}
