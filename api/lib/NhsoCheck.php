<?php
// เช็กสิทธิ์ออนไลน์กับ สปสช. จากเซิร์ฟเวอร์ระบบตู้ (ตู้/โปรแกรมภายนอกไม่เรียกเอง จึงปลอมผลไม่ได้)
// รูปแบบคำตอบที่รองรับ: {"status":"200","description":"Success","JsonContent":{maininscl, subinscl, hmain, service_list:[...]}}
// หรือ JsonContent อย่างเดียว
//
// กติกา
// - ไม่โยน exception: เช็กไม่ได้ (ปิดอยู่ / หมดเวลา / ตอบผิดรูป) คืน checked = false ให้ตู้ใช้กฎ HOSxP ต่อ
// - เก็บเฉพาะรหัสสิทธิ์และรายการบริการ ไม่เก็บ/ไม่ส่งต่อ เลขบัตร ชื่อ วันเกิด อายุ เพศ จาก สปสช.
// - ไม่เขียนเลขบัตรลง log

class NhsoCheck
{
    /** ทดสอบ: แทนการยิง HTTP fn(string $url, string $method, array $headers, ?string $body, int $timeout): [int $status, string $body] */
    public static $transport = null;

    /** ผลต่อเลขบัตรในคำขอเดียว (REST จองเรียก evaluate วันนี้ + วันนัด) */
    private static array $cache = [];

    public static function settings(): array
    {
        $s = App::config()['nhso_check'] ?? [];
        return array_merge([
            'enabled' => false,
            'mode' => 'http',          // http | fake (fake ใช้ได้เฉพาะฐาน _dev/_test)
            'url' => '',               // {cid} = เลขบัตร เช่น http://10.0.0.5:8080/nhso/right/{cid}
            'method' => 'POST',        // POST ส่ง {"<body_field>": "<cid>"} · GET ใช้ {cid} ใน url
            'body_field' => 'pid',
            'headers' => [],           // ['Authorization: Bearer ...']
            'timeout' => 5,
            'verify_ssl' => true,
        ], is_array($s) ? $s : []);
    }

    /** สถานะสำหรับหน้าเจ้าหน้าที่ (ไม่แสดง header/token) */
    public static function status(): array
    {
        $s = self::settings();
        $host = $s['url'] !== '' ? (parse_url(str_replace('{cid}', 'x', $s['url']), PHP_URL_HOST) ?: '') : '';
        return [
            'enabled' => (bool)$s['enabled'],
            'mode' => $s['mode'] === 'fake' ? 'fake' : 'http',
            'host' => $host,
            'method' => strtoupper((string)$s['method']) === 'GET' ? 'GET' : 'POST',
            'timeout' => (int)$s['timeout'],
            'ready' => (bool)$s['enabled'] && ($s['mode'] === 'fake' ? App::demoAllowed() : $s['url'] !== ''),
        ];
    }

    public static function reset(): void
    {
        self::$cache = [];
    }

    private static function fail(string $reason, string $message): array
    {
        return ['checked' => false, 'reason' => $reason, 'message' => $message];
    }

    /** เช็กสิทธิ์ของเลขบัตรนี้ คืน checked = true พร้อมสิทธิ์และรายการบริการ หรือ checked = false พร้อมเหตุผล */
    public static function check(string $cid): array
    {
        $cid = preg_replace('/\D/', '', $cid);
        if (isset(self::$cache[$cid])) {
            return self::$cache[$cid];
        }
        return self::$cache[$cid] = self::fetch($cid);
    }

