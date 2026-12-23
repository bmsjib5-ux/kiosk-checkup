<?php
// Slot นัดที่ตารางคิวของ HOSxP (แบบเดียวกับ BMS-Appointment/slot-admin + gateway.create_qs_schedule)
// 21/12/2569 ผู้ใช้เลือก "HOSxP อย่างเดียว": ตู้จองคิวจาก opd_qs_slot ตรง · ตู้จองคิวได้ทุกประเภท
//
// ตาราง HOSxP (อ่านจาก hosxp_direct ฐานเดียวกับที่เขียน):
//   opd_queue_slot        ช่วงเวลาหลัก (08:00:00-08:59:59) = "ช่วงเวลา" ของตู้ (period 08:00-08:59)
//   opd_queue_slot_type   ประเภทคิว (Walkin / นัดหมาย / นัด Online) queue_priority_id น้อย = จองก่อน
//   opd_qs_limit_type + opd_qs_limit  ชุดโควตา (จำนวนต่อประเภท) ใช้ชุดเดิมซ้ำถ้าตัวเลขตรง
//   opd_queue_schedule    ใบเปิดตรวจ 1 แถว = วัน + doctor_code + ช่วงเวลา
//   opd_qs_slot           คิว 1 แถว = ที่นั่ง 1 ที่ (เลขคิว เวลา ประเภท) ตู้จอง = slot_register 'Y' + ref_key 'CKBK:<booking_id>'
//   opd_qs_slot_summary   สรุปโควตา 1 แถวต่อวัน (ช่วงเวลาต่อกันด้วย ', ')
//
// กันพลาด:
//  - เขียนได้เฉพาะฐานใน hosxp_direct.write_test_databases (ตรวจชื่อฐานจริงทุกครั้ง)
//  - ทุกแถวที่สร้าง/แก้จดใน checkup_hosxp_qs_write · ลด/ลบได้เฉพาะคิวและตารางที่ระบบนี้สร้าง (จดไว้) และยังว่าง ลบด้วยเลข id เท่านั้น
//  - กันจองเกิน: จอง 1 คิว = UPDATE opd_qs_slot ... WHERE opd_qs_slot_id = ? AND คิวยังว่าง (0 แถว = มีคนจองไปก่อน ลองคิวถัดไป)

class HosxpSlots extends HosxpDirect
{
    public const REF_PREFIX = 'CKBK:';
    private const READ_TABLES = ['opd_queue_slot', 'opd_queue_slot_type', 'opd_queue_schedule', 'opd_qs_slot'];
    private const WRITE_TABLES = ['opd_qs_limit_type', 'opd_qs_limit', 'opd_queue_schedule', 'opd_qs_slot', 'opd_qs_slot_summary'];
    private const THAI_DOW = ['อาทิตย์', 'จันทร์', 'อังคาร', 'พุธ', 'พฤหัสบดี', 'ศุกร์', 'เสาร์'];

    /** แถวที่จะจดหลัง transaction ของ HOSxP สำเร็จ [table, pk, action, date, before] */
    private static array $pendingLog = [];
    /** id ของแถวจดที่จะทำเครื่องหมายว่าลบแล้ว (หลัง commit) */
    private static array $pendingDeleted = [];

    /** คลินิก(+แพทย์) ที่เจ้าหน้าที่เลือกดู/ตั้งค่าในคำขอนี้ (null = คลินิกของตู้ตาม hosxp_slot) */
    private static ?array $pick = null;

    /**
     * เลือกคลินิกที่จะดู/เปิดตาราง (หน้าเจ้าหน้าที่เท่านั้น ตู้จองคลินิกของตู้เสมอ)
     * มีแพทย์ = doctor_code 'คลินิก:แพทย์' (tmpl_type 3 แบบ HOSxP) · ไม่มี = doctor_code = คลินิก (tmpl_type 2)
     */
    public static function useClinic(?string $clinic, ?string $doctor = null): void
    {
        self::$pick = null;
        $clinic = trim((string)$clinic);
        $doctor = trim((string)$doctor);
        if ($clinic === '') {
            return;
        }
        if (!preg_match('/^[0-9A-Za-z]{1,10}$/', $clinic) || ($doctor !== '' && !preg_match('/^[0-9A-Za-z]{1,10}$/', $doctor))) {
            throw new ApiError('VALIDATION', 'รหัสคลินิก/แพทย์ไม่ถูกต้อง', 422);
        }
        $code = $doctor !== '' ? $clinic . ':' . $doctor : $clinic;
        if ($code === self::kioskSettings()['doctor_code']) {
            return;
        }
        if (!self::one('SELECT clinic FROM clinic WHERE clinic = ?', [$clinic])) {
            throw new ApiError('NOT_FOUND', 'ไม่พบคลินิก ' . $clinic . ' ใน HOSxP', 404);
        }
        self::$pick = ['clinic' => $clinic, 'doctor_code' => $code, 'tmpl_type' => $doctor !== '' ? 3 : 2, 'prefix' => '', 'kiosk' => false];
    }

    /** ค่าตั้งของคลินิกที่กำลังดู (ที่เลือกไว้ หรือคลินิกของตู้) */
    public static function settings(): array
    {
        return self::$pick ?? self::kioskSettings();
    }

    /** ค่าตั้งของตู้: clinic / doctor_code (รูปตาม tmpl_type) / tmpl_type / prefix · ตั้งจากแท็บ Slot นัด (kioskChoice) ก่อน แล้ว hosxp_slot ใน config */
    public static function kioskSettings(): array
    {
        $out = self::kioskConfig();
        $set = self::kioskChoice();
        if ($set && $set['clinic'] !== $out['clinic']) { // คลินิกเดียวกับ config = คงแพทย์/tmpl_type ของ config
            $out = array_merge($out, ['clinic' => $set['clinic'], 'doctor_code' => $set['clinic'], 'tmpl_type' => 2]);
        }
        if ($out['doctor_code'] === '') {
            throw new ApiError('SLOT_NOT_CONFIGURED', 'ยังไม่ได้ตั้งคลินิกของตู้ ตั้งได้ที่แท็บ Slot นัด', 500);
        }
        return $out;
    }

    private static function kioskConfig(): array
    {
        $cfg = App::config();
        $s = (array)($cfg['hosxp_slot'] ?? []);
        $clinic = trim((string)($s['clinic'] ?? ''));
        if ($clinic === '') {
            $clinic = trim((string)($cfg['hosxp_visit']['clinic'] ?? '')); // ว่าง = คลินิกเดียวกับใบนัด
        }
        $doc = trim((string)($s['doctor_code'] ?? ''));
        return [
            'clinic' => $clinic,
            'doctor_code' => $doc !== '' ? $doc : $clinic,
            'tmpl_type' => isset($s['tmpl_type']) && $s['tmpl_type'] !== null && $s['tmpl_type'] !== '' ? (int)$s['tmpl_type'] : 2,
            'prefix' => preg_replace('/[^0-9A-Za-z]/', '', (string)($s['prefix'] ?? '')),
            'kiosk' => true,
        ];
    }

    /** การ์ด "คลินิกของตู้": ค่าที่ใช้อยู่ + ที่มา (screen / config / null = ยังไม่ได้ตั้ง) + ตัวเลือกคลินิก/แผนกจาก HOSxP */
    public static function kioskInfo(): array
    {
        $set = self::kioskChoice();
        $visit = (array)(App::config()['hosxp_visit'] ?? []);
        $clinic = $set['clinic'] ?? self::kioskConfig()['clinic'];
        [$depRows, $clinics] = BmsSession::parallel([
            function () { return self::hasTable('kskdepartment') ? self::all('SELECT depcode, department, depcode_active FROM kskdepartment ORDER BY depcode') : []; },
            function () { return self::clinics(); },
        ]);
        $deps = [];
        foreach ($depRows as $r) {
            if (strtoupper(trim((string)$r['depcode_active'])) !== 'N') {
                $deps[] = ['code' => trim((string)$r['depcode']), 'name' => trim((string)$r['department'])];
            }
        }
        return ['clinic' => $clinic, 'depcode' => $set ? $set['depcode'] : trim((string)($visit['depcode'] ?? '')),
            'source' => $set ? 'screen' : ($clinic !== '' ? 'config' : null), 'database' => self::currentDatabase(),
            'clinics' => $clinics, 'departments' => $deps];
    }

