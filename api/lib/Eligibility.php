<?php
// ฟังก์ชันตัดสินสิทธิ์ตรวจสุขภาพ "ตัวเดียว" ที่ตู้ (Kiosk) และรายงานตรวจเคลมใช้ร่วมกัน (AGENTS.md)
// เป็น pure function: ไม่อ่านฐานข้อมูลเอง ผู้เรียกส่งกฎ ข้อมูลผู้ป่วย และวันตรวจครั้งล่าสุดมาให้
//
// rule    = แถวจาก checkup_rule + has_lab (bool: ผูก lab ใน checkup_rule_lab แล้ว)
//           หรือกฎที่กางจากเงื่อนไข Package (มี pkg_rule_id, rule_id ติดลบ) ซึ่งมาทีหลังกฎของรายการเอง
// patient = ['sex' => '1'|'2', 'birthday' => 'Y-m-d', 'right_group' => 'UC'|'SSS'|'OFC'|'OTHER',
//            'nhso_classes' => null | ['SSS', 'AC', ...] (กลุ่มสิทธิ์จาก สปสช. · null/ไม่มี = ไม่รู้ ถือว่าผ่านเงื่อนไขกลุ่ม)]

class Eligibility
{
    /** อายุเต็มปี ณ วันที่ $on */
    public static function ageAt(string $birthday, string $on): int
    {
        [$by, $bm, $bd] = array_map('intval', explode('-', $birthday));
        [$ty, $tm, $td] = array_map('intval', explode('-', $on));
        $age = $ty - $by;
        if ($tm < $bm || ($tm === $bm && $td < $bd)) {
            $age--;
        }
        return $age;
    }

    /** บวกเดือน ถ้าวันที่เกินสิ้นเดือนให้ปัดเป็นวันสิ้นเดือน (31 ม.ค. + 1 เดือน = 28/29 ก.พ.) */
    public static function addMonths(string $date, int $months): string
    {
        [$y, $m, $d] = array_map('intval', explode('-', $date));
        $total = $y * 12 + ($m - 1) + $months;
        $ny = intdiv($total, 12);
        $nm = $total % 12 + 1;
        $last = cal_days_in_month(CAL_GREGORIAN, $nm, $ny);
        return sprintf('%04d-%02d-%02d', $ny, $nm, min($d, $last));
    }

    /** ปีงบประมาณ (ค.ศ.) ของวันที่: เริ่ม 1 ต.ค. เช่น 2026-10-01 = ปีงบ 2027 */
    public static function fiscalYear(string $date): int
    {
        [$y, $m] = array_map('intval', explode('-', $date));
        return $m >= 10 ? $y + 1 : $y;
    }

    /**
     * วันแรกที่ตรวจได้อีกครั้งหลังตรวจครั้งก่อน ตามวิธีนับรอบ (interval_kind)
     * M = + interval_month เดือน · F = ต้นปีงบที่ห่างจากปีงบที่ตรวจ interval_month/12 ปี · O = ตรวจครั้งเดียว (null = ไม่มีอีก)
     */
    public static function nextDate(array $rule, ?string $lastDate): ?string
    {
        if ($lastDate === null) {
            return null;
        }
        $kind = $rule['interval_kind'] ?? 'M';
        if ($kind === 'O') {
            return null;
        }
        if ($kind === 'F') {
            $years = max(1, intdiv((int)$rule['interval_month'], 12));
            return sprintf('%04d-10-01', self::fiscalYear($lastDate) + $years - 1);
        }
        return self::addMonths($lastDate, (int)$rule['interval_month']);
    }

    /**
     * วันแรกที่ตรวจฟรีได้อีกเมื่อเคยตรวจรายการนั้นใน HOSxP แล้ว (LabHistory)
     * $months = null: ทั่วไป ต้นปีงบถัดไป · มีค่า: ผู้ป่วยคลินิกพิเศษ + N เดือน
     */
    public static function nextAfterHistory(string $last, ?int $months): string
    {
        return $months === null ? sprintf('%04d-10-01', self::fiscalYear($last)) : self::addMonths($last, $months);
    }

    /** ข้อความเหตุผลที่ยังตรวจฟรีไม่ได้ (ขึ้นจอตู้ด้วย จึงไม่บอกว่าผู้ป่วยอยู่คลินิกอะไร) */
    public static function reasonText(?string $reason, ?int $months = null): ?string
    {
        switch ($reason) {
            case 'ROUND': return 'ยังไม่ครบรอบตรวจ';
            case 'FISCAL_YEAR': return 'ตรวจไปแล้วในปีงบประมาณนี้';
            case 'RECENT_MONTHS': return 'ตรวจไปแล้วภายใน ' . $months . ' เดือน';
        }
        return null;
    }