    private static function fetch(string $cid): array
    {
        $s = self::settings();
        if (empty($s['enabled'])) {
            return self::fail('DISABLED', 'ยังไม่ได้เปิดการเช็กสิทธิ์กับ สปสช.');
        }
        if ($cid === '' || strlen($cid) !== 13) {
            return self::fail('NO_CID', 'ไม่มีเลขบัตรสำหรับเช็กสิทธิ์กับ สปสช.');
        }
        if ($s['mode'] === 'fake') {
            return App::demoAllowed() ? self::fake($cid) : self::fail('DISABLED', 'โหมดจำลอง สปสช. ใช้ได้เฉพาะฐานทดสอบ');
        }
        if (trim((string)$s['url']) === '') {
            return self::fail('DISABLED', 'ยังไม่ได้ตั้ง URL บริการเช็กสิทธิ์ สปสช.');
        }
        $method = strtoupper((string)$s['method']) === 'GET' ? 'GET' : 'POST';
        $url = str_replace('{cid}', rawurlencode($cid), (string)$s['url']);
        $body = $method === 'POST' ? json_encode([(string)$s['body_field'] => $cid]) : null;
        $headers = array_values(array_filter(array_map('strval', (array)$s['headers'])));
        $timeout = max(1, (int)$s['timeout']);
        try {
            [$status, $raw] = self::$transport
                ? (self::$transport)($url, $method, $headers, $body, $timeout)
                : self::http($url, $method, $headers, $body, $timeout, !empty($s['verify_ssl']));
        } catch (Throwable $e) {
            error_log('[checkup] nhso check: ' . $e->getMessage());
            return self::fail('UNREACHABLE', 'ติดต่อบริการเช็กสิทธิ์ สปสช. ไม่ได้');
        }
        if ($status === 0) {
            return self::fail('UNREACHABLE', 'ติดต่อบริการเช็กสิทธิ์ สปสช. ไม่ได้ หรือหมดเวลา');
        }
        if ($status < 200 || $status >= 300) {
            error_log('[checkup] nhso check: HTTP ' . $status);
            return self::fail('HTTP_' . $status, 'บริการเช็กสิทธิ์ สปสช. ตอบผิดพลาด (HTTP ' . $status . ')');
        }
        return self::parse((string)$raw);
    }

    /** แปลงคำตอบเป็นผลที่ใช้ต่อ (public เพื่อทดสอบ) */
    public static function parse(string $raw): array
    {
        $d = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', trim($raw)), true);
        if (!is_array($d)) {
            return self::fail('BAD_RESPONSE', 'คำตอบจากบริการเช็กสิทธิ์ สปสช. ไม่ใช่ JSON');
        }
        if (isset($d['status']) && is_scalar($d['status']) && (string)$d['status'] !== '200') {
            $desc = is_scalar($d['description'] ?? null) ? mb_substr(trim((string)$d['description']), 0, 120) : '';
            return self::fail('NHSO_' . preg_replace('/[^A-Za-z0-9]/', '', (string)$d['status']), 'สปสช. ตอบ: ' . ($desc !== '' ? $desc : 'ไม่สำเร็จ'));
        }
        $c = isset($d['JsonContent']) && is_array($d['JsonContent']) ? $d['JsonContent'] : $d;
        $main = strtoupper(trim((string)(is_scalar($c['maininscl'] ?? null) ? $c['maininscl'] : '')));
        if ($main === '') {
            return self::fail('NO_RIGHT', 'สปสช. ไม่พบข้อมูลสิทธิ์ของเลขบัตรนี้');
        }
        $str = function ($k, $len = 200) use ($c) {
            $v = is_scalar($c[$k] ?? null) ? trim((string)$c[$k]) : '';
            return $v === '' ? null : mb_substr($v, 0, $len);
        };
        $services = [];
        $classes = []; // กลุ่มสิทธิ์ (class_id) ที่ผู้ป่วยมีบริการ Active อย่างน้อย 1 ตัว
        foreach ((is_array($c['service_list'] ?? null) ? $c['service_list'] : []) as $sv) {
            if (!is_array($sv)) {
                continue;
            }
            $id = strtoupper(trim((string)(is_scalar($sv['service_id'] ?? null) ? $sv['service_id'] : '')));
            if (!preg_match('/^[A-Z0-9_.-]{1,20}$/', $id)) {
                continue;
            }
            $status = strtolower(trim((string)(is_scalar($sv['service_status'] ?? null) ? $sv['service_status'] : 'active')));
            if ($status !== '' && $status !== 'active') {
                continue;
            }
            $services[$id] = [
                'start' => self::date($sv['start_date'] ?? null),
                'end' => self::date($sv['end_date'] ?? null),
            ];
            $cls = strtoupper(trim((string)(is_scalar($sv['class_id'] ?? null) ? $sv['class_id'] : '')));
            if (preg_match('/^[A-Z0-9_-]{1,10}$/', $cls)) {
                $classes[$cls] = true;
            }
        }
        ksort($services);
        ksort($classes);
        return [
            'checked' => true,
            'maininscl' => $main,
            'maininscl_name' => $str('maininscl_desc'),
            'subinscl' => $str('subinscl', 20),
            'subinscl_name' => $str('subinscl_desc'),
            'hmain' => $str('hmain', 20),
            'hmain_name' => $str('hmain_desc'),
            'services' => $services,
            'classes' => array_keys($classes),
        ];
    }

