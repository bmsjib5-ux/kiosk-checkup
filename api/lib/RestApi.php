<?php
// REST API v1 สำหรับโปรแกรมตู้ภายนอก (แอป C#/Android ของผู้ขายตู้ ฯลฯ) ไม่ใช่หน้าเว็บ kiosk/
// - ยืนยันตัวด้วย header X-API-Key (ไม่มีคุกกี้/session) ค่าตั้งอยู่ที่ api/config.php -> rest_api
// - ไม่จำสถานะระหว่างคำขอ: คำขอจองส่งเลขบัตรมาด้วย แล้วคำนวณสิทธิ์ใหม่ (Eligibility ตัวเดียวกับตู้และรายงานเคลม)
// - ตรรกะการจองใช้ Kiosk::bookFor ตัวเดียวกับตู้ ห้ามเขียนกฎแยก
// - audit log (checkup_api_log): คำขอที่แตะข้อมูลผู้ป่วยเขียนแถวก่อนอ่านข้อมูล เขียนไม่ได้ = ไม่ตอบข้อมูล
//   แล้วอัปเดตผล (status, HN, booking_id) ตอนจบ · API key ไม่ผ่านบันทึกด้วย (client = NULL)

class RestApi
{
    public const VERSION = '1.10.0';

    /** ข้อมูลของคำขอปัจจุบันที่จะลง audit log (endpoint เติม hn / booking_id) */
    public static array $audit = ['hn' => null, 'booking_id' => null];

    /** ค่าตั้ง rest_api (ไม่มี = ปิด) */
    public static function settings(?array $cfg = null): array
    {
        $cfg = $cfg ?? App::config();
        $r = is_array($cfg['rest_api'] ?? null) ? $cfg['rest_api'] : [];
        return [
            'clients' => is_array($r['clients'] ?? null) ? $r['clients'] : [],
            'cors_origins' => is_array($r['cors_origins'] ?? null) ? $r['cors_origins'] : [],
            // 'direct' = อ่านผู้ป่วย/Package/ประวัติจากฐาน HOSxP ตรง (hosxp_direct) ฐานเดียวกับที่ส่งใบนัดเข้า ใช้ทดสอบครบวงกับฐานทดสอบ
            'hosxp_read' => ($r['hosxp_read'] ?? '') === 'direct' ? 'direct' : 'db',
        ];
    }

    public static function hashKey(string $key): string
    {
        return hash('sha256', $key);
    }

    /** ตรวจ API key คืนชื่อเครื่อง (key ของ clients) หรือ throw */
    public static function authenticate(array $settings, string $key, string $ip): string
    {
        if (!$settings['clients']) {
            throw new ApiError('API_DISABLED', 'ยังไม่ได้เปิดใช้ REST API (ตั้ง rest_api.clients ใน api/config.php)', 503);
        }
        if ($key === '') {
            throw new ApiError('UNAUTHORIZED', 'ต้องส่ง API key ใน header X-API-Key', 401);
        }
        $hash = self::hashKey($key);
        foreach ($settings['clients'] as $name => $c) {
            $want = strtolower((string)($c['key_sha256'] ?? ''));
            if (strlen($want) !== 64 || !hash_equals($want, $hash)) {
                continue;
            }
            $ips = array_map('strval', (array)($c['ips'] ?? []));
            if ($ips && !App::ipAllowed((string)$ip, $ips)) {
                throw new ApiError('FORBIDDEN', 'API key นี้ใช้จากเครื่องนี้ไม่ได้', 403);
            }
            return (string)$name;
        }
        throw new ApiError('UNAUTHORIZED', 'API key ไม่ถูกต้อง', 401);
    }

    /** header CORS เมื่อ Origin อยู่ใน cors_origins ('*' = ทุกที่) แอปที่ไม่ใช่เบราว์เซอร์ไม่ต้องใช้ */
    public static function corsHeaders(array $settings, string $origin): array
    {
        $allow = array_map('strval', $settings['cors_origins']);
        $any = in_array('*', $allow, true);
        if ($origin === '' || (!$any && !in_array($origin, $allow, true))) {
            return [];
        }
        return [
            'Access-Control-Allow-Origin' => $any ? '*' : $origin,
            'Access-Control-Allow-Methods' => 'GET, POST, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, X-API-Key',
            'Access-Control-Max-Age' => '600',
            'Vary' => 'Origin',
        ];
    }

