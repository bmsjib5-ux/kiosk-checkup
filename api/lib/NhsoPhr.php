<?php
// เช็ก Package ตรวจสุขภาพของผู้ป่วยหนึ่งคนกับ สปสช. ผ่าน API กรมธรรม์รายบุคคล (NHSO ENDPOINT FOR PHR v2.5.6)
// ผู้ใช้ขอ 21/12/2569 · หน้าเจ้าหน้าที่แท็บ "ทดสอบ Package" (ชื่อเดิม "เช็ก Package กับ สปสช.") · อ่านอย่างเดียว ไม่เขียน HOSxP
//
// ใช้ 3 เส้น (POST, header Phr-Api-Key + KeyId ที่ สปสช. ออกให้):
//   benefit/getlist  {pid}       สิทธิ์ + service_list (บริการที่ Active)
//   quotaPP/getlist  {pid, sid}  โควตาที่ใช้ไป/คงเหลือ + วันที่รับได้ครั้งถัดไป ต่อรหัสบริการ
//   servicePP/getlist {pid}      ประวัติรับบริการ P&P ทั้งหมด (ไม่ส่ง sid) จับคู่ด้วย service_item = รหัสบริการ (ยืนยันจาก log จริง 22/12/2569)
//   โควตาไม่บอกว่าเคยรับแล้ว (เคยพบ quota_used 0 ทั้งที่มีประวัติ) ต้องดูจากประวัติเสมอ
// ไม่ใช้ Package ก็ได้ (nhsoOnly, ผู้ใช้ขอ 22/12/2569): ทุกบริการที่ สปสช. ให้สิทธิ์ + โควตาต่อรหัส + ประวัติรวม
// รายการใน Package -> รหัสบริการ สปสช. ด้วยตารางจับคู่ของแท็บ Map รหัส สปสช. (checkup_nhso_service_map)
//
// กติกา: ไม่ส่งชื่อ/วันเกิด/เลขบัตรจาก สปสช. กลับเบราว์เซอร์ · ไม่เขียนเลขบัตรลง log
// · ทุกครั้งที่เช็กลง log 1 แถวใน checkup_api_log เป็น JSON (checkLogged, ผู้ใช้ขอ 22/12/2569) เก็บเฉพาะช่องใน LOG_KEYS
// · คีย์อยู่ใน config.php (nhso_phr) ไม่ส่งออกเบราว์เซอร์ · โหมด fake ใช้ได้เฉพาะฐาน _dev/_test

class NhsoPhr
{
    /** ทดสอบ: แทนการยิง HTTP fn(array $requests): array  แต่ละคำขอ [path, body] คืน [[status, raw], ...] ตามลำดับ */
    public static $transport = null;

    /** path ในตาราง log (แยกจากแถวของ REST API) */
    public const LOG_PATH = 'staff/nhso-phr/check';

    /** ช่องจาก สปสช. ที่เก็บค่าลง log ได้ · ช่องอื่น (ชื่อ เลขบัตร วันเกิด HN ปลายทาง และช่องที่ยังไม่รู้จัก) เก็บแค่ชื่อช่อง */
    private const LOG_KEYS = '/^(status|description|JsonContent|(main|sub)inscl(_desc|_name)?|hmain(_op|_ip)?(_desc|_name)?|hsub(_desc|_name)?'
        . '|class_(id|name)|service_(id|name|type|status|inout|date|date_th|date_time|item|item_name|list_total)|package_(type|target_group)'
        . '|(start|end)_date|quota_(used|balance)|eligible_next_date|used|remark|hcode|hname|h_codename|sub_item_(no|name)|data_source|updated_date(_th|_time)?)$/';

    /** ยิง สปสช. พร้อมกันไม่เกินเท่านี้ (เช็กแบบไม่ใช้ Package มีราว 40 บริการต่อคน) */
    private const PARALLEL = 30;

    /** รอเชื่อมต่อ สปสช. (วินาที) · เวลารวมต่อเส้น = nhso_phr.timeout · ทั้งการเช็ก 1 ครั้งไม่เกิน MAX_TOTAL (น้อยกว่า set_time_limit ของเส้นนี้) */
    private const CONNECT_TIMEOUT = 15;
    private const MAX_TOTAL = 70;

    /** เวลาที่ต้องหยุดยิง สปสช. ของการเช็กครั้งนี้ (microtime) */
    private static float $until = 0.0;

    /** ข้อมูลของการเช็กครั้งนี้สำหรับ log */
    private static array $trace = [];

    public const STATUS = [
        'OK' => 'เบิกได้',
        'WAIT' => 'ยังไม่ถึงรอบ / โควตาหมด',
        'NOT_ENTITLED' => 'ไม่มีสิทธิ์ตาม สปสช.',
        'UNKNOWN' => 'เช็กโควตาไม่ได้',
        'UNMAPPED' => 'ยังไม่ได้จับคู่รหัส สปสช.',
    ];

    public static function settings(): array
    {
        $s = App::config()['nhso_phr'] ?? [];
        return array_merge([
            'enabled' => false,
            'mode' => 'http',   // http | fake (fake ใช้ได้เฉพาะฐาน _dev/_test)
            'base_url' => 'https://tnhsoapi.nhso.go.th/m/v1/api/phr/',
            'api_key' => '',    // Phr-Api-Key
            'key_id' => '',     // KeyId
            'timeout' => 25,
            'verify_ssl' => true,
        ], is_array($s) ? $s : []);
    }

