<?php
// ค่าตั้ง วันที่ และรูปแบบคำตอบ JSON ของ API

class ApiError extends Exception
{
    public string $errCode;
    public int $status;
    public array $extra;

    public function __construct(string $code, string $message, int $status = 400, array $extra = [])
    {
        parent::__construct($message);
        $this->errCode = $code;
        $this->status = $status;
        $this->extra = $extra;
    }
}

class App
{
    private static ?array $config = null;

    /** migration ฉบับ MySQL ตามลำดับ (ฉบับ PostgreSQL รวมอยู่ใน database/pg/001_checkup_pg.sql) */
    public const MYSQL_MIGRATIONS = ['001_checkup_tables.sql', '003_checkup_support.sql', '005_package_link.sql',
        '006_package_rule.sql', '007_rule_fields.sql', '008_api_log.sql', '009_nhso_service_map.sql', '010_nhso_class.sql', '011_api_log_json.sql',
        '012_hosxp_visit_write.sql', '013_previsit_confirm.sql', '014_visit_open.sql', '015_visit_write_direct.sql', '016_hosxp_slot.sql', '017_nhso_service_group.sql',
        '018_visit_charge.sql', '019_nhso_class_seed.sql'];

    /** ชื่อฐานทดสอบของ CheckUP ที่สคริปต์สร้าง/ลบฐานยอมให้ใช้ (กันพลาดไปลบ hosxp4_test หรือฐาน HOSxP จริง) */
    public static function isCheckupTestDbName(string $name): bool
    {
        return (bool)preg_match('/^checkup(_[a-z0-9]+)*_(dev|test)$/', $name);
    }

    /** อ่านค่าตั้งใหม่ครั้งถัดไป (หลังบันทึกค่าฐานจากหน้าตั้งค่าครั้งแรก) */
    public static function reset(): void
    {
        self::$config = null;
    }

    public static function config(): array
    {
        if (self::$config === null) {
            $cfg = self::readConfig(__DIR__ . '/../config.php');
            // ค่าฐานที่ตั้งจากหน้าตั้งค่าครั้งแรก (api/keys/checkup_db.json) ทับ 'db' · ชุดทดสอบไม่อ่าน
            $cfg['db'] = DbSettings::apply($cfg['db'] ?? []);
            // ให้ชุดทดสอบเปลี่ยนฐานได้ (CHECKUP_DB_NAME=checkup_test)
            // ทดสอบกับ PostgreSQL: CHECKUP_DB_DRIVER=pgsql + CHECKUP_DB_HOST / _PORT / _USER (รหัสผ่านจาก PGPASSWORD หรือ pgpass)
            $driver = getenv('CHECKUP_DB_DRIVER');
            if ($driver) {
                $cfg['db']['driver'] = $driver === 'pgsql' ? 'pgsql' : 'mysql';
                foreach (['host', 'port', 'user', 'pass'] as $k) {
                    $v = getenv('CHECKUP_DB_' . strtoupper($k));
                    if ($v !== false) {
                        $cfg['db'][$k] = $v;
                    } elseif ($cfg['db']['driver'] === 'pgsql') {
                        $cfg['db'][$k] = ['host' => '127.0.0.1', 'port' => 5432, 'user' => 'postgres', 'pass' => null][$k];
                    }
                }
            }
            $override = getenv('CHECKUP_DB_NAME');
            // ชุดทดสอบที่ชี้ไฟล์ค่าฐานเอง (DbSettings::$dir) = ใช้ค่าในไฟล์นั้น
            if ($override && ($cfg['db']['source'] ?? '') !== 'screen') {
                $cfg['db']['name'] = $override;
                // ชุดทดสอบ: ฐาน HOSxP ตรงชี้ฐานทดสอบเดียวกัน ไม่แตะฐาน HOSxP ที่ตั้งไว้ใน config
                $cfg['hosxp_direct'] = array_merge($cfg['db'], ['driver' => $cfg['db']['driver'] ?? 'mysql', 'write_test_databases' => [$override]]);
            }
            date_default_timezone_set($cfg['timezone'] ?? 'Asia/Bangkok');
            self::$config = $cfg;
        }
        return self::$config;
    }

