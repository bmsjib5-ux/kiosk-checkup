<?php
// ต่อ HOSxP ผ่าน BMS Session (อ่านอย่างเดียว) ใช้กับหน้าเจ้าหน้าที่เท่านั้น ตู้ยังอ่านฐานตรงผ่าน Db
//
// 1) เจ้าหน้าที่เปิดหน้าจาก HOSxP (?bms-session-id=GUID) หรือวาง session id เอง
// 2) เซิร์ฟเวอร์ถาม hosxp.net/phapi/PasteJSON ได้ user_info: ชื่อ, รหัส รพ., bms_url (tunnel), bms_session_code (Bearer)
// 3) อ่าน HOSxP ด้วย POST {bms_url}/api/sql + parameter binding (ไม่ประกอบค่าลง SQL เอง)
//
// ข้อจำกัดที่รู้แล้วของ /api/sql: อ่านอย่างเดียว · ห้าม SELECT DISTINCT (ใช้ GROUP BY) · ชื่อ/เลขบัตรผู้ป่วยได้ [MASKED]
// ถ้าไม่ได้เปิดจาก HOSxP dashboard พร้อม marketplace-token · คำตอบเกิน ~1.2 MB ถูกตัดเงียบ · คำสั่งนานเกิน ~10 วินาทีขาด
// Bearer (bms_session_code) เก็บใน PHP session ฝั่งเซิร์ฟเวอร์เท่านั้น ห้ามส่งให้เบราว์เซอร์

class BmsSession
{
    public const MASKED = '[MASKED]';

    /** ตัวส่ง HTTP แทนได้ในชุดทดสอบ: fn(string $method, string $url, array $headers, ?string $body): [int $status, string $raw] */
    public static $transport = null;

    /** คำสั่งที่ส่งไป /api/sql พร้อมกันได้สูงสุด (เท่ากับที่เบราว์เซอร์ใช้ต่อเครื่อง) */
    private const PARALLEL = 6;
    private static ?CurlHandle $handle = null;
    private static bool $tasksRunning = false;
    private static ?CurlMultiHandle $multi = null; // ใช้ซ้ำทั้งคำขอ การเชื่อมต่อจะได้ไม่ต้องเปิดใหม่ทุกชุด

    /**
     * /api/sql ทำงานทีละคำสั่ง (วัดจริง 23/12/2569: 12 คำสั่งพร้อมกัน = 6.5 วินาที) เวลาจึงขึ้นกับจำนวนคำสั่ง
     * คำสั่งที่รอพร้อมกันและอ่านเฉพาะตารางในรายการนี้ถูกรวมเป็นคำสั่งเดียว (เฉพาะ PostgreSQL) · ผลเท่ากับถามทีละคำสั่ง
     * ห้ามใส่ตารางที่มีชื่อ/เลขบัตร/ข้อมูลผู้ป่วยหรือบุคลากร: ผลที่รวมเป็น JSON ทำให้ BMS Session ปิดบังข้อมูลให้ไม่ได้
     * เบราว์เซอร์ใช้รายการเดียวกัน (Auth::bmsApi -> staff/hosxp.js)
     */
    public const BUNDLE_TABLES = ['ckup_prog', 'ckup_prog_detail', 'ckup_prog_service', 'ckup_service', 'ckup_service_detail', 'ckup_room_service',
        'ckup_visit_status_type', 'lab_items', 'lab_items_sub_group', 'lab_items_sub_group_list', 'xray_items', 'nondrugitems', 'paidst', 'pttype',
        'kskdepartment', 'clinic', 'holiday', 'opd_queue_slot', 'opd_queue_slot_type', 'opd_queue_schedule', 'opd_qs_limit_type', 'opd_qs_limit',
        'opd_qs_clinic_doctor_prefix', 'information_schema.columns'];

    /** ค่าตั้งที่ชุดทดสอบใส่ทับ bms_session ใน config */
    public static array $configOverride = [];

    public static function config(): array
    {
        return array_merge([
            'paste_url' => 'https://hosxp.net/phapi/PasteJSON',
            'hospital_code' => '',
            'app' => 'Kiosk-CheckUP',
            'timeout' => 20,
            'max_hours' => 12,
        ], App::config()['bms_session'] ?? [], self::$configOverride);
    }