    /**
     * ตรวจกฎ 1 ข้อกับผู้ป่วย ณ วันรับบริการ
     * รอบตรวจผ่านเมื่อไม่เคยตรวจ หรือ $onDate >= nextDate() (แบบ O: เคยตรวจแล้วไม่ผ่าน)
     * ok_age รวมเกณฑ์ "เกิดก่อน พ.ศ." (born_before_be) ด้วย
     * $history = null (ปิดการเช็ก) หรือ ['last' => วันที่มีผลรายการนี้ใน HOSxP ครั้งล่าสุด, 'months' => null ทั่วไป | N คลินิกพิเศษ]
     * ok_interval ต้องผ่านทั้งรอบของกฎและประวัติ · ไม่ผ่าน: next_date = วันหลังกว่า, reason/last_date = ข้อที่ทำให้ได้วันนั้น
     */
    public static function checkRule(array $rule, array $patient, string $onDate, ?string $lastDate, ?array $history = null): array
    {
        // ไม่มีวันเกิดใน HOSxP = ตัดสินอายุไม่ได้ ถือว่าไม่ผ่านเกณฑ์อายุ
        $age = empty($patient['birthday']) ? null : self::ageAt($patient['birthday'], $onDate);
        $lastDate = $lastDate ?: null;
        $next = self::nextDate($rule, $lastDate);
        $reason = $lastDate === null || ($next !== null && $onDate >= $next) ? null : 'ROUND';
        $shownLast = $lastDate;
        $months = $history['months'] ?? null;
        if (!empty($history['last'])) {
            $again = self::nextAfterHistory($history['last'], $months);
            // ตรวจได้ครั้งเดียว (ROUND ที่ไม่มีวันถัดไป) ชนะเสมอ
            if ($onDate < $again && ($reason === null || ($next !== null && $again > $next))) {
                $next = $again;
                $shownLast = $history['last'];
                $reason = $months === null ? 'FISCAL_YEAR' : 'RECENT_MONTHS';
            }
        }
        $born = empty($rule['born_before_be'])
            || (!empty($patient['birthday']) && (int)substr($patient['birthday'], 0, 4) + 543 < (int)$rule['born_before_be']);
        return [
            'age' => $age,
            'ok_age' => $age !== null && $born && $age >= (int)$rule['age_min'] && ($rule['age_max'] === null || $age <= (int)$rule['age_max']),
            'ok_sex' => empty($rule['sex']) || (string)$rule['sex'] === (string)$patient['sex'],
            'ok_right' => $rule['right_group'] === 'ALL' || $rule['right_group'] === $patient['right_group'],
            // กลุ่มสิทธิ์ สปสช. (class_id): ว่าง = ไม่จำกัด · ไม่รู้กลุ่มของผู้ป่วย (เช็ก สปสช. ไม่ได้ / รายงานเคลม) = ผ่าน
            'ok_class' => empty($rule['nhso_class_id']) || !isset($patient['nhso_classes'])
                || in_array(strtoupper((string)$rule['nhso_class_id']), $patient['nhso_classes'], true),
            'ok_interval' => $reason === null,
            'ok_claim_code' => isset($rule['claim_code']) && trim((string)$rule['claim_code']) !== '',
            'next_date' => $next,
            'last_date' => $shownLast,
            'reason' => $reason,
            'reason_text' => self::reasonText($reason, $months),
        ];
    }

    /** ลำดับในกลุ่มเดียวกัน: กฎของรายการเองก่อนค่าตั้งต้นจาก Package (pkg_rule_id) แล้วตามเลขกฎ */
    private static function order(array $r): array
    {
        return [isset($r['pkg_rule_id']) ? 1 : 0, abs((int)$r['rule_id'])];
    }

    /** กฎที่มีผล ณ $onDate ของรายการ $itemCode เรียง: สิทธิ์ตรง -> ALL -> อื่นๆ แล้วกฎของรายการก่อนกฎ Package */
    public static function candidates(array $rules, string $itemCode, string $rightGroup, string $onDate): array
    {
        $out = array_values(array_filter($rules, function ($r) use ($itemCode, $onDate) {
            return $r['item_code'] === $itemCode
                && (int)$r['active'] === 1
                && $r['effective_from'] <= $onDate
                && ($r['effective_to'] === null || $r['effective_to'] >= $onDate);
        }));
        $rank = function ($r) use ($rightGroup) {
            if ($r['right_group'] === $rightGroup) {
                return 0;
            }
            return $r['right_group'] === 'ALL' ? 1 : 2;
        };
        usort($out, function ($a, $b) use ($rank) {
            return array_merge([$rank($a)], self::order($a)) <=> array_merge([$rank($b)], self::order($b));
        });
        return $out;
    }