    /** อ่านไฟล์ค่าตั้ง ไม่มีไฟล์ = หยุด (ไม่ถอยไปใช้ config.example.php ที่เป็นค่าสาธิต) */
    public static function readConfig(string $file): array
    {
        if (!is_file($file)) {
            throw new ApiError('CONFIG', 'ระบบยังไม่ได้ตั้งค่า (ไม่พบไฟล์ api/config.php) กรุณาติดต่อเจ้าหน้าที่', 500);
        }
        $cfg = require $file;
        if (!is_array($cfg)) {
            throw new ApiError('CONFIG', 'ไฟล์ api/config.php ไม่ถูกต้อง', 500);
        }
        return $cfg;
    }

    /** โหมดสาธิต (แผงผู้ป่วยตัวอย่างพร้อมเลขบัตร) ใช้ได้เฉพาะฐานทดสอบ _dev/_test เท่านั้น */
    public static function demoAllowed(?array $cfg = null): bool
    {
        $cfg = $cfg ?? self::config();
        return !empty($cfg['demo_mode']) && (bool)preg_match('/_(dev|test)$/', (string)($cfg['db']['name'] ?? ''));
    }

    /** วันนี้ (Y-m-d) ใช้ demo_today ถ้าตั้งไว้ */
    public static function today(): string
    {
        $cfg = self::config();
        return $cfg['demo_today'] ?: date('Y-m-d');
    }

    /** ค่าข้อความจาก body (ไม่มี = $default) ส่ง array/object มา = BAD_REQUEST แทน PHP warning */
    public static function str(array $in, string $key, string $default = ''): string
    {
        if (!array_key_exists($key, $in) || $in[$key] === null) {
            return $default;
        }
        if (!is_scalar($in[$key])) {
            throw new ApiError('BAD_REQUEST', 'ข้อมูลที่ส่งมาไม่ถูกต้อง (' . $key . ')', 400, ['field' => $key]);
        }
        return (string)$in[$key];
    }

    public static function setting(string $key): string
    {
        Db::$queries++;
        $st = Db::pdo()->prepare('SELECT v FROM checkup_setting WHERE k = ?');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $v === false ? '' : (string)$v;
    }

    public static function json($data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function error(string $code, string $message, int $status, array $extra = []): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => false, 'error' => array_merge(['code' => $code, 'message' => $message], $extra)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** อ่าน body JSON ของคำขอ */
    public static function body(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === '' || $raw === false) {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new ApiError('BAD_REQUEST', 'ข้อมูลที่ส่งมาไม่ถูกต้อง', 400);
        }
        return $data;
    }

    /** $ip อยู่ในรายการไหม: IP ตรงตัว หรือช่วง CIDR เช่น '10.91.114.0/24' (IPv4/IPv6) · ช่วงเขียนผิด = ไม่ผ่าน */
    public static function ipAllowed(string $ip, array $list): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach ($list as $entry) {
            $entry = trim((string)$entry);
            if (strpos($entry, '/') === false) {
                if ($entry !== '' && @inet_pton($entry) === $bin) {
                    return true;
                }
                continue;
            }
            [$net, $bits] = explode('/', $entry, 2);
            $netBin = @inet_pton($net);
            if ($netBin === false || strlen($netBin) !== strlen($bin) || !ctype_digit($bits) || (int)$bits > strlen($bin) * 8) {
                continue;
            }
            $bits = (int)$bits;
            $bytes = intdiv($bits, 8);
            if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($bin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }

    public static function isDate($s): bool
    {
        if (!is_string($s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $s));
        return checkdate($m, $d, $y);
    }
}
