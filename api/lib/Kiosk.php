<?php
// ขั้นตอนของตู้: config / lookup / slots / book
// $session คือข้อมูลของตู้เครื่องนั้นใน PHP session (ส่งเป็น reference เพื่อทดสอบได้)

class Kiosk
{
    public static function config(): array
    {
        $cfg = App::config();
        $extras = array_map(function ($x) {
            return ['item_code' => $x['item_code'], 'item_name' => $x['item_name'], 'price' => (float)$x['price']];
        }, Db::all('SELECT item_code, item_name, price FROM checkup_extra WHERE active = 1 ORDER BY sort_order, item_code'));

        $out = [
            'hospital_name' => App::setting('hospital_name'),
            'location' => App::setting('location'),
            'today' => App::today(),
            'booking_months' => (int)$cfg['booking_months'],
            'extras' => $extras,
            'card_reader_url' => (string)$cfg['card_reader_url'],
            'demo' => null,
        ];
        if (App::demoAllowed($cfg)) {
            $demo = [];
            foreach (Db::all('SELECT cid FROM patient WHERE cid IS NOT NULL AND birthday IS NOT NULL ORDER BY hn LIMIT 10') as $r) {
                try {
                    $p = Patients::byCid($r['cid']);
                } catch (ApiError $e) {
                    continue; // เช่น เลขบัตรซ้ำหลาย HN
                }
                if (!$p) {
                    continue; // อ่าน HOSxP จากฐานตรง (hosxp_read = direct) แต่ผู้ป่วยตัวอย่างอยู่ในตารางจำลองเท่านั้น
                }
                $demo[] = ['cid' => $r['cid'], 'label' => $p['name'] . ' (' . Eligibility::ageAt($p['birthday'], App::today()) . ' ปี, ' . $p['right_group'] . ')'];
            }
            if (!empty($cfg['demo_unknown_cid'])) {
                $demo[] = ['cid' => $cfg['demo_unknown_cid'], 'label' => 'ไม่พบในระบบ (ทดสอบ)'];
            }
            $out['demo'] = ['patients' => $demo];
        }
        return $out;
    }

    private static function item(array $r): array
    {
        $out = [
            'rule_id' => $r['rule_id'],
            'item_code' => $r['item_code'],
            'item_name' => $r['item_name'],
            // Package ของ HOSxP ที่รายการนี้อยู่ (ckup_prog_id + ชื่อที่บันทึกไว้กับกฎ) ให้ตู้จัดกลุ่มแสดงได้
            'package_id' => isset($r['package_id']) ? (int)$r['package_id'] : null,
            'package_name' => isset($r['package_name']) && $r['package_name'] !== '' ? (string)$r['package_name'] : null,
            'need_fasting' => (int)$r['need_fasting'],
            'prep_note' => $r['prep_note'],
        ];
        // ผลเทียบกับ สปสช.: eligible / unmapped / unverified / not_eligible และรหัสบริการที่ใช้เคลม
        if (array_key_exists('nhso_status', $r)) {
            $out['nhso_status'] = $r['nhso_status'];
            $out['nhso_service_id'] = $r['nhso_service_id'];
        }
        return $out;
    }

    /** ผู้ป่วยจากเลขบัตร (ตรวจ checksum) ไม่พบ = PATIENT_NOT_FOUND ใช้ร่วมกับ REST API v1 */
    public static function patientByCid(string $cid): array
    {
        $cid = preg_replace('/\D/', '', $cid);
        if (!Patients::validCid($cid)) {
            throw new ApiError('CID_INVALID', 'เลขบัตรประชาชนไม่ถูกต้อง กรุณาตรวจสอบอีกครั้ง', 400);
        }
        $p = Patients::byCid($cid);
        if (!$p) {
            throw new ApiError('PATIENT_NOT_FOUND', 'ไม่พบข้อมูลในระบบโรงพยาบาล กรุณาติดต่อเจ้าหน้าที่', 404);
        }
        $p['cid'] = $cid; // ใช้เช็กสิทธิ์ สปสช. ฝั่งเซิร์ฟเวอร์เท่านั้น forKiosk() ไม่ส่งออก
        return $p;
    }

    public static function lookup(string $cid, array &$session): array
    {
        $session = [];
        return self::lookupPatient(self::patientByCid($cid), $session);
    }

    /** ผลสิทธิ์ของผู้ป่วยที่หาเจอแล้ว (REST API v1 ใช้เพื่อบันทึก HN ลง audit log ก่อนประเมินสิทธิ์) */
    public static function lookupPatient(array $p, array &$session): array
    {
        $session = [];
        $today = App::today();
        // เซิร์ฟเวอร์เช็ก สปสช. เอง เช็กไม่ได้ = ใช้กฎ HOSxP ต่อ (nhso.checked = false)
        $nhso = NhsoCheck::check($p['cid'] ?? '');
        $p = Patients::withNhso($p, $nhso);
        $ev = Patients::evaluate($p, $today, $nhso);
        $existing = Booking::activeFor($p['hn'], $today);

        $session = [
            'hn' => $p['hn'],
            'at' => time(),
            'free_rule_ids' => array_column($ev['free'], 'rule_id'),
            'nhso' => $nhso, // ใช้ซ้ำตอนจอง (ไม่มีข้อมูลรายบุคคล)
        ];
        return [
            'patient' => Patients::forKiosk($p, $ev['age']) + ['nhso' => Patients::nhsoPublic($nhso, $p)],
            'free' => array_map([self::class, 'item'], $ev['free']),
            'notDue' => array_map(function ($r) {
                return self::item($r) + ['last_date' => $r['last_date'], 'next_date' => $r['next_date'], 'reason' => $r['reason'], 'reason_text' => $r['reason_text']];
            }, $ev['notDue']),
            'nhsoDenied' => array_map(function ($r) {
                return self::item($r) + ['nhso_service_ids' => $r['nhso_service_ids']];
            }, $ev['nhsoDenied'] ?? []),
            'existing' => $existing ? Booking::slip($existing, $p) : null,
        ];
    }