    /** สถานะสำหรับหน้าเจ้าหน้าที่ (ไม่ส่งคีย์) */
    public static function status(): array
    {
        $s = self::settings();
        $fake = $s['mode'] === 'fake';
        $ready = (bool)$s['enabled'] && ($fake ? self::fakeAllowed() : trim((string)$s['base_url']) !== '' && $s['api_key'] !== '' && $s['key_id'] !== '');
        $msg = null;
        if (!$s['enabled']) {
            $msg = 'ยังไม่ได้เปิดใช้ (nhso_phr.enabled ใน config.php)';
        } elseif ($fake && !self::fakeAllowed()) {
            $msg = 'โหมดจำลองใช้ได้เฉพาะฐานทดสอบ (ชื่อลงท้าย _dev / _test)';
        } elseif (!$fake && ($s['api_key'] === '' || $s['key_id'] === '')) {
            $msg = 'ยังไม่ได้ใส่ Phr-Api-Key / KeyId ที่ สปสช. ออกให้ (config.php)';
        }
        return [
            'enabled' => (bool)$s['enabled'],
            'mode' => $fake ? 'fake' : 'http',
            'host' => $fake ? null : (parse_url((string)$s['base_url'], PHP_URL_HOST) ?: null),
            'ready' => $ready,
            'message' => $msg,
        ];
    }

    /** โหมดจำลอง: เฉพาะฐานระบบตู้ชื่อลงท้าย _dev / _test (ไม่ขึ้นกับ demo_mode ที่เปิดแผงจำลองเสียบบัตร) */
    private static function fakeAllowed(): bool
    {
        return (bool)preg_match('/_(dev|test)$/', (string)(App::config()['db']['name'] ?? ''));
    }

    /** Package ทั้งหมดของ HOSxP + รหัสบริการ สปสช. ที่จับคู่แล้วต่อรายการ (หน้าจอใช้เฉพาะ Package ที่ mapped > 0) */
    public static function packageList(): array
    {
        $pkgs = Hosxp::packages(false);
        [$sids, $names] = self::servicesOf(array_merge([], ...array_map(function ($p) { return $p['items']; }, $pkgs)));
        // Package ที่ตั้งเงื่อนไขทั้ง Package และยังใช้อยู่ (นับแบบเดียวกับป้าย "เงื่อนไข Package" บนการ์ด)
        $ruled = [];
        foreach (Db::all('SELECT package_id FROM checkup_pkg_rule WHERE active = 1 AND (effective_to IS NULL OR effective_to >= ?)', [App::today()]) as $r) {
            $ruled[(int)$r['package_id']] = true;
        }
        return array_map(function ($p) use ($sids, $names, $ruled) {
            $items = array_map(function ($it) use ($sids, $names) {
                return ['type_name' => $it['type_name'], 'items_code' => $it['items_code'], 'name' => $it['name'],
                    'services' => array_map(function ($sid) use ($names) { return ['service_id' => $sid, 'name' => $names[$sid] ?? null]; }, $sids[$it['detail_id']] ?? [])];
            }, $p['items']);
            return ['prog_id' => $p['prog_id'], 'name' => $p['name'], 'active' => $p['active'], 'has_pkg_rule' => $p['active'] && isset($ruled[$p['prog_id']]), 'items' => $items,
                'mapped' => count(array_filter($items, function ($i) { return (bool)$i['services']; }))];
        }, $pkgs);
    }

    /** check() + ลง log 1 แถว ทั้งสำเร็จและไม่สำเร็จ · เขียน log ไม่ได้ = จดใน error_log แต่ยังตอบผล */
    public static function checkLogged(array $in, string $user, string $ip, ?string $today = null): array
    {
        self::$trace = [];
        $t0 = microtime(true);
        try {
            $r = self::check($in, $today);
        } catch (ApiError $e) {
            $e->extra += ['calls' => self::callsOut()];
            self::logWrite($in, $user, $ip, $t0, $e->status, $e->errCode, ['ok' => false, 'error' => ['code' => $e->errCode, 'message' => self::maskDigits($e->getMessage())]]);
            throw $e;
        } catch (Throwable $e) {
            self::logWrite($in, $user, $ip, $t0, 500, 'SERVER_ERROR', ['ok' => false, 'error' => ['code' => 'SERVER_ERROR']]);
            throw $e;
        }
        $data = $r;
        unset($data['statuses']);
        $data['patient'] = $r['patient'] ? ['hn' => $r['patient']['hn']] : null; // log เก็บแค่ HN
        self::logWrite($in, $user, $ip, $t0, 200, null, ['ok' => true, 'data' => $data]);
        return $r + ['calls' => self::callsOut()];
    }

    /** ทุกเส้นที่ยิง สปสช. ครั้งนี้ ส่งให้หน้าจอดู · ข้อมูลส่วนตัวถูกตัดแบบเดียวกับที่เก็บลง log */
    private static function callsOut(): array
    {
        return array_map(function ($c) { return json_decode(RestApi::logJson($c, 1000000), true); }, self::$trace['calls'] ?? []);
    }

