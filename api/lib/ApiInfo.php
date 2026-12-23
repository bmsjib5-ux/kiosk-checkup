<?php
/**
 * ข้อมูลสำหรับเชื่อมตู้ (แท็บการเชื่อมต่อ): IP ปัจจุบันของเครื่องเซิร์ฟเวอร์ เส้น REST API v1 และเครื่องที่อนุญาต
 * เส้น API อ่านจาก openapi-v1.json (ที่เดียวกับเอกสาร) · ห้ามส่ง key หรือ hash ของ key
 */
class ApiInfo
{
    /** การ์ดเสมือน/VPN: ตู้ในวงเดียวกันมักต่อไม่ได้ จึงไว้ท้ายรายการ */
    private const VIRTUAL = '/virtual|hyper-v|vmware|virtualbox|vpn|\btap\b|\btun\b|tailscale|wireguard|zerotier|docker|bluetooth|\bwsl\b/i';

    public static function info(): array
    {
        $doc = self::doc();
        return [
            'version' => (string)($doc['info']['version'] ?? ''),
            'addresses' => self::addresses(self::interfaces()),
            'lan_open' => self::lanOpen(PHP_SAPI, (string)($_SERVER['SERVER_NAME'] ?? '')),
            'endpoints' => self::endpoints(),
            'clients' => RestApi::clientsPublic(),
            'kiosk_allow_ips' => array_values(array_map('strval', (array)(App::config()['kiosk_allow_ips'] ?? []))),
        ];
    }

    /** IPv4 ของการ์ดเครือข่ายที่ใช้งานอยู่ [['ip', 'name', 'virtual'], ...] การ์ดจริงขึ้นก่อน */
    public static function addresses(array $interfaces): array
    {
        $real = $virtual = [];
        foreach ($interfaces as $key => $i) {
            if (empty($i['up'])) {
                continue;
            }
            $name = trim((string)($i['description'] ?? '')) ?: (string)$key;
            foreach ((array)($i['unicast'] ?? []) as $u) {
                $ip = (string)($u['address'] ?? '');
                if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || preg_match('/^(127\.|169\.254\.|0\.)/', $ip)) {
                    continue;
                }
                $v = (bool)preg_match(self::VIRTUAL, $name);
                $row = ['ip' => $ip, 'name' => $name, 'virtual' => $v];
                if ($v) {
                    $virtual[$ip] = $row;
                } else {
                    $real[$ip] = $row;
                }
            }
        }
        return array_values($real + $virtual);
    }

    /** เครื่องอื่นในเครือข่ายต่อเข้ามาได้ไหม · null = ไม่รู้ (Apache ฯลฯ) · ไม่ได้ตรวจ Firewall */
    public static function lanOpen(string $sapi, string $bound): ?bool
    {
        if ($sapi !== 'cli-server' || $bound === '') {
            return null;
        }
        $h = strtolower(trim($bound, '[]'));
        return !($h === 'localhost' || $h === '::1' || strpos($h, '127.') === 0);
    }

    /** [['method', 'path' => '/v1/...', 'summary', 'key' => ต้องส่ง X-API-Key ไหม], ...] */
    public static function endpoints(): array
    {
        $out = [];
        foreach ((array)(self::doc()['paths'] ?? []) as $path => $ops) {
            foreach ((array)$ops as $method => $op) {
                if (!in_array($method, ['get', 'post', 'put', 'delete'], true)) {
                    continue;
                }
                $out[] = [
                    'method' => strtoupper($method), 'path' => '/v1' . $path, 'summary' => (string)($op['summary'] ?? ''),
                    'key' => !(isset($op['security']) && $op['security'] === []),
                ];
            }
        }
        return $out;
    }

    private static function interfaces(): array
    {
        $list = function_exists('net_get_interfaces') ? @net_get_interfaces() : false;
        if (is_array($list) && $list) {
            return $list;
        }
        return array_map(function ($ip) { return ['description' => '', 'up' => true, 'unicast' => [['address' => $ip]]]; }, @gethostbynamel((string)gethostname()) ?: []);
    }

    private static function doc(): array
    {
        $d = json_decode((string)@file_get_contents(dirname(__DIR__) . '/openapi-v1.json'), true);
        return is_array($d) ? $d : [];
    }
}
