<?php
// จุดเดียวที่อ่านตารางหลักของ HOSxP (อ่านอย่างเดียว)
// โครงสร้างตาม HOSxP v3 ถ้าย้ายไป HOSxP XE ให้แก้คิวรีในไฟล์นี้ไฟล์เดียว
// ห้ามเขียนลงตาราง HOSxP จากที่นี่ ยกเว้น writeAppointment เมื่อทีม HOSxP อนุมัติแล้ว

class Hosxp
{
    /** การเชื่อมต่อ BMS Session ของเจ้าหน้าที่ที่ล็อกอินอยู่ (null = อ่านฐานตรงผ่าน Db เหมือนตู้) */
    private static ?array $bms = null;

    /** อ่านจากฐานตรงทดสอบ (hosxp_direct) แทน ใช้เฉพาะหน้าตั้งค่า Package เมื่อเลือกแหล่ง "ฐานตรงทดสอบ" */
    private static bool $direct = false;

    /** หน้าเจ้าหน้าที่ในโหมด hosxp_read = 'bms' ที่ยังไม่ได้เชื่อมต่อ BMS Session: ห้ามอ่านจากที่อื่นแทน */
    private static bool $needSession = false;

    /** หน้าเจ้าหน้าที่ที่ล็อกอินด้วย BMS Session เรียกก่อนอ่าน HOSxP ตู้ไม่เรียก จึงอ่านฐานตรงเสมอ */
    public static function useBms(?array $conn): void
    {
        self::$bms = $conn;
        self::$direct = false;
        self::$needSession = false;
    }

    /** สลับไปอ่านฐานตรงทดสอบ (HosxpDirect) ในคำขอนี้ */
    public static function useDirect(bool $on = true): void
    {
        self::$direct = $on;
    }

    /**
     * config hosxp_read = 'direct': ทุกหน้า (เจ้าหน้าที่ ตู้ REST API) อ่านตาราง HOSxP จากฐานตรง (hosxp_direct)
     * แทนตารางจำลองใน checkup_ และแทน BMS Session (18/12/2569 ผู้ใช้ขอ) · ไม่ได้ตั้ง hosxp_direct = ไม่มีผล
     */
    public static function directForced(): bool
    {
        return (App::config()['hosxp_read'] ?? '') === 'direct' && HosxpDirect::configured();
    }

    /** ตู้/REST ไม่มี BMS Session ของเจ้าหน้าที่: ทั้ง 'direct' และ 'bms' อ่านฐานตรง */
    public static function kioskDirect(): bool
    {
        return in_array(App::config()['hosxp_read'] ?? '', ['direct', 'bms'], true) && HosxpDirect::configured();
    }

    /** config hosxp_read = 'bms' (ผู้ใช้ขอ 23/12/2569): หน้าเจ้าหน้าที่อ่าน HOSxP ผ่าน BMS Session เท่านั้น ฐานตรงใช้เขียนอย่างเดียว */
    public static function sessionOnly(): bool
    {
        return (App::config()['hosxp_read'] ?? '') === 'bms';
    }

    /** ตั้งแหล่งอ่านของหน้าเจ้าหน้าที่ในโหมด session อย่างเดียว · $conn null = ล็อกอินด้วยรหัสผ่าน (อ่าน HOSxP ไม่ได้) */
    public static function useSessionOnly(?array $conn): void
    {
        self::useBms($conn);
        self::$needSession = $conn === null;
        HosxpDirect::useSession($conn);
    }

    public static function needSessionError(): ApiError
    {
        return new ApiError('BMS_NEEDED', 'ส่วนนี้อ่านข้อมูล HOSxP ผ่าน BMS Session เท่านั้น กรุณาเชื่อมต่อด้วย bms-session-id ก่อน', 403);
    }

    /** 'direct' = ฐานตรงทดสอบ, 'bms' = อ่านผ่าน BMS Session, 'db' = อ่านฐานตรง, 'none' = ต้องเชื่อมต่อ BMS Session ก่อน */
    public static function source(): string
    {
        return self::$direct ? 'direct' : (self::$bms ? 'bms' : (self::$needSession ? 'none' : 'db'));
    }

    /** คิวรีตาราง HOSxP (ใช้ ? เป็นพารามิเตอร์ทั้งสองทาง) SQL ต้องใช้ได้ทั้ง MySQL และ PostgreSQL และห้าม DISTINCT */
    private static function rows(string $sql, array $params = []): array
    {
        if (self::$direct) {
            return HosxpDirect::select($sql, $params);
        }
        if (self::$needSession) {
            throw self::needSessionError();
        }
        return self::$bms ? BmsSession::query(self::$bms, $sql, $params) : Db::all($sql, $params);
    }