    /** ดึง session id จาก GUID ล้วน หรือจากลิงก์ที่มี ?bms-session-id= อยู่ข้างใน */
    public static function extractSid(string $v): string
    {
        $v = trim($v);
        if (preg_match('/[?&#]bms[-_]session[-_]id=([0-9A-Fa-f][0-9A-Fa-f-]{15,63})/i', $v, $m)) {
            return $m[1];
        }
        if (preg_match('/\b([0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12})\b/', $v, $m)) {
            return $m[1];
        }
        return $v;
    }

    private static function http(string $method, string $url, array $headers, ?string $body = null): array
    {
        if (self::$transport) {
            return (self::$transport)($method, $url, $headers, $body);
        }
        $inTask = Fiber::getCurrent() !== null && self::$tasksRunning;
        if ($inTask) {
            $ch = curl_init();
        } else { // ใช้การเชื่อมต่อเดิมซ้ำในคำขอเดียวกัน (ค่าตั้งทุกช่องล้างใหม่ทุกครั้ง)
            self::$handle = self::$handle ?? curl_init();
            $ch = self::$handle;
            curl_reset($ch);
        }
        $timeout = (int)self::config()['timeout'];
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_CUSTOMREQUEST => $method,
            // nginx ของ hosxp.net ตอบ 403 (หน้า HTML) ถ้าไม่มี User-Agent ซึ่ง PHP curl ไม่ส่งให้เอง
            CURLOPT_USERAGENT => 'Kiosk-CheckUP/1.0',
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = $inTask ? Fiber::suspend($ch) : curl_exec($ch); // ใน parallel(): พักงานนี้ไว้ให้งานอื่นส่งคำสั่งพร้อมกัน
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        if ($raw === false) {
            throw new ApiError('BMS_UNREACHABLE', 'ติดต่อ BMS Session ไม่ได้' . ($err ? ' (' . $err . ')' : ''), 502);
        }
        return [$status, (string)$raw];
    }