    /** dd/mm/yyyy (พ.ศ. หรือ ค.ศ.) หรือ yyyy-mm-dd -> Y-m-d · ปี 9999 / อ่านไม่ได้ = null (ไม่จำกัด) */
    public static function date($v): ?string
    {
        $v = is_scalar($v) ? trim((string)$v) : '';
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $v, $m)) {
            [$d, $mo, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m)) {
            [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        } else {
            return null;
        }
        if ($y >= 9000) {
            return null;
        }
        if ($y > 2400) {
            $y -= 543;
        }
        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    /** บริการนี้ใช้ได้ ณ วันที่ $on ไหม */
    public static function activeOn(array $svc, string $on): bool
    {
        return ($svc['start'] === null || $svc['start'] <= $on) && ($svc['end'] === null || $svc['end'] >= $on);
    }

    private static function http(string $url, string $method, array $headers, ?string $body, int $timeout, bool $verify): array
    {
        $ch = curl_init($url);
        $h = array_merge(['Accept: application/json', 'User-Agent: Kiosk-CheckUP'], $body !== null ? ['Content-Type: application/json'] : [], $headers);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $h,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = $raw === false ? 0 : (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($raw === false) {
            error_log('[checkup] nhso check: ' . curl_error($ch));
        }
        curl_close($ch);
        return [$status, (string)$raw];
    }

    /**
     * โหมดจำลอง (ฐาน _dev/_test เท่านั้น): สิทธิ์ตาม HOSxP และได้ทุกรหัสบริการที่นำเข้าไว้
     * ยกเว้นเลขบัตรลงท้าย 0 = สปสช. ไม่ตอบ (ทดสอบทางสำรอง)
     */
    private static function fake(string $cid): array
    {
        if (substr($cid, -1) === '0') {
            return self::fail('UNREACHABLE', 'จำลอง: สปสช. ไม่ตอบ');
        }
        $rows = Hosxp::findPatientsByCid($cid);
        $main = $rows ? strtoupper((string)$rows[0]['hipdata_code']) : '';
        $services = [];
        $classes = [];
        foreach (Db::all('SELECT service_id, class_id FROM checkup_nhso_service WHERE ignored = 0') as $r) {
            $services[$r['service_id']] = ['start' => null, 'end' => null];
            if ($r['class_id'] !== null && $r['class_id'] !== '') {
                $classes[strtoupper($r['class_id'])] = true;
            }
        }
        ksort($classes);
        return $main === '' ? self::fail('NO_RIGHT', 'จำลอง: ไม่พบสิทธิ์') : [
            'checked' => true, 'maininscl' => $main, 'maininscl_name' => null, 'subinscl' => null, 'subinscl_name' => null,
            'hmain' => null, 'hmain_name' => 'จำลอง (ฐานทดสอบ)', 'services' => $services, 'classes' => array_keys($classes),
        ];
    }
}