    /** ตั้งคลินิก + แผนกในใบนัดของตู้ (checkup_setting ไม่แตะ HOSxP) ทุกเครื่องที่ใช้ฐานระบบเดียวกันได้ค่านี้ · คลินิกว่าง = ล้าง กลับไปใช้ config */
    public static function setKioskClinic(string $clinic, string $depcode, string $by): array
    {
        $clinic = trim($clinic);
        $depcode = trim($depcode);
        if ($clinic === '') {
            Db::exec('DELETE FROM checkup_setting WHERE k = ?', [self::kioskClinicKey()]);
        } else {
            if (!preg_match('/^[0-9A-Za-z]{1,3}$/', $clinic) || !preg_match('/^[0-9A-Za-z]{0,3}$/', $depcode)) {
                throw new ApiError('VALIDATION', 'รหัสคลินิก/แผนกไม่ถูกต้อง', 422);
            }
            if (!self::one('SELECT clinic FROM clinic WHERE clinic = ?', [$clinic])) {
                throw new ApiError('NOT_FOUND', 'ไม่พบคลินิก ' . $clinic . ' ใน HOSxP', 404);
            }
            if ($depcode !== '' && !self::one('SELECT depcode FROM kskdepartment WHERE depcode = ?', [$depcode])) {
                throw new ApiError('NOT_FOUND', 'ไม่พบแผนก ' . $depcode . ' ใน HOSxP', 404);
            }
            Db::exec(Db::upsert('checkup_setting', ['k', 'v'], ['k'], ['v' => null]), [self::kioskClinicKey(), json_encode(['clinic' => $clinic, 'depcode' => $depcode])]);
        }
        error_log('checkup kiosk clinic ' . self::currentDatabase() . ' = ' . ($clinic !== '' ? $clinic . '/' . $depcode : '(clear)') . ' by ' . $by);
        return self::kioskInfo();
    }

    /** '08:00:00' + '08:59:59' -> '08:00-08:59' (รูปเดียวกับ checkup_booking.slot_period) */
    public static function period($start, $finish): string
    {
        return substr((string)$start, 0, 5) . '-' . substr((string)$finish, 0, 5);
    }

    private static function taken(array $r): bool
    {
        return strtoupper(trim((string)($r['slot_register'] ?? ''))) === 'Y'
            || strtoupper(trim((string)($r['slot_busy'] ?? ''))) === 'Y'
            || trim((string)($r['vn'] ?? '')) !== '';
    }

    private static function requireTables(array $tables): void
    {
        foreach ($tables as $t) {
            if (!self::hasTable($t)) {
                throw new ApiError('NO_TABLE', 'ฐาน ' . self::currentDatabase() . ' ไม่มีตารางคิว ' . $t . ' ของ HOSxP', 422);
            }
        }
    }

    // ---------------------------------------------------------------- อ่าน

    /** ช่วงเวลา ประเภทคิว ชุดโควตา ค่าตั้ง และฐานที่ต่ออยู่ (ฟอร์มเปิดตาราง) */
    public static function catalog(): array
    {
        self::requireTables(self::READ_TABLES);
        $s = self::settings();
        $db = self::currentDatabase();
        $hasLimits = self::hasTable('opd_qs_limit_type') && self::hasTable('opd_qs_limit');
        $q = BmsSession::parallel([
            'periods' => function () { return self::all('SELECT opd_queue_slot_id, opd_queue_slot_name, opd_queue_slot_start_time, opd_queue_slot_finish_time FROM opd_queue_slot ORDER BY opd_queue_slot_start_time, opd_queue_slot_id'); },
            'types' => function () { return self::all('SELECT opd_queue_slot_type_id, opd_queue_slot_type_name, queue_priority_id FROM opd_queue_slot_type ORDER BY opd_queue_slot_type_id'); },
            'limit_types' => function () use ($hasLimits) { return $hasLimits ? self::all('SELECT opd_qs_limit_type_id, opd_qs_limit_type_name FROM opd_qs_limit_type ORDER BY opd_qs_limit_type_id') : []; },
            'limits' => function () use ($hasLimits) { return $hasLimits ? self::all('SELECT opd_qs_limit_type_id, opd_queue_slot_type_id, limit_qty FROM opd_qs_limit') : []; },
            'prefix' => function () use ($s) { return self::prefixInfo($s); },
            'kiosk' => function () { return self::kioskInfo(); },
            'doctors' => function () use ($s) { return self::doctors($s['clinic']); },
        ]);
        $periods = array_map(function ($r) {
            return ['id' => (int)$r['opd_queue_slot_id'], 'name' => trim((string)$r['opd_queue_slot_name']),
                'start' => substr((string)$r['opd_queue_slot_start_time'], 0, 8), 'finish' => substr((string)$r['opd_queue_slot_finish_time'], 0, 8),
                'period' => self::period($r['opd_queue_slot_start_time'], $r['opd_queue_slot_finish_time'])];
        }, $q['periods']);
        $types = array_map(function ($r) {
            return ['id' => (int)$r['opd_queue_slot_type_id'], 'name' => trim((string)$r['opd_queue_slot_type_name']), 'priority' => $r['queue_priority_id'] === null ? 99 : (int)$r['queue_priority_id']];
        }, $q['types']);
        $limits = [];
        if ($hasLimits) {
            $names = [];
            foreach ($q['limit_types'] as $r) {
                $names[(int)$r['opd_qs_limit_type_id']] = trim((string)$r['opd_qs_limit_type_name']);
            }
            $qty = [];
            foreach ($q['limits'] as $r) {
                $qty[(int)$r['opd_qs_limit_type_id']][(string)(int)$r['opd_queue_slot_type_id']] = (int)$r['limit_qty'];
            }
            foreach ($names as $id => $n) {
                $limits[] = ['id' => $id, 'name' => $n, 'qty' => (object)($qty[$id] ?? [])];
            }
        }
        $prefix = $q['prefix'];
        $kiosk = $q['kiosk'];
        $clinics = $kiosk['clinics'];
        unset($kiosk['clinics']); // ใช้รายการเดียวกับ clinics ด้านนอก
        return ['settings' => $s, 'database' => $db, 'writable' => self::writeAllowed($db), 'write_note' => self::writeBlock(), 'periods' => $periods, 'types' => $types, 'limits' => $limits, 'prefix' => $prefix['prefix'], 'prefix_source' => $prefix['source'],
            'kiosk_clinic' => $kiosk['clinic'], 'clinics' => $clinics, 'kiosk' => $kiosk, 'doctors' => $q['doctors']];
    }

    /** คลินิกที่ใช้งานอยู่ของ HOSxP (+คลินิกของตู้) app_qs = เปิดจองคิวผ่านแอป clinic.use_app_qs_slot ('Y' = เปิด, null = ฐานไม่มีช่องนี้) */
    public static function clinics(): array
    {
        $cols = self::columns('clinic');
        $sel = ['clinic', 'name'];
        foreach (['active_status', 'use_app_qs_slot', 'opd_qs_schedule_tmpl_type_id'] as $c) {
            if (in_array($c, $cols, true)) {
                $sel[] = $c;
            }
        }
        $kiosk = self::kioskChoice()['clinic'] ?? self::kioskConfig()['clinic'];
        $out = [];
        foreach (self::all('SELECT ' . implode(', ', $sel) . ' FROM clinic ORDER BY clinic') as $r) {
            $code = trim((string)$r['clinic']);
            if (strtoupper(trim((string)($r['active_status'] ?? 'Y'))) === 'N' && $code !== $kiosk) {
                continue;
            }
            $out[] = ['code' => $code, 'name' => trim((string)$r['name']),
                'app_qs' => array_key_exists('use_app_qs_slot', $r) ? strtoupper(trim((string)$r['use_app_qs_slot'])) === 'Y' : null,
                'tmpl_type' => isset($r['opd_qs_schedule_tmpl_type_id']) ? (int)$r['opd_qs_schedule_tmpl_type_id'] : null,
                'kiosk' => $code === $kiosk];
        }
        return $out;
    }