    /**
     * วันที่จาก HOSxP เป็น Y-m-d เสมอ (ผ่าน BMS Session อาจได้ ISO แบบ 2026-01-11T17:00:00.000Z = 12 ม.ค. เวลาไทย)
     */
    public static function dateOnly($v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $v = (string)$v;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return $v;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T.*(Z|[+-]\d{2}:?\d{2})$/', $v)) {
            $d = new DateTime($v);
            $d->setTimezone(new DateTimeZone(date_default_timezone_get()));
            return $d->format('Y-m-d');
        }
        return substr($v, 0, 10);
    }

    private static function patientRow(array $r): array
    {
        $r['birthday'] = self::dateOnly($r['birthday'] ?? null);
        $r['hn'] = (string)$r['hn'];
        return $r;
    }

    private static function in(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    /**
     * lab ใน HOSxP ที่ผูกกับรายการตรวจ (checkup_rule_lab อยู่ฝั่งระบบตู้ ไม่ JOIN ข้ามไปฐาน HOSxP)
     * คืน [lab_items_code => [item_code, ...]]
     */
    private static function labMap(?string $itemCode = null): array
    {
        $sql = 'SELECT item_code, lab_items_code FROM checkup_rule_lab';
        $rows = $itemCode === null ? Db::all($sql) : Db::all($sql . ' WHERE item_code = ?', [$itemCode]);
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['lab_items_code']][] = $r['item_code'];
        }
        return $map;
    }

    /** ผู้ป่วยที่ยังมีชีวิตตามเลขบัตร (อ่านสูงสุด 2 แถว พอให้รู้ว่ามี HN ซ้ำ) */
    public static function findPatientsByCid(string $cid): array
    {
        return array_map([self::class, 'patientRow'], self::rows(
            "SELECT p.hn, p.pname, p.fname, p.lname, p.birthday, p.sex, p.pttype, t.hipdata_code
               FROM patient p
               LEFT JOIN pttype t ON t.pttype = p.pttype
              WHERE p.cid = ? AND (p.death IS NULL OR p.death <> 'Y')
              ORDER BY p.hn
              LIMIT 2",
            [$cid]
        ));
    }

    public static function findPatientByHn(string $hn): ?array
    {
        $rows = self::rows(
            "SELECT p.hn, p.pname, p.fname, p.lname, p.birthday, p.sex, p.pttype, t.hipdata_code
               FROM patient p
               LEFT JOIN pttype t ON t.pttype = p.pttype
              WHERE p.hn = ?",
            [$hn]
        );
        return $rows ? self::patientRow($rows[0]) : null;
    }

    /** เลขบัตรของ HN (ฝั่งเซิร์ฟเวอร์เท่านั้น ใช้เช็กสิทธิ์ สปสช. ตอนเจ้าหน้าที่ค้นด้วย HN · ไม่ส่งออกเบราว์เซอร์) */
    public static function cidByHn(string $hn): ?string
    {
        $r = self::rows('SELECT cid FROM patient WHERE hn = ?', [$hn]);
        $cid = $r ? trim((string)$r[0]['cid']) : '';
        return $cid !== '' ? $cid : null;
    }

    /** ชื่อผู้ป่วยหลาย HN (หน้ารายชื่อผู้จอง) ผ่าน BMS Session ชื่ออาจถูกปิดบัง ได้แค่คำนำหน้า */
    public static function namesByHn(array $hns): array
    {
        if (!$hns) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_values($hns), 500) as $chunk) {
            foreach (self::rows('SELECT hn, pname, fname, lname FROM patient WHERE hn IN (' . self::in($chunk) . ')', $chunk) as $r) {
                $out[(string)$r['hn']] = trim($r['pname'] . $r['fname'] . ' ' . $r['lname']);
            }
        }
        return $out;
    }

    /** รหัสแผนก (ovst.main_dep) ของ visit ตรวจสุขภาพตามสิทธิ์ ถ้ายังไม่ตั้งค่า ระบบหยุดทำงานแทนการเดา */
    public static function checkupDepartments(): array
    {
        $deps = array_values(array_filter(array_map('trim', explode(',', App::setting('checkup_departments')))));
        if (!$deps) {
            throw new ApiError('CONFIG', 'ระบบยังไม่ได้ตั้งค่าแผนกตรวจสุขภาพ กรุณาติดต่อเจ้าหน้าที่', 500);
        }
        return $deps;
    }

    /**
     * วันที่สั่ง lab ของรายการตรวจ $itemCode ครั้งล่าสุดก่อน $before นับเฉพาะ visit ตรวจสุขภาพ
     * $labCodes = lab ของรายการ (Rules::labCodesOf รวมรายการจากเงื่อนไข Package) null = อ่าน checkup_rule_lab
     */
    public static function lastCheckupLabDate(string $hn, string $itemCode, string $before, ?array $labCodes = null): ?string
    {
        $deps = self::checkupDepartments();
        $codes = $labCodes === null ? array_keys(self::labMap($itemCode)) : array_values(array_map('intval', $labCodes));
        if (!$codes) {
            return null;
        }
        $rows = self::rows(
            'SELECT MAX(h.order_date) AS d
               FROM lab_head h
               JOIN lab_order o ON o.lab_order_number = h.lab_order_number
               JOIN ovst v      ON v.vn = h.vn
              WHERE h.hn = ? AND o.lab_items_code IN (' . self::in($codes) . ') AND h.order_date < ? AND v.main_dep IN (' . self::in($deps) . ')',
            array_merge([$hn], $codes, [$before], $deps)
        );
        return self::dateOnly($rows[0]['d'] ?? null);
    }

    /**
     * วันที่สั่ง lab ตรวจสุขภาพทั้งหมดก่อน $before ของหลาย HN ในครั้งเดียว (รายงานเคลม)
     * คืน [hn][item_code] = [วันที่เรียงจากเก่าไปใหม่]
     */
    public static function checkupLabDates(array $hns, string $before, ?array $map = null): array
    {
        $hns = array_values(array_unique($hns));
        $map = $map ?? self::labMap();
        if (!$hns || !$map) {
            return [];
        }
        $deps = self::checkupDepartments();
        $codes = array_keys($map);
        $out = [];
        foreach (array_chunk($hns, 500) as $chunk) {
            $rows = self::rows(
                'SELECT h.hn, o.lab_items_code, h.order_date AS d
                   FROM lab_head h
                   JOIN lab_order o ON o.lab_order_number = h.lab_order_number
                   JOIN ovst v      ON v.vn = h.vn
                  WHERE h.hn IN (' . self::in($chunk) . ') AND o.lab_items_code IN (' . self::in($codes) . ')
                    AND h.order_date < ? AND v.main_dep IN (' . self::in($deps) . ')
                  GROUP BY h.hn, o.lab_items_code, h.order_date',
                array_merge($chunk, $codes, [$before], $deps)
            );
            foreach ($rows as $r) {
                $d = self::dateOnly($r['d']);
                foreach ($map[(int)$r['lab_items_code']] ?? [] as $item) {
                    $out[(string)$r['hn']][$item][$d] = $d;
                }
            }
        }
        foreach ($out as &$items) {
            foreach ($items as &$dates) {
                ksort($dates);
                $dates = array_values($dates);
            }
        }
        return $out;
    }

    /**
     * วันที่มีผลตรวจแล้วของแต่ละรายการ จากทุกแผนกใน HOSxP ตั้งแต่ $from ถึงก่อน $before (LabHistory)
     * นับเฉพาะที่ยืนยันแล้วและมีผล (ใบ Lab ของ HOSxP เก็บแถวว่างของรายการที่ไม่ได้ตรวจด้วย)
     * คืน [hn][item_code] = [วันที่เรียงจากเก่าไปใหม่]
     */
    public static function labHistoryDates(array $hns, string $from, string $before, array $map): array
    {
        $hns = array_values(array_unique(array_map('strval', $hns)));
        if (!$hns || !$map) {
            return [];
        }
        $codes = array_keys($map);
        $out = [];
        foreach (array_chunk($hns, 500) as $chunk) {
            $rows = self::rows(
                'SELECT h.hn, o.lab_items_code, h.order_date AS d
                   FROM lab_head h
                   JOIN lab_order o ON o.lab_order_number = h.lab_order_number
                  WHERE h.hn IN (' . self::in($chunk) . ') AND h.order_date >= ? AND h.order_date < ?
                    AND o.lab_items_code IN (' . self::in($codes) . ") AND o.confirm = 'Y' AND TRIM(o.lab_order_result) <> ''
                  GROUP BY h.hn, o.lab_items_code, h.order_date",
                array_merge($chunk, [$from, $before], $codes)
            );
            foreach ($rows as $r) {
                $d = self::dateOnly($r['d']);
                foreach ($map[(int)$r['lab_items_code']] ?? [] as $item) {
                    $out[(string)$r['hn']][$item][$d] = $d;
                }
            }
        }
        foreach ($out as &$items) {
            foreach ($items as &$dates) {
                ksort($dates);
                $dates = array_values($dates);
            }
            unset($dates);
            ksort($items);
        }
        unset($items);
        return $out;
    }

    /**
     * ทะเบียนคลินิกพิเศษของผู้ป่วย: [hn => [['regdate', 'dchdate', 'discharge', 'status'], ...]]
     * $clinics ว่าง = ทุกคลินิกที่ clinic.chronic = 'Y' · ฐานไม่มีตาราง/คอลัมน์นี้ = ถือว่าไม่มีใครอยู่คลินิกพิเศษ
     */
    public static function specialClinicHns(array $hns, array $clinics): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('strval', $hns))), 500) as $chunk) {
            $rows = self::tryRows(
                'SELECT m.hn, m.regdate, m.dchdate, m.discharge, m.clinic_member_status_id
                   FROM clinicmember m JOIN clinic c ON c.clinic = m.clinic
                  WHERE m.hn IN (' . self::in($chunk) . ') AND ' . ($clinics ? 'm.clinic IN (' . self::in($clinics) . ')' : "c.chronic = 'Y'"),
                array_merge($chunk, $clinics)
            );
            foreach ($rows ?? [] as $r) {
                $out[(string)$r['hn']][] = ['regdate' => self::dateOnly($r['regdate']), 'dchdate' => self::dateOnly($r['dchdate']),
                    'discharge' => strtoupper(trim((string)$r['discharge'])), 'status' => (int)$r['clinic_member_status_id']];
            }
        }
        return $out;
    }

    /** คลินิกให้เลือกในการ์ดตั้งค่าเช็กประวัติ (null = ฐานนี้ไม่มีช่อง clinic.chronic) */
    public static function chronicClinicOptions(): ?array
    {
        $rows = self::tryRows('SELECT clinic, name, chronic, active_status FROM clinic ORDER BY clinic');
        if ($rows === null) {
            return null;
        }
        return array_map(function ($r) {
            return ['code' => trim((string)$r['clinic']), 'name' => trim((string)$r['name']), 'chronic' => self::yn($r['chronic']), 'active' => $r['active_status'] !== 'N'];
        }, $rows);
    }

    /**
     * lab ตรวจสุขภาพในช่วงวันที่ (รายงานเคลม) 1 แถวต่อ visit ต่อรายการตรวจ
     * all_confirmed = 1 เมื่อ lab ที่ผูกกับรายการและสั่งใน visit นั้นยืนยันผลครบทุกตัว
     * ผ่าน BMS Session อ่านทีละเดือน (คำตอบเกิน ~1.2 MB ถูกตัด และคำสั่งนานเกิน ~10 วินาทีขาด)
     */
    public static function checkupLabRows(string $from, string $to, ?array $map = null): array
    {
        $deps = self::checkupDepartments();
        $map = $map ?? self::labMap(); // [lab => [item_code]] จาก Rules::labMapOf (รวมรายการจากเงื่อนไข Package)
        if (!$map) {
            return [];
        }
        $codes = array_keys($map);
        $ranges = [[$from, $to]];
        if (self::$bms) {
            $ranges = [];
            for ($s = $from; $s <= $to; $s = date('Y-m-d', strtotime(date('Y-m-01', strtotime($s)) . ' +1 month'))) {
                $ranges[] = [$s, min($to, date('Y-m-t', strtotime($s)))];
            }
        }
        $agg = [];
        foreach ($ranges as [$a, $b]) {
            $rows = self::rows(
                'SELECT v.vn, v.hn, h.order_date AS service_date, p.pname, p.fname, p.lname, p.birthday, p.sex,
                        t.hipdata_code, o.lab_items_code,
                        MIN(CASE WHEN o.confirm = \'Y\' THEN 1 ELSE 0 END) AS all_confirmed
                   FROM lab_head h
                   JOIN lab_order o   ON o.lab_order_number = h.lab_order_number
                   JOIN ovst v        ON v.vn = h.vn
                   JOIN patient p     ON p.hn = v.hn
                   LEFT JOIN pttype t ON t.pttype = v.pttype
                  WHERE h.order_date BETWEEN ? AND ? AND o.lab_items_code IN (' . self::in($codes) . ') AND v.main_dep IN (' . self::in($deps) . ')
                  GROUP BY v.vn, v.hn, h.order_date, p.pname, p.fname, p.lname, p.birthday, p.sex, t.hipdata_code, o.lab_items_code',
                array_merge([$a, $b], $codes, $deps)
            );
            foreach ($rows as $r) {
                $date = self::dateOnly($r['service_date']);
                foreach ($map[(int)$r['lab_items_code']] ?? [] as $item) {
                    $key = $r['vn'] . '|' . $date . '|' . $item;
                    $conf = (int)$r['all_confirmed'];
                    if (isset($agg[$key])) {
                        $agg[$key]['all_confirmed'] = min($agg[$key]['all_confirmed'], $conf);
                        continue;
                    }
                    $agg[$key] = [
                        'vn' => (string)$r['vn'], 'hn' => (string)$r['hn'], 'service_date' => $date,
                        'pname' => $r['pname'], 'fname' => $r['fname'], 'lname' => $r['lname'],
                        'birthday' => self::dateOnly($r['birthday']), 'sex' => $r['sex'],
                        'hipdata_code' => $r['hipdata_code'], 'item_code' => $item, 'all_confirmed' => $conf,
                    ];
                }
            }
        }
        $out = array_values($agg);
        usort($out, function ($x, $y) {
            return [$x['service_date'], $x['hn'], $x['item_code']] <=> [$y['service_date'], $y['hn'], $y['item_code']];
        });
        return $out;
    }

    /**
     * คอลัมน์ที่มีจริงของตาราง HOSxP ที่ระบุ (ตรวจโครงสร้างในแท็บการเชื่อมต่อ) คืน [ตาราง => [คอลัมน์ => true]] ชื่อเป็นตัวเล็ก
     * อ่าน information_schema ของฐานที่ต่ออยู่ (MySQL = DATABASE(), PostgreSQL = current_schema())
     */
    public static function tableColumns(array $tables): array
    {
        if (!$tables) {
            return [];
        }
        if (self::$direct) {
            $pg = HosxpDirect::driver() === 'pgsql';
        } elseif (self::$bms) {
            $v = self::rows('SELECT version() AS v');
            $pg = stripos((string)($v[0]['v'] ?? ''), 'postgres') !== false;
        } else {
            $pg = Db::isPg();
        }
        $in = implode(',', array_fill(0, count($tables), '?'));
        $sql = $pg
            ? "SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = current_schema() AND table_name IN ($in)"
            : "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($in)";
        $out = [];
        foreach (self::rows($sql, array_values($tables)) as $r) {
            $r = array_change_key_case($r, CASE_LOWER);
            $out[strtolower((string)$r['t'])][strtolower((string)$r['c'])] = true;
        }
        return $out;
    }

    /** ทดสอบอ่าน HOSxP ทางที่ใช้อยู่ (แท็บการเชื่อมต่อ) */
    public static function ping(): array
    {
        $t = microtime(true);
        $rows = self::rows('SELECT COUNT(*) AS n FROM lab_items');
        return ['source' => self::source(), 'lab_items' => (int)($rows[0]['n'] ?? 0), 'ms' => (int)round((microtime(true) - $t) * 1000)];
    }

    /** วันหยุดราชการ/โรงพยาบาลจากตาราง holiday */
    public static function holidays(string $from, string $to): array
    {
        return array_map([self::class, 'dateOnly'], array_column(self::rows('SELECT holiday_date FROM holiday WHERE holiday_date BETWEEN ? AND ?', [$from, $to]), 'holiday_date'));
    }

    public static function searchLabItems(string $q): array
    {
        $q = trim($q);
        if ($q === '') {
            return [];
        }
        $params = ['%' . $q . '%'];
        $sql = 'SELECT lab_items_code, lab_items_name FROM lab_items WHERE lab_items_name LIKE ?';
        if (ctype_digit($q)) {
            $sql .= ' OR lab_items_code = ?';
            $params[] = (int)$q;
        }
        return self::rows($sql . ' ORDER BY lab_items_name LIMIT 30', $params);
    }

    public static function labItemNames(array $codes): array
    {
        if (!$codes) {
            return [];
        }
        $codes = array_values(array_map('intval', $codes));
        $out = [];
        foreach (self::rows('SELECT lab_items_code, lab_items_name FROM lab_items WHERE lab_items_code IN (' . self::in($codes) . ')', $codes) as $r) {
            $out[(int)$r['lab_items_code']] = $r['lab_items_name'];
        }
        return $out;
    }

    // ====================== Package ตรวจสุขภาพ (ckup_prog) ======================

    /** ชนิดรายการใน Package (ckup_prog_detail_type_id) ที่ระบบนี้รู้จัก */
    public const ITEM_TYPES = [1 => 'ค่าบริการ', 2 => 'Lab', 3 => 'Lab Group', 4 => 'X-Ray'];

    private static function trimRow(array $r): array
    {
        foreach ($r as $k => $v) {
            if (is_string($v)) {
                $r[$k] = trim($v); // PostgreSQL char(n) เติมช่องว่างท้าย
            }
        }
        return $r;
    }

    /** ชื่อกลุ่ม Lab + lab ในกลุ่ม [code => ['name' => ..., 'labs' => [[code, name], ...]]] */
    public static function labGroups(array $codes): array
    {
        $codes = array_values(array_unique(array_map('intval', $codes)));
        if (!$codes) {
            return [];
        }
        // listed = สมาชิก Profile ใน lab_items_sub_group_list (lab ที่กลุ่มหลักเป็นกลุ่มอื่น) · บางฐานไม่มีตารางนี้ = ข้าม
        [$groups, $rows, $listed] = BmsSession::parallel([
            function () use ($codes) { return self::rows('SELECT lab_items_sub_group_code, lab_items_sub_group_name FROM lab_items_sub_group WHERE lab_items_sub_group_code IN (' . self::in($codes) . ')', $codes); },
            function () use ($codes) { return self::rows('SELECT lab_items_code, lab_items_name, lab_items_sub_group_code FROM lab_items WHERE lab_items_sub_group_code IN (' . self::in($codes) . ') ORDER BY lab_items_code', $codes); },
            function () use ($codes) {
                return self::tryRows('SELECT s.lab_items_sub_group_code, l.lab_items_code, l.lab_items_name FROM lab_items_sub_group_list s'
                    . ' JOIN lab_items l ON l.lab_items_code = s.lab_items_code WHERE s.lab_items_sub_group_code IN (' . self::in($codes) . ')', $codes);
            },
        ]);
        $out = [];
        foreach ($groups as $r) {
            $out[(int)$r['lab_items_sub_group_code']] = ['name' => trim((string)$r['lab_items_sub_group_name']), 'labs' => []];
        }
        foreach (array_merge($rows, $listed ?? []) as $r) {
            $g = (int)$r['lab_items_sub_group_code'];
            if (isset($out[$g])) {
                $out[$g]['labs'][(int)$r['lab_items_code']] = ['lab_items_code' => (int)$r['lab_items_code'], 'lab_items_name' => trim((string)$r['lab_items_name'])];
            }
        }
        foreach ($out as &$g) {
            ksort($g['labs']);
            $g['labs'] = array_values($g['labs']);
        }
        unset($g);
        return $out;
    }

    private static function namesByCode(string $table, string $codeCol, string $nameCol, array $codes, bool $numeric = true): array
    {
        $codes = array_values(array_unique($numeric ? array_map('intval', $codes) : array_map('strval', $codes)));
        if (!$codes) {
            return [];
        }
        $out = [];
        try {
            foreach (self::rows("SELECT $codeCol AS c, $nameCol AS n FROM $table WHERE $codeCol IN (" . self::in($codes) . ')', $codes) as $r) {
                $out[$numeric ? (int)$r['c'] : trim((string)$r['c'])] = trim((string)$r['n']);
            }
        } catch (Throwable $e) {
            // ตารางชื่อรายการเสริม (เช่น nondrugitems) อาจไม่มีในบางฐาน: แสดงรหัสแทนชื่อ
        }
        return $out;
    }

    // ---------- นัดตรวจสุขภาพจาก ckup_pre_* (หน้าเจ้าหน้าที่) · SQL ชุดเดียวกับ HosxpClient.preVisits ใน staff/hosxp.js ----------

    /** ชื่อสถานะสำรองเมื่อฐานไม่มีตาราง ckup_visit_status_type */
    public const STATUS_NAMES = [1 => 'รอส่งตรวจ', 2 => 'กำลังตรวจ', 3 => 'รอผล', 4 => 'รายงานผล'];

    private const PRE_VISIT_COLS = 'ckup_pre_visit_id, patient_hn, ckup_pre_visit_vstdate, ckup_pre_visit_vsttime, ckup_pre_visit_prog_id,
        ckup_pre_visit_prog_list, pttype, ckup_visit_status_type_id, ckup_ovst_id, ckup_pre_lab_order_number, ckup_pre_lab_order_num_list, ckup_pre_visit_note,
        ckup_pre_visit_add_date';

    /** อ่าน ckup_pre_visit ตามเงื่อนไข: ลองรวมช่องเสริม oapp_id ก่อน ฐานที่ไม่มีช่องอ่านใหม่โดยไม่มี */
    private static function preVisitRows(string $where, array $params, string $order = 'ckup_pre_visit_vstdate, ckup_pre_visit_vsttime, ckup_pre_visit_id'): array
    {
        $sql = 'SELECT ' . self::PRE_VISIT_COLS . '%s FROM ckup_pre_visit WHERE ' . $where . ' ORDER BY ' . $order;
        return self::tryRows(sprintf($sql, ', oapp_id'), $params) ?? self::rows(sprintf($sql, ''), $params);
    }

    /** แถวจาก $sql ที่มี {in} แทนที่ด้วยรายการค่า แบ่งก้อนละ 500 (/api/sql รับ 500 ค่าต่อคำสั่ง วัดจริง 23/12/2569) */
    private static function rowsIn(string $sql, array $values, bool $try = false): ?array
    {
        $out = [];
        foreach (array_chunk(array_values($values), 500) as $chunk) {
            $q = str_replace('{in}', self::in($chunk), $sql);
            $rows = $try ? self::tryRows($q, $chunk) : self::rows($q, $chunk);
            if ($rows === null) {
                return null;
            }
            $out = array_merge($out, $rows);
        }
        return $out;
    }

    private static function intList($csv): array
    {
        return array_values(array_filter(array_map('intval', preg_split('/\s*,\s*/', trim((string)$csv))), function ($v) { return $v > 0; }));
    }

    /** ประกอบแถว ckup_pre_visit เป็นรูปแบบที่หน้าเจ้าหน้าที่ใช้ (ดูหัวข้อ Interfaces ในแผน) */
    private static function shapePreVisits(array $rows, bool $withItems, bool $withSheets = true): array
    {
        if (!$rows) {
            return [];
        }
        $rows = array_map([self::class, 'trimRow'], $rows);
        $nums = [];
        $progs = [];
        foreach ($rows as $r) {
            $list = self::intList($r['ckup_pre_lab_order_num_list'] ?? '');
            if (!$list && (int)($r['ckup_pre_lab_order_number'] ?? 0) > 0) {
                $list = [(int)$r['ckup_pre_lab_order_number']];
            }
            if (!$withSheets && (int)($r['oapp_id'] ?? 0) > 0) {
                $list = []; // ไม่ใช้ใบ Lab และรู้เลขใบนัดแล้ว = ไม่ต้องอ่านหัวใบ
            }
            foreach ($list as $n) {
                $nums[$n] = $n;
            }
            foreach (array_merge([(int)($r['ckup_pre_visit_prog_id'] ?? 0)], self::intList($r['ckup_pre_visit_prog_list'] ?? '')) as $pid) {
                if ($pid > 0) {
                    $progs[$pid] = $pid;
                }
            }
        }
        $nums = array_values($nums);
        [$progNames, $statusRows, $names, $pttypeNames, $headRows, $serviceRows] = BmsSession::parallel([
            function () use ($progs) { return self::namesByCode('ckup_prog', 'ckup_prog_id', 'ckup_prog_name', array_values($progs)); },
            function () { return self::tryRows('SELECT ckup_visit_status_type_id, ckup_visit_status_type_name FROM ckup_visit_status_type') ?? []; },
            function () use ($rows) { return self::namesByHn(array_values(array_unique(array_map(function ($r) { return (string)$r['patient_hn']; }, $rows)))); },
            function () use ($rows) { return self::namesByCode('pttype', 'pttype', 'name', array_values(array_filter(array_map(function ($r) { return (string)$r['pttype']; }, $rows), 'strlen')), false); },
            function () use ($nums) { return self::rowsIn('SELECT ckup_pre_lab_order_number, form_name, oapp_id, vn FROM ckup_pre_lab_head WHERE ckup_pre_lab_order_number IN ({in})', $nums); },
            function () use ($nums, $withSheets) {
                return !$withSheets ? [] : self::rowsIn('SELECT ckup_pre_lab_order_service_id, ckup_pre_lab_order_number, lab_order_type, lab_code, lab_name, price FROM ckup_pre_lab_order_service
                                      WHERE ckup_pre_lab_order_number IN ({in}) ORDER BY ckup_pre_lab_order_service_id', $nums);
            },
        ]);
        $statusNames = self::STATUS_NAMES;
        foreach ($statusRows as $s) {
            $statusNames[(int)$s['ckup_visit_status_type_id']] = trim((string)$s['ckup_visit_status_type_name']);
        }
        $statusNames[1] = self::STATUS_NAMES[1]; // HOSxP เรียก "รอตรวจ" หน้าจอนี้ใช้ "รอส่งตรวจ" (ผู้ใช้ขอ 21/12/2569) คู่กับ staff/hosxp.js
        $heads = [];
        $services = [];
        foreach ($headRows as $h) {
            $heads[(int)$h['ckup_pre_lab_order_number']] = self::trimRow($h);
        }
        foreach ($serviceRows as $sv) {
            $services[(int)$sv['ckup_pre_lab_order_number']][] = self::trimRow($sv);
        }
        // วันและช่วงเวลานัดจากใบนัด oapp + สถานะนัด/ยืนยันนัด (nexttime_end / oapp_confirm_* อาจไม่มีในฐานรุ่นเก่า)
        $oappIds = [];
        foreach ($rows as $r) {
            $id = (int)($r['oapp_id'] ?? 0);
            foreach (self::intList($r['ckup_pre_lab_order_num_list'] ?? '') ?: [(int)($r['ckup_pre_lab_order_number'] ?? 0)] as $n) {
                $id = $id ?: (int)($heads[$n]['oapp_id'] ?? 0);
            }
            if ($id > 0) {
                $oappIds[$id] = $id;
            }
        }
        $oapps = [];
        if ($oappIds) {
            $sql = 'SELECT oapp_id, nextdate, nexttime%s FROM oapp WHERE oapp_id IN ({in})';
            $ids = array_values($oappIds);
            $got = self::rowsIn(sprintf($sql, ', nexttime_end, oapp_status_id, oapp_confirm_type_id, oapp_confirm_datetime'), $ids, true)
                ?? self::rowsIn(sprintf($sql, ', nexttime_end'), $ids, true) ?? self::rowsIn(sprintf($sql, ''), $ids);
            foreach ($got as $o) {
                $oapps[(int)$o['oapp_id']] = self::trimRow($o);
            }
        }
        $hm = function ($t) { return $t !== null && (string)$t !== '' ? substr((string)$t, 0, 5) : null; };
        $out = [];
        foreach ($rows as $r) {
            $list = self::intList($r['ckup_pre_lab_order_num_list'] ?? '');
            if (!$list && (int)($r['ckup_pre_lab_order_number'] ?? 0) > 0) {
                $list = [(int)$r['ckup_pre_lab_order_number']];
            }
            $sheets = [];
            $oappFromHead = null;
            foreach ($list as $n) {
                $h = $heads[$n] ?? null;
                $sv = $services[$n] ?? [];
                $sheet = [
                    'number' => $n,
                    'form_name' => $h ? (string)$h['form_name'] : '',
                    'total' => (float)array_sum(array_map(function ($x) { return (float)$x['price']; }, $sv)),
                    'vn' => $h && (string)$h['vn'] !== '' ? (string)$h['vn'] : null,
                ];
                if ($withItems) {
                    $sheet['items'] = array_map(function ($x) {
                        return ['lab_code' => (int)$x['lab_code'], 'type' => (string)$x['lab_order_type'], 'name' => (string)$x['lab_name'], 'price' => (float)$x['price']];
                    }, $sv);
                }
                $sheets[] = $sheet;
                if ($oappFromHead === null && $h && (int)$h['oapp_id'] > 0) {
                    $oappFromHead = (int)$h['oapp_id'];
                }
            }
            $status = $r['ckup_visit_status_type_id'] === null || $r['ckup_visit_status_type_id'] === '' ? null : (int)$r['ckup_visit_status_type_id'];
            $progId = (int)($r['ckup_pre_visit_prog_id'] ?? 0) ?: null;
            $hn = (string)$r['patient_hn'];
            $oappId = (int)($r['oapp_id'] ?? 0) ?: $oappFromHead;
            $o = $oappId ? ($oapps[$oappId] ?? null) : null;
            $time = $hm($r['ckup_pre_visit_vsttime']);
            $out[] = [
                'pre_visit_id' => (int)$r['ckup_pre_visit_id'],
                'hn' => $hn,
                'name' => $names[$hn] ?? '',
                'date' => self::dateOnly($r['ckup_pre_visit_vstdate']),
                'time' => $r['ckup_pre_visit_vsttime'] ? substr((string)$r['ckup_pre_visit_vsttime'], 0, 5) : null,
                'prog_id' => $progId,
                'prog_name' => $progId !== null ? ($progNames[$progId] ?? null) : null,
                'prog_list' => self::intList($r['ckup_pre_visit_prog_list'] ?? ''),
                'pttype' => (string)$r['pttype'] !== '' ? (string)$r['pttype'] : null,
                'pttype_name' => $pttypeNames[(string)$r['pttype']] ?? null,
                'appt_date' => $o && $o['nextdate'] ? self::dateOnly($o['nextdate']) : self::dateOnly($r['ckup_pre_visit_vstdate']),
                'reg_date' => self::dateOnly($r['ckup_pre_visit_add_date'] ?? null),
                'time_from' => $o && $hm($o['nexttime']) !== null ? $hm($o['nexttime']) : $time,
                'time_to' => $o ? $hm($o['nexttime_end'] ?? null) : null,
                'status_id' => $status,
                'status_name' => $status !== null ? ($statusNames[$status] ?? (string)$status) : '',
                'ovst_id' => (int)($r['ckup_ovst_id'] ?? 0) ?: null,
                'oapp_id' => $oappId,
                // ยืนยันนัด = oapp.oapp_confirm_type_id 1 (oapp_confirm_type: 1 ยืนยันแล้ว 2 รอยืนยัน) · null = ฐานไม่มีช่อง/ไม่มีใบนัด
                'oapp_status_id' => $o && isset($o['oapp_status_id']) && $o['oapp_status_id'] !== '' ? (int)$o['oapp_status_id'] : null,
                'confirmed' => $o && array_key_exists('oapp_confirm_type_id', $o) ? (int)$o['oapp_confirm_type_id'] === 1 : null,
                'confirmed_at' => $o && !empty($o['oapp_confirm_datetime']) && (int)$o['oapp_confirm_type_id'] === 1 ? substr((string)$o['oapp_confirm_datetime'], 0, 16) : null,
                'lab_orders' => $list,
                'sheets' => $sheets,
                'total' => (float)array_sum(array_column($sheets, 'total')),
                'note' => (string)($r['ckup_pre_visit_note'] ?? '') !== '' ? (string)$r['ckup_pre_visit_note'] : null,
            ];
        }
        return $out;
    }

    /**
     * นัดตรวจสุขภาพช่วงวันที่ $from–$to (ไม่ส่ง $to = วันเดียว) ทุกที่มา: ตู้และหน้าจอ HOSxP เรียงตามวัน เวลา
     * $by = 'appt' กรองตามวันนัด (ckup_pre_visit_vstdate) · 'reg' ตามวันที่ลงทะเบียน (ckup_pre_visit_add_date)
     */
    public static function preVisits(string $from, ?string $to = null, string $by = 'appt'): array
    {
        $col = $by === 'reg' ? 'ckup_pre_visit_add_date' : 'ckup_pre_visit_vstdate';
        return self::shapePreVisits(self::preVisitRows($col . ' BETWEEN ? AND ?', [$from, $to ?? $from]), false);
    }

    /**
     * visit ตรวจสุขภาพจริงใน HOSxP (ckup_ovst) ของ HN ในช่วงวันที่ คืน ["hn ตัดศูนย์นำหน้า|Y-m-d" => true]
     * ใช้กับ Dashboard ฝั่งเซิร์ฟเวอร์เท่านั้น (ไม่มีคู่ใน staff/hosxp.js) · read-only
     */
    public static function checkupVisitDays(array $hns, string $from, string $to): array
    {
        $hns = array_values(array_unique(array_filter(array_map('trim', $hns), 'strlen')));
        $out = [];
        foreach (array_chunk($hns, 100) as $chunk) {
            foreach (self::rows('SELECT patient_hn, vstdate FROM ckup_ovst WHERE vstdate >= ? AND vstdate <= ? AND patient_hn IN (' . self::in($chunk) . ')',
                array_merge([$from, $to], $chunk)) as $r) {
                $out[ltrim(trim((string)$r['patient_hn']), '0') . '|' . self::dateOnly($r['vstdate'])] = true;
            }
        }
        return $out;
    }

    /**
     * ทะเบียนนัด: นัดตรวจสุขภาพ (ckup_pre_visit) ตามช่วงวันนัด · read-only ฝั่งเซิร์ฟเวอร์ ใช้ตัวประกอบแถวเดียวกับ preVisits
     * อ่านทีละ $page แถวตามเลข ckup_pre_visit_id เพราะคำตอบ /api/sql ที่ใหญ่เกิน ~1.2 MB ถูกตัด · ไม่ส่งเลขบัตร/วันเกิดออก
     */
    public static function registry(string $from, string $to, int $page = 1000): array
    {
        $rows = [];
        $last = 0;
        do {
            $chunk = self::preVisitRows('ckup_pre_visit_vstdate BETWEEN ? AND ? AND ckup_pre_visit_id > ?', [$from, $to, $last], 'ckup_pre_visit_id LIMIT ' . $page);
            $rows = array_merge($rows, $chunk);
            $last = $chunk ? (int)end($chunk)['ckup_pre_visit_id'] : $last;
        } while (count($chunk) === $page);
        $keep = array_flip(['pre_visit_id', 'hn', 'name', 'reg_date', 'time_from', 'time_to', 'prog_id', 'prog_name', 'pttype', 'pttype_name',
            'status_id', 'status_name', 'oapp_id', 'oapp_status_id', 'confirmed', 'confirmed_at', 'note']);
        $out = array_map(function ($r) use ($keep) {
            // date = วันนัดใน ckup_pre_visit (วันเดียวกับที่ใช้กรอง) · oapp_date มีเมื่อใบนัดถูกเลื่อนไปคนละวัน
            return ['date' => $r['date'], 'oapp_date' => $r['appt_date'] !== $r['date'] ? $r['appt_date'] : null,
                'more_progs' => max(0, count($r['prog_list']) - 1)] + array_intersect_key($r, $keep);
        }, self::shapePreVisits($rows, false, false));
        usort($out, function ($a, $b) {
            return [$a['date'], (string)$a['time_from'], $a['pre_visit_id']] <=> [$b['date'], (string)$b['time_from'], $b['pre_visit_id']];
        });
        return $out;
    }

    /** นัดตามเลข ckup_pre_visit_id (ยืนยันนัด) รูปแบบเดียวกับ preVisits */
    public static function preVisitsByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($v) { return $v > 0; })));
        $rows = [];
        foreach (array_chunk($ids, 100) as $chunk) {
            $rows = array_merge($rows, self::preVisitRows('ckup_pre_visit_id IN (' . self::in($chunk) . ')', $chunk));
        }
        return self::shapePreVisits($rows, false);
    }

    /** นัดเดียวพร้อมรายการในใบ Lab และใบนัด oapp */
    public static function preVisitDetail(int $preVisitId): ?array
    {
        $rows = self::shapePreVisits(self::preVisitRows('ckup_pre_visit_id = ?', [$preVisitId]), true);
        if (!$rows) {
            return null;
        }
        $d = $rows[0];
        $d['oapp'] = null;
        if ($d['oapp_id']) {
            $o = self::rows('SELECT oapp_id, nextdate, nexttime, nexttime_end, clinic, depcode, note FROM oapp WHERE oapp_id = ?', [$d['oapp_id']]);
            if ($o) {
                $o = self::trimRow($o[0]);
                $d['oapp'] = ['oapp_id' => (int)$o['oapp_id'], 'nextdate' => self::dateOnly($o['nextdate']), 'nexttime' => $o['nexttime'],
                              'nexttime_end' => $o['nexttime_end'], 'clinic' => $o['clinic'], 'depcode' => $o['depcode'], 'note' => $o['note']];
            }
        }
        return $d;
    }

    /** นัดตรวจสุขภาพของ HN ตั้งแต่วันที่ $from (เตือนจองซ้ำกับนัดที่สร้างใน HOSxP) */
    public static function futurePreVisits(string $hn, string $from): array
    {
        $rows = self::rows('SELECT ckup_pre_visit_id, ckup_pre_visit_vstdate, ckup_pre_visit_prog_id FROM ckup_pre_visit
                             WHERE patient_hn = ? AND ckup_pre_visit_vstdate >= ? ORDER BY ckup_pre_visit_vstdate, ckup_pre_visit_id', [$hn, $from]);
        $names = self::namesByCode('ckup_prog', 'ckup_prog_id', 'ckup_prog_name', array_column($rows, 'ckup_pre_visit_prog_id'));
        return array_map(function ($r) use ($names) {
            $pid = (int)$r['ckup_pre_visit_prog_id'];
            return ['pre_visit_id' => (int)$r['ckup_pre_visit_id'], 'date' => self::dateOnly($r['ckup_pre_visit_vstdate']), 'prog_id' => $pid ?: null, 'prog_name' => $names[$pid] ?? null];
        }, $rows);
    }

    /** คอลัมน์ค่าตั้ง Package ในหน้าจอ HOSxP (ฐาน HOSxP รุ่นเก่าอาจไม่มี -> อ่านเฉพาะคอลัมน์หลัก) */
    public const PROG_SETTINGS = ['ckup_prog_icode', 'ckup_prog_income', 'ckup_split_lab_form', 'ckup_split_detail', 'ckup_check_order',
        'ckup_split_lab_option', 'ckup_receive_charge', 'ckup_prog_use_sex', 'ckup_prog_sex_id', 'paidst', 'ckup_prog_use_paidst'];

    /** อ่านตารางที่บางฐานอาจไม่มี: ไม่มีตาราง/คอลัมน์ = null (session หมดอายุยังโยนต่อ) */
    private static function tryRows(string $sql, array $params = []): ?array
    {
        try {
            return self::rows($sql, $params);
        } catch (PDOException $e) {
            return null;
        } catch (ApiError $e) {
            if ($e->errCode === 'HOSXP_QUERY') {
                return null;
            }
            throw $e;
        }
    }

    private static function yn($v): bool
    {
        return strtoupper(trim((string)$v)) === 'Y';
    }

    /** ชื่อรายการตามชนิด {type: {code: [name, labs]}} ใช้ทั้งรายการใน Package และแคตตาล็อกจุดบริการ */
    private static function itemNames(array $byType): array
    {
        [$labs, $groups, $xray] = BmsSession::parallel([
            function () use ($byType) { return self::labItemNames(array_filter($byType[2] ?? [], 'is_numeric')); },
            function () use ($byType) { return self::labGroups(array_filter($byType[3] ?? [], 'is_numeric')); },
            function () use ($byType) { return self::namesByCode('xray_items', 'xray_items_code', 'xray_items_name', array_filter($byType[4] ?? [], 'is_numeric')); },
        ]);
        $out = [2 => [], 3 => [], 4 => []];
        foreach ($labs as $c => $n) {
            $out[2][(int)$c] = [trim((string)$n), [['lab_items_code' => (int)$c, 'lab_items_name' => trim((string)$n)]]];
        }
        foreach ($groups as $c => $g) {
            $out[3][(int)$c] = [$g['name'], $g['labs']];
        }
        foreach ($xray as $c => $n) {
            $out[4][(int)$c] = [$n, []];
        }
        return $out;
    }

    /** จุดบริการ + ห้องตรวจ [service_id => {service_id, name, active, rooms:[{depcode, name}]}] */
    private static function services(): array
    {
        // ชื่อแผนกถามเฉพาะที่ผูกกับจุดบริการ ในรอบเดียวกับรายการห้อง
        [$rows, $rooms, $deps] = BmsSession::parallel([
            function () { return self::tryRows('SELECT ckup_service_id, ckup_service_name, ckup_service_active FROM ckup_service ORDER BY ckup_service_id') ?? []; },
            function () { return self::tryRows('SELECT ckup_service_id, depcode FROM ckup_room_service ORDER BY ckup_room_service_id') ?? []; },
            function () { return self::tryRows('SELECT depcode, department FROM kskdepartment WHERE depcode IN (SELECT depcode FROM ckup_room_service)') ?? []; },
        ]);
        $depNames = [];
        foreach ($deps as $r) {
            $depNames[trim((string)$r['depcode'])] = trim((string)$r['department']);
        }
        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['ckup_service_id'];
            $out[$id] = ['service_id' => $id, 'name' => trim((string)$r['ckup_service_name']), 'active' => self::yn($r['ckup_service_active']), 'rooms' => []];
        }
        foreach ($rooms as $r) {
            $id = (int)$r['ckup_service_id'];
            $dep = trim((string)$r['depcode']);
            if (isset($out[$id]) && $dep !== '') {
                $out[$id]['rooms'][] = ['depcode' => $dep, 'name' => $depNames[$dep] ?? null];
            }
        }
        return $out;
    }

    /**
     * Package ตรวจสุขภาพทั้งหมดพร้อมรายการ อ่านจาก ckup_prog + ckup_prog_detail
     * + ค่าตั้งของ Package ในหน้าจอ HOSxP (settings), จุดบริการที่ใช้ (ckup_prog_service + ckup_service + ckup_room_service)
     * และจำนวน visit ที่ใช้ Package แล้ว (ckup_ovst)
     * รายการแต่ละแถวมีชื่อ lab ที่เกี่ยวข้อง (Lab = ตัวเอง, Lab Group = lab ในกลุ่ม) ใช้ผูกเงื่อนไขสิทธิ์ และจุดบริการของรายการ
     */
    public static function packages(bool $withVisits = true): array
    {
        $base = 'ckup_prog_id, ckup_prog_name, ckup_prog_price, ckup_prog_year, ckup_prog_active';
        $dcols = 'ckup_prog_detail_id, ckup_prog_id, ckup_prog_detail_type_id, ckup_prog_detail_items_code, ckup_prog_detail_qty, ckup_prog_detail_price, nondrug_icode';
        [$progs, $details, $services, $linkRows, $visitRows] = BmsSession::parallel([
            function () use ($base) {
                return self::tryRows("SELECT $base, " . implode(', ', self::PROG_SETTINGS) . ' FROM ckup_prog ORDER BY ckup_prog_id')
                    ?? self::rows("SELECT $base FROM ckup_prog ORDER BY ckup_prog_id");
            },
            function () use ($dcols) {
                return self::tryRows("SELECT $dcols, ckup_service_id, item_link_code FROM ckup_prog_detail ORDER BY ckup_prog_id, ckup_prog_detail_id")
                    ?? self::rows("SELECT $dcols FROM ckup_prog_detail ORDER BY ckup_prog_id, ckup_prog_detail_id");
            },
            function () { return self::services(); },
            function () { return self::tryRows('SELECT ckup_prog_service_id, ckup_service_id, ckup_prog_id, ckup_mobile_link FROM ckup_prog_service ORDER BY ckup_prog_service_id') ?? []; },
            function () use ($withVisits) { return !$withVisits ? [] : self::tryRows('SELECT ckup_prog_id, COUNT(*) AS n FROM ckup_ovst GROUP BY ckup_prog_id') ?? []; },
        ]);
        $progs = array_map([self::class, 'trimRow'], $progs);
        if (!$progs) {
            return [];
        }
        $details = array_map([self::class, 'trimRow'], $details);
        $byType = [];
        foreach ($details as $d) {
            $byType[(int)$d['ckup_prog_detail_type_id']][] = $d['ckup_prog_detail_items_code'];
        }
        $icodes = array_filter(array_merge(array_column($details, 'nondrug_icode'), array_column($progs, 'ckup_prog_icode')), function ($v) { return $v !== null && $v !== ''; });
        [$names, $nondrug, $paidst] = BmsSession::parallel([
            function () use ($byType) { return self::itemNames($byType); },
            function () use ($icodes) { return self::namesByCode('nondrugitems', 'icode', 'name', $icodes, false); },
            function () use ($progs) { return self::namesByCode('paidst', 'paidst', 'name', array_filter(array_column($progs, 'paidst')), false); },
        ]);
        $links = [];
        foreach ($linkRows as $r) {
            $links[(int)$r['ckup_prog_id']][(int)$r['ckup_service_id']] = self::yn($r['ckup_mobile_link']);
        }
        $visits = [];
        foreach ($visitRows as $r) {
            $visits[(int)$r['ckup_prog_id']] = (int)$r['n'];
        }

        $items = [];
        foreach ($details as $d) {
            $type = (int)$d['ckup_prog_detail_type_id'];
            $code = $d['ckup_prog_detail_items_code'] === null ? null : (int)$d['ckup_prog_detail_items_code'];
            [$name, $itemLabs] = $code !== null && isset($names[$type][$code]) ? $names[$type][$code] : [null, []];
            if ($name === null && !empty($d['nondrug_icode'])) {
                $name = $nondrug[$d['nondrug_icode']] ?? null;
            }
            $sid = isset($d['ckup_service_id']) && $d['ckup_service_id'] !== null && $d['ckup_service_id'] !== '' ? (int)$d['ckup_service_id'] : null;
            $items[(int)$d['ckup_prog_id']][] = [
                'detail_id' => (int)$d['ckup_prog_detail_id'],
                'type_id' => $type,
                'type_name' => self::ITEM_TYPES[$type] ?? ('ชนิด ' . $type),
                'items_code' => $code,
                'name' => $name !== null ? trim((string)$name) : '(ไม่พบชื่อรายการ รหัส ' . ($code ?? $d['nondrug_icode'] ?? '-') . ')',
                'name_found' => $name !== null,
                'qty' => $d['ckup_prog_detail_qty'] === null ? null : (float)$d['ckup_prog_detail_qty'],
                'price' => $d['ckup_prog_detail_price'] === null ? null : (float)$d['ckup_prog_detail_price'],
                'labs' => $itemLabs,
                'service_id' => $sid,
                'service_name' => $sid !== null ? ($services[$sid]['name'] ?? '(ไม่พบจุดบริการ ' . $sid . ')') : null,
                'nondrug_icode' => ($d['nondrug_icode'] ?? '') !== '' ? (string)$d['nondrug_icode'] : null,
                'link_code' => ($d['item_link_code'] ?? '') !== '' ? (string)$d['item_link_code'] : null,
            ];
        }
        return array_map(function ($p) use ($items, $services, $links, $visits, $paidst, $nondrug) {
            $id = (int)$p['ckup_prog_id'];
            $its = $items[$id] ?? [];
            // จุดบริการของ Package: ที่ผูกใน ckup_prog_service + ที่รายการอ้างถึงแต่ยังไม่ผูก (linked = false)
            $sids = array_keys($links[$id] ?? []);
            foreach ($its as $i) {
                if ($i['service_id'] !== null && !in_array($i['service_id'], $sids, true)) {
                    $sids[] = $i['service_id'];
                }
            }
            $svc = array_map(function ($sid) use ($services, $links, $id) {
                $s = $services[$sid] ?? ['service_id' => $sid, 'name' => '(ไม่พบจุดบริการ ' . $sid . ')', 'active' => false, 'rooms' => []];
                return $s + ['linked' => isset($links[$id][$sid]), 'hl7' => $links[$id][$sid] ?? false];
            }, $sids);
            $sv = function ($k) use ($p) { return array_key_exists($k, $p) && $p[$k] !== null && $p[$k] !== '' ? (string)$p[$k] : null; };
            // ราคารายการรวมแบบหน้าจอ HOSxP: นับเฉพาะรายการที่อยู่ในจุดบริการ (ฐานที่ไม่มีจุดบริการ = นับทุกรายการ)
            $total = 0.0;
            $unassigned = 0;
            foreach ($its as $i) {
                if ($services && $i['service_id'] === null) {
                    $unassigned++;
                    continue;
                }
                $total += ($i['price'] ?? 0) * ($i['qty'] ?? 1);
            }
            return [
                'prog_id' => $id,
                'name' => (string)$p['ckup_prog_name'],
                'price' => $p['ckup_prog_price'] === null ? null : (float)$p['ckup_prog_price'],
                'year' => $p['ckup_prog_year'] === null ? '' : (string)$p['ckup_prog_year'],
                'active' => self::yn($p['ckup_prog_active']),
                'items' => $its,
                'items_total' => round($total, 2),
                'items_unassigned' => $unassigned,
                'visits' => $visits[$id] ?? 0,
                'services' => $svc,
                'settings' => [
                    'check_order' => self::yn($p['ckup_check_order'] ?? ''),
                    'split_lab_form' => self::yn($p['ckup_split_lab_form'] ?? ''),
                    'split_lab_option' => $sv('ckup_split_lab_option'),
                    'use_sex' => self::yn($p['ckup_prog_use_sex'] ?? ''),
                    'sex_id' => $sv('ckup_prog_sex_id'),
                    'split_detail' => self::yn($p['ckup_split_detail'] ?? ''),
                    'receive_charge' => self::yn($p['ckup_receive_charge'] ?? ''),
                    'use_paidst' => self::yn($p['ckup_prog_use_paidst'] ?? ''),
                    'paidst' => $sv('paidst'),
                    'paidst_name' => $sv('paidst') !== null ? ($paidst[$sv('paidst')] ?? null) : null,
                    'icode' => $sv('ckup_prog_icode'),
                    'icode_name' => $sv('ckup_prog_icode') !== null ? ($nondrug[$sv('ckup_prog_icode')] ?? null) : null,
                    'income' => $sv('ckup_prog_income'),
                ],
            ];
        }, $progs);
    }

    /** ประเภทการชำระเงิน (paidst) ใช้ในฟอร์มค่าตั้ง Package */
    public static function paidstList(): array
    {
        return array_map(function ($r) { return ['code' => trim((string)$r['paidst']), 'name' => trim((string)$r['name'])]; },
            self::tryRows('SELECT paidst, name FROM paidst ORDER BY paidst') ?? []);
    }

    /**
     * แคตตาล็อกจุดบริการ (ckup_service + ckup_service_detail + ckup_room_service) แบบหน้าจอ HOSxP "เลือกรายการ"
     * [{service_id, name, active, rooms, items: [{type_id, type_name, code, name, name_found, nondrug_icode}]}]
     */
    public static function serviceCatalog(): array
    {
        [$services, $rows] = BmsSession::parallel([
            function () { return self::services(); },
            function () {
                return array_map([self::class, 'trimRow'], self::tryRows(
                    'SELECT ckup_service_detail_id, ckup_service_id, ckup_prog_detail_type_id, ckup_service_items_code, nondrug_icode
                       FROM ckup_service_detail ORDER BY ckup_service_id, ckup_service_detail_id') ?? []);
            },
        ]);
        $byType = [];
        foreach ($rows as $r) {
            $byType[(int)$r['ckup_prog_detail_type_id']][] = $r['ckup_service_items_code'];
        }
        [$names, $nondrug] = BmsSession::parallel([
            function () use ($byType) { return self::itemNames($byType); },
            function () use ($rows) { return self::namesByCode('nondrugitems', 'icode', 'name', array_filter(array_column($rows, 'nondrug_icode')), false); },
        ]);
        foreach ($services as &$s) {
            $s['items'] = [];
        }
        unset($s);
        foreach ($rows as $r) {
            $sid = (int)$r['ckup_service_id'];
            if (!isset($services[$sid])) {
                continue;
            }
            $type = (int)$r['ckup_prog_detail_type_id'];
            $code = $r['ckup_service_items_code'] === null ? null : (int)$r['ckup_service_items_code'];
            $name = $code !== null && isset($names[$type][$code]) ? $names[$type][$code][0] : null;
            if ($name === null && !empty($r['nondrug_icode'])) {
                $name = $nondrug[$r['nondrug_icode']] ?? null;
            }
            $services[$sid]['items'][] = [
                'type_id' => $type, 'type_name' => self::ITEM_TYPES[$type] ?? ('ชนิด ' . $type), 'code' => $code,
                'name' => $name ?? '(ไม่พบชื่อรายการ รหัส ' . ($code ?? '-') . ')', 'name_found' => $name !== null,
                'nondrug_icode' => ($r['nondrug_icode'] ?? '') !== '' ? (string)$r['nondrug_icode'] : null,
            ];
        }
        return array_values($services);
    }

    /** ค้นหารายการของ HOSxP ตามชนิด (1 ค่าบริการ = nondrugitems ที่เปิดใช้, 2 Lab, 3 Lab Group, 4 X-Ray) */
    public static function searchPackageItems(int $type, string $q): array
    {
        $q = trim($q);
        if ($q === '') {
            return [];
        }
        if ($type === 1) {
            return self::searchCharges($q);
        }
        $def = [2 => ['lab_items', 'lab_items_code', 'lab_items_name'], 3 => ['lab_items_sub_group', 'lab_items_sub_group_code', 'lab_items_sub_group_name'],
                4 => ['xray_items', 'xray_items_code', 'xray_items_name']][$type] ?? null;
        if (!$def) {
            throw new ApiError('VALIDATION', 'ชนิดรายการต้องเป็น ค่าบริการ, Lab, Lab Group หรือ X-Ray', 422);
        }
        [$t, $c, $n] = $def;
        // LOWER ทั้งสองข้าง: PostgreSQL LIKE แยกตัวพิมพ์
        $params = ['%' . mb_strtolower($q) . '%'];
        $sql = "SELECT $c AS code, $n AS name FROM $t WHERE LOWER($n) LIKE ?";
        if (ctype_digit($q)) {
            $sql .= " OR $c = ?";
            $params[] = (int)$q;
        }
        return array_map(function ($r) {
            return ['code' => (int)$r['code'], 'name' => trim((string)$r['name'])];
        }, self::rows($sql . " ORDER BY $n LIMIT 30", $params));
    }

    /** ค่าบริการ (nondrugitems) จากชื่อ หรือต้นรหัส icode · icode เป็นข้อความ รับเฉพาะที่เป็นตัวเลข เพราะตารางจับคู่เก็บรหัสเป็นตัวเลข */
    private static function searchCharges(string $q): array
    {
        $where = 'LOWER(name) LIKE ?';
        $params = ['%' . mb_strtolower($q) . '%'];
        if (ctype_digit($q)) {
            $where .= ' OR icode LIKE ?';
            $params[] = $q . '%';
        }
        $sql = "SELECT icode AS code, name FROM nondrugitems WHERE ($where)%s ORDER BY name, icode LIMIT 30";
        $rows = self::tryRows(str_replace('%s', " AND (istatus IS NULL OR istatus <> 'N')", $sql), $params)
            ?? self::rows(str_replace('%s', '', $sql), $params); // บางฐานไม่มีช่อง istatus
        $out = [];
        foreach ($rows as $r) {
            $code = trim((string)$r['code']);
            if ($code !== '' && (string)(int)$code === $code) {
                $out[] = ['code' => (int)$code, 'name' => trim((string)$r['name'])];
            }
        }
        return $out;
    }

    /**
     * Lab / Lab Group / X-Ray ที่เปิดใช้ทั้งหมด สำหรับจับคู่อัตโนมัติ (NhsoAutoMap) · in_package = อยู่ใน Package ตรวจสุขภาพ
     * คืน {items: [{type, code, name, in_package}]}
     */
    public static function mapCatalog(): array
    {
        $def = [2 => ['lab_items', 'lab_items_code', 'lab_items_name'], 3 => ['lab_items_sub_group', 'lab_items_sub_group_code', 'lab_items_sub_group_name'],
                4 => ['xray_items', 'xray_items_code', 'xray_items_name']];
        $tasks = ['used' => function () { return self::tryRows('SELECT ckup_prog_detail_type_id AS type, ckup_prog_detail_items_code AS code FROM ckup_prog_detail GROUP BY ckup_prog_detail_type_id, ckup_prog_detail_items_code') ?? []; }];
        foreach ($def as $type => [$t, $c, $n]) {
            $tasks[$type] = function () use ($t, $c, $n) {
                $sql = "SELECT $c AS code, $n AS name%s FROM $t ORDER BY $c";
                return self::tryRows(sprintf($sql, ', active_status AS active')) ?? self::rows(sprintf($sql, '')); // บางฐานไม่มีช่อง active_status
            };
        }
        $got = BmsSession::parallel($tasks);
        $used = [];
        foreach ($got['used'] as $r) {
            $used[(int)$r['type'] . ':' . (int)$r['code']] = true;
        }
        $items = [];
        foreach (array_keys($def) as $type) {
            foreach ($got[$type] as $r) {
                $name = trim((string)$r['name']);
                if ($name !== '' && strtoupper(trim((string)($r['active'] ?? 'Y'))) !== 'N') {
                    $items[] = ['type' => $type, 'code' => (int)$r['code'], 'name' => $name, 'in_package' => isset($used[$type . ':' . (int)$r['code']])];
                }
            }
        }
        return ['items' => $items];
    }

    /**
     * บันทึกนัดลงตาราง oapp ของ HOSxP — ยังไม่เปิดใช้ (รอทีม HOSxP อนุมัติขั้นตอน)
     * คืน oapp_id หรือ null เมื่อปิดอยู่
     */
    public static function writeAppointment(array $booking): ?int
    {
        if (empty(App::config()['oapp_write_enabled'])) {
            return null;
        }
        throw new ApiError('NOT_IMPLEMENTED', 'การบันทึกนัดลง HOSxP ยังไม่ได้รับอนุมัติ', 500);
    }
}