    /** ช่วงวันที่ที่ตู้เลือกได้: พรุ่งนี้ ถึงสิ้นเดือนสุดท้ายของ booking_months */
    public static function window(): array
    {
        $today = new DateTimeImmutable(App::today());
        $months = (int)App::config()['booking_months'];
        return [
            $today->modify('+1 day')->format('Y-m-d'),
            $today->modify('first day of this month')->modify("+$months months")->modify('-1 day')->format('Y-m-d'),
        ];
    }

    public static function slots(string $ym): array
    {
        [$from, $to] = self::window();
        return array_values(array_map(function ($s) use ($from, $to) {
            $open = !$s['closed'] && $s['date'] >= $from && $s['date'] <= $to;
            return ['date' => $s['date'], 'period' => $s['period'], 'capacity' => $s['capacity'], 'left' => $open ? $s['left'] : 0, 'closed' => !$open];
        }, Slots::month($ym)));
    }

    public static function book(array &$session, array $in): array
    {
        $minutes = (int)App::config()['kiosk_session_minutes'];
        if (empty($session['hn']) || empty($session['at']) || time() - $session['at'] > $minutes * 60) {
            $session = [];
            throw new ApiError('SESSION_EXPIRED', 'หมดเวลาทำรายการ กรุณาเสียบบัตรใหม่อีกครั้ง', 401);
        }
        $slip = self::bookFor(Patients::byHn($session['hn']), $session['free_rule_ids'], $in, $session['nhso'] ?? null);
        $session = []; // จองแล้วจบรายการของผู้ป่วยคนนี้
        return $slip;
    }

    /**
     * จองให้ผู้ป่วย $p: เลือกได้เฉพาะรายการที่ฟรีวันนี้ ($freeRuleIdsToday) และยังฟรี ณ วันนัด
     * ใช้ร่วมกันระหว่างตู้ (session) และ REST API v1 (ส่งเลขบัตรมาทุกคำขอ)
     * $nhso = ผลเช็ก สปสช. (ตู้ใช้ของตอน lookup) · null = เช็กใหม่จาก $p['cid']
     */
    public static function bookFor(array $p, array $freeRuleIdsToday, array $in, ?array $nhso = null): array
    {
        $nhso = $nhso ?? NhsoCheck::check($p['cid'] ?? '');
        $p = Patients::withNhso($p, $nhso);
        $date = App::str($in, 'date');
        $period = App::str($in, 'period');
        [$from, $to] = self::window();
        if (!App::isDate($date) || $date < $from || $date > $to) {
            throw new ApiError('BAD_DATE', 'วันนัดไม่อยู่ในช่วงที่เปิดให้จอง', 400);
        }
        if (!Slots::validPeriod($period)) {
            throw new ApiError('BAD_DATE', 'ช่วงเวลาไม่ถูกต้อง', 400);
        }
        $ruleIds = array_values(array_unique(array_map('intval', (array)($in['ruleIds'] ?? []))));
        $extraCodes = array_values(array_unique(array_map('strval', (array)($in['extraCodes'] ?? []))));
        if (!$ruleIds && !$extraCodes) {
            throw new ApiError('NO_ITEMS', 'กรุณาเลือกรายการตรวจอย่างน้อย 1 รายการ', 400);
        }

        // ประเมินสิทธิ์ใหม่ ณ วันนัด (อายุคิด ณ วันรับบริการ)
        $atDate = Patients::evaluate($p, $date, $nhso); // สิทธิ์ สปสช. ต้องยังใช้ได้ ณ วันนัด
        $freeAtDate = [];
        foreach ($atDate['free'] as $r) {
            $freeAtDate[$r['item_code']] = $r;
        }
        $rules = [];
        foreach (Rules::forEligibility() as $r) {
            $rules[$r['rule_id']] = $r;
        }
        $items = [];
        $bad = [];
        foreach ($ruleIds as $id) {
            $r = $rules[$id] ?? null;
            if (!$r || !in_array($id, $freeRuleIdsToday, true) || !isset($freeAtDate[$r['item_code']])) {
                $bad[] = $r ? $r['item_name'] : "รายการ $id";
                continue;
            }
            $use = $freeAtDate[$r['item_code']]; // กฎที่มีผล ณ วันนัด
            $items[] = self::item($use) + ['free' => true];
        }
        if ($bad) {
            throw new ApiError('ITEM_NOT_ELIGIBLE', 'รายการต่อไปนี้ไม่ได้รับสิทธิ์ตรวจฟรีในวันนัดที่เลือก: ' . implode(', ', $bad), 409, ['items' => $bad]);
        }
        if ($extraCodes) {
            $in = implode(',', array_fill(0, count($extraCodes), '?'));
            $found = Db::all("SELECT item_code, item_name, price FROM checkup_extra WHERE active = 1 AND item_code IN ($in) ORDER BY sort_order", $extraCodes);
            if (count($found) !== count($extraCodes)) {
                throw new ApiError('BAD_REQUEST', 'รายการเสริมไม่ถูกต้อง', 400);
            }
            foreach ($found as $x) {
                $items[] = ['item_code' => $x['item_code'], 'item_name' => $x['item_name'], 'package_id' => null, 'package_name' => null, 'free' => false, 'price' => (float)$x['price'], 'need_fasting' => 0, 'prep_note' => null];
            }
        }

        $booking = Booking::book($p['hn'], $p['right_group'], $items, $date, $period);
        return Booking::slip($booking, $p);
    }
}