    /**
     * รันงานอ่านหลายงานพร้อมกัน คืนผลตามคีย์เดิม · /api/sql ไป-กลับครั้งละ 0.2-0.5 วินาที ยิงทีละคำสั่งทั้งหน้าจึงช้ามาก
     * งานเขียนโค้ดตามปกติ (เรียก query() ได้หลายครั้ง และเรียก parallel() ซ้อนได้) · ทางอื่นที่ไม่ใช่ BMS Session ทำทีละงานตามลำดับ
     * งานในชุดเดียวกันห้ามเปลี่ยนค่า static ที่งานอื่นใช้ และห้ามเขียนข้อมูล · งานใดผิดพลาด = โยนข้อผิดพลาดแรก ไม่ทำงานที่เหลือต่อ
     * @param array<int|string, callable> $tasks
     */
    public static function parallel(array $tasks): array
    {
        if (self::$tasksRunning && Fiber::getCurrent() !== null) {
            return Fiber::suspend($tasks);
        }
        if (self::$multi === null) {
            self::$multi = curl_multi_init();
            curl_multi_setopt(self::$multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, self::PARALLEL);
        }
        $multi = self::$multi;
        $asks = [];     // คำสั่งที่รวมกันได้และรออยู่ [fiber, {conn, sql, params}]
        $ready = [];    // [fiber, ค่าที่ส่งกลับเข้าไป, เริ่มแล้วหรือยัง]
        $waiting = [];  // id ของ curl => [fiber, curl]
        $groups = [];   // id ของ fiber => [กลุ่ม, คีย์]
        $open = function (array $list, ?Fiber $parent) use (&$ready, &$groups): stdClass {
            $g = (object)['parent' => $parent, 'left' => count($list), 'out' => array_fill_keys(array_keys($list), null)];
            foreach ($list as $k => $fn) {
                $f = new Fiber($fn);
                $groups[spl_object_id($f)] = [$g, $k, $f];
                $ready[] = [$f, null];
            }
            if (!$list && $parent) {
                $ready[] = [$parent, []];
            }
            return $g;
        };
        self::$tasksRunning = true;
        try {
            $root = $open($tasks, null);
            while ($ready || $waiting || $asks) {
                while ($ready) {
                    [$f, $value] = array_shift($ready);
                    $asked = $f->isStarted() ? $f->resume($value) : $f->start();
                    if ($f->isTerminated()) {
                        [$g, $k] = $groups[spl_object_id($f)];
                        unset($groups[spl_object_id($f)]);
                        if (isset($g->asks)) { // คำสั่งรวมตอบแล้ว: ส่งแถวคืนแต่ละงาน (null = รวมไม่ได้ ให้งานนั้นถามเอง)
                            $rows = $f->getReturn();
                            foreach ($g->asks as $i => [$task]) {
                                $ready[] = [$task, $rows[$i] ?? null];
                            }
                            continue;
                        }
                        $g->out[$k] = $f->getReturn();
                        if (--$g->left === 0 && $g->parent) {
                            $ready[] = [$g->parent, $g->out];
                        }
                    } elseif (is_array($asked)) {
                        $open($asked, $f);
                    } elseif ($asked instanceof stdClass) {
                        $asks[] = [$f, $asked];
                    } else {
                        curl_multi_add_handle($multi, $asked);
                        $waiting[spl_object_id($asked)] = [$f, $asked];
                    }
                }
                if (count($asks) === 1) {
                    $ready[] = [$asks[0][0], null];
                } elseif ($asks) {
                    $list = $asks;
                    $f = new Fiber(function () use ($list) { return self::bundle(array_column($list, 1)); });
                    $groups[spl_object_id($f)] = [(object)['asks' => $list], 0, $f];
                    $ready[] = [$f, null];
                }
                if ($asks) {
                    $asks = [];
                    continue;
                }
                if (!$waiting) {
                    break;
                }
                do {
                    $code = curl_multi_exec($multi, $active);
                } while ($code === CURLM_CALL_MULTI_PERFORM);
                while ($info = curl_multi_info_read($multi)) {
                    $ch = $info['handle'];
                    [$f] = $waiting[spl_object_id($ch)];
                    unset($waiting[spl_object_id($ch)]);
                    $raw = $info['result'] === CURLE_OK ? (string)curl_multi_getcontent($ch) : false;
                    curl_multi_remove_handle($multi, $ch);
                    $ready[] = [$f, $raw];
                }
                if (!$ready && curl_multi_select($multi, 0.5) === -1) {
                    usleep(2000);
                }
            }
            return $root->out;
        } finally {
            self::$tasksRunning = false;
            foreach ($waiting as [, $ch]) {
                curl_multi_remove_handle($multi, $ch);
            }
        }
    }

    /** รวมคำสั่งนี้กับคำสั่งอื่นได้ไหม: SELECT ธรรมดาบน PostgreSQL ที่ทุกตารางอยู่ใน BUNDLE_TABLES */
    public static function bundleable(array $conn, string $sql): bool
    {
        if (!preg_match('/post|pg/i', (string)($conn['db_type'] ?? '')) || !preg_match('/^\s*SELECT\b/i', $sql)
            || preg_match('/;|--|\/\*|\bUNION\b|\bFROM\s+[\w.]+(\s+(AS\s+)?\w+)?\s*,/i', $sql)) {
            return false;
        }
        preg_match_all('/\b(?:FROM|JOIN)\s+([\w.]+)/i', $sql, $m);
        return count($m[1]) === preg_match_all('/\b(?:FROM|JOIN)\b/i', $sql) && !array_diff(array_map('strtolower', $m[1]), self::BUNDLE_TABLES);
    }