    /**
     * ตรวจ key แล้วเรียก $fn($client) คืนข้อมูลที่จะตอบ
     * $req = ['method', 'path', 'ip', 'key'] · $audit = true สำหรับคำขอที่แตะข้อมูลผู้ป่วย
     */
    public static function handle(array $req, bool $audit, int $okStatus, callable $fn)
    {
        self::$audit = ['hn' => null, 'booking_id' => null];
        try {
            $client = self::authenticate(self::settings(), (string)$req['key'], (string)$req['ip']);
        } catch (ApiError $e) {
            if ($e->errCode !== 'API_DISABLED') {
                self::logDenied($req, $e->status, $e->errCode);
            }
            throw $e;
        }
        if (!$audit) {
            return $fn($client);
        }
        $logId = self::logStart($client, $req);
        try {
            $data = $fn($client);
        } catch (ApiError $e) {
            self::logFinish($logId, $e->status, $e->errCode, ['ok' => false, 'error' => array_merge(['code' => $e->errCode, 'message' => $e->getMessage()], $e->extra)]);
            throw $e;
        } catch (Throwable $e) {
            self::logFinish($logId, 500, 'SERVER_ERROR', ['ok' => false, 'error' => ['code' => 'SERVER_ERROR']]);
            throw $e;
        }
        self::logFinish($logId, $okStatus, null, ['ok' => true, 'data' => $data]);
        return $data;
    }

    private static function now(): string
    {
        return date('Y-m-d H:i:s'); // เวลาจริงเสมอ (ไม่ใช้ demo_today)
    }

    /** เขียนแถวก่อนแตะข้อมูลผู้ป่วย เขียนไม่ได้ = หยุด (ไม่มีการเปิดดูข้อมูลที่ไม่ถูกบันทึก) */
    public static function logStart(string $client, array $req): int
    {
        try {
            Db::exec('INSERT INTO checkup_api_log (created_at, client, ip, method, path, status, request_json) VALUES (?, ?, ?, ?, ?, 0, ?)',
                [self::now(), $client, substr((string)$req['ip'], 0, 45), substr((string)$req['method'], 0, 8), substr((string)$req['path'], 0, 100),
                 self::requestJson($req)]);
            return (int)Db::pdo()->lastInsertId();
        } catch (Throwable $e) {
            error_log('[checkup] audit log: ' . $e->getMessage());
            throw new ApiError('AUDIT_LOG', 'ระบบบันทึกการใช้งานขัดข้อง ยังให้บริการไม่ได้ กรุณาติดต่อเจ้าหน้าที่', 503);
        }
    }

    /** อัปเดตผลของคำขอ ถ้าพลาดแค่เขียน error_log (แถวที่ status 0 ยังบอกว่ามีการเรียก) */
    public static function logFinish(int $logId, int $status, ?string $errCode, $response = null): void
    {
        try {
            Db::exec('UPDATE checkup_api_log SET status = ?, error_code = ?, hn = ?, booking_id = ?, response_json = ? WHERE log_id = ?',
                [$status, $errCode, self::$audit['hn'], self::$audit['booking_id'], $response === null ? null : self::logJson($response), $logId]);
        } catch (Throwable $e) {
            error_log('[checkup] audit log finish ' . $logId . ': ' . $e->getMessage());
        }
    }

    /** key ไม่ผ่าน (ไม่หยุดคำตอบถ้าเขียนไม่ได้ เพราะคำขอถูกปฏิเสธอยู่แล้ว) */
    public static function logDenied(array $req, int $status, string $errCode): void
    {
        try {
            Db::exec('INSERT INTO checkup_api_log (created_at, client, ip, method, path, status, error_code) VALUES (?, NULL, ?, ?, ?, ?, ?)',
                [self::now(), substr((string)$req['ip'], 0, 45), substr((string)$req['method'], 0, 8), substr((string)$req['path'], 0, 100), $status, $errCode]);
        } catch (Throwable $e) {
            error_log('[checkup] audit log denied: ' . $e->getMessage());
        }
    }

