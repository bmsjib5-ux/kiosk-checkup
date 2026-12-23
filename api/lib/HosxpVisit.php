<?php
/**
 * เปิด visit อัตโนมัติตามเวลานัด: ovst + vn_stat + ovst_seq + visit_pttype + ckup_ovst + ใบ Lab ตามสิทธิ์
 * + lab_order_service และค่าใช้จ่าย opitemrece รายการละ 1 แถว ลูกหนี้สิทธิ (paidst 02) (ผู้ใช้อนุมัติ 23/12/2569)
 * เขียนเฉพาะฐานใน hosxp_direct.write_test_databases · จดทุกเลขใน checkup_visit_open · ยกเลิกด้วยเลขที่จดไว้เท่านั้น
 * ไม่แตะ oapp / ckup_pre_lab_* · ไม่สั่ง X-ray · ovst_key เว้นว่าง (ห้ามใช้กับฐานจริงจนทีม HOSxP ยืนยัน)
 * spec: docs/superpowers/specs/2026-12-18-checkup-auto-open-visit-design.md
 */
class HosxpVisit extends HosxpDirect
{
    /** สถานะการชำระเงินของรายการฟรีตามสิทธิ์: ลูกหนี้สิทธิ (ผู้ป่วยไม่ต้องจ่าย) */
    private const PAIDST = '02';

    private const DEFAULTS = [
        'enabled' => false,
        'lead_minutes' => 0,
        'depcode' => null,
        'doctor' => null,
        'spclty' => null,
        'hcode' => null,
        'ovstist' => '00',
        'staff' => 'kiosk',
        'close_day_at' => '20:00',
    ];