    private static function logWrite(array $in, string $user, string $ip, float $t0, int $status, ?string $err, array $response): void
    {
        if (Features::settingsOnly()) {
            return; // ตาราง log อยู่ในส่วนที่ปิด (Features::OFF_TABLES) ดูผลและคำตอบ สปสช. บนหน้าจอได้อย่างเดียว
        }
        $t = self::$trace;
        $calls = $t['calls'] ?? [];
        $scalar = function ($k) use ($in) { return is_scalar($in[$k] ?? null) ? self::maskDigits(mb_substr((string)$in[$k], 0, 40)) : null; };
        $req = [
            'request' => ['method' => 'POST', 'path' => self::LOG_PATH, 'body' => ['q' => $scalar('q'), 'prog_id' => is_numeric($in['prog_id'] ?? null) ? (int)$in['prog_id'] : null, 'nhso_only' => !empty($in['nhso_only']), 'date' => $scalar('date')]],
            'info' => ['scope' => $t['scope'] ?? null, 'prog_id' => $t['prog_id'] ?? null, 'package' => $t['package'] ?? null, 'date' => $t['date'] ?? null,
                'summary' => $response['data']['summary'] ?? null, 'calls' => count($calls), 'ms' => (int)round((microtime(true) - $t0) * 1000)],
        ];
        try {
            Db::exec('INSERT INTO checkup_api_log (created_at, client, ip, method, path, status, error_code, hn, request_json, response_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [date('Y-m-d H:i:s'), mb_substr($user, 0, 40), substr($ip, 0, 45), 'POST', self::LOG_PATH, $status, $err === null ? null : substr($err, 0, 40),
                 $t['hn'] ?? null, RestApi::logJson($req), RestApi::logJson(['response' => $response, 'calls' => $calls], 250000)]);
        } catch (Throwable $e) {
            error_log('[checkup] nhso phr log: ' . $e->getMessage());
        }
    }

    /** เลขยาว 10 หลักขึ้นไป (มีขีด/ช่องว่างคั่นได้) = อาจเป็นเลขบัตรที่พิมพ์ขาด/เกิน */
    private static function maskDigits(string $s): string
    {
        return (string)preg_replace('/\d(?:[\s-]?\d){9,}/', '[ซ่อนเลขบัตร]', $s);
    }

    /** ทุกคำขอที่ยิง สปสช. + คำตอบ (ตัดข้อมูลส่วนตัว) · benefit เก็บเฉพาะรหัสบริการใน Package ($sids null = ไม่ใช้ Package เก็บทุกรหัส) */
    private static function traceCalls(array $reqs, array $res, ?array $sids): array
    {
        $out = [];
        foreach ($reqs as $i => [$path, $body]) {
            [$http, $raw] = $res[$i];
            $raw = preg_replace('/^\xEF\xBB\xBF/', '', trim((string)$raw));
            $d = json_decode($raw, true);
            if (is_array($d) && $path === 'benefit/getlist' && is_array($d['JsonContent']['service_list'] ?? null)) {
                $all = $d['JsonContent']['service_list'];
                $d['JsonContent']['service_list'] = array_values(array_filter($all, function ($s) use ($sids) {
                    return is_array($s) && ($sids === null || in_array(self::sid($s['service_id'] ?? null), $sids, true));
                }));
                $d['JsonContent']['service_list_total'] = count($all);
            }
            $out[] = [
                'path' => $path,
                'request' => $body, // pid ถูกปิดใน RestApi::logJson
                'http' => $http,
                'ms' => $res[$i][2] ?? null,
                'error' => $res[$i][3] ?? null,
                'tries' => $res[$i][5] ?? 1,
                'response' => is_array($d) ? self::logClean($d) : ($raw === '' ? null : self::maskDigits(mb_substr($raw, 0, 300))),
            ];
        }
        return $out;
    }

    private static function logClean(array $d): array
    {
        foreach ($d as $k => $v) {
            if (is_array($v)) {
                $d[$k] = self::logClean($v);
            } elseif ($v !== null && !preg_match(self::LOG_KEYS, (string)$k)) {
                $d[$k] = '[ซ่อน]';
            }
        }
        return $d;
    }

    /** log การเช็กของวันหนึ่ง (ใหม่สุดก่อน) กรอง HN ได้ */
    public static function logList(string $date, string $hn = '', int $limit = 200): array
    {
        $where = 'path = ? AND created_at >= ? AND created_at < ?';
        $params = [self::LOG_PATH, $date . ' 00:00:00', date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00'];
        if ($hn !== '') {
            $where .= ' AND hn = ?';
            $params[] = $hn;
        }
        return array_map(function ($r) {
            $j = json_decode((string)$r['request_json'], true);
            return ['log_id' => (int)$r['log_id'], 'created_at' => $r['created_at'], 'user' => $r['client'], 'ip' => $r['ip'], 'hn' => $r['hn'],
                'status' => (int)$r['status'], 'error_code' => $r['error_code'], 'info' => $j['info'] ?? null];
        }, Db::all('SELECT log_id, created_at, client, ip, hn, status, error_code, request_json FROM checkup_api_log WHERE ' . $where
            . ' ORDER BY log_id DESC LIMIT ' . max(1, min(1000, $limit)), $params));
    }

    /** แถวเดียวพร้อม JSON: request, info, response, calls */
    public static function logGet(int $id): array
    {
        $r = Db::one('SELECT * FROM checkup_api_log WHERE log_id = ? AND path = ?', [$id, self::LOG_PATH]);
        if (!$r) {
            throw new ApiError('NOT_FOUND', 'ไม่พบบันทึกนี้', 404);
        }
        $q = json_decode((string)$r['request_json'], true) ?: [];
        $s = json_decode((string)$r['response_json'], true) ?: [];
        return ['log_id' => (int)$r['log_id'], 'created_at' => $r['created_at'], 'user' => $r['client'], 'ip' => $r['ip'], 'hn' => $r['hn'],
            'status' => (int)$r['status'], 'error_code' => $r['error_code'], 'request' => $q['request'] ?? null, 'info' => $q['info'] ?? null,
            'response' => isset($s['truncated']) ? $s : ($s['response'] ?? null), 'calls' => $s['calls'] ?? []];
    }

    /**
     * เช็กผู้ป่วยหนึ่งคน: $in = {q: เลขบัตร 13 หลัก หรือ HN, prog_id?: int, nhso_only?: bool, date?: Y-m-d}
     * prog_id ว่าง = Package ของนัดตรวจสุขภาพที่ใกล้ที่สุด (วันนี้เป็นต้นไป) ไม่มีนัด = เช็กกับ สปสช. อย่างเดียว
     * nhso_only = ไม่ใช้ Package แม้ผู้ป่วยมีนัด
     */
    public static function check(array $in, ?string $today = null): array
    {
        $today = $today ?? App::today();
        self::$until = microtime(true) + self::MAX_TOTAL;
        $st = self::status();
        if (!$st['ready']) {
            throw new ApiError('NHSO_PHR_OFF', $st['message'] ?? 'ยังไม่พร้อมเช็กกับ สปสช.', 409);
        }
        $date = (string)($in['date'] ?? '') !== '' ? (string)$in['date'] : $today;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) {
            throw new ApiError('VALIDATION', 'วันที่รับบริการไม่ถูกต้อง', 422);
        }
        // BMS Session ไม่ให้ค้นผู้ป่วยด้วยเลขบัตร (403 SENSITIVE_BLOCKED): ส่งเลขที่พิมพ์ไป สปสช. ตรง ๆ จึงไม่รู้ HN/นัด ต้องเลือก Package เอง
        $skip = Hosxp::source() === 'bms' && self::cidOf((string)($in['q'] ?? '')) !== null;
        if ($skip && empty($in['nhso_only']) && (int)($in['prog_id'] ?? 0) <= 0) {
            throw new ApiError('PACKAGE_REQUIRED', 'เลือก Package ที่จะทดสอบ หรือเลือก "ไม่ใช้ Package" เพราะ BMS Session ไม่ให้ค้นนัดของผู้ป่วยด้วยเลขบัตร', 422);
        }
        // อ่านผ่าน BMS Session คำสั่งละ 0.2-0.5 วิ: ผู้ป่วย+นัด กับ Package ไม่ต้องรอกัน
        [[$cid, $patient, $appts], $packages] = BmsSession::parallel([
            function () use ($in, $today) {
                [$cid, $patient] = self::patient((string)($in['q'] ?? ''));
                return [$cid, $patient, $patient ? Hosxp::futurePreVisits($patient['hn'], $today) : []];
            },
            function () use ($in) { return empty($in['nhso_only']) ? Hosxp::packages(false) : []; },
        ]);
        self::$trace['hn'] = $patient['hn'] ?? null;
        if (!empty($in['nhso_only'])) {
            return self::nhsoOnly($cid, $patient, $appts, $date, $st['mode'], false) + ['patient_skipped' => $skip];
        }
        $progId = (int)($in['prog_id'] ?? 0);
        $from = 'select';
        if ($progId <= 0) {
            foreach ($appts as $a) {
                if (!empty($a['prog_id'])) {
                    $progId = (int)$a['prog_id'];
                    $from = 'appointment';
                    if ((string)($in['date'] ?? '') === '' && $a['date']) {
                        $date = $a['date'];
                    }
                    break;
                }
            }
        }
        if ($progId <= 0) {
            return self::nhsoOnly($cid, $patient, $appts, $date, $st['mode'], true);
        }
        $pkg = null;
        foreach ($packages as $p) {
            if ($p['prog_id'] === $progId) {
                $pkg = $p;
                break;
            }
        }
        if (!$pkg) {
            throw new ApiError('NOT_FOUND', 'ไม่พบ Package ' . $progId . ' ใน HOSxP', 404);
        }

        self::$trace += ['scope' => 'package', 'prog_id' => $progId, 'package' => $pkg['name'], 'date' => $date];

        // รายการ -> รหัสบริการ สปสช.
        [$sidsByItem, $svcNames] = self::servicesOf($pkg['items']);
        $sids = [];
        foreach ($sidsByItem as $list) {
            foreach ($list as $sid) {
                $sids[$sid] = true;
            }
        }
        $sids = array_keys($sids);
        sort($sids);

        // ยิง สปสช. พร้อมกัน: benefit + ประวัติทั้งหมด อย่างละ 1 ครั้ง + quotaPP ต่อรหัสบริการ
        $reqs = [['benefit/getlist', ['pid' => $cid]], ['servicePP/getlist', ['pid' => $cid]]];
        foreach ($sids as $sid) {
            $reqs[] = ['quotaPP/getlist', ['pid' => $cid, 'sid' => $sid]];
        }
        $res = self::send($reqs, $cid);
        self::$trace['calls'] = self::traceCalls($reqs, $res, $sids);
        $benefit = self::content($res[0]);
        if (!$benefit['ok']) {
            throw new ApiError('NHSO_' . $benefit['code'], $benefit['message'], 502);
        }
        $b = $benefit['data'];
        $active = [];
        foreach (self::listOf($b, 'service_list') as $sv) {
            $id = self::sid($sv['service_id'] ?? null);
            if ($id === null) {
                continue;
            }
            if (self::isActive($sv, $date)) {
                $active[$id] = true;
            }
            $svcNames[$id] = $svcNames[$id] ?? self::str($sv['service_name'] ?? null, 300);
        }

        [$history, $histErr] = self::history($res[1]);
        $per = [];
        foreach ($sids as $i => $sid) {
            $per[$sid] = self::serviceResult($sid, isset($active[$sid]), $res[2 + $i], $history, $histErr, $date) + ['name' => $svcNames[$sid] ?? null];
        }

        $rank = ['OK' => 0, 'WAIT' => 1, 'UNKNOWN' => 2, 'NOT_ENTITLED' => 3];
        $items = [];
        $count = array_fill_keys(array_keys(self::STATUS), 0);
        foreach ($pkg['items'] as $it) {
            $list = $sidsByItem[$it['detail_id']] ?? [];
            $svcs = array_map(function ($sid) use ($per) { return $per[$sid]; }, $list);
            usort($svcs, function ($a, $b) use ($rank) { return $rank[$a['status']] <=> $rank[$b['status']]; });
            $status = $svcs ? $svcs[0]['status'] : 'UNMAPPED';
            $count[$status]++;
            $items[] = [
                'detail_id' => $it['detail_id'], 'type_name' => $it['type_name'], 'items_code' => $it['items_code'], 'name' => $it['name'],
                'status' => $status, 'status_name' => self::STATUS[$status], 'services' => $svcs,
            ];
        }

        return [
            'date' => $date,
            'mode' => $st['mode'],
            'patient' => self::patientOut($patient),
            'patient_skipped' => $skip,
            'appointments' => $appts,
            'package' => ['prog_id' => $pkg['prog_id'], 'name' => $pkg['name'], 'from' => $from],
            'right' => self::rightOut($b),
            'items' => $items,
            'history' => $history,
            'history_error' => $histErr,
            'summary' => $count,
            'statuses' => self::STATUS,
        ];
    }

    /**
     * เช็กกับ สปสช. อย่างเดียว ไม่ใช้ Package: ทุกบริการที่ให้สิทธิ์ ณ วันรับบริการ + โควตาต่อรหัส + ประวัติรับบริการทั้งหมด
     */
    private static function nhsoOnly(string $cid, ?array $patient, array $appts, string $date, string $mode, bool $noAppt): array
    {
        self::$trace += ['scope' => 'nhso', 'date' => $date];
        $reqs = [['benefit/getlist', ['pid' => $cid]], ['servicePP/getlist', ['pid' => $cid]]];
        $res = self::send($reqs, $cid);
        self::$trace['calls'] = self::traceCalls($reqs, $res, null);
        $benefit = self::content($res[0]);
        if (!$benefit['ok']) {
            throw new ApiError('NHSO_' . $benefit['code'], $benefit['message'], 502);
        }
        $list = [];
        foreach (self::listOf($benefit['data'], 'service_list') as $sv) {
            $id = self::sid($sv['service_id'] ?? null);
            if ($id !== null && self::isActive($sv, $date)) {
                $list[$id] = $list[$id] ?? ['name' => self::str($sv['service_name'] ?? null, 300), 'class_name' => self::str($sv['class_name'] ?? null)];
            }
        }
        ksort($list);
        $reqs = array_map(function ($sid) use ($cid) { return ['quotaPP/getlist', ['pid' => $cid, 'sid' => (string)$sid]]; }, array_keys($list));
        $quota = $reqs ? self::send($reqs, $cid) : [];
        self::$trace['calls'] = array_merge(self::$trace['calls'], self::traceCalls($reqs, $quota, null));

        [$history, $histErr] = self::history($res[1]);
        $count = array_fill_keys(array_keys(self::STATUS), 0);
        $services = [];
        foreach (array_keys($list) as $i => $sid) {
            $r = self::serviceResult((string)$sid, true, $quota[$i], $history, $histErr, $date);
            $count[$r['status']]++;
            $services[] = $r + $list[$sid];
        }
        return [
            'date' => $date, 'mode' => $mode, 'patient' => self::patientOut($patient), 'appointments' => $appts,
            'package' => null, 'no_appointment' => $noAppt, 'right' => self::rightOut($benefit['data']), 'items' => [],
            'services' => $services, 'history' => $history, 'history_error' => $histErr,
            'summary' => $count, 'statuses' => self::STATUS,
        ];
    }

    /** บริการใน benefit ใช้ได้ ณ วันรับบริการ (Active และอยู่ในช่วงวันที่) */
    private static function isActive(array $sv, string $date): bool
    {
        $state = strtolower(trim((string)(is_scalar($sv['service_status'] ?? null) ? $sv['service_status'] : 'active')));
        return ($state === '' || $state === 'active')
            && NhsoCheck::activeOn(['start' => NhsoCheck::date($sv['start_date'] ?? null), 'end' => NhsoCheck::date($sv['end_date'] ?? null)], $date);
    }

    private static function rightOut(array $b): array
    {
        return [
            'maininscl' => self::str($b['maininscl'] ?? null, 20),
            'maininscl_name' => self::str($b['maininscl_desc'] ?? null),
            'subinscl' => self::str($b['subinscl'] ?? null, 20),
            'subinscl_name' => self::str($b['subinscl_desc'] ?? null),
            'hmain' => self::str($b['hmain'] ?? null, 20),
            'hmain_name' => self::str($b['hmain_desc'] ?? null),
            'hsub_name' => self::str($b['hsub_desc'] ?? null),
        ];
    }

    /** คำตอบ servicePP (ไม่ส่ง sid) -> [ประวัติทั้งหมด ใหม่สุดก่อน, ข้อผิดพลาด|null] */
    private static function history(array $res): array
    {
        $h = self::content($res);
        $out = [];
        foreach ($h['ok'] ? self::listOf($h['data'], 'service_list') : [] as $row) {
            $v = self::visitOut($row);
            if ($v !== null) {
                $out[] = $v;
            }
        }
        usort($out, function ($a, $b) { return strcmp($b['date'], $a['date']); });
        return [$out, $h['ok'] ? null : $h['message']];
    }

    /** แถวประวัติ servicePP · ไม่มีวันที่ = null · code = รหัสบริการ */
    private static function visitOut(array $r): ?array
    {
        $d = self::dt($r['service_date'] ?? null);
        return $d === null ? null : ['date' => $d, 'code' => self::sid($r['service_item'] ?? null), 'hcode' => self::str($r['hcode'] ?? ($r['hmain_ip'] ?? null), 20), 'hname' => self::str($r['h_codename'] ?? ($r['hname'] ?? null)),
            'item' => self::str($r['service_item_name'] ?? ($r['sub_item_name'] ?? null))];
    }

    /** ข้อความที่พิมพ์เป็นเลขบัตร 13 หลัก (มีขีด/ช่องว่างได้) = เลขล้วน ไม่ใช่ = null */
    private static function cidOf(string $q): ?string
    {
        $digits = preg_replace('/\D/', '', $q);
        return strlen($digits) === 13 && preg_match('/^[\d\s-]+$/', trim($q)) ? $digits : null;
    }

    /** เลขบัตร (13 หลัก) หรือ HN -> [cid, ผู้ป่วยใน HOSxP|null] · เลขบัตรไม่ส่งกลับเบราว์เซอร์ · อ่านผ่าน BMS Session = ไม่ค้นด้วยเลขบัตร */
    private static function patient(string $q): array
    {
        $q = trim($q);
        $digits = self::cidOf($q);
        if ($digits !== null) {
            $rows = Hosxp::source() === 'bms' ? [] : Hosxp::findPatientsByCid($digits);
            return [$digits, $rows ? $rows[0] : null];
        }
        if ($q === '' || !preg_match('/^[0-9A-Za-z\/-]{1,20}$/', $q)) {
            throw new ApiError('VALIDATION', 'ใส่เลขบัตรประชาชน 13 หลัก หรือ HN', 422);
        }
        $p = Hosxp::findPatientByHn($q);
        if (!$p && ctype_digit($q)) {
            foreach ([str_pad($q, 9, '0', STR_PAD_LEFT), str_pad($q, 7, '0', STR_PAD_LEFT)] as $hn) {
                if ($hn !== $q && ($p = Hosxp::findPatientByHn($hn))) {
                    break;
                }
            }
        }
        if (!$p) {
            throw new ApiError('NOT_FOUND', 'ไม่พบ HN ' . $q . ' ใน HOSxP', 404);
        }
        $cid = Hosxp::cidByHn($p['hn']);
        if ($cid === null && Hosxp::source() === 'bms') { // BMS Session ปิดบังเลขบัตร ห้ามไปอ่านจากทางอื่นแทน
            throw new ApiError('NO_CID', 'อ่านเลขบัตรของ HN ' . $p['hn'] . ' ไม่ได้ เพราะ BMS Session ปิดบังเลขบัตรไว้ ให้ใส่เลขบัตรประชาชน 13 หลักแทน HN', 422);
        }
        if ($cid === null || strlen(preg_replace('/\D/', '', $cid)) !== 13) {
            throw new ApiError('NO_CID', 'HN ' . $p['hn'] . ' ไม่มีเลขบัตรประชาชน 13 หลักใน HOSxP', 422);
        }
        return [preg_replace('/\D/', '', $cid), $p];
    }

    private static function patientOut(?array $p): ?array
    {
        if (!$p) {
            return null;
        }
        return [
            'hn' => $p['hn'],
            'name' => trim(($p['pname'] ?? '') . ($p['fname'] ?? '') . ' ' . ($p['lname'] ?? '')),
            'sex' => $p['sex'] ?? null,
            'birthday' => $p['birthday'] ?? null,
            'pttype' => $p['pttype'] ?? null,
            'hipdata_code' => $p['hipdata_code'] ?? null,
        ];
    }

    /**
     * [detail_id => [service_id ...]] จากตารางจับคู่: Lab / Lab Group ตรงเมื่อ lab ซ้อนกัน (NhsoServices::servicesByItem)
     * X-Ray ตรงเมื่อรหัส X-Ray เดียวกัน · ค่าบริการตรงเมื่อ icode เดียวกัน (ckup_prog_detail.nondrug_icode) · ข้ามรหัสที่ตั้ง "ไม่เกี่ยวกับตู้" · คืนชื่อบริการด้วย
     */
    private static function servicesOf(array $items): array
    {
        $labs = [];
        foreach ($items as $it) {
            $codes = array_values(array_filter(array_map(function ($l) { return (int)($l['lab_items_code'] ?? 0); }, $it['labs'] ?? [])));
            if ($codes) {
                $labs[$it['detail_id']] = $codes;
            }
        }
        $out = $labs ? NhsoServices::servicesByItem($labs) : [];
        $all = [];
        $xray = [];
        $charge = [];
        foreach (NhsoServices::all() as $s) {
            $all[$s['service_id']] = $s;
            foreach ($s['items'] as $m) {
                if ($m['type'] === 4) {
                    $xray[$m['code']][] = $s['service_id'];
                } elseif ($m['type'] === 1) {
                    $charge[$m['code']][] = $s['service_id'];
                }
            }
        }
        foreach ($items as $it) {
            if ((int)$it['type_id'] === 4 && $it['items_code'] !== null && isset($xray[$it['items_code']])) {
                $out[$it['detail_id']] = array_merge($out[$it['detail_id']] ?? [], $xray[$it['items_code']]);
            } elseif ((int)$it['type_id'] === 1 && isset($charge[$it['nondrug_icode'] ?? ''])) {
                $out[$it['detail_id']] = $charge[$it['nondrug_icode']];
            }
        }
        $names = [];
        foreach ($out as $d => $list) {
            $list = array_values(array_unique(array_filter($list, function ($sid) use ($all) { return isset($all[$sid]) && !$all[$sid]['ignored']; })));
            sort($list);
            $out[$d] = $list;
            foreach ($list as $sid) {
                $names[$sid] = $all[$sid]['service_name'];
            }
        }
        return [array_filter($out), $names];
    }

    /** ผลต่อรหัสบริการ: สิทธิ์ (benefit) + โควตา (quotaPP) + ครั้งล่าสุดจากประวัติ (รหัสเดียวกัน) */
    private static function serviceResult(string $sid, bool $entitled, array $quotaRes, array $history, ?string $histErr, string $date): array
    {
        $q = self::content($quotaRes);
        $quota = null;
        if ($q['ok']) {
            foreach (self::listOf($q['data'], 'quotaPP') as $r) {
                if (self::sid($r['service_id'] ?? null) !== $sid || strtoupper(trim((string)($r['used'] ?? 'Y'))) === 'N') {
                    continue;
                }
                $next = self::dt($r['eligible_next_date'] ?? null);
                $quota = [
                    'used' => is_numeric($r['quota_used'] ?? null) ? (int)$r['quota_used'] : null,
                    'balance' => is_numeric($r['quota_balance'] ?? null) ? (int)$r['quota_balance'] : null,
                    'next_date' => $next,
                    'remark' => self::str($r['remark'] ?? null),
                ];
                break;
            }
        }
        $mine = array_values(array_filter($history, function ($v) use ($sid) { return $v['code'] === $sid; })); // ใหม่สุดก่อน
        if (!$entitled) {
            $status = 'NOT_ENTITLED';
        } elseif ($quota !== null && (($quota['balance'] !== null && $quota['balance'] <= 0) || ($quota['next_date'] !== null && substr($quota['next_date'], 0, 10) > $date))) {
            $status = 'WAIT';
        } elseif (!$q['ok']) {
            $status = 'UNKNOWN';
        } else {
            $status = 'OK';
        }
        return [
            'service_id' => $sid, 'entitled' => $entitled, 'status' => $status, 'status_name' => self::STATUS[$status],
            'quota' => $quota, 'quota_error' => $q['ok'] ? null : $q['message'],
            'last' => $mine[0] ?? null, 'times' => count($mine), 'history_error' => $histErr,
        ];
    }

    /** [status, raw] -> ok + JsonContent (array) หรือเหตุผล · 200 ที่ JsonContent เป็นข้อความ = ไม่พบข้อมูล (ok, ว่าง) */
    private static function content(array $res): array
    {
        [$http, $raw] = $res;
        if ($http === 0) {
            return ['ok' => false, 'code' => 'UNREACHABLE', 'message' => ($res[4] ?? true) === false
                ? 'ต่อเซิร์ฟเวอร์ สปสช. ไม่ติด' . (($res[5] ?? 1) > 1 ? ' (ลองแล้ว ' . $res[5] . ' ครั้ง)' : '') . ' เซิร์ฟเวอร์ สปสช. หรือเครือข่ายอาจมีปัญหา กรุณาลองใหม่ภายหลัง'
                : 'เซิร์ฟเวอร์ สปสช. ไม่ตอบภายในเวลาที่รอ กรุณาลองใหม่อีกครั้ง'];
        }
        $d = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', trim((string)$raw)), true);
        $st = is_array($d) && is_scalar($d['status'] ?? null) ? (string)$d['status'] : (string)$http;
        if ($http === 401 || $st === '401') {
            return ['ok' => false, 'code' => '401', 'message' => 'สปสช. ไม่รับคีย์ (Phr-Api-Key / KeyId ไม่ถูกต้อง)'];
        }
        if (!is_array($d)) {
            return ['ok' => false, 'code' => 'BAD_RESPONSE', 'message' => 'คำตอบจาก สปสช. ไม่ใช่ JSON (HTTP ' . $http . ')'];
        }
        if ($st !== '200' || $http < 200 || $http >= 300) {
            $why = is_scalar($d['JsonContent'] ?? null) ? (string)$d['JsonContent'] : (is_scalar($d['description'] ?? null) ? (string)$d['description'] : '');
            return ['ok' => false, 'code' => preg_replace('/[^A-Za-z0-9]/', '', $st) ?: 'ERROR', 'message' => 'สปสช. ตอบ ' . $st . ($why !== '' ? ': ' . mb_substr($why, 0, 150) : '')];
        }
        return ['ok' => true, 'data' => is_array($d['JsonContent'] ?? null) ? $d['JsonContent'] : []];
    }

    private static function listOf(array $c, string $key): array
    {
        return array_values(array_filter(is_array($c[$key] ?? null) ? $c[$key] : [], 'is_array'));
    }

    private static function sid($v): ?string
    {
        $id = strtoupper(trim(is_scalar($v) ? (string)$v : ''));
        return preg_match('/^[A-Z0-9_.-]{1,20}$/', $id) ? $id : null;
    }

    private static function str($v, int $len = 200): ?string
    {
        $v = is_scalar($v) ? trim((string)$v) : '';
        return $v === '' ? null : mb_substr($v, 0, $len);
    }

    /** "2023-12-31 09:10:00" / "2023-12-31" -> Y-m-d H:i:s หรือ Y-m-d · อื่น ๆ ใช้ NhsoCheck::date */
    private static function dt($v): ?string
    {
        $v = is_scalar($v) ? trim((string)$v) : '';
        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2})(?::\d{2})?)?/', $v, $m)) {
            if ((int)substr($m[1], 0, 4) >= 9000) {
                return null;
            }
            return $m[1] . (isset($m[2]) && $m[2] !== '00:00' ? ' ' . $m[2] : '');
        }
        return NhsoCheck::date($v);
    }

    /**
     * ยิงทุกคำขอพร้อมกัน (ชุดละไม่เกิน PARALLEL) เส้นที่ต่อไม่ติดลองซ้ำ 1 ครั้ง (ผู้ใช้ขอ 23/12/2569 ทุกเส้นเป็นการอ่าน ยิงซ้ำได้)
     * · ต่อติดแล้วแต่ไม่ตอบ ไม่ลองซ้ำ เพราะรอครบเวลาไปแล้ว
     * คืน [[http, raw, ms?, ข้อผิดพลาดการเชื่อมต่อ?, ต่อติดไหม?, ยิงกี่ครั้ง?], ...] ตามลำดับ
     */
    private static function send(array $reqs, string $cid): array
    {
        $out = [];
        foreach (array_chunk($reqs, self::PARALLEL) as $part) {
            $res = self::once($part, $cid);
            $again = array_keys(array_filter($res, function ($r) { return $r[0] === 0 && ($r[4] ?? true) === false; }));
            if ($again && self::$until - microtime(true) >= 2) {
                foreach (self::once(array_map(function ($i) use ($part) { return $part[$i]; }, $again), $cid) as $k => $r) {
                    $res[$again[$k]] = array_replace([0, '', null, null, true], $r) + [5 => 2];
                }
            }
            array_push($out, ...$res);
        }
        return $out;
    }

    private static function once(array $reqs, string $cid): array
    {
        $s = self::settings();
        if (self::$transport) {
            return (self::$transport)($reqs);
        }
        if ($s['mode'] === 'fake') {
            return array_map(function ($r) use ($cid) { return self::fake($r[0], $r[1], $cid); }, $reqs);
        }
        $left = (int)floor(self::$until - microtime(true));
        if ($left < 1) {
            return array_fill(0, count($reqs), [0, '', 0, 'ไม่ได้ยิง: ใช้เวลาครบ ' . self::MAX_TOTAL . ' วินาทีแล้ว', true]);
        }
        $base = rtrim((string)$s['base_url'], '/') . '/';
        $timeout = min($left, max(2, (int)$s['timeout']));
        $https = stripos($base, 'https:') === 0;
        $verify = !empty($s['verify_ssl']);
        $mh = curl_multi_init();
        $handles = [];
        foreach ($reqs as $i => [$path, $body]) {
            $ch = curl_init($base . $path);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($body),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'User-Agent: Kiosk-CheckUP',
                    'Phr-Api-Key: ' . $s['api_key'], 'KeyId: ' . $s['key_id']],
                CURLOPT_CONNECTTIMEOUT => min(self::CONNECT_TIMEOUT, $timeout),
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$i] = $ch;
        }
        do {
            $rc = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running && $rc === CURLM_OK);
        // curl_multi: curl_error() ว่างจนกว่าจะอ่านผลของแต่ละเส้นด้วย curl_multi_info_read
        $errs = [];
        while ($info = curl_multi_info_read($mh)) {
            if ($info['result'] !== CURLE_OK) {
                $errs[(int)array_search($info['handle'], $handles, true)] = curl_error($info['handle']) ?: (string)curl_strerror($info['result']);
            }
        }
        $out = [];
        foreach ($handles as $i => $ch) {
            $raw = curl_multi_getcontent($ch);
            $err = $errs[$i] ?? curl_error($ch);
            $code = $err !== '' ? 0 : (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($err !== '') {
                error_log('[checkup] nhso phr ' . $reqs[$i][0] . ': ' . $err); // ไม่ใส่เลขบัตร
            }
            $out[$i] = [$code, (string)$raw, (int)round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000), $err !== '' ? $err : null,
                $err === '' || curl_getinfo($ch, $https ? CURLINFO_APPCONNECT_TIME : CURLINFO_CONNECT_TIME) > 0];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }

    /**
     * โหมดจำลอง (ฐาน _dev/_test เท่านั้น) ไม่มีข้อมูลรายบุคคลจริง:
     * สิทธิ์ตาม HOSxP · ทุกรหัสบริการที่นำเข้าไว้ (ไม่ได้ตั้ง "ไม่เกี่ยวกับตู้") Active
     * เลขบัตรลงท้าย 9 = ใช้โควตาหมดทุกบริการ (รับได้อีกปีหน้า) · ลงท้าย 0 = สปสช. ไม่ตอบ
     */
    private static function fake(string $path, array $body, string $cid): array
    {
        if (substr($cid, -1) === '0') {
            return [0, ''];
        }
        $ok = function ($content) { return [200, json_encode(['status' => '200', 'description' => 'Success', 'JsonContent' => $content], JSON_UNESCAPED_UNICODE)]; };
        $sid = $body['sid'] ?? null;
        if ($path === 'benefit/getlist') {
            $rows = Hosxp::findPatientsByCid($cid);
            $main = $rows ? strtoupper((string)$rows[0]['hipdata_code']) : 'UCS';
            $list = [];
            foreach (Db::all('SELECT service_id, service_name, class_id, class_name FROM checkup_nhso_service WHERE ignored = 0 ORDER BY service_id') as $r) {
                $list[] = ['class_id' => $r['class_id'], 'class_name' => $r['class_name'], 'service_id' => $r['service_id'], 'service_name' => $r['service_name'],
                    'service_status' => 'Active', 'start_date' => '1/10/2568', 'end_date' => null];
            }
            return $ok(['maininscl' => $main ?: 'UCS', 'maininscl_desc' => 'จำลอง (ฐานทดสอบ)', 'subinscl' => null, 'subinscl_desc' => null,
                'hmain' => null, 'hmain_desc' => 'จำลอง (ฐานทดสอบ)', 'service_list' => $list]);
        }
        if ($path === 'quotaPP/getlist') {
            $used = substr($cid, -1) === '9';
            return $ok(['quotaPP' => [['service_id' => $sid, 'quota_used' => $used ? '1' : '0', 'quota_balance' => $used ? '0' : '1',
                'eligible_next_date' => $used ? date('Y-m-d', strtotime(App::today() . ' +1 year')) . ' 00:00:00' : null, 'used' => 'Y', 'remark' => 'จำลอง']]]);
        }
        if ($path === 'servicePP/getlist') {
            $rows = substr($cid, -1) === '9' ? Db::all('SELECT service_id, service_name FROM checkup_nhso_service WHERE ignored = 0 ORDER BY service_id LIMIT 2') : [];
            return $ok(['service_list' => array_map(function ($r) {
                return ['service_date' => date('Y-m-d', strtotime(App::today() . ' -2 months')) . ' 00:00:00', 'hcode' => '00000', 'h_codename' => 'หน่วยบริการจำลอง',
                    'service_item' => $r['service_id'], 'service_item_name' => $r['service_name']];
            }, $rows)]);
        }
        return [404, ''];
    }
}
