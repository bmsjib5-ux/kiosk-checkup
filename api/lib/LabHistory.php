<?php
// เช็กประวัติตรวจใน HOSxP (ทุกแผนก) ก่อนให้ตรวจฟรี · ผู้ใช้อนุมัติ 22/12/2569
//   ทั่วไป: ตรวจรายการนั้นแล้วในปีงบเดียวกัน = ไม่ฟรีซ้ำ
//   ผู้ป่วยคลินิกพิเศษ (เบาหวาน ความดัน ฯลฯ): ตรวจแล้วภายใน N เดือน = ไม่ฟรีซ้ำ
// ค่าตั้งอยู่ใน checkup_setting · ตัดสินที่ Eligibility::checkRule ตัวเดียว (ตู้ / REST API / รายงานเคลม)

class LabHistory
{
    /** ใช้เมื่อฐานยังไม่มีแถวค่าตั้ง (ลงรุ่นใหม่แต่ยังไม่รัน migration) ค่าเดียวกับ database/003 */
    private const DEFAULTS = ['history_check' => '1', 'history_special_months' => '3', 'history_clinics' => ''];

    /** clinic_member_status ของ HOSxP: 2 = ตาย (บางฐานไม่ได้ลง discharge ไว้) */
    private const STATUS_DEAD = 2;

    /** ['enabled' => bool, 'months' => int, 'clinics' => [รหัส...] (ว่าง = ทุกคลินิก chronic = Y)] */
    public static function settings(): array
    {
        $v = self::DEFAULTS;
        foreach (Db::all('SELECT k, v FROM checkup_setting WHERE k IN (?, ?, ?)', array_keys(self::DEFAULTS)) as $r) {
            $v[$r['k']] = (string)$r['v'];
        }
        return [
            'enabled' => $v['history_check'] === '1',
            'months' => max(1, (int)$v['history_special_months']),
            'clinics' => array_values(array_filter(array_map('trim', explode(',', $v['history_clinics'])), 'strlen')),
        ];
    }

    public static function save(array $in, string $user): array
    {
        $months = $in['months'] ?? null;
        if (!is_numeric($months) || (int)$months != $months || $months < 1 || $months > 24) {
            throw new ApiError('VALIDATION', 'จำนวนเดือนต้องเป็น 1–24', 422);
        }
        $clinics = is_array($in['clinics'] ?? []) ? array_values(array_unique(array_map('strval', $in['clinics'] ?? []))) : ['?'];
        foreach ($clinics as $c) {
            if (!preg_match('/^[0-9A-Za-z]{1,10}$/', $c)) {
                throw new ApiError('VALIDATION', 'รหัสคลินิกไม่ถูกต้อง', 422);
            }
        }
        sort($clinics, SORT_STRING);
        $csv = implode(',', $clinics);
        if (strlen($csv) > 500) {
            throw new ApiError('VALIDATION', 'เลือกคลินิกมากเกินไป', 422);
        }
        $sql = Db::upsert('checkup_setting', ['k', 'v'], ['k'], ['v' => null]);
        foreach (['history_check' => !empty($in['enabled']) ? '1' : '0', 'history_special_months' => (string)(int)$months, 'history_clinics' => $csv] as $k => $v) {
            Db::exec($sql, [$k, $v]);
        }
        error_log('checkup history settings by ' . $user . ': ' . (!empty($in['enabled']) ? 'on' : 'off') . ', months ' . (int)$months . ', clinics ' . ($csv ?: '(chronic)'));
        return self::settings();
    }

    /** อ่านผลตรวจและทะเบียนคลินิกของผู้ป่วยรอบเดียว สำหรับวันรับบริการ $from ถึง $to · null = ปิดการเช็ก */
    public static function load(array $hns, string $from, string $to, array $map): ?array
    {
        $s = self::settings();
        if (!$s['enabled']) {
            return null;
        }
        // ผลที่เก่ากว่านี้ไม่มีผลกับเกณฑ์ใด: ต้นปีงบของวันแรก หรือย้อนไป N เดือน
        $since = min(sprintf('%04d-10-01', Eligibility::fiscalYear($from) - 1), Eligibility::addMonths($from, -$s['months']));
        $dates = Hosxp::labHistoryDates($hns, $since, $to, $map);
        return ['months' => $s['months'], 'dates' => $dates, 'members' => $dates ? Hosxp::specialClinicHns(array_keys($dates), $s['clinics']) : []];
    }

    /** ประวัติของรายการหนึ่ง ณ $onDate ในรูปที่ Eligibility::checkRule ใช้ */
    public static function of(?array $loaded, string $hn, string $item, string $onDate): ?array
    {
        if ($loaded === null) {
            return null;
        }
        $last = null;
        foreach ($loaded['dates'][$hn][$item] ?? [] as $d) {
            if ($d < $onDate) {
                $last = $d;
            }
        }
        return ['last' => $last, 'months' => self::isSpecial($loaded['members'][$hn] ?? [], $onDate) ? $loaded['months'] : null];
    }

    /** อยู่คลินิกพิเศษ ณ $onDate: ลงทะเบียนแล้ว และยังไม่จำหน่าย/เสียชีวิต (สถานะว่าง = ยังอยู่) */
    public static function isSpecial(array $members, string $onDate): bool
    {
        foreach ($members as $m) {
            $left = $m['discharge'] === 'Y' || $m['status'] === self::STATUS_DEAD;
            if (($m['regdate'] === null || $m['regdate'] <= $onDate) && (!$left || ($m['dchdate'] !== null && $m['dchdate'] > $onDate))) {
                return true;
            }
        }
        return false;
    }
}