    /** แพทย์ที่เคยมีตาราง/อักษรนำเลขคิวในคลินิกนี้ (ตาราง HOSxP แบบ คลินิก:แพทย์) */
    public static function doctors(string $clinic): array
    {
        if ($clinic === '') {
            return [];
        }
        [$prefixRows, $schedRows] = BmsSession::parallel([
            function () use ($clinic) { return self::hasTable('opd_qs_clinic_doctor_prefix') ? self::all('SELECT doctor_code FROM opd_qs_clinic_doctor_prefix WHERE clinic = ?', [$clinic]) : []; },
            function () use ($clinic) { return self::all('SELECT doctor_code FROM opd_queue_schedule WHERE doctor_code LIKE ? GROUP BY doctor_code', [$clinic . ':%']); },
        ]);
        $codes = [];
        foreach ($prefixRows as $r) {
            $codes[trim((string)$r['doctor_code'])] = true;
        }
        foreach ($schedRows as $r) {
            $codes[substr(trim((string)$r['doctor_code']), strlen($clinic) + 1)] = true;
        }
        unset($codes['']);
        $names = [];
        if ($codes && self::hasTable('doctor')) {
            $keys = array_keys($codes);
            $in = implode(',', array_fill(0, count($keys), '?'));
            foreach (self::all("SELECT code, name FROM doctor WHERE code IN ($in)", array_map('strval', $keys)) as $r) {
                $names[trim((string)$r['code'])] = trim((string)$r['name']);
            }
        }
        $out = [];
        foreach (array_keys($codes) as $c) {
            $out[] = ['code' => (string)$c, 'name' => $names[(string)$c] ?? ''];
        }
        usort($out, function ($a, $b) { return strcmp($a['code'], $b['code']); });
        return $out;
    }

    /** เปิด/ปิดจองคิวผ่านแอปของคลินิก = clinic.use_app_qs_slot 'Y'/'N' (ผู้ใช้อนุมัติ 21/12/2569 เฉพาะฐานทดสอบ · จดค่าเดิมคืนได้) */
    public static function setClinicAppQs(string $clinic, bool $on, string $by): array
    {
        $clinic = trim($clinic);
        if (!preg_match('/^[0-9A-Za-z]{1,10}$/', $clinic)) {
            throw new ApiError('VALIDATION', 'รหัสคลินิกไม่ถูกต้อง', 422);
        }
        self::qsWritable();
        if (!in_array('use_app_qs_slot', self::columns('clinic'), true)) {
            throw new ApiError('NO_COLUMN', 'ตาราง clinic ของฐาน ' . self::currentDatabase() . ' ไม่มีช่อง use_app_qs_slot', 422);
        }
        $row = self::one('SELECT clinic, use_app_qs_slot FROM clinic WHERE clinic = ?', [$clinic]);
        if (!$row) {
            throw new ApiError('NOT_FOUND', 'ไม่พบคลินิก ' . $clinic . ' ใน HOSxP', 404);
        }
        self::write($on ? 'เปิดจองคิวผ่านแอปของคลินิก' : 'ปิดจองคิวผ่านแอปของคลินิก', $by, function () use ($clinic, $on, $row) {
            self::pdo()->prepare('UPDATE clinic SET use_app_qs_slot = ? WHERE clinic = ?')->execute([$on ? 'Y' : 'N', $clinic]);
            self::$pendingLog[] = ['clinic', 0, 'UPDATE', null, ['clinic' => $clinic, 'use_app_qs_slot' => $row['use_app_qs_slot']], $clinic];
        });
        return ['clinic' => $clinic, 'app_qs' => $on];
    }