    /** ถามหลายคำสั่งในคำสั่งเดียว คืน [แถวของแต่ละคำสั่ง] หรือ null = รวมไม่ได้ (เช่น ฐานนี้ไม่มีบางตาราง) ให้ถามทีละคำสั่งแทน */
    private static function bundle(array $asks): ?array
    {
        $parts = [];
        $params = [];
        foreach ($asks as $i => $a) {
            $parts[] = 'SELECT ' . $i . ' AS q, CAST((SELECT json_agg(bundle_row) FROM (' . $a->sql . ') bundle_row) AS text) AS j'; // ชื่อย่อต้องไม่ซ้ำชื่อคอลัมน์ในคำสั่ง
            $params = array_merge($params, array_values($a->params));
        }
        try {
            $rows = self::query($asks[0]->conn, implode(' UNION ALL ', $parts), $params);
        } catch (ApiError $e) {
            if ($e->status === 401) {
                throw $e;
            }
            return null;
        }
        $out = [];
        foreach ($rows as $r) {
            $list = ($r['j'] ?? null) === null ? [] : json_decode((string)$r['j'], true);
            if (!is_array($list) || ($list && !is_array($list[0] ?? null))) { // คำตอบยาวจนถูกตัด หรือไม่ใช่รายการแถว
                return null;
            }
            $out[(int)$r['q']] = $list;
        }
        return count($out) === count($asks) ? $out : null;
    }

    /**
     * ถาม PasteJSON แล้วคืนข้อมูลการเชื่อมต่อ (เก็บใน PHP session)
     * hospital_code ใน config ต้องตรงกับ รพ. ของ session กัน session ของ รพ. อื่นเข้ามาแก้กฎ
     */
    public static function lookup(string $sidOrLink, string $marketplaceToken = ''): array
    {
        $sid = self::extractSid($sidOrLink);
        if (!preg_match('/^[0-9A-Fa-f][0-9A-Fa-f-]{15,63}$/', $sid)) {
            throw new ApiError('BMS_SID_INVALID', 'รูปแบบ bms-session-id ไม่ถูกต้อง', 400);
        }
        $cfg = self::config();
        [$status, $raw] = self::http('GET', $cfg['paste_url'] . '?Action=GET&code=' . rawurlencode($sid), ['Accept: application/json']);
        $j = json_decode($raw, true);
        if (!is_array($j)) { // ได้หน้า HTML = ถูกบล็อกก่อนถึงระบบ session ไม่ใช่ session หมดอายุ
            throw new ApiError('BMS_UNREACHABLE', 'hosxp.net ปฏิเสธการเชื่อมต่อ (HTTP ' . $status . ') กรุณาแจ้งผู้ดูแลระบบ', 502);
        }
        $u = $j['result']['user_info'] ?? null;
        if ((int)($j['MessageCode'] ?? 0) !== 200 || !is_array($u)) {
            throw new ApiError('BMS_SESSION_EXPIRED', 'BMS Session นี้ใช้ไม่ได้แล้วหรือหมดอายุ กรุณาเปิดหน้านี้ใหม่จาก HOSxP', 401);
        }
        $url = rtrim(trim((string)($u['bms_url'] ?? '')), '/');
        $token = trim((string)($u['bms_session_code'] ?? ''));
        if (!preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?$#', $url) || $token === '') {
            throw new ApiError('BMS_SESSION_INCOMPLETE', 'BMS Session ไม่มีที่อยู่ API ของโรงพยาบาล (bms_url) กรุณาเปิดหน้านี้ใหม่จาก HOSxP', 502);
        }
        $hcode = trim((string)($u['hospital_code'] ?? ''));
        $want = trim((string)$cfg['hospital_code']);
        if ($want === '') {
            throw new ApiError('BMS_NOT_CONFIGURED', 'ยังไม่ได้ตั้งรหัสโรงพยาบาลที่อนุญาต ให้ผู้ดูแลระบบตั้ง bms_session.hospital_code = \'' . $hcode . '\' ใน api/config.php', 403);
        }
        if ($hcode !== $want) {
            throw new ApiError('BMS_WRONG_HOSPITAL', 'BMS Session นี้เป็นของโรงพยาบาลรหัส ' . $hcode . ' ไม่ใช่ ' . $want, 403);
        }
        $ttl = (int)($j['result']['expired_second'] ?? 0);
        $maxTtl = (int)$cfg['max_hours'] * 3600;
        return [
            'url' => $url,
            'token' => $token,
            'marketplace_token' => trim($marketplaceToken),
            'db_type' => (string)($u['bms_database_type'] ?? ''),
            'db_name' => (string)($u['bms_database_name'] ?? ''),
            'hospital_code' => $hcode,
            'location' => trim((string)($u['location'] ?? '')),
            'name' => trim((string)($u['name'] ?? '')),
            'doctor_code' => trim((string)($u['doctor_code'] ?? '')),
            'until' => time() + ($ttl > 0 ? min($ttl, $maxTtl) : $maxTtl),
        ];
    }