    public static function settings(): array
    {
        $cfg = (array)(App::config()['open_visit'] ?? []);
        $s = array_merge(self::DEFAULTS, array_intersect_key($cfg, self::DEFAULTS));
        $s['enabled'] = (bool)$s['enabled'];
        $s['lead_minutes'] = max(0, (int)$s['lead_minutes']);
        $s['close_day_at'] = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$s['close_day_at']) ? (string)$s['close_day_at'] : '20:00';
        $s['ovstist'] = (string)$s['ovstist'];
        $s['staff'] = (string)$s['staff'];
        return $s;
    }

    /**
     * นัดที่ถึงเวลาเปิด visit ณ $now (Y-m-d H:i:s) ของฐานที่ต่ออยู่ (ไม่ต้องเป็นฐานที่เขียนได้ ผู้เปิดตรวจเอง)
     * ทุกข้อ: ส่งจากตู้ (checkup_hosxp_visit_write ที่ยังไม่ลบ) · oapp ยืนยันแล้ว (type 1) + สถานะ 1 · วันนัด = วันของ $now
     * · $now >= เวลานัด - lead_minutes · ckup_pre_visit สถานะ 1 + ckup_ovst_id ว่าง · มี patient
     * · ยังไม่เคย OPENED/UNDONE/NO_SHOW/SKIPPED และ FAILED น้อยกว่า 3 ครั้ง
     * skip = 'HOSXP_OPENED' เมื่อ HN มี ovst วันนัดที่มี ckup_ovst อยู่แล้ว (เจ้าหน้าที่เปิดเองใน HOSxP)
     * $onlyIds = เฉพาะนัดเหล่านี้ (ยืนยัน+เปิด visit ทันที) · $ignoreTime = ไม่รอถึงเวลานัด (ยังต้องเป็นนัดวันนี้)
     * $why = [pre_visit_id => [code, ข้อความ]] ของนัดใน $onlyIds ที่เปิดไม่ได้
     */
    public static function due(string $now, ?array $onlyIds = null, bool $ignoreTime = false, ?array &$why = null): array
    {
        $why = [];
        $only = $onlyIds === null ? null : array_fill_keys(array_map('intval', $onlyIds), true);
        $no = function (int $id, string $code, string $msg) use (&$why, $only) {
            if ($only !== null && isset($only[$id]) && !isset($why[$id])) {
                $why[$id] = [$code, $msg];
            }
        };
        $ts = strtotime($now);
        if ($ts === false) {
            throw new ApiError('BAD_DATE', 'เวลาไม่ถูกต้อง', 400);
        }
        $today = date('Y-m-d', $ts);
        $lead = self::settings()['lead_minutes'] * 60;
        $db = self::currentDatabase();

        $writes = [];
        // เฉพาะนัดวันนี้ (ไม่อ่านประวัติทั้งหมดทุกรอบ) · ใบนัดที่ยกเลิกในระบบตู้แล้วแต่แถว HOSxP ยังอยู่ = ไม่เปิด
        foreach (Db::all('SELECT w.id, w.ckup_pre_visit_id, w.oapp_id, w.hn, w.lab_order_numbers, w.booking_id, b.status AS booking_status
                            FROM checkup_hosxp_visit_write w LEFT JOIN checkup_booking b ON b.booking_id = w.booking_id
                           WHERE w.db_name = ? AND w.deleted_at IS NULL AND COALESCE(b.slot_date, w.appt_date) = ? ORDER BY w.id', [$db, $today]) as $w) {
            if ($only !== null && !isset($only[(int)$w['ckup_pre_visit_id']])) {
                continue;
            }
            if ($w['booking_id'] !== null && $w['booking_status'] !== 'BOOKED') {
                unset($writes[(int)$w['ckup_pre_visit_id']]);
                continue;
            }
            $writes[(int)$w['ckup_pre_visit_id']] = $w; // ส่งซ้ำหลังลบ: แถวล่าสุดที่ยังไม่ลบ
        }
        foreach (array_keys($only ?? []) as $id) {
            if (!isset($writes[$id])) {
                $no($id, 'NOT_FROM_KIOSK', 'ไม่ใช่นัดวันนี้ที่ระบบตู้ส่งเข้า HOSxP (เปิด visit ให้ได้เฉพาะนัดวันนี้ที่ส่งจากระบบตู้)');
            }
        }
        if (!$writes) {
            return [];
        }
        $blocked = [];
        $ours = [];
        foreach (Db::all('SELECT ckup_pre_visit_id, status, attempts, vn FROM checkup_visit_open WHERE db_name = ?', [$db]) as $o) {
            if ($o['status'] !== 'FAILED' || (int)$o['attempts'] >= 3) {
                $blocked[(int)$o['ckup_pre_visit_id']] = true;
                $no((int)$o['ckup_pre_visit_id'], $o['status'] === 'OPENED' ? 'ALREADY_OPENED' : 'VISIT_' . $o['status'],
                    $o['status'] === 'OPENED' ? 'เปิด visit ไว้แล้ว' . ($o['vn'] ? ' (VN ' . $o['vn'] . ')' : '')
                    : ($o['status'] === 'FAILED' ? 'เปิด visit ไม่สำเร็จครบ 3 ครั้งแล้ว' : 'นัดนี้เคยเปิด/ยกเลิก visit ไปแล้ว (' . $o['status'] . ')'));
            }
            if ($o['status'] === 'OPENED' && $o['vn']) {
                $ours[(string)$o['vn']] = true; // visit ที่ระบบนี้เปิดเอง ไม่นับเป็น "HOSxP เปิดไว้แล้ว"
            }
        }
        $pvIds = array_values(array_diff(array_keys($writes), array_keys($blocked)));
        if (!$pvIds) {
            return [];
        }
        $pvs = self::rowsIn('SELECT ckup_pre_visit_id, ckup_pre_visit_vstdate, ckup_pre_visit_vsttime, patient_hn, ckup_visit_status_type_id, ckup_ovst_id
                             FROM ckup_pre_visit WHERE ckup_pre_visit_id IN ({in})', 'ckup_pre_visit_id', $pvIds);
        $cand = [];
        foreach ($pvIds as $id) {
            $p = $pvs[$id][0] ?? null;
            if (!$p || substr((string)$p['ckup_pre_visit_vstdate'], 0, 10) !== $today) {
                $no($id, 'NOT_TODAY', 'ไม่ใช่นัดวันนี้');
                continue;
            }
            if ((int)$p['ckup_visit_status_type_id'] !== 1 || !empty($p['ckup_ovst_id'])) {
                $no($id, 'PRE_VISIT_STARTED', 'HOSxP เปิด visit จากนัดนี้แล้ว');
                continue;
            }
            $time = substr((string)($p['ckup_pre_visit_vsttime'] ?: '00:00:00'), 0, 8);
            if (!$ignoreTime && strtotime($today . ' ' . $time) - $lead > $ts) {
                continue;
            }
            $cand[$id] = ['p' => $p, 'time' => $time];
        }
        if (!$cand) {
            return [];
        }
        $oapps = self::rowsIn('SELECT oapp_id, oapp_confirm_type_id, oapp_status_id FROM oapp WHERE oapp_id IN ({in})', 'oapp_id',
            array_map(function ($id) use ($writes) { return (int)$writes[$id]['oapp_id']; }, array_keys($cand)));
        $hns = array_values(array_unique(array_map(function ($c) { return (string)$c['p']['patient_hn']; }, $cand)));
        $patients = self::rowsIn('SELECT hn FROM patient WHERE hn IN ({in})', 'hn', $hns);
        $opened = [];
        $vRows = $hns ? self::all('SELECT vn, hn FROM ovst WHERE vstdate = ? AND hn IN (' . implode(',', array_fill(0, count($hns), '?')) . ')',
            array_merge([$today], $hns)) : [];
        if ($vRows) {
            $ck = self::rowsIn('SELECT vn FROM ckup_ovst WHERE vn IN ({in})', 'vn', array_column($vRows, 'vn'));
            foreach ($vRows as $v) {
                if (isset($ck[$v['vn']]) && !isset($ours[(string)$v['vn']])) {
                    $opened[(string)$v['hn']] = true;
                }
            }
        }
        $out = [];
        foreach ($cand as $id => $c) {
            $w = $writes[$id];
            $o = $oapps[(int)$w['oapp_id']][0] ?? null;
            $hn = (string)$c['p']['patient_hn'];
            if (!$o || (int)$o['oapp_confirm_type_id'] !== 1 || (int)$o['oapp_status_id'] !== 1) {
                $no($id, 'NOT_CONFIRMED', 'ใบนัดยังไม่ยืนยัน หรือปิดไปแล้ว');
                continue;
            }
            if (!isset($patients[$hn])) {
                $no($id, 'PATIENT_NOT_FOUND', 'ไม่พบผู้ป่วย HN ' . $hn . ' ใน HOSxP');
                continue;
            }
            $out[] = [
                'pre_visit_id' => $id,
                'write_id' => (int)$w['id'],
                'oapp_id' => (int)$w['oapp_id'],
                'hn' => $hn,
                'appt_date' => $today,
                'appt_time' => $c['time'],
                'lab_order_numbers' => array_values(array_filter(array_map('intval', explode(',', (string)$w['lab_order_numbers'])))),
                'skip' => isset($opened[$hn]) ? 'HOSXP_OPENED' : null,
            ];
        }
        usort($out, function ($a, $b) { return [$a['appt_time'], $a['pre_visit_id']] <=> [$b['appt_time'], $b['pre_visit_id']]; });
        return $out;
    }

    /** ตารางที่เปิด/ยกเลิก visit เขียนจริง (ต้องย้อน transaction ได้) */
    private const WRITE_TABLES = ['ovst', 'vn_stat', 'ovst_seq', 'visit_pttype', 'ckup_ovst', 'ckup_pre_visit', 'lab_head', 'lab_order',
                                  'lab_order_service', 'opitemrece'];
    /** ตารางที่ต้องมีครบก่อนเขียน */
    private const OPEN_TABLES = ['patient', 'ovst', 'vn_stat', 'ovst_seq', 'visit_pttype', 'ckup_ovst', 'ckup_pre_visit',
                                 'ckup_pre_lab_head', 'ckup_pre_lab_order', 'ckup_pre_lab_order_service', 'lab_head', 'lab_order',
                                 'lab_order_service', 'opitemrece', 'nondrugitems'];

    /**
     * เปิด visit ของนัด 1 รายการ (แถวจาก due) · vstdate/vsttime และเวลาสั่ง Lab = วัน-เวลานัด · VN = เวลาที่เปิดจริง ($now)
     * คืน OPENED พร้อมเลขทุกตัว หรือ SKIPPED (HOSxP เปิดไว้แล้ว / นัดนี้เปิดแล้ว) · เขียนไม่สำเร็จโยน ApiError (ผู้เรียกจด FAILED)
     */
    public static function openOne(array $due, string $now, string $by): array
    {
        $db = self::requireOpenWritable();
        $pvId = (int)$due['pre_visit_id'];
        if (($due['skip'] ?? null) === 'HOSXP_OPENED') {
            $id = self::saveLog($db, $due, ['status' => 'SKIPPED', 'reason' => 'HOSxP เปิด visit ตรวจสุขภาพไว้แล้ว'], $by);
            return ['status' => 'SKIPPED', 'log_id' => $id, 'reason' => 'HOSxP เปิด visit ตรวจสุขภาพไว้แล้ว'];
        }
        $ts = strtotime($now);
        $cfg = self::settings();
        $vcfg = self::visitSettings();
        $date = (string)$due['appt_date'];
        $time = (string)$due['appt_time'];
        $nowStr = date('Y-m-d H:i:s', $ts);

        $patCols = self::columns('patient');
        $addr = array_values(array_intersect(['chwpart', 'amppart', 'tmbpart', 'moopart'], $patCols));
        $p = self::one('SELECT hn, sex, birthday' . ($addr ? ', ' . implode(', ', $addr) : '') . ' FROM patient WHERE hn = ?', [$due['hn']]);
        if (!$p) {
            throw new ApiError('PATIENT_NOT_FOUND', 'ไม่พบผู้ป่วย HN ' . $due['hn'] . ' ใน HOSxP', 404);
        }
        $heads = self::rowsIn('SELECT ckup_pre_lab_order_number, form_name, sub_group_list, hospital_department_id FROM ckup_pre_lab_head
                               WHERE ckup_pre_lab_order_number IN ({in})', 'ckup_pre_lab_order_number', $due['lab_order_numbers']);
        $orders = self::rowsIn('SELECT ckup_pre_lab_order_number, lab_items_code, lab_items_sub_group_code, lab_items_name_ref FROM ckup_pre_lab_order
                                WHERE ckup_pre_lab_order_number IN ({in}) ORDER BY ckup_pre_lab_order_number, lab_items_code', 'ckup_pre_lab_order_number', $due['lab_order_numbers']);
        $services = self::servicesOf($due['lab_order_numbers']);
        $hcode = self::hcode($cfg);

        $out = self::tx(function () use ($db, $due, $pvId, $ts, $cfg, $vcfg, $date, $time, $nowStr, $p, $heads, $orders, $services, $hcode, $by) {
            $pv = self::one('SELECT ckup_visit_status_type_id, ckup_ovst_id, pttype, ckup_pre_visit_depcode, ckup_pre_visit_doctor,
                                    ckup_pre_visit_prog_id, ckup_pre_visit_prog_list, ckup_service_type_id
                             FROM ckup_pre_visit WHERE ckup_pre_visit_id = ? FOR UPDATE', [$pvId]);
            if (!$pv || (int)$pv['ckup_visit_status_type_id'] !== 1 || !empty($pv['ckup_ovst_id'])) {
                return ['status' => 'SKIPPED']; // อีกงานเปิดไปแล้ว หรือหน้าจอ HOSxP เปิดจากนัดนี้แล้ว
            }
            $nz = function ($v) { $v = trim((string)$v); return $v === '' ? null : $v; };
            $dep = $nz($pv['ckup_pre_visit_depcode']) ?? $nz($cfg['depcode']) ?? $nz($vcfg['depcode']);
            $doctor = $nz($pv['ckup_pre_visit_doctor']) ?? $nz($cfg['doctor']) ?? $nz($vcfg['doctor']);
            $pttype = $nz($pv['pttype']);
            $staff = $cfg['staff'];
            $hdep = $vcfg['hospital_department_id'] !== null ? (int)$vcfg['hospital_department_id'] : 1;

            $vn = null;
            for ($i = 0; $i < 120; $i++) {
                $try = self::makeVn(date('Y-m-d', $ts + $i), date('H:i:s', $ts + $i));
                if (!self::one('SELECT vn FROM ovst WHERE vn = ?', [$try]) && !self::one('SELECT vn FROM vn_stat WHERE vn = ?', [$try])) {
                    $vn = $try;
                    break;
                }
            }
            if ($vn === null) {
                throw new ApiError('VN_BUSY', 'หาเลข VN ว่างไม่ได้ ลองใหม่อีกครั้ง', 409);
            }
            $be = sprintf('%02d', ((int)substr($date, 0, 4) + 543) % 100) . substr($date, 5, 2) . substr($date, 8, 2);
            $oqueue = self::serialNumber('ovst-q-' . $be)
                ?? (int)(self::one('SELECT COALESCE(MAX(oqueue), 0) AS m FROM ovst WHERE vstdate = ?', [$date])['m'] ?? 0) + 1;
            $seq = self::serialNumber('seq_id') ?? (int)(self::one('SELECT COALESCE(MAX(seq_id), 0) AS m FROM ovst_seq')['m'] ?? 0) + 1;

            self::insertRow('ovst', [
                'vn' => $vn, 'hn' => $due['hn'], 'vstdate' => $date, 'vsttime' => $time, 'doctor' => $doctor, 'oqueue' => $oqueue,
                'ovstist' => $cfg['ovstist'], 'pttype' => $pttype, 'spclty' => $nz($cfg['spclty']), 'hcode' => $hcode,
                'main_dep' => $dep, 'cur_dep' => $dep, 'cur_dep_busy' => 'N', 'cur_dep_time' => $time, 'visit_type' => 'I',
                'staff' => $staff, 'hos_guid' => self::guid(),
            ], ['vn', 'hn', 'vstdate']);
            [$y, $m, $d] = $p['birthday'] ? self::ageYmd(substr((string)$p['birthday'], 0, 10), $date) : [null, null, null];
            $aid = isset($p['chwpart'], $p['amppart'], $p['tmbpart']) ? $p['chwpart'] . $p['amppart'] . $p['tmbpart'] : null;
            self::insertRow('vn_stat', [
                'vn' => $vn, 'hn' => $due['hn'], 'sex' => $p['sex'], 'age_y' => $y, 'age_m' => $m, 'age_d' => $d, 'aid' => $aid,
                'moopart' => $p['moopart'] ?? null, 'vstdate' => $date, 'hcode' => $hcode, 'pttype' => $pttype,
            ], ['vn', 'hn']);
            self::insertRow('ovst_seq', [
                'vn' => $vn, 'seq_id' => $seq, 'update_datetime' => $nowStr, 'last_check_datetime' => $nowStr,
                'hospital_department_id' => $hdep, 'register_depcode' => $dep, 'finance_status_flag' => 1, 'has_arrear' => 'N',
            ], ['vn']);
            if ($pttype !== null) {
                self::insertRow('visit_pttype', ['vn' => $vn, 'pttype' => $pttype, 'staff' => $staff, 'pttype_number' => 1,
                    'update_datetime' => $nowStr], ['vn', 'pttype']);
            }

            $labNums = $serviceIds = $chargeGuids = $noCode = [];
            $labItems = 0;
            foreach ($due['lab_order_numbers'] as $pre) {
                $h = $heads[$pre][0] ?? null;
                $rows = $orders[$pre] ?? [];
                if (!$h || !$rows) {
                    continue; // ใบล่วงหน้าถูกลบหรือไม่มีรายการแล้วใน HOSxP
                }
                [$num] = self::nextId('lab_head', 'lab_order_number', 'lab_order_number');
                self::insertRow('lab_head', [
                    'lab_order_number' => $num, 'vn' => $vn, 'hn' => $due['hn'], 'order_date' => $date, 'order_time' => $time,
                    'department' => 'OPD', 'order_department' => $dep, 'doctor_code' => $doctor, 'form_name' => $h['form_name'],
                    'sub_group_list' => $h['sub_group_list'], 'confirm_report' => 'N',
                    'hospital_department_id' => $h['hospital_department_id'] !== null ? (int)$h['hospital_department_id'] : $hdep,
                    'order_staff' => $staff,
                ], ['lab_order_number', 'vn', 'hn']);
                foreach ($rows as $o) {
                    self::insertRow('lab_order', [
                        'lab_order_number' => $num, 'lab_items_code' => (int)$o['lab_items_code'],
                        'lab_items_sub_group_code' => $o['lab_items_sub_group_code'], 'lab_items_name_ref' => $o['lab_items_name_ref'],
                        'confirm' => 'N', 'order_type' => 'A', 'staff_lock_result' => 'N', 'hos_guid' => self::guid(),
                    ], ['lab_order_number', 'lab_items_code']);
                    $labItems++;
                }
                foreach ($services[$pre] ?? [] as $sv) {
                    $guid = null;
                    if ($pttype !== null && !$sv['chargeable']) {
                        $noCode[] = $sv['lab_name'];
                    } elseif ($pttype !== null) {
                        // ฟรีตามสิทธิ์ = ลูกหนี้สิทธิ · ไม่มีสิทธิ์ใน HOSxP = ไม่รู้จะตั้งลูกหนี้กับใคร ไม่ลง
                        $guid = self::guid();
                        self::insertRow('opitemrece', [
                            'hos_guid' => $guid, 'vn' => $vn, 'hn' => $due['hn'], 'icode' => $sv['icode'], 'qty' => 1,
                            'unitprice' => $sv['price'], 'sum_price' => $sv['price'], 'discount' => 0,
                            'vstdate' => $date, 'vsttime' => $time, 'rxdate' => $date, 'rxtime' => $time, 'doctor' => $doctor,
                            'dep_code' => $dep, 'sub_type' => '3', 'pttype' => $pttype, 'income' => $sv['income'], 'paidst' => self::PAIDST,
                            'staff' => $staff, 'item_no' => count($chargeGuids) + 1, 'last_modified' => $nowStr,
                        ], ['hos_guid', 'vn', 'icode', 'sum_price', 'paidst']);
                        $chargeGuids[] = $guid;
                    }
                    [$sid] = self::nextId('lab_order_service', 'lab_order_service_id', 'lab_order_service_id');
                    self::insertRow('lab_order_service', [
                        'lab_order_service_id' => $sid, 'lab_order_number' => $num, 'lab_order_type' => $sv['lab_order_type'],
                        'lab_code' => (int)$sv['lab_code'], 'lab_name' => $sv['lab_name'], 'price' => $sv['price'], 'opi_guid' => $guid,
                        'icode' => $sv['icode'], 'vn' => $vn, 'department' => 'OPD', 'specimen_code' => $sv['specimen_code'],
                    ], ['lab_order_service_id', 'lab_order_number', 'lab_code']);
                    $serviceIds[] = (int)$sid;
                }
                $labNums[] = (int)$num;
            }
            [$ckId] = self::nextId('ckup_ovst', 'ckup_ovst_id', 'ckup_ovst_id');
            self::insertRow('ckup_ovst', [
                'ckup_ovst_id' => $ckId, 'vn' => $vn, 'patient_hn' => $due['hn'], 'vstdate' => $date, 'pttype' => $pttype,
                'ckup_service_type_id' => $pv['ckup_service_type_id'], 'ckup_visit_status_type_id' => 1,
                'ckup_prog_id' => $pv['ckup_pre_visit_prog_id'], 'ckup_prog_list' => $pv['ckup_pre_visit_prog_list'], 'staff' => $staff,
                'lab_order_number' => $labNums ? end($labNums) : null, 'lab_order_number_list' => $labNums ? implode(',', $labNums) : null,
                'xray_xn_list' => '-999', 'ckup_patient_comp_id' => 0,
            ], ['ckup_ovst_id', 'vn']);
            self::pdo()->prepare('UPDATE ckup_pre_visit SET ckup_visit_status_type_id = 2, ckup_ovst_id = ? WHERE ckup_pre_visit_id = ?')
                ->execute([$ckId, $pvId]);
            return ['status' => 'OPENED', 'vn' => $vn, 'ckup_ovst_id' => (int)$ckId, 'lab_order_numbers' => $labNums, 'oqueue' => (int)$oqueue,
                    'pttype' => $pttype, 'lab_items' => $labItems, 'service_ids' => $serviceIds, 'charge_guids' => $chargeGuids,
                    'charges' => count($chargeGuids), 'charge_note' => self::chargeNote($pttype, count($serviceIds), $noCode)];
        }, 'เปิด visit');

        if ($out['status'] === 'SKIPPED') {
            $old = Db::one("SELECT id FROM checkup_visit_open WHERE db_name = ? AND ckup_pre_visit_id = ? AND status = 'OPENED' ORDER BY id DESC LIMIT 1", [$db, $pvId]);
            $id = $old ? (int)$old['id'] : self::saveLog($db, $due, ['status' => 'SKIPPED', 'reason' => 'นัดนี้เปิด visit แล้ว'], $by);
            return ['status' => 'SKIPPED', 'log_id' => $id, 'reason' => 'นัดนี้เปิด visit แล้ว'];
        }
        $out['log_id'] = self::saveLog($db, $due, ['status' => 'OPENED', 'vn' => $out['vn'], 'ckup_ovst_id' => $out['ckup_ovst_id'],
            'lab_order_numbers' => implode(',', $out['lab_order_numbers']), 'oqueue' => $out['oqueue'], 'reason' => $out['charge_note'],
            'pttype' => $out['pttype'], 'lab_items' => $out['lab_items'], 'lab_service_ids' => implode(',', $out['service_ids']),
            'charge_guids' => implode(',', $out['charge_guids'])], $by);
        return $out;
    }

    /**
     * รายการสั่ง (ชุดตรวจ/รายการเดี่ยว) ของใบ Lab ล่วงหน้า [เลขใบ => แถว] ราคาและ icode ตามที่จดไว้ตอนส่งนัด
     * + income (หมวดค่าใช้จ่ายจาก nondrugitems) · chargeable (มี icode ที่ HOSxP รู้จัก) · specimen_code (จาก lab_items / lab_items_sub_group)
     */
    private static function servicesOf(array $preNumbers): array
    {
        $out = self::rowsIn('SELECT ckup_pre_lab_order_number, ckup_pre_lab_order_service_id, lab_order_type, lab_code, lab_name, price, icode
                             FROM ckup_pre_lab_order_service WHERE ckup_pre_lab_order_number IN ({in}) ORDER BY ckup_pre_lab_order_number, ckup_pre_lab_order_service_id',
            'ckup_pre_lab_order_number', $preNumbers);
        $icodes = $codes = [];
        foreach ($out as $rows) {
            foreach ($rows as $r) {
                $icodes[trim((string)$r['icode'])] = true;
                $codes[$r['lab_order_type'] === 'PROFILE' ? 'PROFILE' : 'ITEM'][(int)$r['lab_code']] = true;
            }
        }
        unset($icodes['']);
        $income = self::rowsIn('SELECT icode, income FROM nondrugitems WHERE icode IN ({in})', 'icode', array_map('strval', array_keys($icodes)));
        $specimen = [];
        foreach (['PROFILE' => ['lab_items_sub_group', 'lab_items_sub_group_code'], 'ITEM' => ['lab_items', 'lab_items_code']] as $type => [$table, $pk]) {
            $specimen[$type] = !empty($codes[$type]) && in_array('specimen_code', self::columns($table), true)
                ? self::rowsIn("SELECT $pk, specimen_code FROM $table WHERE $pk IN ({in})", $pk, array_keys($codes[$type])) : [];
        }
        foreach ($out as &$rows) {
            foreach ($rows as &$r) {
                $type = $r['lab_order_type'] === 'PROFILE' ? 'PROFILE' : 'ITEM';
                $icode = trim((string)$r['icode']);
                $r['lab_order_type'] = $type;
                $r['icode'] = $icode !== '' ? $icode : null;
                $r['price'] = $r['price'] !== null ? $r['price'] : 0;
                $r['chargeable'] = $icode !== '' && isset($income[$icode]);
                $r['income'] = $income[$icode][0]['income'] ?? null;
                $r['specimen_code'] = $specimen[$type][(int)$r['lab_code']][0]['specimen_code'] ?? null;
            }
            unset($r);
        }
        unset($rows);
        return $out;
    }

    /** เหตุผลที่ค่าใช้จ่ายไม่ครบทุกรายการ (ขึ้นหน้าจอ) · ครบ = null */
    private static function chargeNote(?string $pttype, int $services, array $noCode): ?string
    {
        if ($services === 0) {
            return null;
        }
        if ($pttype === null) {
            return 'ไม่ได้ลงค่าใช้จ่าย: ผู้ป่วยไม่มีสิทธิ์ใน HOSxP';
        }
        return $noCode ? 'ไม่ได้ลงค่าใช้จ่าย ' . count($noCode) . ' รายการ (ไม่มีรหัสค่าใช้จ่ายใน HOSxP): ' . implode(', ', $noCode) : null;
    }

    /**
     * visit มีอะไรเกิดขึ้นแล้วหรือยัง: null = ยังไม่มี (ยกเลิกได้) ไม่งั้นเหตุผล
     * $log (แถว checkup_visit_open): เทียบกับสิ่งที่ระบบเขียนไว้ — ใบ Lab/รายการ/สิทธิ์/สถานะตรวจสุขภาพที่เจ้าหน้าที่เพิ่มหรือเปลี่ยน = มาแล้ว
     */
    public static function activity(string $vn, ?array $log = null): ?string
    {
        $n = function (string $sql) use ($vn) { return (int)(self::one($sql, [$vn])['n'] ?? 0) > 0; };
        $own = self::csv($log['charge_guids'] ?? null);
        $charges = self::all('SELECT hos_guid, paidst, finance_number FROM opitemrece WHERE vn = ?', [$vn]);
        foreach ($charges as $c) {
            if (!in_array((string)$c['hos_guid'], $own, true)) {
                return 'มีค่าใช้จ่าย';
            }
            if ((string)$c['paidst'] !== self::PAIDST || trim((string)$c['finance_number']) !== '') {
                return 'ค่าใช้จ่ายถูกแก้หรือชำระแล้ว';
            }
        }
        if (count($charges) !== count($own)) {
            return 'ค่าใช้จ่ายถูกแก้หรือชำระแล้ว'; // เจ้าหน้าที่ลบบางรายการของระบบออก
        }
        if ($n('SELECT COUNT(*) AS n FROM ovstdiag WHERE vn = ?')) {
            return 'มีวินิจฉัย';
        }
        if ($n('SELECT COUNT(*) AS n FROM opdscreen WHERE vn = ?')) {
            return 'มีซักประวัติ';
        }
        // ช่องรับ Lab ต่างกันแต่ละ รพ. (receive_date / lab_receive): ตรวจเฉพาะช่องที่ฐานมี
        $lh = self::columns('lab_head');
        $recv = array_values(array_filter([in_array('receive_date', $lh, true) ? 'receive_date IS NOT NULL' : null,
                                           in_array('lab_receive', $lh, true) ? "lab_receive = 'Y'" : null]));
        if ($recv && $n('SELECT COUNT(*) AS n FROM lab_head WHERE vn = ? AND (' . implode(' OR ', $recv) . ')')) {
            return 'รับ Lab แล้ว';
        }
        if ($n("SELECT COUNT(*) AS n FROM lab_order WHERE lab_order_number IN (SELECT lab_order_number FROM lab_head WHERE vn = ?)
                AND lab_order_result IS NOT NULL AND lab_order_result <> ''")) {
            return 'มีผล Lab';
        }
        if ($n('SELECT COUNT(*) AS n FROM ovst WHERE vn = ? AND cur_dep IS NOT NULL AND main_dep IS NOT NULL AND cur_dep <> main_dep')) {
            return 'ย้ายแผนกแล้ว';
        }
        return $log === null ? null : self::changedSinceOpen($vn, $log);
    }

    /** รายการที่จดคั่นด้วย , · ว่าง (log ก่อน 018) = [] */
    private static function csv($v): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string)$v)), 'strlen'));
    }

    /** สิ่งที่ระบบเขียนไว้ถูกเพิ่ม/เปลี่ยนในวันนั้น (เจ้าหน้าที่ลงทะเบียน/สั่ง Lab เพิ่ม) */
    private static function changedSinceOpen(string $vn, array $log): ?string
    {
        $nums = array_values(array_filter(array_map('intval', explode(',', (string)$log['lab_order_numbers']))));
        foreach (self::all('SELECT lab_order_number FROM lab_head WHERE vn = ?', [$vn]) as $h) {
            if (!in_array((int)$h['lab_order_number'], $nums, true)) {
                return 'มีใบ Lab เพิ่ม';
            }
        }
        if ($nums && $log['lab_items'] !== null) {
            $in = implode(',', array_fill(0, count($nums), '?'));
            if ((int)(self::one("SELECT COUNT(*) AS n FROM lab_order WHERE lab_order_number IN ($in)", $nums)['n'] ?? 0) !== (int)$log['lab_items']) {
                return 'แก้รายการ Lab แล้ว';
            }
        }
        if ($nums) {
            $ids = [];
            foreach (self::all('SELECT lab_order_service_id FROM lab_order_service WHERE lab_order_number IN (' . implode(',', array_fill(0, count($nums), '?')) . ')', $nums) as $r) {
                $ids[] = (string)$r['lab_order_service_id'];
            }
            $want = self::csv($log['lab_service_ids'] ?? null);
            sort($ids);
            sort($want);
            if ($ids !== $want) {
                return 'แก้รายการ Lab แล้ว';
            }
        }
        $pt = self::all('SELECT pttype FROM visit_pttype WHERE vn = ?', [$vn]);
        $want = $log['pttype'] !== null && $log['pttype'] !== '' ? [(string)$log['pttype']] : [];
        if (array_map(function ($r) { return (string)$r['pttype']; }, $pt) !== $want) {
            return 'เปลี่ยนสิทธิ์แล้ว';
        }
        if ($log['ckup_ovst_id'] !== null) {
            $ck = self::one('SELECT ckup_visit_status_type_id, lab_order_number_list FROM ckup_ovst WHERE ckup_ovst_id = ? AND vn = ?', [(int)$log['ckup_ovst_id'], $vn]);
            if ($ck && ((int)$ck['ckup_visit_status_type_id'] !== 1 || (string)$ck['lab_order_number_list'] !== (string)$log['lab_order_numbers'])) {
                return 'เริ่มตรวจสุขภาพแล้ว';
            }
        }
        return null;
    }

    /**
     * ยกเลิก visit ที่ระบบเปิด ลบตามเลขที่จดไว้เท่านั้น และเฉพาะเมื่อ visit ยังไม่มีอะไรเกิดขึ้น
     * $status: UNDONE (เจ้าหน้าที่กด) / NO_SHOW (ยกเลิกเองตอนจบวัน) · reason: NOT_FOUND / WRITE_NOT_ALLOWED / VISIT_STARTED
     */
    public static function undo(int $logId, string $by, string $status = 'UNDONE'): array
    {
        $log = Db::one("SELECT * FROM checkup_visit_open WHERE id = ? AND status = 'OPENED'", [$logId]);
        if (!$log || !$log['vn']) {
            return ['undone' => false, 'reason' => 'NOT_FOUND'];
        }
        $db = self::currentDatabase();
        if ($log['db_name'] !== $db || !self::writeAllowed($db)) {
            return ['undone' => false, 'reason' => 'WRITE_NOT_ALLOWED'];
        }
        $vn = (string)$log['vn'];
        $hn = (string)$log['hn'];
        $nums = array_values(array_filter(array_map('intval', explode(',', (string)$log['lab_order_numbers']))));
        $ck = $log['ckup_ovst_id'] !== null ? (int)$log['ckup_ovst_id'] : null;
        $done = self::tx(function () use ($vn, $hn, $nums, $ck, $log) {
            // รอล็อกไม่เกิน 5 วินาที (HOSxP เปิดแถวค้างไว้ = ล้มรอบนี้ ไม่ค้างทั้งงาน)
            self::pdo()->exec(self::driver() === 'pgsql' ? "SET LOCAL lock_timeout = '5s'" : 'SET SESSION innodb_lock_wait_timeout = 5');
            // ล็อกแถว ovst ก่อนเช็คกิจกรรม กันเจ้าหน้าที่เริ่มตรวจระหว่างลบ
            if (!self::one('SELECT vn FROM ovst WHERE vn = ? AND hn = ? FOR UPDATE', [$vn, $hn])) {
                return 'GONE';
            }
            if (self::activity($vn, $log) !== null) {
                return 'VISIT_STARTED';
            }
            $pdo = self::pdo();
            foreach ([['opitemrece', 'hos_guid', self::csv($log['charge_guids'] ?? null)],
                      ['lab_order_service', 'lab_order_service_id', array_map('intval', self::csv($log['lab_service_ids'] ?? null))]] as [$table, $pk, $ids]) {
                if ($ids) {
                    $pdo->prepare("DELETE FROM $table WHERE vn = ? AND $pk IN (" . implode(',', array_fill(0, count($ids), '?')) . ')')
                        ->execute(array_merge([$vn], $ids));
                }
            }
            if ($nums) {
                $in = implode(',', array_fill(0, count($nums), '?'));
                $pdo->prepare("DELETE FROM lab_order WHERE lab_order_number IN ($in)")->execute($nums);
                $pdo->prepare("DELETE FROM lab_head WHERE vn = ? AND lab_order_number IN ($in)")->execute(array_merge([$vn], $nums));
            }
            if ($ck !== null) {
                $pdo->prepare('DELETE FROM ckup_ovst WHERE ckup_ovst_id = ? AND vn = ?')->execute([$ck, $vn]);
                $pdo->prepare('UPDATE ckup_pre_visit SET ckup_visit_status_type_id = 1, ckup_ovst_id = NULL
                               WHERE ckup_pre_visit_id = ? AND ckup_ovst_id = ?')->execute([(int)$log['ckup_pre_visit_id'], $ck]);
            }
            if ($log['pttype'] !== null && $log['pttype'] !== '') {
                $pdo->prepare('DELETE FROM visit_pttype WHERE vn = ? AND pttype = ?')->execute([$vn, (string)$log['pttype']]);
            }
            $pdo->prepare('DELETE FROM ovst_seq WHERE vn = ?')->execute([$vn]);
            $pdo->prepare('DELETE FROM vn_stat WHERE vn = ? AND hn = ?')->execute([$vn, $hn]);
            $pdo->prepare('DELETE FROM ovst WHERE vn = ? AND hn = ?')->execute([$vn, $hn]);
            return 'OK';
        }, 'ยกเลิก visit');
        if ($done === 'VISIT_STARTED') {
            return ['undone' => false, 'reason' => 'VISIT_STARTED'];
        }
        Db::exec('UPDATE checkup_visit_open SET status = ?, undone_at = ?, undone_by = ?, updated_at = ?, reason = ? WHERE id = ?',
            [$status, date('Y-m-d H:i:s'), substr($by, 0, 50), date('Y-m-d H:i:s'), $done === 'GONE' ? 'visit ถูกลบใน HOSxP แล้ว' : null, $logId]);
        return ['undone' => true, 'reason' => null];
    }

    /**
     * ยกเลิก visit ที่ระบบเปิดแล้วคนไม่มา: แถว OPENED ของฐานนี้ที่วันนัดผ่านไปแล้ว หรือเป็นวันนี้และเลย close_day_at
     * ใช้เงื่อนไขเดียวกับปุ่ม (undo) ทุกข้อ · visit ที่มีอะไรเกิดขึ้นแล้วเก็บไว้ (kept) · สถานะ NO_SHOW
     */
    public static function closeDay(string $now, string $by): array
    {
        $out = ['no_show' => [], 'kept' => []];
        $db = self::currentDatabase();
        if (!self::writeAllowed($db)) {
            return $out;
        }
        $ts = strtotime($now);
        $today = date('Y-m-d', $ts);
        $late = date('H:i', $ts) >= self::settings()['close_day_at'];
        foreach (Db::all("SELECT id, appt_date FROM checkup_visit_open WHERE db_name = ? AND status = 'OPENED' AND appt_date <= ? ORDER BY id",
            [$db, $today]) as $r) {
            $d = substr((string)$r['appt_date'], 0, 10);
            if ($d === $today && !$late) {
                continue;
            }
            try {
                $u = self::undo((int)$r['id'], $by, 'NO_SHOW');
            } catch (Throwable $e) {
                // ใบเดียวพัง (ล็อกค้าง/ตารางเปลี่ยน) ไม่หยุดทั้งรอบ: เก็บไว้ ลองใหม่รอบหน้า
                $msg = $e instanceof ApiError ? $e->getMessage() : self::safeMessage($e);
                error_log('[checkup] no-show undo ' . $r['id'] . ' ' . $msg);
                $out['kept'][] = ['log_id' => (int)$r['id'], 'reason' => 'ERROR: ' . $msg];
                continue;
            }
            if ($u['undone']) {
                $out['no_show'][] = (int)$r['id'];
            } elseif ($u['reason'] !== 'NOT_FOUND') {
                $out['kept'][] = ['log_id' => (int)$r['id'], 'reason' => $u['reason']];
            }
        }
        return $out;
    }

    /**
     * รอบของงานตั้งเวลา (และปุ่ม "เปิดตอนนี้"): ยกเลิกคนไม่มาก่อน แล้วเปิดนัดที่ถึงเวลา
     * ล็อกระดับงานไม่ได้ (อีกรอบกำลังทำ) = busy ไม่ทำอะไร · dry-run: บอกว่าจะเปิดนัดไหน ไม่เขียน ไม่ขอเลข serial ไม่จดรอบ
     */
    public static function run(string $now, bool $dryRun = false, string $by = 'auto'): array
    {
        $out = ['opened' => [], 'skipped' => [], 'failed' => [], 'no_show' => [], 'dry_run' => $dryRun, 'busy' => false];
        if (!Db::lock('checkup_open_visit', 0)) {
            $out['busy'] = true;
            return $out;
        }
        try {
            $now = date('Y-m-d H:i:s', strtotime($now));
            if ($dryRun) {
                foreach (self::due($now) as $d) {
                    $row = ['pre_visit_id' => $d['pre_visit_id'], 'hn' => $d['hn'], 'appt_time' => $d['appt_time'], 'labs' => count($d['lab_order_numbers'])];
                    if ($d['skip']) {
                        $out['skipped'][] = $row + ['reason' => 'HOSxP เปิด visit ตรวจสุขภาพไว้แล้ว'];
                    } else {
                        $out['opened'][] = $row;
                    }
                }
                return $out;
            }
            self::requireOpenWritable(); // ไม่งั้นทุกนัดจะถูกจด FAILED เพราะฐานเขียนไม่ได้
            $out['no_show'] = self::closeDay($now, $by)['no_show'];
            foreach (self::due($now) as $d) {
                self::openInto($d, $now, $by, $out);
            }
            $summary = json_encode(['opened' => count($out['opened']), 'skipped' => count($out['skipped']), 'failed' => count($out['failed']),
                'no_show' => count($out['no_show']), 'by' => $by], JSON_UNESCAPED_UNICODE);
            Db::exec(Db::upsert('checkup_job_run', ['job', 'last_run_at', 'last_result'], ['job'], ['last_run_at' => null, 'last_result' => null]),
                ['open_visit', date('Y-m-d H:i:s'), $summary]);
            return $out;
        } finally {
            Db::unlock('checkup_open_visit');
        }
    }

    /** เปิด 1 นัดแล้วใส่ผลลง $out (opened / skipped / failed) · ล้ม = จด FAILED ลองใหม่ได้ */
    private static function openInto(array $d, string $now, string $by, array &$out): void
    {
        try {
            $r = self::openOne($d, $now, $by);
        } catch (Throwable $e) {
            $msg = $e instanceof ApiError ? $e->getMessage() : self::safeMessage($e);
            error_log('[checkup] open visit ' . $d['pre_visit_id'] . ' ' . $msg);
            self::recordFailed($d, $msg, $by);
            $out['failed'][] = ['pre_visit_id' => $d['pre_visit_id'], 'hn' => $d['hn'], 'reason' => $msg];
            return;
        }
        if ($r['status'] === 'OPENED') {
            $out['opened'][] = ['pre_visit_id' => $d['pre_visit_id'], 'hn' => $d['hn'], 'vn' => $r['vn'], 'log_id' => $r['log_id'],
                                'labs' => count($r['lab_order_numbers']), 'charges' => $r['charges'], 'charge_note' => $r['charge_note']];
        } else {
            $out['skipped'][] = ['pre_visit_id' => $d['pre_visit_id'], 'hn' => $d['hn'], 'reason' => $r['reason']];
        }
    }

    /**
     * ยืนยันนัดแล้วเปิด visit ทันที (ปุ่มยืนยันนัด / REST POST appointments/confirm) ไม่รอถึงเวลานัด
     * เงื่อนไขเดียวกับ due (นัดวันนี้ ส่งจากระบบตู้ ยืนยันแล้ว ยังไม่เคยเปิด) · ไม่ขึ้นกับ open_visit.enabled (ฐานต้องอยู่ใน write_test_databases)
     * คืน opened / skipped [{pre_visit_id, hn, reason(code), message}] / failed · อีกรอบกำลังเปิดอยู่เกิน 10 วินาที = BUSY
     */
    public static function openNow(array $preVisitIds, string $now, string $by): array
    {
        $out = ['opened' => [], 'skipped' => [], 'failed' => []];
        $ids = array_values(array_unique(array_filter(array_map('intval', $preVisitIds), function ($v) { return $v > 0; })));
        if (!$ids) {
            return $out;
        }
        $now = date('Y-m-d H:i:s', strtotime($now));
        self::requireOpenWritable();
        if (!Db::lock('checkup_open_visit', 10)) {
            throw new ApiError('BUSY', 'อีกรอบกำลังเปิด visit อยู่ ลองกดเปิด visit อีกครั้งในอีกสักครู่', 409);
        }
        try {
            $seen = [];
            foreach (self::due($now, $ids, true, $why) as $d) {
                $seen[$d['pre_visit_id']] = true;
                $n = count($out['skipped']);
                self::openInto($d, $now, $by, $out);
                if (count($out['skipped']) > $n) {
                    $last = &$out['skipped'][$n];
                    $last = ['pre_visit_id' => $last['pre_visit_id'], 'hn' => $last['hn'],
                             'reason' => $d['skip'] === 'HOSXP_OPENED' ? 'HOSXP_OPENED' : 'ALREADY_OPENED', 'message' => $last['reason']];
                    unset($last);
                }
            }
            foreach ($ids as $id) {
                if (!isset($seen[$id])) {
                    [$code, $msg] = $why[$id] ?? ['NOT_OPENED', 'เปิด visit ไม่ได้'];
                    $out['skipped'][] = ['pre_visit_id' => $id, 'hn' => null, 'reason' => $code, 'message' => $msg];
                }
            }
        } finally {
            Db::unlock('checkup_open_visit');
        }
        foreach ($out['failed'] as &$f) {
            $f = ['pre_visit_id' => $f['pre_visit_id'], 'hn' => $f['hn'], 'reason' => 'OPEN_FAILED', 'message' => $f['reason']];
        }
        unset($f);
        return $out;
    }

    /** ตรวจก่อนเขียน: ฐานที่เขียนได้ + ตารางครบ + migration 014 รันแล้ว (กันเขียน HOSxP แล้วจดเลขไม่ได้) */
    private static function requireOpenWritable(): string
    {
        $db = self::currentDatabase();
        if (!self::writeAllowed($db)) {
            throw new ApiError('WRITE_NOT_ALLOWED', 'ฐาน ' . $db . ' ไม่อยู่ในรายชื่อฐานทดสอบที่อนุญาตให้เขียน (hosxp_direct.write_test_databases)', 403);
        }
        try {
            Db::one('SELECT id, write_id, lab_order_numbers, lab_service_ids, charge_guids FROM checkup_visit_open WHERE 1 = 0');
        } catch (PDOException $e) {
            throw new ApiError('SCHEMA_OUTDATED', 'ฐานระบบตู้ยังไม่ได้อัปเดตโครงสร้าง (database/014_visit_open.sql, 018_visit_charge.sql) กดอัปเดตโครงสร้างในแท็บการเชื่อมต่อก่อน', 503);
        }
        foreach (self::OPEN_TABLES as $t) {
            if (!self::hasTable($t)) {
                throw new ApiError('NO_TABLE', 'ฐาน ' . $db . ' ไม่มีตาราง ' . $t, 422);
            }
        }
        if (self::driver() === 'mysql') {
            // MyISAM ย้อน transaction ไม่ได้: ล้มกลางทางจะเหลือ visit ที่ไม่มีเลขจดไว้ ลบคืนไม่ได้
            $in = implode(',', array_fill(0, count(self::WRITE_TABLES), '?'));
            foreach (self::all("SELECT table_name AS t, engine AS e FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ($in)",
                self::WRITE_TABLES) as $r) {
                if (strtolower((string)$r['e']) !== 'innodb') {
                    throw new ApiError('NON_TRANSACTIONAL', 'ตาราง ' . $r['t'] . ' ของฐาน ' . $db . ' เป็น ' . $r['e'] . ' ย้อนการเขียนไม่ได้ เปิด visit อัตโนมัติได้เฉพาะตาราง InnoDB', 422);
                }
            }
        }
        return $db;
    }

    /** จดแถว checkup_visit_open: มีแถว FAILED ของนัดนี้อยู่แล้วเขียนทับ (ไม่งั้นเพิ่ม) คืน id */
    private static function saveLog(string $db, array $due, array $f, string $by): int
    {
        $now = date('Y-m-d H:i:s');
        $old = Db::one("SELECT id FROM checkup_visit_open WHERE db_name = ? AND ckup_pre_visit_id = ? AND status = 'FAILED' ORDER BY id DESC LIMIT 1",
            [$db, (int)$due['pre_visit_id']]);
        $f += ['vn' => null, 'ckup_ovst_id' => null, 'lab_order_numbers' => null, 'oqueue' => null, 'reason' => null, 'pttype' => null, 'lab_items' => null,
               'lab_service_ids' => null, 'charge_guids' => null];
        $reason = $f['reason'] !== null ? mb_substr((string)$f['reason'], 0, 250) : null;
        if ($old) {
            Db::exec('UPDATE checkup_visit_open SET status = ?, vn = ?, ckup_ovst_id = ?, lab_order_numbers = ?, oqueue = ?, reason = ?,
                      pttype = ?, lab_items = ?, lab_service_ids = ?, charge_guids = ?, attempts = attempts + ?, updated_at = ?, created_by = ? WHERE id = ?',
                [$f['status'], $f['vn'], $f['ckup_ovst_id'], $f['lab_order_numbers'], $f['oqueue'], $reason,
                 $f['pttype'], $f['lab_items'], $f['lab_service_ids'], $f['charge_guids'], $f['status'] === 'FAILED' ? 1 : 0, $now, substr($by, 0, 50), (int)$old['id']]);
            return (int)$old['id'];
        }
        Db::exec('INSERT INTO checkup_visit_open (db_name, ckup_pre_visit_id, write_id, oapp_id, hn, appt_date, vn, ckup_ovst_id,
                  lab_order_numbers, oqueue, pttype, lab_items, lab_service_ids, charge_guids, status, reason, attempts, created_by, updated_at)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$db, (int)$due['pre_visit_id'], $due['write_id'] ?? null, $due['oapp_id'] ?? null, (string)$due['hn'], (string)$due['appt_date'],
             $f['vn'], $f['ckup_ovst_id'], $f['lab_order_numbers'], $f['oqueue'], $f['pttype'], $f['lab_items'], $f['lab_service_ids'], $f['charge_guids'], $f['status'], $reason,
             $f['status'] === 'FAILED' ? 1 : 0, substr($by, 0, 50), $now]);
        return (int)Db::one('SELECT MAX(id) AS id FROM checkup_visit_open WHERE db_name = ? AND ckup_pre_visit_id = ?',
            [$db, (int)$due['pre_visit_id']])['id'];
    }

    /** จดว่าเปิดไม่สำเร็จ (ลองใหม่รอบถัดไป สูงสุด 3 ครั้งในวันนั้น) */
    public static function recordFailed(array $due, string $reason, string $by): int
    {
        return self::saveLog(self::currentDatabase(), $due, ['status' => 'FAILED', 'reason' => $reason], $by);
    }

    /** รหัสสถานพยาบาล: opdconfig.hospitalcode ของ HOSxP ไม่งั้นค่าตั้ง */
    private static function hcode(array $cfg): ?string
    {
        if (self::hasTable('opdconfig')) {
            try {
                $r = self::one('SELECT hospitalcode FROM opdconfig');
                if ($r && trim((string)$r['hospitalcode']) !== '') {
                    return trim((string)$r['hospitalcode']);
                }
            } catch (PDOException $e) {
                // ไม่มีคอลัมน์ hospitalcode: ใช้ค่าตั้ง
            }
        }
        return $cfg['hcode'] !== null && $cfg['hcode'] !== '' ? (string)$cfg['hcode'] : null;
    }

    /** hos_guid แบบแถวใน hosxp4_test: {XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX} ตัวพิมพ์ใหญ่ */
    private static function guid(): string
    {
        $h = strtoupper(bin2hex(random_bytes(16)));
        return '{' . substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20) . '}';
    }

    /** VN แบบ HOSxP: ปี พ.ศ. 2 หลัก + ดดวว + ชชนนวว */
    public static function makeVn(string $date, string $time): string
    {
        $d = new DateTime($date . ' ' . $time);
        return sprintf('%02d', ((int)$d->format('Y') + 543) % 100) . $d->format('mdHis');
    }

    /** อายุ [ปี, เดือน, วัน] ณ วันรับบริการ */
    public static function ageYmd(string $birthday, string $on): array
    {
        $diff = (new DateTime($birthday))->diff(new DateTime($on));
        return [(int)$diff->y, (int)$diff->m, (int)$diff->d];
    }
}