    /**
     * ตารางคิวทั้งเดือนของคลินิกตรวจสุขภาพ: 1 แถว = วัน + ช่วงเวลา (opd_queue_schedule)
     * capacity = คิวทั้งหมดทุกประเภท · booked = คิวที่ถูกจอง/ใช้แล้ว (ตู้หรือ HOSxP) · kiosk = จองจากตู้
     */
    public static function month(string $ym): array
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            throw new ApiError('BAD_REQUEST', 'เดือนไม่ถูกต้อง', 400);
        }
        $from = $ym . '-01';
        return self::range($from, date('Y-m-t', strtotime($from)));
    }

    public static function range(string $from, string $to): array
    {
        self::requireTables(self::READ_TABLES);
        $s = self::settings();
        $db = self::currentDatabase();
        [$scheds, $queues] = BmsSession::parallel([
            function () use ($from, $to, $s) { return self::all('SELECT s.opd_queue_schedule_id, s.schedule_date, s.opd_queue_slot_id, s.opd_qs_limit_type_id,
                                    q.opd_queue_slot_name, q.opd_queue_slot_start_time, q.opd_queue_slot_finish_time
                               FROM opd_queue_schedule s JOIN opd_queue_slot q ON q.opd_queue_slot_id = s.opd_queue_slot_id
                              WHERE s.schedule_date BETWEEN ? AND ? AND s.doctor_code = ?
                              ORDER BY s.schedule_date, q.opd_queue_slot_start_time, s.opd_queue_schedule_id', [$from, $to, $s['doctor_code']]); },
            function () use ($from, $to, $s) { return self::all('SELECT opd_qs_slot_id, opd_queue_schedule_id, opd_queue_slot_type_id, slot_register, slot_busy, vn, ref_key
                              FROM opd_qs_slot WHERE schedule_date BETWEEN ? AND ? AND doctor_code = ?', [$from, $to, $s['doctor_code']]); },
        ]);
        $slots = [];
        foreach ($queues as $r) {
            $slots[(int)$r['opd_queue_schedule_id']][] = $r;
        }
        $ours = self::oursIn($db, $from, $to);
        // ปิดรับจากตู้ / นัดค้างของตู้ = เฉพาะคลินิกของตู้
        $kiosk = !empty($s['kiosk']) && !Features::settingsOnly(); // โหมดตั้งค่าอย่างเดียวไม่มีตารางของตู้
        $closed = [];
        foreach ($kiosk ? Db::all('SELECT slot_date, slot_period FROM checkup_slot_closed WHERE slot_date BETWEEN ? AND ?', [$from, $to]) : [] as $r) {
            $closed[Hosxp::dateOnly($r['slot_date']) . '|' . $r['slot_period']] = true;
        }
        $pending = [];
        foreach ($kiosk ? Db::all("SELECT slot_date, slot_period, COUNT(*) AS n FROM checkup_booking WHERE status = 'BOOKED' AND slot_date BETWEEN ? AND ? GROUP BY slot_date, slot_period", [$from, $to]) : [] as $r) {
            $pending[Hosxp::dateOnly($r['slot_date']) . '|' . $r['slot_period']] = (int)$r['n'];
        }
        $out = [];
        foreach ($scheds as $h) {
            $sid = (int)$h['opd_queue_schedule_id'];
            $date = Hosxp::dateOnly($h['schedule_date']);
            $period = self::period($h['opd_queue_slot_start_time'], $h['opd_queue_slot_finish_time']);
            $cap = $used = $kiosk = $removable = 0;
            $types = [];
            foreach ($slots[$sid] ?? [] as $r) {
                $t = (string)(int)$r['opd_queue_slot_type_id'];
                $types[$t] = $types[$t] ?? ['total' => 0, 'used' => 0, 'removable' => 0];
                $types[$t]['total']++;
                $cap++;
                if (self::taken($r)) {
                    $used++;
                    $types[$t]['used']++;
                    if (strpos((string)$r['ref_key'], self::REF_PREFIX) === 0) {
                        $kiosk++;
                    }
                } elseif (isset($ours['opd_qs_slot'][(int)$r['opd_qs_slot_id']])) {
                    $removable++;
                    $types[$t]['removable']++;
                }
            }
            $out[] = [
                'date' => $date, 'period' => $period, 'name' => trim((string)$h['opd_queue_slot_name']),
                'schedule_id' => $sid, 'slot_id' => (int)$h['opd_queue_slot_id'],
                'capacity' => $cap, 'booked' => $used, 'left' => max(0, $cap - $used), 'kiosk' => $kiosk,
                'closed' => isset($closed[$date . '|ALL']) || isset($closed[$date . '|' . $period]),
                'pending' => $pending[$date . '|' . $period] ?? 0,
                'types' => (object)$types,
                'ours' => isset($ours['opd_queue_schedule'][$sid]), 'removable' => $removable,
            ];
        }
        return $out;
    }

    /** แถวที่ระบบนี้สร้างไว้ (ยังไม่ลบ) [table][pk] = log id */
    private static function oursIn(string $db, string $from, string $to): array
    {
        $out = ['opd_queue_schedule' => [], 'opd_qs_slot' => []];
        foreach (Db::all("SELECT id, table_name, pk FROM checkup_hosxp_qs_write
                           WHERE db_name = ? AND action = 'INSERT' AND deleted_at IS NULL AND schedule_date BETWEEN ? AND ?
                             AND table_name IN ('opd_queue_schedule', 'opd_qs_slot')", [$db, $from, $to]) as $r) {
            $out[$r['table_name']][(int)$r['pk']] = (int)$r['id'];
        }
        return $out;
    }

    /** อักษรนำที่เจ้าหน้าที่ตั้งจากแท็บ Slot นัด (checkup_setting ไม่แตะ HOSxP) */
    private static function prefixKey(string $doctorCode): string
    {
        return 'slot_prefix:' . $doctorCode;
    }

    /** ตั้ง/ล้าง (ค่าว่าง) อักษรนำเลขคิวของคลินิกที่กำลังดู · HOSxP ตั้งไว้แล้ว = แก้ที่ HOSxP */
    public static function setPrefix(string $prefix, string $by): array
    {
        $s = self::settings();
        $prefix = strtoupper(trim($prefix));
        if ($prefix !== '' && !preg_match('/^[A-Z]{1,5}$/', $prefix)) {
            throw new ApiError('VALIDATION', 'อักษรนำเลขคิวต้องเป็นตัวอักษรอังกฤษ 1–5 ตัว เช่น HC', 422);
        }
        if (self::prefixInfo($s)['source'] === 'hosxp') {
            throw new ApiError('PREFIX_IN_HOSXP', 'คลินิกนี้ตั้งอักษรนำเลขคิวไว้ใน HOSxP แล้ว ต้องแก้ที่ HOSxP', 409);
        }
        if ($prefix === '') {
            Db::exec('DELETE FROM checkup_setting WHERE k = ?', [self::prefixKey($s['doctor_code'])]);
        } else {
            Db::exec(Db::upsert('checkup_setting', ['k', 'v'], ['k'], ['v' => null]), [self::prefixKey($s['doctor_code']), $prefix]);
        }
        error_log('checkup slot prefix ' . $s['doctor_code'] . ' = ' . ($prefix ?: '(clear)') . ' by ' . $by);
        return self::prefixInfo($s);
    }

    private static function prefix(array $s): string
    {
        $p = self::prefixInfo($s)['prefix'];
        if ($p === null) {
            throw new ApiError('NO_QUEUE_PREFIX', 'คลินิก ' . $s['clinic'] . ' ยังไม่ได้ตั้งอักษรนำเลขคิว ใส่ที่ช่อง "เลขคิวขึ้นต้นด้วย" ด้านบนของแท็บ Slot นัด แล้วกดบันทึก', 422);
        }
        return $p;
    }

    /**
     * อักษรนำเลขคิวและที่มา: opd_qs_clinic_doctor_prefix / clinic.queue_prefix (hosxp) -> ตั้งจากหน้าจอ (screen)
     * -> คิวเดิมของ doctor_code (queues) -> hosxp_slot.prefix (config) · ไม่มีเลย = null
     */
    private static function prefixInfo(array $s): array
    {
        $plain = strpos($s['doctor_code'], ':') !== false ? substr($s['doctor_code'], strpos($s['doctor_code'], ':') + 1) : $s['doctor_code'];
        $byDoctor = self::hasTable('opd_qs_clinic_doctor_prefix');
        $byClinic = $s['clinic'] !== '' && in_array('queue_prefix', self::columns('clinic'), true);
        foreach (BmsSession::parallel([
            function () use ($s, $plain, $byDoctor) { return $byDoctor ? self::one('SELECT queue_prefix FROM opd_qs_clinic_doctor_prefix WHERE clinic = ? AND doctor_code = ?', [$s['clinic'], $plain]) : null; },
            function () use ($s, $byClinic) { return $byClinic ? self::one('SELECT queue_prefix FROM clinic WHERE clinic = ?', [$s['clinic']]) : null; },
        ]) as $r) {
            if ($r && trim((string)$r['queue_prefix']) !== '') {
                return ['prefix' => trim((string)$r['queue_prefix']), 'source' => 'hosxp'];
            }
        }
        $set = App::setting(self::prefixKey($s['doctor_code']));
        if ($set !== '') {
            return ['prefix' => $set, 'source' => 'screen'];
        }
        $r = self::one("SELECT queue_slot_number, queue_slot_number_int FROM opd_qs_slot WHERE doctor_code = ? AND queue_slot_number IS NOT NULL
                         ORDER BY schedule_date DESC, queue_slot_number_int DESC LIMIT 1", [$s['doctor_code']]);
        if ($r && preg_match('/^([A-Za-z]+)\d+$/', trim((string)$r['queue_slot_number']), $m)) {
            return ['prefix' => $m[1], 'source' => 'queues'];
        }
        if ($s['prefix'] !== '') {
            return ['prefix' => $s['prefix'], 'source' => 'config'];
        }
        return ['prefix' => null, 'source' => null];
    }

    // ---------------------------------------------------------------- เขียน (เฉพาะฐานทดสอบ)

    private static function qsWritable(): string
    {
        try {
            Db::one('SELECT id, row_before, pk_text FROM checkup_hosxp_qs_write WHERE 1 = 0');
            if (!Features::settingsOnly()) {
                Db::one('SELECT qs_slot_id, qs_db FROM checkup_booking WHERE 1 = 0');
            }
        } catch (PDOException $e) {
            throw new ApiError('SCHEMA_OUTDATED', 'ฐานระบบตู้ยังไม่ได้อัปเดตโครงสร้าง (database/016_hosxp_slot.sql) กดอัปเดตโครงสร้างในแท็บการเชื่อมต่อก่อน', 503);
        }
        $db = self::currentDatabase();
        if (!self::writeAllowed($db)) {
            throw new ApiError('WRITE_NOT_ALLOWED', 'ฐาน ' . $db . ' ไม่อยู่ในรายชื่อฐานทดสอบที่อนุญาตให้เขียนตารางคิว (hosxp_direct.write_test_databases)', 403);
        }
        self::requireTables(array_merge(self::READ_TABLES, self::WRITE_TABLES));
        if (self::driver() === 'mysql') {
            // MyISAM ย้อน transaction ไม่ได้: ล้มกลางทางจะเหลือคิวที่ไม่ได้จดเลข ลบคืนไม่ได้
            $in = implode(',', array_fill(0, count(self::WRITE_TABLES), '?'));
            foreach (self::all("SELECT table_name AS t, engine AS e FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ($in)", self::WRITE_TABLES) as $r) {
                if (strtolower((string)$r['e']) !== 'innodb') {
                    throw new ApiError('NON_TRANSACTIONAL', 'ตาราง ' . $r['t'] . ' ของฐาน ' . $db . ' เป็น ' . $r['e'] . ' ย้อนการเขียนไม่ได้', 422);
                }
            }
        }
        return $db;
    }

    /** INSERT แถว (เฉพาะคอลัมน์ที่ฐานมี) แล้วรอจด */
    private static function add(string $table, array $row, string $pk, ?string $date): void
    {
        self::insertRow($table, array_filter($row, function ($v) { return $v !== null; }), [$pk]);
        self::$pendingLog[] = [$table, (int)$row[$pk], 'INSERT', $date, null];
    }

    /** UPDATE แถวเดียวด้วย pk (จดค่าเดิมไว้คืนได้) */
    private static function change(string $table, string $pk, int $id, array $set, ?string $date): void
    {
        $before = self::one("SELECT * FROM $table WHERE $pk = ?", [$id]);
        $cols = array_keys($set);
        self::pdo()->prepare("UPDATE $table SET " . implode(', ', array_map(function ($c) { return "$c = ?"; }, $cols)) . " WHERE $pk = ?")
            ->execute(array_merge(array_values($set), [$id]));
        self::$pendingLog[] = [$table, $id, 'UPDATE', $date, $before];
    }

    /** จดทุกแถวที่เพิ่งเขียน (หลัง HOSxP commit แล้ว) */
    private static function flushLog(string $db, string $by): void
    {
        $rows = self::$pendingLog;
        $deleted = self::$pendingDeleted;
        self::$pendingLog = self::$pendingDeleted = [];
        if (!$rows && !$deleted) {
            return;
        }
        Db::tx(function (PDO $pdo) use ($rows, $deleted, $db, $by) {
            $st = $pdo->prepare('INSERT INTO checkup_hosxp_qs_write (db_name, table_name, pk, pk_text, action, schedule_date, row_before, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($rows as $r) {
                [$t, $pk, $a, $d, $before] = $r;
                $st->execute([$db, $t, $pk, $r[5] ?? null, $a, $d, $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE), $by]);
            }
            $now = date('Y-m-d H:i:s');
            $st = $pdo->prepare('UPDATE checkup_hosxp_qs_write SET deleted_at = ?, deleted_by = ? WHERE id = ? AND db_name = ? AND deleted_at IS NULL');
            $one = $pdo->prepare('SELECT table_name, pk FROM checkup_hosxp_qs_write WHERE id = ?');
            // แถวที่ลบไปแล้ว: แถวจดการแก้ (UPDATE) ของแถวเดียวกันก็ปิดด้วย
            $upd = $pdo->prepare("UPDATE checkup_hosxp_qs_write SET deleted_at = ?, deleted_by = ? WHERE db_name = ? AND table_name = ? AND pk = ? AND action = 'UPDATE' AND deleted_at IS NULL");
            foreach ($deleted as $id) {
                $st->execute([$now, $by, $id, $db]);
                $one->execute([$id]);
                if ($r = $one->fetch(PDO::FETCH_ASSOC)) {
                    $upd->execute([$now, $by, $db, $r['table_name'], (int)$r['pk']]);
                }
            }
        });
    }

    /** เขียน HOSxP ใน transaction เดียว แล้วจดเลขแถว */
    private static function write(string $what, string $by, callable $fn)
    {
        $db = self::qsWritable();
        self::$pendingLog = self::$pendingDeleted = [];
        try {
            $r = self::tx($fn, $what);
        } catch (Throwable $e) {
            self::$pendingLog = self::$pendingDeleted = [];
            throw $e;
        }
        self::flushLog($db, $by);
        return $r;
    }

    private static function sec(string $t): int
    {
        $p = array_map('intval', explode(':', substr($t, 0, 8)) + [0, 0, 0]);
        return $p[0] * 3600 + $p[1] * 60 + ($p[2] ?? 0);
    }

    private static function hms(int $sec): string
    {
        $sec = max(0, min(86399, $sec));
        return sprintf('%02d:%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60);
    }

    /** ชุดโควตาที่ตัวเลขตรงกับที่ขอ ไม่มีก็สร้างใหม่ (แบบ gateway.ensure_limit_type) */
    private static function limitType(array $qty, array $typeNames): int
    {
        $have = [];
        foreach (self::all('SELECT opd_qs_limit_type_id, opd_queue_slot_type_id, limit_qty FROM opd_qs_limit') as $r) {
            if ((int)$r['limit_qty'] > 0) {
                $have[(int)$r['opd_qs_limit_type_id']][(int)$r['opd_queue_slot_type_id']] = (int)$r['limit_qty'];
            }
        }
        ksort($have);
        foreach ($have as $id => $m) {
            ksort($m);
            if ($m === $qty) {
                return $id;
            }
        }
        $label = implode(' / ', array_map(function ($t) use ($qty, $typeNames) { return ($typeNames[$t] ?? 'ประเภท ' . $t) . ' ' . $qty[$t]; }, array_keys($qty))) . ' = ' . array_sum($qty);
        [$tid] = self::nextId('opd_qs_limit_type', 'opd_qs_limit_type_id', 'opd_qs_limit_type_id');
        self::add('opd_qs_limit_type', ['opd_qs_limit_type_id' => $tid, 'opd_qs_limit_type_name' => mb_substr($label, 0, 120)], 'opd_qs_limit_type_id', null);
        foreach ($qty as $t => $n) {
            [$lid] = self::nextId('opd_qs_limit', 'opd_qs_limit_id', 'opd_qs_limit_id');
            self::add('opd_qs_limit', ['opd_qs_limit_id' => $lid, 'opd_qs_limit_type_id' => $tid, 'opd_queue_slot_type_id' => $t, 'limit_qty' => $n], 'opd_qs_limit_id', null);
        }
        return $tid;
    }

    /**
     * เปิดตารางคิวเป็นช่วงวัน (3 ชั้นแบบ HOSxP) ข้ามวันหยุด (holiday) วันที่ไม่ได้เลือก และวัน+ช่วงที่มีตารางอยู่แล้ว
     * $weekdays = [1..7] (1 = จันทร์) · $lines = [['slot_id' => opd_queue_slot_id, 'limits' => [type_id => จำนวน]], ...]
     */
    public static function create(string $from, string $to, array $weekdays, array $lines, string $by): array
    {
        if (!App::isDate($from) || !App::isDate($to) || $to < $from) {
            throw new ApiError('VALIDATION', 'ช่วงวันที่ไม่ถูกต้อง', 422);
        }
        if ($from <= App::today()) {
            throw new ApiError('VALIDATION', 'เปิดตารางได้ตั้งแต่พรุ่งนี้เป็นต้นไป', 422);
        }
        if ((strtotime($to) - strtotime($from)) / 86400 > 186) {
            throw new ApiError('VALIDATION', 'เปิดได้ครั้งละไม่เกิน 6 เดือน', 422);
        }
        $weekdays = array_values(array_intersect(array_map('intval', $weekdays), [1, 2, 3, 4, 5, 6, 7]));
        if (!$weekdays) {
            throw new ApiError('VALIDATION', 'กรุณาเลือกวันในสัปดาห์', 422);
        }
        $db = self::qsWritable();
        $s = self::settings();
        $cat = self::catalog();
        $win = [];
        foreach ($cat['periods'] as $p) {
            $win[$p['id']] = $p;
        }
        $typeNames = [];
        $prio = [];
        foreach ($cat['types'] as $t) {
            $typeNames[$t['id']] = $t['name'];
            $prio[$t['id']] = $t['priority'];
        }
        $plan = [];
        foreach ($lines as $l) {
            $l = is_array($l) ? $l : [];
            $gid = (int)($l['slot_id'] ?? 0);
            if (!isset($win[$gid])) {
                throw new ApiError('VALIDATION', 'ไม่รู้จักช่วงเวลา opd_queue_slot_id ' . $gid, 422);
            }
            if (isset($plan[$gid])) {
                throw new ApiError('VALIDATION', 'เลือกช่วง ' . $win[$gid]['name'] . ' ซ้ำ', 422);
            }
            $qty = [];
            foreach ((array)($l['limits'] ?? []) as $t => $n) {
                if (!isset($typeNames[(int)$t])) {
                    throw new ApiError('VALIDATION', 'ไม่รู้จักประเภทคิว ' . $t, 422);
                }
                if (!is_numeric($n) || (int)$n < 0 || (int)$n > 300) {
                    throw new ApiError('VALIDATION', 'จำนวนคิวต่อประเภทต้องเป็น 0–300', 422);
                }
                if ((int)$n > 0) {
                    $qty[(int)$t] = (int)$n;
                }
            }
            ksort($qty);
            if (!$qty) {
                throw new ApiError('VALIDATION', 'ช่วง ' . $win[$gid]['name'] . ' ยังไม่ได้ใส่จำนวนคิว', 422);
            }
            if (array_sum($qty) > 300) {
                throw new ApiError('VALIDATION', 'ช่วง ' . $win[$gid]['name'] . ' ขอคิวเกิน 300 ใบ', 422);
            }
            $plan[$gid] = ['gid' => $gid, 'qty' => $qty, 'win' => $win[$gid]];
        }
        if (!$plan) {
            throw new ApiError('VALIDATION', 'กรุณาเลือกช่วงเวลาอย่างน้อย 1 ช่วง', 422);
        }
        uasort($plan, function ($a, $b) { return strcmp($a['win']['start'], $b['win']['start']); });

        $holidays = array_map([Hosxp::class, 'dateOnly'], array_column(self::all('SELECT holiday_date FROM holiday WHERE holiday_date BETWEEN ? AND ?', [$from, $to]), 'holiday_date'));
        $exist = [];
        foreach (self::all('SELECT schedule_date, opd_queue_slot_id FROM opd_queue_schedule WHERE schedule_date BETWEEN ? AND ? AND doctor_code = ?', [$from, $to, $s['doctor_code']]) as $r) {
            $exist[Hosxp::dateOnly($r['schedule_date']) . '|' . (int)$r['opd_queue_slot_id']] = true;
        }
        $days = $skippedHoliday = $skippedExisting = [];
        $total = 0;
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $iso = $d->format('Y-m-d');
            if (!in_array((int)$d->format('N'), $weekdays, true)) {
                continue;
            }
            if (in_array($iso, $holidays, true)) {
                $skippedHoliday[] = $iso;
                continue;
            }
            $todo = [];
            foreach ($plan as $p) {
                if (isset($exist[$iso . '|' . $p['gid']])) {
                    $skippedExisting[] = $iso . ' ' . $p['win']['period'];
                } else {
                    $todo[] = $p;
                    $total += array_sum($p['qty']);
                }
            }
            if ($todo) {
                $days[$iso] = $todo;
            }
        }
        if (!$days) {
            return ['schedules' => 0, 'queues' => 0, 'skipped_holidays' => $skippedHoliday, 'skipped_existing' => $skippedExisting, 'prefix' => null, 'database' => $db];
        }
        if ($total > 5000) {
            throw new ApiError('VALIDATION', 'ครั้งนี้จะสร้างคิว ' . $total . ' ใบ (เกิน 5,000) ย่อยช่วงวันให้สั้นลง', 422);
        }
        $prefix = self::prefix($s);
        $clinicName = '';
        if ($s['clinic'] !== '') {
            $c = self::one('SELECT name FROM clinic WHERE clinic = ?', [$s['clinic']]);
            $clinicName = $s['clinic'] . '-' . trim((string)($c['name'] ?? ''));
        }
        $now = date('Y-m-d H:i:s');

        $r = self::write('เปิดตารางคิว', $by, function () use ($days, $s, $prefix, $clinicName, $now, $prio, $typeNames) {
            $sched = $queues = 0;
            foreach ($days as $iso => $todo) {
                $no = (int)(self::one('SELECT COALESCE(MAX(queue_slot_number_int), 0) AS n FROM opd_qs_slot WHERE schedule_date = ? AND doctor_code = ?', [$iso, $s['doctor_code']])['n'] ?? 0);
                foreach ($todo as $p) {
                    $lt = self::limitType($p['qty'], $typeNames);
                    [$sid] = self::nextId('opd_queue_schedule', 'opd_queue_schedule_id', 'opd_queue_schedule_id');
                    $n = array_sum($p['qty']);
                    self::add('opd_queue_schedule', [
                        'opd_queue_schedule_id' => $sid, 'schedule_date' => $iso, 'doctor_code' => $s['doctor_code'],
                        'opd_queue_slot_id' => $p['gid'], 'opd_qs_limit_type_id' => $lt, 'opd_qs_schedule_tmpl_type_id' => $s['tmpl_type'],
                        'slot_count' => $n, 'confirm_count' => 0, 'available_count' => $n,
                        'description_name' => $clinicName !== '' ? mb_substr('คลินิก : ' . $clinicName, 0, 120) : null,
                        'clinic_code' => $s['clinic'] !== '' ? $s['clinic'] : null, 'ref_clinic_name' => $clinicName !== '' ? mb_substr($clinicName, 0, 100) : null,
                        'update_datetime' => $now,
                    ], 'opd_queue_schedule_id', $iso);
                    $sched++;
                    // เวลาต่อคิว = ช่วงเวลา / จำนวนคิวทุกประเภท · ลำดับเวลานับต่อกันข้ามประเภท (ประเภทที่ priority น้อยได้เวลาต้นช่วง)
                    $a = self::sec($p['win']['start']);
                    $step = max(1, intdiv(max(1, self::sec($p['win']['finish']) - $a), $n));
                    $types = array_keys($p['qty']);
                    usort($types, function ($x, $y) use ($prio) { return [$prio[$x] ?? 99, $x] <=> [$prio[$y] ?? 99, $y]; });
                    $i = 0;
                    foreach ($types as $t) {
                        for ($k = 0; $k < $p['qty'][$t]; $k++) {
                            $no++;
                            $t1 = $a + 1 + $i * $step;
                            $t2 = $t1 + $step - 1;
                            $i++;
                            self::addQueue($iso, $sid, $s, $prefix, $no, $t, self::hms($t1), self::hms($t2), $step, $now);
                        }
                    }
                    $queues += $n;
                    self::summaryAdd($iso, $s, substr($p['win']['start'], 0, 5) . ' - ' . substr($p['win']['finish'], 0, 5), $n);
                }
            }
            return ['schedules' => $sched, 'queues' => $queues];
        });
        return $r + ['skipped_holidays' => $skippedHoliday, 'skipped_existing' => $skippedExisting, 'prefix' => $prefix, 'database' => $db];
    }

    private static function addQueue(string $iso, int $sid, array $s, string $prefix, int $no, int $type, string $t1, string $t2, int $step, string $now): void
    {
        [$id] = self::nextId('opd_qs_slot', 'opd_qs_slot_id', 'opd_qs_slot_id');
        self::add('opd_qs_slot', [
            'opd_qs_slot_id' => $id, 'schedule_date' => $iso, 'opd_queue_schedule_id' => $sid, 'doctor_code' => $s['doctor_code'],
            'queue_slot_number' => $prefix . str_pad((string)$no, 3, '0', STR_PAD_LEFT), 'queue_slot_number_int' => $no,
            'start_time' => $t1, 'finish_time' => $t2, 'time_second' => $step,
            'slot_busy' => 'N', 'slot_register' => 'N', 'call_status' => 'N', 'opd_queue_slot_type_id' => $type,
            'opd_qs_schedule_tmpl_type_id' => $s['tmpl_type'],
            'slot_key' => str_replace(':', '', $t1) . str_replace(':', '', $t2) . '-' . $no, 'update_datetime' => $now,
        ], 'opd_qs_slot_id', $iso);
    }

    /** บรรทัดสรุปของวัน: HOSxP เก็บ 1 วัน = 1 แถว ต่อช่วงเวลาด้วย ', ' โควตารวมกัน · $text null = ไม่เพิ่มช่วงเวลา */
    private static function summaryAdd(string $iso, array $s, ?string $text, int $n): void
    {
        $row = self::one('SELECT opd_qs_slot_summary_id, interval_summary_text, total_limit FROM opd_qs_slot_summary WHERE schedule_date = ? AND doctor_code = ?
                           ORDER BY opd_qs_slot_summary_id LIMIT 1', [$iso, $s['doctor_code']]);
        if (!$row) {
            if ($n <= 0) {
                return;
            }
            [$id] = self::nextId('opd_qs_slot_summary', 'opd_qs_slot_summary_id', 'opd_qs_slot_summary_id');
            self::add('opd_qs_slot_summary', ['opd_qs_slot_summary_id' => $id, 'schedule_date' => $iso, 'doctor_code' => $s['doctor_code'],
                'interval_summary_text' => $text, 'total_limit' => $n, 'day_name' => self::THAI_DOW[(int)date('w', strtotime($iso))],
                'opd_qs_schedule_tmpl_type_id' => $s['tmpl_type']], 'opd_qs_slot_summary_id', $iso);
            return;
        }
        $parts = array_values(array_filter(array_map('trim', explode(',', (string)$row['interval_summary_text'])), 'strlen'));
        if ($text !== null && !in_array($text, $parts, true)) {
            $parts[] = $text;
        }
        sort($parts);
        self::change('opd_qs_slot_summary', 'opd_qs_slot_summary_id', (int)$row['opd_qs_slot_summary_id'],
            ['interval_summary_text' => implode(', ', $parts), 'total_limit' => max(0, (int)$row['total_limit'] + $n)], $iso);
    }

    /** ตารางของคลินิกนี้ (ตรวจว่า id เป็นของ doctor_code ที่ตั้งไว้) */
    private static function schedule(int $sid): array
    {
        $s = self::settings();
        $h = self::one('SELECT s.opd_queue_schedule_id, s.schedule_date, s.slot_count, s.available_count, s.opd_queue_slot_id,
                               q.opd_queue_slot_start_time, q.opd_queue_slot_finish_time
                          FROM opd_queue_schedule s JOIN opd_queue_slot q ON q.opd_queue_slot_id = s.opd_queue_slot_id
                         WHERE s.opd_queue_schedule_id = ? AND s.doctor_code = ?', [$sid, $s['doctor_code']]);
        if (!$h) {
            throw new ApiError('NOT_FOUND', 'ไม่พบตารางคิวเลขที่ ' . $sid . ' ของคลินิก ' . $s['clinic'], 404);
        }
        $h['schedule_date'] = Hosxp::dateOnly($h['schedule_date']);
        return $h + ['settings' => $s];
    }

    /** เพิ่มคิว $n ใบ ประเภท $type ต่อท้ายตาราง (เลขคิวต่อจากเลขสูงสุดของวัน เวลาเท่าคิวสุดท้าย แบบ HOSxP เมื่อช่วงเต็ม) */
    public static function addQueues(int $sid, int $type, int $n, string $by): array
    {
        if ($n < 1 || $n > 100) {
            throw new ApiError('VALIDATION', 'เพิ่มได้ครั้งละ 1–100 คิว', 422);
        }
        self::qsWritable();
        $h = self::schedule($sid);
        if ($h['schedule_date'] <= App::today()) {
            throw new ApiError('VALIDATION', 'แก้ได้เฉพาะตารางตั้งแต่พรุ่งนี้', 422);
        }
        $s = $h['settings'];
        if (!self::one('SELECT opd_queue_slot_type_id FROM opd_queue_slot_type WHERE opd_queue_slot_type_id = ?', [$type])) {
            throw new ApiError('VALIDATION', 'ไม่รู้จักประเภทคิว ' . $type, 422);
        }
        $prefix = self::prefix($s);
        $now = date('Y-m-d H:i:s');
        $r = self::write('เพิ่มคิว', $by, function () use ($sid, $type, $n, $h, $s, $prefix, $now) {
            $last = self::one('SELECT start_time, finish_time, time_second FROM opd_qs_slot WHERE opd_queue_schedule_id = ? ORDER BY queue_slot_number_int DESC, opd_qs_slot_id DESC LIMIT 1', [$sid]);
            $t1 = $last ? substr((string)$last['start_time'], 0, 8) : self::hms(self::sec((string)$h['opd_queue_slot_start_time']) + 1);
            $t2 = $last ? substr((string)$last['finish_time'], 0, 8) : substr((string)$h['opd_queue_slot_finish_time'], 0, 8);
            $step = $last ? (int)$last['time_second'] : max(1, self::sec($t2) - self::sec($t1));
            $no = (int)(self::one('SELECT COALESCE(MAX(queue_slot_number_int), 0) AS n FROM opd_qs_slot WHERE schedule_date = ? AND doctor_code = ?', [$h['schedule_date'], $s['doctor_code']])['n'] ?? 0);
            for ($i = 0; $i < $n; $i++) {
                self::addQueue($h['schedule_date'], $sid, $s, $prefix, ++$no, $type, $t1, $t2, $step, $now);
            }
            self::change('opd_queue_schedule', 'opd_queue_schedule_id', $sid, ['slot_count' => (int)$h['slot_count'] + $n,
                'available_count' => (int)$h['available_count'] + $n, 'update_datetime' => $now], $h['schedule_date']);
            self::summaryAdd($h['schedule_date'], $s, null, $n);
            return ['added' => $n];
        });
        return $r;
    }

    /** คิวว่างของตารางที่ระบบนี้สร้าง [opd_qs_slot_id => log id] เลขคิวมากก่อน */
    private static function removableQueues(int $sid, ?int $type): array
    {
        $db = self::currentDatabase();
        $ours = [];
        foreach (Db::all("SELECT id, pk FROM checkup_hosxp_qs_write WHERE db_name = ? AND table_name = 'opd_qs_slot' AND action = 'INSERT' AND deleted_at IS NULL", [$db]) as $r) {
            $ours[(int)$r['pk']] = (int)$r['id'];
        }
        $out = [];
        foreach (self::all('SELECT opd_qs_slot_id, opd_queue_slot_type_id, slot_register, slot_busy, vn FROM opd_qs_slot WHERE opd_queue_schedule_id = ?
                             ORDER BY queue_slot_number_int DESC, opd_qs_slot_id DESC', [$sid]) as $r) {
            $id = (int)$r['opd_qs_slot_id'];
            if (isset($ours[$id]) && !self::taken($r) && ($type === null || (int)$r['opd_queue_slot_type_id'] === $type)) {
                $out[$id] = $ours[$id];
            }
        }
        return $out;
    }

    /** ลบคิวว่าง $n ใบ (เฉพาะคิวที่ระบบนี้สร้าง) ด้วยเลข opd_qs_slot_id */
    public static function removeQueues(int $sid, ?int $type, int $n, string $by): array
    {
        if ($n < 1 || $n > 300) {
            throw new ApiError('VALIDATION', 'ลดได้ครั้งละ 1–300 คิว', 422);
        }
        self::qsWritable();
        $h = self::schedule($sid);
        if ($h['schedule_date'] <= App::today()) {
            throw new ApiError('VALIDATION', 'แก้ได้เฉพาะตารางตั้งแต่พรุ่งนี้', 422);
        }
        $can = self::removableQueues($sid, $type);
        if (count($can) < $n) {
            throw new ApiError('VALIDATION', 'ลดได้สูงสุด ' . count($can) . ' คิว (เฉพาะคิวว่างที่สร้างจากหน้านี้ คิวที่ HOSxP สร้างเองต้องลดในโปรแกรม HOSxP)', 422);
        }
        $pick = array_slice($can, 0, $n, true);
        return self::deleteQueues($h, $pick, $by, false);
    }

    /** ลบทั้งตาราง (เฉพาะตารางที่ระบบนี้สร้าง และทุกคิวยังว่าง) */
    public static function deleteSchedule(int $sid, string $by): array
    {
        self::qsWritable();
        $h = self::schedule($sid);
        $db = self::currentDatabase();
        $log = Db::one("SELECT id FROM checkup_hosxp_qs_write WHERE db_name = ? AND table_name = 'opd_queue_schedule' AND pk = ? AND action = 'INSERT' AND deleted_at IS NULL", [$db, $sid]);
        if (!$log) {
            throw new ApiError('NOT_OURS', 'ตารางนี้ไม่ได้สร้างจากหน้านี้ ลบได้ในโปรแกรม HOSxP เท่านั้น', 409);
        }
        $all = self::all('SELECT opd_qs_slot_id FROM opd_qs_slot WHERE opd_queue_schedule_id = ?', [$sid]);
        $can = self::removableQueues($sid, null);
        if (count($can) !== count($all)) {
            throw new ApiError('SLOT_IN_USE', 'ตารางนี้มีคิวที่ถูกจองหรือใช้แล้ว ' . (count($all) - count($can)) . ' คิว ยกเลิกนัดก่อนแล้วจึงลบตาราง', 409);
        }
        return self::deleteQueues($h, $can, $by, (int)$log['id']);
    }

    /** @param int|false $schedLogId ลบแถว opd_queue_schedule ด้วย (id ของแถวจด) */
    private static function deleteQueues(array $h, array $pick, string $by, $schedLogId): array
    {
        $sid = (int)$h['opd_queue_schedule_id'];
        $s = $h['settings'];
        $now = date('Y-m-d H:i:s');
        $ids = array_keys($pick);
        $logIds = array_values($pick);
        if ($schedLogId) {
            $logIds[] = $schedLogId;
        }
        return self::write($schedLogId ? 'ลบตารางคิว' : 'ลดคิว', $by, function () use ($ids, $logIds, $sid, $h, $s, $now, $schedLogId) {
            self::$pendingDeleted = $logIds;
            $gone = 0;
            foreach ($ids as $id) {
                // ตรวจซ้ำตอนลงมือ: ยังว่างอยู่จริง (กันคนจองแทรกระหว่างกด)
                $st = self::pdo()->prepare("DELETE FROM opd_qs_slot WHERE opd_qs_slot_id = ? AND opd_queue_schedule_id = ?
                                               AND COALESCE(slot_register, 'N') <> 'Y' AND COALESCE(slot_busy, 'N') <> 'Y' AND COALESCE(vn, '') = ''");
                $st->execute([$id, $sid]);
                if ($st->rowCount() !== 1) {
                    throw new ApiError('SLOT_IN_USE', 'คิวเลขที่ ' . $id . ' เพิ่งถูกจอง ลองใหม่อีกครั้ง', 409);
                }
                $gone++;
            }
            if ($schedLogId) {
                self::pdo()->prepare('DELETE FROM opd_queue_schedule WHERE opd_queue_schedule_id = ?')->execute([$sid]);
                $text = substr((string)$h['opd_queue_slot_start_time'], 0, 5) . ' - ' . substr((string)$h['opd_queue_slot_finish_time'], 0, 5);
                self::summaryRemove($h['schedule_date'], $s, $text, $gone);
            } else {
                self::change('opd_queue_schedule', 'opd_queue_schedule_id', $sid, ['slot_count' => max(0, (int)$h['slot_count'] - $gone),
                    'available_count' => max(0, (int)$h['available_count'] - $gone), 'update_datetime' => $now], $h['schedule_date']);
                self::summaryAdd($h['schedule_date'], $s, null, -$gone);
            }
            return ['removed' => $gone];
        });
    }

    /** ตัดช่วงเวลาออกจากบรรทัดสรุป ถ้าวันนั้นไม่เหลือตารางและแถวสรุปเป็นของระบบนี้ = ลบแถว */
    private static function summaryRemove(string $iso, array $s, string $text, int $n): void
    {
        $row = self::one('SELECT opd_qs_slot_summary_id, interval_summary_text, total_limit FROM opd_qs_slot_summary WHERE schedule_date = ? AND doctor_code = ?
                           ORDER BY opd_qs_slot_summary_id LIMIT 1', [$iso, $s['doctor_code']]);
        if (!$row) {
            return;
        }
        $id = (int)$row['opd_qs_slot_summary_id'];
        $left = (int)(self::one('SELECT COUNT(*) AS n FROM opd_queue_schedule WHERE schedule_date = ? AND doctor_code = ?', [$iso, $s['doctor_code']])['n'] ?? 0);
        $db = self::currentDatabase();
        $ours = Db::one("SELECT id FROM checkup_hosxp_qs_write WHERE db_name = ? AND table_name = 'opd_qs_slot_summary' AND pk = ? AND action = 'INSERT' AND deleted_at IS NULL", [$db, $id]);
        if ($left === 0 && $ours) {
            self::pdo()->prepare('DELETE FROM opd_qs_slot_summary WHERE opd_qs_slot_summary_id = ?')->execute([$id]);
            self::$pendingDeleted[] = (int)$ours['id'];
            return;
        }
        $parts = array_values(array_filter(array_map('trim', explode(',', (string)$row['interval_summary_text'])), function ($p) use ($text) { return $p !== '' && $p !== $text; }));
        self::change('opd_qs_slot_summary', 'opd_qs_slot_summary_id', $id,
            ['interval_summary_text' => implode(', ', $parts), 'total_limit' => max(0, (int)$row['total_limit'] - $n)], $iso);
    }

    // ---------------------------------------------------------------- จอง/คืนคิวจากตู้

    /**
     * จองคิวว่าง 1 ใบของวัน+ช่วงเวลาให้ใบนัด $bookingId (ประเภทคิว priority น้อยก่อน แล้วเลขคิวน้อยก่อน)
     * กันจองเกิน: UPDATE ... WHERE opd_qs_slot_id = ? AND คิวยังว่าง (0 แถว = มีคนจองไปก่อน ลองคิวถัดไป) · ไม่มีคิวว่าง = SLOT_FULL
     */
    public static function claim(string $date, string $period, int $bookingId): array
    {
        $db = self::qsWritable();
        $s = self::kioskSettings(); // ตู้จองคลินิกของตู้เสมอ
        $prio = [];
        foreach (self::all('SELECT opd_queue_slot_type_id, queue_priority_id FROM opd_queue_slot_type') as $r) {
            $prio[(int)$r['opd_queue_slot_type_id']] = $r['queue_priority_id'] === null ? 99 : (int)$r['queue_priority_id'];
        }
        $cands = [];
        foreach (self::all("SELECT q.opd_qs_slot_id, q.opd_queue_slot_type_id, q.queue_slot_number, q.queue_slot_number_int, q.start_time, q.finish_time,
                                   s.opd_queue_slot_id, t.opd_queue_slot_start_time, t.opd_queue_slot_finish_time
                              FROM opd_qs_slot q
                              JOIN opd_queue_schedule s ON s.opd_queue_schedule_id = q.opd_queue_schedule_id
                              JOIN opd_queue_slot t ON t.opd_queue_slot_id = s.opd_queue_slot_id
                             WHERE q.schedule_date = ? AND q.doctor_code = ?
                               AND COALESCE(q.slot_register, 'N') <> 'Y' AND COALESCE(q.slot_busy, 'N') <> 'Y' AND COALESCE(q.vn, '') = ''", [$date, $s['doctor_code']]) as $r) {
            if (self::period($r['opd_queue_slot_start_time'], $r['opd_queue_slot_finish_time']) === $period) {
                $cands[] = $r;
            }
        }
        usort($cands, function ($a, $b) use ($prio) {
            return [$prio[(int)$a['opd_queue_slot_type_id']] ?? 99, (int)$a['queue_slot_number_int'], (int)$a['opd_qs_slot_id']]
                <=> [$prio[(int)$b['opd_queue_slot_type_id']] ?? 99, (int)$b['queue_slot_number_int'], (int)$b['opd_qs_slot_id']];
        });
        $now = date('Y-m-d H:i:s');
        $st = self::pdo()->prepare("UPDATE opd_qs_slot SET slot_register = 'Y', ref_key = ?, queue_datetime = ?, update_datetime = ?
                                     WHERE opd_qs_slot_id = ? AND COALESCE(slot_register, 'N') <> 'Y' AND COALESCE(slot_busy, 'N') <> 'Y' AND COALESCE(vn, '') = ''");
        foreach (array_slice($cands, 0, 30) as $r) {
            $st->execute([self::REF_PREFIX . $bookingId, $now, $now, (int)$r['opd_qs_slot_id']]);
            if ($st->rowCount() === 1) {
                return ['qs_slot_id' => (int)$r['opd_qs_slot_id'], 'queue_number' => trim((string)$r['queue_slot_number']),
                    'opd_queue_slot_id' => (int)$r['opd_queue_slot_id'], 'start' => substr((string)$r['start_time'], 0, 8), 'db' => $db];
            }
        }
        throw new ApiError('SLOT_FULL', 'ช่วงเวลานี้เต็มหรือปิดรับแล้ว กรุณาเลือกช่วงเวลาอื่น', 409);
    }

    /** คืนคิวที่ใบนัด $bookingId จองไว้ (เฉพาะคิวที่ ref_key ยังเป็นของใบนัดนี้ และคนไข้ยังไม่มา) คืน true เมื่อคืนได้ */
    public static function release(int $qsSlotId, int $bookingId, ?string $qsDb): bool
    {
        $db = self::currentDatabase();
        if ($qsDb !== null && $qsDb !== '' && $qsDb !== $db) {
            throw new ApiError('QS_DB_MISMATCH', 'ใบนัดนี้จองคิวไว้ที่ฐาน ' . $qsDb . ' แต่ตอนนี้ต่อฐาน ' . $db . ' คืนคิวไม่ได้', 409);
        }
        if (!self::writeAllowed($db)) {
            throw new ApiError('WRITE_NOT_ALLOWED', 'ฐาน ' . $db . ' ไม่อยู่ในรายชื่อฐานทดสอบที่อนุญาตให้เขียนตารางคิว (hosxp_direct.write_test_databases)', 403);
        }
        $st = self::pdo()->prepare("UPDATE opd_qs_slot SET slot_register = 'N', ref_key = NULL, queue_datetime = NULL, update_datetime = ?
                                     WHERE opd_qs_slot_id = ? AND ref_key = ? AND COALESCE(vn, '') = ''");
        $st->execute([date('Y-m-d H:i:s'), $qsSlotId, self::REF_PREFIX . $bookingId]);
        return $st->rowCount() === 1;
    }

    /** ช่อง oapp ที่ผูกคิว (ใส่ตอนส่งใบนัดเข้า HOSxP) [] = ไม่ได้จองคิวไว้/คนละฐาน */
    public static function oappFields(?int $qsSlotId, ?string $qsDb): array
    {
        if (!$qsSlotId || ($qsDb !== null && $qsDb !== '' && $qsDb !== self::currentDatabase())) {
            return [];
        }
        $r = self::one('SELECT q.opd_qs_slot_id, s.opd_queue_slot_id FROM opd_qs_slot q JOIN opd_queue_schedule s ON s.opd_queue_schedule_id = q.opd_queue_schedule_id
                         WHERE q.opd_qs_slot_id = ?', [$qsSlotId]);
        return $r ? ['opd_qs_slot_id' => (int)$r['opd_qs_slot_id'], 'opd_queue_slot_id' => (int)$r['opd_queue_slot_id']] : [];
    }
}