    /** ชนิดค่าที่ /api/sql ใช้ bind (วันที่ต้องเป็น date ไม่งั้น PostgreSQL เทียบ date กับ text ไม่ได้) */
    private static function valueType($v): string
    {
        if (is_int($v)) {
            return 'integer';
        }
        if (is_float($v)) {
            return 'float';
        }
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? 'date' : 'string';
    }

    /** แปลง ? เป็น :p0 :p1 ... (SQL ของเราไม่มี ? อยู่ในข้อความ) */
    public static function namedParams(string $sql, array $params): array
    {
        $params = array_values($params);
        $i = 0;
        $out = preg_replace_callback('/\?/', function () use (&$i) {
            return ':p' . $i++;
        }, $sql);
        if ($i !== count($params)) {
            throw new LogicException('จำนวนพารามิเตอร์ไม่ตรงกับ ? ใน SQL');
        }
        $bind = [];
        foreach ($params as $k => $v) {
            $bind['p' . $k] = ['value' => $v === null ? null : (is_int($v) || is_float($v) ? $v : (string)$v), 'value_type' => self::valueType($v)];
        }
        return [$out, $bind];
    }

    /** รัน SELECT ผ่าน /api/sql คืนแถว (ค่า [MASKED] กลายเป็นสตริงว่าง) */
    public static function query(array $conn, string $sql, array $params = []): array
    {
        if ((int)($conn['until'] ?? 0) < time()) {
            throw new ApiError('BMS_SESSION_EXPIRED', 'BMS Session หมดเวลาแล้ว กรุณาเปิดหน้านี้ใหม่จาก HOSxP', 401);
        }
        if (self::$tasksRunning && !self::$transport && Fiber::getCurrent() !== null && self::bundleable($conn, $sql)) {
            $rows = Fiber::suspend((object)['conn' => $conn, 'sql' => $sql, 'params' => $params]); // รอรวมกับคำสั่งอื่นใน parallel()
            if ($rows !== null) {
                return $rows;
            }
        }
        [$named, $bind] = self::namedParams($sql, $params);
        $body = ['sql' => $named, 'app' => self::config()['app']];
        if ($bind) {
            $body['params'] = $bind;
        }
        if (!empty($conn['marketplace_token'])) {
            $body['marketplace-token'] = $conn['marketplace_token'];
        }
        Db::$queries++;
        [$status, $raw] = self::http('POST', $conn['url'] . '/api/sql', [
            'Authorization: Bearer ' . $conn['token'],
            'Content-Type: application/json',
            'Accept: application/json',
        ], json_encode($body, JSON_UNESCAPED_UNICODE));
        $j = json_decode($raw, true);
        if ($status === 401 || (is_array($j) && (int)($j['MessageCode'] ?? 0) === 401)) {
            throw new ApiError('BMS_SESSION_EXPIRED', 'BMS Session หมดอายุ กรุณาเปิดหน้านี้ใหม่จาก HOSxP', 401);
        }
        if (!is_array($j)) {
            throw new ApiError('BMS_UNREACHABLE', 'ระบบ HOSxP ของโรงพยาบาลไม่ตอบ (HTTP ' . $status . ') อาจเพราะคำสั่งนานเกินไป ลองช่วงวันที่สั้นลง', 502);
        }
        if ((int)($j['MessageCode'] ?? 0) !== 200) {
            error_log('[checkup] /api/sql ' . $status . ' ' . ($j['Message'] ?? '') . ' :: ' . $named);
            throw new ApiError('HOSXP_QUERY', 'อ่านข้อมูล HOSxP ผ่าน BMS Session ไม่สำเร็จ (' . ($j['MessageCode'] ?? $status) . '): ' . mb_substr((string)($j['Message'] ?? ''), 0, 200), 502);
        }
        $rows = is_array($j['data'] ?? null) ? $j['data'] : [];
        foreach ($rows as &$r) {
            foreach ($r as $k => $v) {
                if ($v === self::MASKED) {
                    $r[$k] = '';
                }
            }
        }
        return $rows;
    }
}