    /** กฎแรกในลำดับที่ผ่าน อายุ เพศ สิทธิ์ กลุ่มสิทธิ์ สปสช. และรหัสเคลม (รอบตรวจตัดสินทีหลัง) */
    public static function pickRule(array $candidates, array $patient, string $onDate): ?array
    {
        foreach ($candidates as $r) {
            $c = self::checkRule($r, $patient, $onDate, null);
            if ($c['ok_age'] && $c['ok_sex'] && $c['ok_right'] && $c['ok_class'] && $c['ok_claim_code']) {
                return $r;
            }
        }
        return null;
    }

    /**
     * ผลเช็กสิทธิ์ สปสช. ซ้อนบนผล evaluate() (pure: ผู้เรียกส่งข้อมูลมาให้)
     * $itemServices = [item_code => [service_id ...]] รหัสบริการ สปสช. ที่จับคู่กับ lab ของรายการนั้น
     * $nhsoServices = null (เช็กไม่ได้) หรือ [service_id => ['start' => ?Y-m-d, 'end' => ?Y-m-d]] ของผู้ป่วย
     * รายการฟรี: unverified = เช็กไม่ได้ ใช้กฎ HOSxP · unmapped = ยังไม่จับคู่ ใช้กฎ HOSxP
     *            eligible = สปสช. มีรหัสที่ตรงและใช้ได้ ณ $onDate · ไม่มี = ย้ายไป nhsoDenied (ไม่ฟรี)
     */
    public static function applyNhso(array $ev, array $itemServices, ?array $nhsoServices, string $onDate): array
    {
        $free = [];
        $denied = [];
        foreach ($ev['free'] as $r) {
            $ids = $itemServices[$r['item_code']] ?? [];
            if ($nhsoServices === null) {
                $free[] = $r + ['nhso_status' => 'unverified', 'nhso_service_id' => null];
                continue;
            }
            if (!$ids) {
                $free[] = $r + ['nhso_status' => 'unmapped', 'nhso_service_id' => null];
                continue;
            }
            $hit = null;
            foreach ($ids as $id) {
                $s = $nhsoServices[$id] ?? null;
                if ($s && ($s['start'] === null || $s['start'] <= $onDate) && ($s['end'] === null || $s['end'] >= $onDate)) {
                    $hit = $id;
                    break;
                }
            }
            if ($hit !== null) {
                $free[] = $r + ['nhso_status' => 'eligible', 'nhso_service_id' => $hit];
            } else {
                $denied[] = $r + ['nhso_status' => 'not_eligible', 'nhso_service_id' => null, 'nhso_service_ids' => array_values($ids)];
            }
        }
        $ev['free'] = $free;
        $ev['nhsoDenied'] = $denied;
        return $ev;
    }

    /**
     * รายการที่ตู้แสดงให้ผู้ป่วย ณ $onDate
     * $lastDate(string $itemCode): ?string = วันตรวจรายการนั้นครั้งล่าสุด (เฉพาะ visit ตรวจสุขภาพ) ก่อน $onDate
     * $history(string $itemCode): ?array = ประวัติผลตรวจใน HOSxP ทุกแผนก (ดู checkRule) ไม่ส่ง = ไม่เช็ก
     * คืน ['age', 'free' => [rule...], 'notDue' => [rule + last_date + next_date + reason + reason_text ...]]
     */
    public static function evaluate(array $patient, string $onDate, array $rules, callable $lastDate, ?callable $history = null): array
    {
        $rules = array_values(array_filter($rules, function ($r) { return !empty($r['has_lab']); }));
        usort($rules, function ($a, $b) { return self::order($a) <=> self::order($b); });

        $free = [];
        $notDue = [];
        $seen = [];
        foreach ($rules as $r) {
            $item = $r['item_code'];
            if (isset($seen[$item])) {
                continue;
            }
            $seen[$item] = true;
            $pick = self::pickRule(self::candidates($rules, $item, $patient['right_group'], $onDate), $patient, $onDate);
            if ($pick === null) {
                continue;
            }
            $check = self::checkRule($pick, $patient, $onDate, $lastDate($item), $history ? $history($item) : null);
            if ($check['ok_interval']) {
                $free[] = $pick;
            } else {
                $notDue[] = $pick + array_intersect_key($check, ['last_date' => 1, 'next_date' => 1, 'reason' => 1, 'reason_text' => 1]);
            }
        }
        return ['age' => self::ageAt($patient['birthday'], $onDate), 'free' => $free, 'notDue' => $notDue];
    }
}