    /** คำขอที่บันทึก: query string + body (JSON ถ้าอ่านได้) ไม่มี API key */
    private static function requestJson(array $req): ?string
    {
        $out = ['method' => $req['method'] ?? '', 'path' => $req['path'] ?? ''];
        $raw = trim((string)($req['body'] ?? ''));
        if ($raw !== '') {
            $j = json_decode($raw, true);
            $out['body'] = is_array($j) ? $j : mb_substr($raw, 0, 2000);
        }
        return self::logJson($out);
    }

    /** JSON สำหรับ audit log: ปิดเลขบัตร (ช่อง cid / ตัวเลข 13 หลัก) และจำกัดขนาด */
    public static function logJson($value, int $max = 60000): string
    {
        $s = json_encode(self::maskIds($value), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($s === false) {
            return '{"error":"encode"}';
        }
        return mb_strlen($s) > $max ? json_encode(['truncated' => true, 'head' => mb_substr($s, 0, $max)], JSON_UNESCAPED_UNICODE) : $s;
    }

    private static function maskIds($v, string $key = '')
    {
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $x) {
                $out[$k] = self::maskIds($x, (string)$k);
            }
            return $out;
        }
        $isIdKey = (bool)preg_match('/^(cid|pid|citizen_?id|person_?id|id_?card)$/i', $key);
        // ช่องชื่อ cid ปิดทั้งค่า · ตัวเลข 13 หลักล้วนปิดทั้งค่า · ข้อความที่มีเลข 13 หลักปนอยู่ ปิดเฉพาะเลข
        if (is_scalar($v) && $v !== '' && ($isIdKey || (!is_string($v) && preg_match('/^\d{13}$/', (string)$v)))) {
            return '[ซ่อนเลขบัตร]';
        }
        return is_string($v) ? preg_replace('/(?<!\d)\d{13}(?!\d)/', '[ซ่อนเลขบัตร]', $v) : $v;
    }

    /** แถวเดียวพร้อม JSON คำขอ/คำตอบ (คลิกแถวในหน้าเจ้าหน้าที่) */
    public static function logGet(int $id): array
    {
        $r = Db::one('SELECT * FROM checkup_api_log WHERE log_id = ?', [$id]);
        if (!$r) {
            throw new ApiError('NOT_FOUND', 'ไม่พบบันทึกนี้', 404);
        }
        foreach (['request_json' => 'request', 'response_json' => 'response'] as $col => $k) {
            $r[$k] = isset($r[$col]) && $r[$col] !== null ? json_decode((string)$r[$col], true) : null;
            unset($r[$col]);
        }
        $r['log_id'] = (int)$r['log_id'];
        $r['status'] = (int)$r['status'];
        $r['booking_id'] = $r['booking_id'] === null ? null : (int)$r['booking_id'];
        return $r;
    }

    /** รายการ audit log ให้หน้าเจ้าหน้าที่ (ใหม่สุดก่อน) กรองตามวันที่ และ/หรือ HN */
    public static function logList(string $date, string $hn = '', int $limit = 500): array
    {
        $where = ['created_at >= ?', 'created_at < ?', 'path <> ?']; // แถวเช็กกับ สปสช. ดูที่แท็บของมันเอง
        $params = [$date . ' 00:00:00', date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00', NhsoPhr::LOG_PATH];
        if ($hn !== '') {
            $where[] = 'hn = ?';
            $params[] = $hn;
        }
        $rows = Db::all('SELECT log_id, created_at, client, ip, method, path, status, error_code, hn, booking_id,
                                CASE WHEN request_json IS NULL AND response_json IS NULL THEN 0 ELSE 1 END AS has_json FROM checkup_api_log WHERE '
            . implode(' AND ', $where) . ' ORDER BY log_id DESC LIMIT ' . max(1, min(2000, $limit)), $params);
        return array_map(function ($r) {
            $r['log_id'] = (int)$r['log_id'];
            $r['status'] = (int)$r['status'];
            $r['booking_id'] = $r['booking_id'] === null ? null : (int)$r['booking_id'];
            $r['has_json'] = (int)$r['has_json'] === 1;
            return $r;
        }, $rows);
    }

    /** ชื่อเครื่องที่ตั้งไว้ (ไม่ส่ง hash ของ key) ให้หน้าเจ้าหน้าที่ */
    public static function clientsPublic(): array
    {
        $out = [];
        foreach (self::settings()['clients'] as $name => $c) {
            $out[] = ['name' => (string)$name, 'ips' => array_values(array_map('strval', (array)($c['ips'] ?? [])))];
        }
        return $out;
    }

    public static function health(string $client): array
    {
        return ['status' => 'ok', 'version' => self::VERSION, 'client' => $client, 'today' => App::today()];
    }

    /** ค่าที่ตู้ต้องใช้: ชื่อ รพ. ช่วงวันที่จองได้ รายการเสริม (ไม่มีผู้ป่วยตัวอย่างของโหมดสาธิต) */
    public static function config(): array
    {
        $c = Kiosk::config();
        [$from, $to] = Kiosk::window();
        return [
            'hospital_name' => $c['hospital_name'],
            'location' => $c['location'],
            'today' => $c['today'],
            'booking_from' => $from,
            'booking_to' => $to,
            'booking_months' => $c['booking_months'],
            'extras' => $c['extras'],
        ];
    }

    /** เช็กสิทธิ์จากเลขบัตร: ผลเหมือน POST /api/kiosk/lookup แต่ไม่เปิด session */
    public static function lookup(array $in): array
    {
        $p = Kiosk::patientByCid(App::str($in, 'cid'));
        self::$audit['hn'] = $p['hn'];
        $session = [];
        return Kiosk::lookupPatient($p, $session);
    }

    public static function slots(string $month): array
    {
        if ($month === '') {
            $month = substr(App::today(), 0, 7);
        }
        return Kiosk::slots($month);
    }

    /** กลุ่มสิทธิ์ สปสช. ที่มีในระบบ */
    public static function nhsoClasses(): array
    {
        return ['classes' => NhsoServices::classes()];
    }

    /** รหัสบริการทั้งหมดในกลุ่มสิทธิ์ (class_id) พร้อมรายการ HOSxP ที่จับคู่ */
    public static function nhsoServices($classId): array
    {
        return NhsoServices::byClass($classId);
    }

    /** Package ของ HOSxP พร้อมรายการที่อยู่ในกลุ่มสิทธิ์ (class_id) */
    public static function nhsoPackages($classId): array
    {
        return NhsoServices::packagesByClass($classId);
    }

    /** จองนัด: ส่ง cid มาด้วย รายการฟรีต้องฟรีทั้งวันนี้และวันนัด (กติกาเดียวกับตู้) */
    public static function book(array $in): array
    {
        $p = Kiosk::patientByCid(App::str($in, 'cid'));
        self::$audit['hn'] = $p['hn'];
        $nhso = NhsoCheck::check($p['cid']);
        $today = Patients::evaluate(Patients::withNhso($p, $nhso), App::today(), $nhso);
        $slip = Kiosk::bookFor($p, array_column($today['free'], 'rule_id'), $in, $nhso);
        self::$audit['booking_id'] = (int)$slip['booking_id'];
        return $slip;
    }

    /**
     * ส่งใบนัดที่จองแล้วเข้า HOSxP (oapp + ckup_pre_visit + ckup_pre_lab_head/order/order_service)
     * ตู้ส่งแค่เลขใบนัด + เลขบัตรของเจ้าของใบนัด รายการ/ราคา/รหัส Lab ระบบสร้างจาก Package ของ HOSxP เอง
     * เขียนได้เฉพาะฐานใน hosxp_direct.write_test_databases (ฐานจริงรอทีม HOSxP อนุมัติ)
     */
    public static function sendToHosxp(int $bookingId, array $in, string $client): array
    {
        $p = Kiosk::patientByCid(App::str($in, 'cid'));
        self::$audit['hn'] = $p['hn'];
        $b = Booking::get($bookingId);
        if (!$b || $b['hn'] !== $p['hn']) {
            // ไม่บอกว่าเลขใบนัดมีอยู่จริงไหม ถ้าไม่ใช่ของผู้ป่วยรายนี้
            throw new ApiError('BOOKING_NOT_FOUND', 'ไม่พบใบนัดนี้ของผู้ป่วยรายนี้', 404);
        }
        self::$audit['booking_id'] = $bookingId;
        return HosxpDirect::sendBooking($bookingId, 'api:' . $client);
    }

    /**
     * ตู้ภายนอกส่งนัดพร้อมรายการเอง (v1.7.0) ไม่ผ่านใบนัดของระบบตู้ ไม่ตรวจสิทธิ์/ที่ว่าง
     * {cid, date, time_from, time_to, items: [ckup_prog_detail_id], ref?, note?}
     */
    public static function appointment(array $in, string $client): array
    {
        $p = Kiosk::patientByCid(App::str($in, 'cid'));
        self::$audit['hn'] = $p['hn'];
        $date = App::str($in, 'date');
        if (!App::isDate($date) || $date < App::today()) {
            throw new ApiError('BAD_DATE', 'วันนัดต้องเป็นวันนี้หรือหลังจากนี้ รูปแบบ YYYY-MM-DD', 400);
        }
        $from = App::str($in, 'time_from');
        $to = App::str($in, 'time_to');
        $hhmm = '/^([01]\d|2[0-3]):[0-5]\d$/';
        if (!preg_match($hhmm, $from) || !preg_match($hhmm, $to) || $to <= $from) {
            throw new ApiError('BAD_DATE', 'เวลาต้องเป็น HH:MM และ time_to ต้องหลัง time_from', 400);
        }
        $items = $in['items'] ?? null;
        $ok = is_array($items) && $items && count($items) <= 200;
        foreach ($ok ? $items : [] as $v) {
            if (!(is_int($v) || (is_string($v) && ctype_digit($v))) || (int)$v <= 0) {
                $ok = false;
            }
        }
        if (!$ok) {
            throw new ApiError('BAD_REQUEST', 'items ต้องเป็นรายการ ckup_prog_detail_id (ตัวเลข) อย่างน้อย 1 รายการ', 400, ['field' => 'items']);
        }
        $ref = App::str($in, 'ref');
        if ($ref !== '' && !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $ref)) {
            throw new ApiError('BAD_REQUEST', 'ref ต้องเป็น A-Z a-z 0-9 . _ - ไม่เกิน 64 ตัว', 400, ['field' => 'ref']);
        }
        return HosxpDirect::sendAppointment([
            'hn' => $p['hn'], 'date' => $date, 'start' => $from . ':00', 'end' => $to . ':00',
            'items' => array_map('intval', $items), 'ref' => $ref !== '' ? $ref : null, 'note' => App::str($in, 'note'),
        ], $client);
    }

    /**
     * ยืนยันนัดตรวจสุขภาพ body {cid, date?, oapp_id?, open_visit?} (v1.8.0) · date ไม่ส่ง = วันนี้
     * ยืนยันได้ทุกนัดตรวจสุขภาพของเจ้าของเลขบัตร (ไม่จำกัดเฉพาะนัดที่ client นี้ส่ง) · open_visit = true เปิด visit ทันทีถ้าเป็นนัดวันนี้
     */
    public static function confirmAppointment(array $in, string $client): array
    {
        $p = Kiosk::patientByCid(App::str($in, 'cid'));
        self::$audit['hn'] = $p['hn'];
        $date = App::str($in, 'date', App::today());
        if (!App::isDate($date)) {
            throw new ApiError('BAD_DATE', 'date ต้องเป็นรูปแบบ YYYY-MM-DD', 400);
        }
        $oapp = $in['oapp_id'] ?? null;
        if ($oapp !== null && !((is_int($oapp) || (is_string($oapp) && ctype_digit($oapp))) && (int)$oapp > 0)) {
            throw new ApiError('BAD_REQUEST', 'oapp_id ต้องเป็นตัวเลข', 400, ['field' => 'oapp_id']);
        }
        $open = $in['open_visit'] ?? false;
        if (!is_bool($open)) {
            throw new ApiError('BAD_REQUEST', 'open_visit ต้องเป็น true หรือ false', 400, ['field' => 'open_visit']);
        }
        return PreVisit::confirmFor((string)$p['hn'], $date, $oapp === null ? null : (int)$oapp, 'api:' . $client, $open);
    }

    /** ยกเลิกนัดที่ตู้เครื่องนี้ส่ง body {cid} เลขบัตรต้องเป็นของเจ้าของนัด */
    public static function cancelAppointment(int $oappId, array $in, string $client): array
    {
        $p = Kiosk::patientByCid(App::str($in, 'cid'));
        self::$audit['hn'] = $p['hn'];
        return HosxpDirect::cancelAppointment($oappId, (string)$p['hn'], $client);
    }
}
