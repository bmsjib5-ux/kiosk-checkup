<?php
// แท็บ "นัดตรวจสุขภาพ" ของเจ้าหน้าที่: ข้อมูลฝั่งระบบตู้ประกอบกับนัดที่อ่านจาก ckup_pre_* + จอง/ส่ง/ยกเลิก
// การอ่าน HOSxP อยู่ที่ Hosxp::preVisits* (คู่กับ HosxpClient.preVisits* ใน staff/hosxp.js)
// การเขียนผ่าน Kiosk::bookFor + HosxpDirect::sendBooking / deleteVisitWrite เท่านั้น ไม่มีกฎแยก
// spec: docs/superpowers/specs/2026-12-18-checkup-pre-visit-booking-screen-design.md

class PreVisit
{
    /** ฐานที่ระบบตู้เขียนนัดลง (hosxp_direct) null = ยังไม่ได้ตั้งค่า / ต่อไม่ได้ */
    private static function writeDb(): ?string
    {
        if (!HosxpDirect::configured()) {
            return null;
        }
        try {
            $db = HosxpDirect::currentDatabase();
        } catch (Throwable $e) {
            return null;
        }
        return $db !== '' ? $db : null;
    }

    /**
     * ข้อมูลจากระบบตู้ของวันที่ $date: ฐานที่เขียน · เขียนได้ไหม · นัดไหนตู้สร้าง · ใบนัดที่ยังไม่ส่งเข้า HOSxP
     * $readDb = ชื่อฐานที่หน้าจออ่านรายการนัดมา ป้าย "ตู้" (และปุ่มยกเลิก) ให้เฉพาะเมื่อเป็นฐานเดียวกับที่เขียน
     * เพราะเลข ckup_pre_visit_id ของคนละฐานชนกันได้
     */
    public static function kioskInfo(string $from, string $to, ?string $readDb, string $by = 'appt', ?array $ids = null): array
    {
        $db = self::writeDb();
        $same = $db !== null && $readDb !== null && $readDb !== '' && $readDb === $db;
        // กรองตามวันที่ลงทะเบียน: ข้อมูลฝั่งตู้ผูกกับนัดที่แสดงด้วยเลข ckup_pre_visit_id (วันนัดอาจอยู่นอกช่วง)
        $byIds = $by === 'reg';
        $ids = $byIds ? array_values(array_unique(array_filter(array_map('intval', $ids ?? []), function ($v) { return $v > 0; }))) : [];
        $mine = [];
        if ($same) {
            // LEFT JOIN: นัดที่ตู้ภายนอกส่งด้วย JSON (source REST_DIRECT) ไม่มีใบนัดในระบบตู้ ใช้ appt_date แทน
            $writes = [];
            if (!$byIds) {
                $writes = Db::all('SELECT w.id, w.booking_id, w.source, w.client, w.ref, w.ckup_pre_visit_id, b.status FROM checkup_hosxp_visit_write w
                                LEFT JOIN checkup_booking b ON b.booking_id = w.booking_id
                               WHERE w.db_name = ? AND w.deleted_at IS NULL AND COALESCE(b.slot_date, w.appt_date) BETWEEN ? AND ?', [$db, $from, $to]);
            }
            foreach (array_chunk($ids, 200) as $chunk) {
                $writes = array_merge($writes, Db::all('SELECT w.id, w.booking_id, w.source, w.client, w.ref, w.ckup_pre_visit_id, b.status FROM checkup_hosxp_visit_write w
                                LEFT JOIN checkup_booking b ON b.booking_id = w.booking_id
                               WHERE w.db_name = ? AND w.deleted_at IS NULL AND w.ckup_pre_visit_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', array_merge([$db], $chunk)));
            }
            foreach ($writes as $w) {
                if ($w['booking_id'] === null) {
                    $mine[(int)$w['ckup_pre_visit_id']] = ['log_id' => (int)$w['id'], 'booking_id' => null, 'source' => 'REST_DIRECT',
                        'client' => (string)$w['client'], 'ref' => $w['ref'], 'cancelled' => false];
                    continue;
                }
                // cancelled = ยกเลิกในระบบตู้แล้ว (เช่นจากแท็บ Slot) แต่แถวใน HOSxP ยังอยู่ -> ปุ่ม "ลบออกจาก HOSxP"
                $mine[(int)$w['ckup_pre_visit_id']] = ['log_id' => (int)$w['id'], 'booking_id' => (int)$w['booking_id'], 'source' => 'BOOKING',
                    'cancelled' => $w['status'] !== 'BOOKED'];
            }
        }
        $unsent = [];
        // ใบนัดที่ยังไม่ส่ง: กรองตามวันที่ลงทะเบียน = วันที่จองในระบบตู้ (created_at) · ตามวันนัด = slot_date
        $unsentWhere = $byIds ? 'created_at >= ? AND created_at < ?' : 'slot_date BETWEEN ? AND ?';
        $unsentArgs = $byIds ? [$from, (new DateTime($to))->modify('+1 day')->format('Y-m-d')] : [$from, $to];
        foreach (Db::all("SELECT booking_id, hn, slot_date, slot_period, items FROM checkup_booking
                           WHERE $unsentWhere AND status = 'BOOKED' AND oapp_id IS NULL ORDER BY slot_date, slot_period, booking_id", $unsentArgs) as $b) {
            $unsent[] = ['booking_id' => (int)$b['booking_id'], 'hn' => (string)$b['hn'], 'slot_date' => Hosxp::dateOnly($b['slot_date']), 'slot_period' => $b['slot_period'],
                         'items_count' => count(json_decode((string)$b['items'], true) ?: [])];
        }
        $canWrite = $db !== null && HosxpDirect::writeAllowed($db);
        // เปิด visit อัตโนมัติ: แถวล่าสุดต่อนัดของฐานนี้ (เฉพาะเมื่อฐานที่อ่านคือฐานที่เขียน เลข pre_visit ชนข้ามฐาน)
        $open = [];
        if ($same) {
            $opens = [];
            if (!$byIds) {
                $opens = Db::all('SELECT id, ckup_pre_visit_id, status, vn, reason, updated_at, created_at FROM checkup_visit_open
                               WHERE db_name = ? AND appt_date BETWEEN ? AND ? ORDER BY id', [$db, $from, $to]);
            }
            foreach (array_chunk($ids, 200) as $chunk) {
                $opens = array_merge($opens, Db::all('SELECT id, ckup_pre_visit_id, status, vn, reason, updated_at, created_at FROM checkup_visit_open
                               WHERE db_name = ? AND ckup_pre_visit_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY id', array_merge([$db], $chunk)));
            }
            foreach ($opens as $o) {
                $open[(int)$o['ckup_pre_visit_id']] = ['log_id' => (int)$o['id'], 'status' => $o['status'], 'vn' => $o['vn'],
                    'reason' => $o['reason'], 'at' => $o['updated_at'] ?? $o['created_at']];
            }
        }
        $cfg = HosxpVisit::settings();
        $job = Db::one("SELECT last_run_at FROM checkup_job_run WHERE job = 'open_visit'");
        return [
            'write_db' => $db,
            'can_write' => $canWrite,
            'same_db' => $same,
            'kiosk_pre_visits' => $mine,
            'unsent' => $unsent,
            'visit_open' => $open,
            'open_visit' => ['enabled' => $cfg['enabled'], 'close_day_at' => $cfg['close_day_at'],
                             'last_run_at' => $job['last_run_at'] ?? null, 'can_run' => $same && $canWrite],
        ];
    }

    // ---------- จอง / ส่ง / ยกเลิก (เขียนฐาน hosxp_direct เท่านั้น) ----------

    /** ฐานเขียนได้ไหม แล้วให้ทุกการอ่าน HOSxP ต่อจากนี้มาจากฐานเดียวกับที่เขียน (กัน Lab ผิด Package) */
    private static function requireWrite(): string
    {
        if (!HosxpDirect::configured()) {
            throw new ApiError('DIRECT_NOT_CONFIGURED', 'ยังไม่ได้ตั้งค่าฐานตรง (hosxp_direct ใน api/config.php) จองนัดจากหน้านี้ไม่ได้', 422);
        }
        $db = HosxpDirect::currentDatabase();
        if (!HosxpDirect::writeAllowed($db)) {
            throw new ApiError('WRITE_NOT_ALLOWED', 'ฐาน ' . $db . ' ยังไม่อนุมัติให้ระบบตู้บันทึกนัด (ไม่อยู่ใน write_test_databases)', 403);
        }
        Hosxp::useDirect();
        return $db;
    }

    /** ผู้ป่วยจากเลขบัตรหรือ HN (มี cid ภายในไว้เช็ก สปสช. ไม่ส่งออก) */
    private static function patient(array $in): array
    {
        $cid = preg_replace('/\D/', '', (string)($in['cid'] ?? ''));
        if ($cid !== '') {
            return Kiosk::patientByCid($cid);
        }
        $hn = trim((string)($in['hn'] ?? ''));
        if ($hn === '') {
            throw new ApiError('BAD_REQUEST', 'กรุณากรอกเลขบัตรประชาชนหรือ HN', 400);
        }
        $p = Patients::byHn($hn);
        if (!$p) {
            throw new ApiError('NOT_FOUND', 'ไม่พบ HN นี้ในระบบโรงพยาบาล', 404);
        }
        $c = Hosxp::cidByHn($hn);
        $p['cid'] = $c !== null && Patients::validCid($c) ? $c : ''; // ไม่มีเลขบัตรที่ถูกต้อง = ไม่เช็ก สปสช. ใช้สิทธิ์ HOSxP
        return $p;
    }

    /** เช็กสิทธิ์แบบเดียวกับตู้ + นัดตรวจสุขภาพที่มีใน HOSxP แล้ว (เตือนจองซ้ำ) + ช่วงวันที่จองได้ */
    public static function lookup(array $in): array
    {
        self::requireWrite();
        $p = self::patient($in);
        $session = [];
        $out = Kiosk::lookupPatient($p, $session);
        $out['future_pre_visits'] = Hosxp::futurePreVisits($p['hn'], App::today());
        $out['window'] = Kiosk::window();
        return $out;
    }

    /** จองด้วยกฎเดียวกับตู้แล้วส่งเข้า HOSxP ทันที · ส่งไม่สำเร็จ ใบนัดยังอยู่ (hosxp_error) ส่งซ้ำได้ */
    public static function book(array $in, string $by): array
    {
        self::requireWrite();
        $p = self::patient($in);
        $nhso = NhsoCheck::check($p['cid']);
        $today = Patients::evaluate(Patients::withNhso($p, $nhso), App::today(), $nhso);
        $slip = Kiosk::bookFor($p, array_column($today['free'], 'rule_id'), $in, $nhso);
        $out = ['slip' => $slip, 'hosxp' => null, 'hosxp_error' => null];
        try {
            $out['hosxp'] = HosxpDirect::sendBooking((int)$slip['booking_id'], $by);
        } catch (ApiError $e) {
            $out['hosxp_error'] = ['code' => $e->errCode, 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            // ใบนัดจองแล้ว (commit ไปแล้ว) ต้องตอบ 201 พร้อมเลขใบนัด ให้เจ้าหน้าที่กดส่งซ้ำได้ ไม่ใช่ 500 แล้วจองซ้ำไม่ได้
            error_log('[checkup] staff send booking ' . $slip['booking_id'] . ': ' . $e->getMessage());
            $out['hosxp_error'] = ['code' => 'HOSXP_SEND_FAILED', 'message' => 'ส่งเข้า HOSxP ไม่สำเร็จ (ระบบขัดข้อง) ใบนัดยังอยู่ กดส่งอีกครั้งได้'];
        }
        return $out;
    }

    // ---------- ยืนยันนัด (ช่องยืนยันของ oapp ในฐาน hosxp_direct เท่านั้น) ----------

    /** ยืนยันนัดที่เลือก (ทีละคนหรือหลายคน) · $openVisit = เปิด visit ทันทีให้นัดวันนี้ (ผลอยู่ใน visit) */
    public static function confirm(array $ids, string $by, bool $openVisit = false, ?string $now = null): array
    {
        self::requireWrite();
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($v) { return $v > 0; })));
        if (!$ids) {
            throw new ApiError('BAD_REQUEST', 'ยังไม่ได้เลือกนัดที่จะยืนยัน', 400);
        }
        if (count($ids) > 300) {
            throw new ApiError('BAD_REQUEST', 'ยืนยันได้ครั้งละไม่เกิน 300 นัด', 400);
        }
        $rows = Hosxp::preVisitsByIds($ids);
        $found = array_column($rows, 'pre_visit_id');
        $out = HosxpDirect::confirmPreVisits($rows, $by, 'CLICK');
        foreach (array_diff($ids, $found) as $missing) {
            $out['skipped'][] = ['pre_visit_id' => $missing, 'hn' => null, 'reason' => 'NOT_FOUND', 'message' => 'ไม่พบนัดนี้ใน HOSxP'];
        }
        if ($openVisit) {
            $out['visit'] = self::openAfter($rows, $out, $by, $now);
        }
        return $out;
    }

    /**
     * หลังยืนยัน: เปิด visit ทันทีให้นัดที่ยืนยันแล้ว (รอบนี้ หรือยืนยันไว้ก่อน) ผ่าน HosxpVisit::openNow
     * นัดวันอื่นข้ามไว้ (เปิดได้ในวันนัด) · ฐาน/ตารางไม่พร้อม = error (การยืนยันยังอยู่)
     */
    private static function openAfter(array $rows, array $out, string $by, ?string $now): array
    {
        $now = $now ?? date('Y-m-d H:i:s');
        $today = substr($now, 0, 10);
        $ok = array_column($out['confirmed'], 'pre_visit_id');
        foreach ($out['skipped'] as $sk) {
            if ($sk['reason'] === 'ALREADY') {
                $ok[] = $sk['pre_visit_id'];
            }
        }
        $res = ['opened' => [], 'skipped' => [], 'failed' => []];
        $hn = [];
        $ids = [];
        foreach ($rows as $r) {
            $hn[$r['pre_visit_id']] = $r['hn'];
            if (!in_array($r['pre_visit_id'], $ok, true)) {
                continue;
            }
            if ($r['appt_date'] !== $today) {
                $res['skipped'][] = ['pre_visit_id' => $r['pre_visit_id'], 'hn' => $r['hn'], 'reason' => 'NOT_TODAY',
                    'message' => 'นัดวันที่ ' . $r['appt_date'] . ' เปิด visit ได้ในวันนัด'];
                continue;
            }
            $ids[] = $r['pre_visit_id'];
        }
        if ($ids) {
            try {
                $v = HosxpVisit::openNow($ids, $now, $by);
                $res['opened'] = $v['opened'];
                $res['skipped'] = array_merge($res['skipped'], $v['skipped']);
                $res['failed'] = $v['failed'];
            } catch (ApiError $e) {
                $res['error'] = ['code' => $e->errCode, 'message' => $e->getMessage()];
            }
        }
        foreach (['skipped', 'failed'] as $k) {
            foreach ($res[$k] as &$x) {
                $x['hn'] = $x['hn'] ?? ($hn[$x['pre_visit_id']] ?? null);
            }
            unset($x);
        }
        return $res;
    }

    /** HN จากบาร์โค้ด: ตัวเลขล้วน ไม่สนเลข 0 นำหน้า (บาร์โค้ดบางแบบตัด 0 ทิ้ง) */
    public static function sameHn(string $a, string $b): bool
    {
        $n = function ($s) { return ltrim(preg_replace('/\D/', '', $s), '0'); };
        return $n($a) !== '' && $n($a) === $n($b);
    }

    /**
     * ยิงบาร์โค้ด HN: ยืนยันนัดของ HN นั้นในช่วงวันที่ที่หน้าจอแสดงทันที
     * หลายนัดที่ยังไม่ยืนยัน = เลือกนัดของวันนี้ ถ้ายังเหลือมากกว่า 1 นัดไม่ยืนยันอะไร (409 ให้เลือกในตาราง)
     */
    public static function confirmScan(string $hn, string $from, string $to, string $by, string $dateBy = 'appt', bool $openVisit = false, ?string $now = null): array
    {
        self::requireWrite();
        $hn = trim($hn);
        if (preg_replace('/\D/', '', $hn) === '') {
            throw new ApiError('BAD_REQUEST', 'HN ต้องเป็นตัวเลข', 400);
        }
        $mine = array_values(array_filter(Hosxp::preVisits($from, $to, $dateBy), function ($r) use ($hn) { return self::sameHn($r['hn'], $hn); }));
        if (!$mine) {
            throw new ApiError('NOT_FOUND', 'ไม่พบนัดตรวจสุขภาพของ HN ' . $hn . ' ในช่วงวันที่ที่แสดง', 404);
        }
        $pending = array_values(array_filter($mine, function ($r) { return $r['confirmed'] !== true; }));
        if (!$pending) {
            // ยืนยันไว้แล้ว: ยิงซ้ำพร้อมเปิด visit = เปิดให้นัดวันนี้ (ถ้ามี)
            $out = ['database' => HosxpDirect::currentDatabase(), 'confirmed' => [], 'skipped' => [], 'already' => self::scanInfo($mine[0])];
            if ($openVisit) {
                $now = $now ?? date('Y-m-d H:i:s');
                $today = array_values(array_filter($mine, function ($r) use ($now) { return $r['appt_date'] === substr($now, 0, 10); }));
                $pick = $today ? [$today[0]] : [$mine[0]];
                $out['visit'] = self::openAfter($pick, ['confirmed' => [], 'skipped' => [['pre_visit_id' => $pick[0]['pre_visit_id'], 'reason' => 'ALREADY']]], $by, $now);
            }
            return $out;
        }
        if (count($pending) > 1) {
            $today = array_values(array_filter($pending, function ($r) { return $r['appt_date'] === App::today(); }));
            if (count($today) !== 1) {
                throw new ApiError('MULTIPLE', 'HN ' . $mine[0]['hn'] . ' มีนัดที่ยังไม่ยืนยัน ' . count($pending) . ' นัดในช่วงที่แสดง กรุณาติ๊กเลือกในตารางแล้วกดยืนยัน', 409);
            }
            $pending = $today;
        }
        $out = HosxpDirect::confirmPreVisits($pending, $by, 'SCAN');
        $out['patient'] = self::scanInfo($pending[0]);
        if ($openVisit) {
            $out['visit'] = self::openAfter($pending, $out, $by, $now);
        }
        return $out;
    }

    /**
     * REST POST v1/appointments/confirm: ยืนยันนัดตรวจสุขภาพของผู้ป่วย ($hn จากเลขบัตร) วันที่ $date [+ เปิด visit ทันที]
     * วันเดียวกันมีหลายนัด ต้องระบุ $oappId (MULTIPLE 409 พร้อมรายการ oapp_id) · ยืนยันไว้แล้ว = ALREADY ใน skipped (ยังเปิด visit ให้ได้)
     */
    public static function confirmFor(string $hn, string $date, ?int $oappId, string $by, bool $openVisit, ?string $now = null): array
    {
        self::requireWrite();
        $mine = array_values(array_filter(Hosxp::preVisits($date, $date), function ($r) use ($hn, $oappId) {
            return self::sameHn((string)$r['hn'], $hn) && ($oappId === null || (int)$r['oapp_id'] === $oappId);
        }));
        if (!$mine) {
            throw new ApiError('NOT_FOUND', 'ไม่พบนัดตรวจสุขภาพของผู้ป่วยนี้วันที่ ' . $date . ($oappId ? ' (oapp_id ' . $oappId . ')' : ''), 404);
        }
        if (count($mine) > 1) {
            throw new ApiError('MULTIPLE', 'ผู้ป่วยมีนัดตรวจสุขภาพวันที่ ' . $date . ' ' . count($mine) . ' นัด กรุณาระบุ oapp_id', 409,
                ['oapp_ids' => array_map(function ($r) { return $r['oapp_id']; }, $mine)]);
        }
        $out = HosxpDirect::confirmPreVisits($mine, $by, 'API');
        if ($openVisit) {
            $out['visit'] = self::openAfter($mine, $out, $by, $now);
        }
        $r = $mine[0];
        $out['appointment'] = ['pre_visit_id' => $r['pre_visit_id'], 'oapp_id' => $r['oapp_id'], 'hn' => $r['hn'], 'date' => $r['appt_date'],
                               'time_from' => $r['time_from'], 'time_to' => $r['time_to']];
        return $out;
    }

    private static function scanInfo(array $r): array
    {
        return ['pre_visit_id' => $r['pre_visit_id'], 'hn' => $r['hn'], 'name' => $r['name'], 'appt_date' => $r['appt_date'],
                'time_from' => $r['time_from'], 'time_to' => $r['time_to'], 'confirmed_at' => $r['confirmed_at']];
    }

    /** ยกเลิกการยืนยัน (ปุ่มเลิกทำของการยืนยันครั้งล่าสุด) */
    public static function undoConfirm(array $logIds, string $by): array
    {
        self::requireWrite();
        if (!$logIds) {
            throw new ApiError('BAD_REQUEST', 'ไม่มีรายการที่จะยกเลิกการยืนยัน', 400);
        }
        return HosxpDirect::undoConfirm($logIds, $by);
    }

    public static function send(int $bookingId, string $by): array
    {
        self::requireWrite();
        return HosxpDirect::sendBooking($bookingId, $by);
    }

    /**
     * ยกเลิกใบนัดที่ระบบตู้สร้าง: ลบแถวใน HOSxP ตามเลขที่จดไว้ (กันเริ่มตรวจในธุรกรรมเดียวกับการลบ) แล้วยกเลิกใบนัดในระบบตู้
     * ใบนัดที่ยกเลิกในระบบตู้ไปแล้วแต่ยังอยู่ใน HOSxP (ยกเลิกจากแท็บ Slot) = ลบออกจาก HOSxP อย่างเดียว (cancelled = false)
     * ส่งไว้คนละฐานกับที่ต่ออยู่ = 403 · มี oapp_id แต่ไม่มีบันทึกการส่ง (ทางเขียนนัดแบบเก่า) = ไม่รู้ว่าต้องลบอะไร ไม่ยกเลิก
     */
    public static function cancel(int $bookingId, string $by): array
    {
        $db = self::requireWrite();
        $b = Booking::get($bookingId);
        $log = $b ? Db::one('SELECT id, db_name FROM checkup_hosxp_visit_write WHERE booking_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1', [$bookingId]) : null;
        if (!$b || ($b['status'] !== 'BOOKED' && !($b['status'] === 'CANCELLED' && $log))) {
            throw new ApiError('NOT_FOUND', 'ไม่พบใบนัดนี้ หรือถูกยกเลิกไปแล้ว', 404);
        }
        if ($log && $log['db_name'] !== $db) {
            throw new ApiError('WRITE_NOT_ALLOWED', 'ใบนัดนี้ส่งไว้ในฐาน ' . $log['db_name'] . ' แต่ตอนนี้ต่อฐาน ' . $db . ' อยู่ จึงยกเลิกจากหน้านี้ไม่ได้', 403);
        }
        if (!$log && !empty($b['oapp_id'])) {
            throw new ApiError('HOSXP_UNLOGGED', 'ใบนัดนี้มีนัด oapp ' . $b['oapp_id'] . ' ใน HOSxP แต่ไม่มีบันทึกว่าระบบตู้สร้างแถวไหน จึงไม่ลบ กรุณายกเลิกนัดในหน้าจอ HOSxP ก่อน', 409);
        }
        $deleted = $log ? HosxpDirect::deleteVisitWrite((int)$log['id'], $by, true)['deleted'] : null;
        return ['deleted' => $deleted, 'cancelled' => $b['status'] === 'BOOKED' ? Booking::cancel($bookingId) : false];
    }
}
