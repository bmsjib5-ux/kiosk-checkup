<?php
// ค่าการเชื่อมต่อฐานของระบบตู้ ('db' = ตาราง checkup_) ตั้งจากหน้าตั้งค่าครั้งแรก (ผู้ใช้ขอ 22/12/2569)
//  - เก็บใน api/keys/checkup_db.json ใช้แทนช่องการเชื่อมต่อของ 'db' ใน config.php (ลบไฟล์ = กลับไปใช้ config.php)
//  - user/pass เข้ารหัส enc:v1 (AES-256-GCM แบบ DirectSettings) คีย์สร้างเองใน api/keys/checkup_db.key
//  - บันทึกได้เมื่อต่อสำเร็จเท่านั้น · ไม่ส่งรหัสผ่านกลับเบราว์เซอร์ · ชุดทดสอบ (CHECKUP_DB_NAME) ไม่อ่านไฟล์นี้
//  - ใครบันทึกได้: (1) Setup::guard (เครื่องเซิร์ฟเวอร์ + ยังตั้งค่าครั้งแรกไม่เสร็จ)
//    (2) เจ้าหน้าที่ที่ล็อกอินอยู่ จากแท็บการเชื่อมต่อ (ผู้ใช้ขอ 23/12/2569) ต้องใส่รหัสผ่านซ้ำ แล้วต้องล็อกอินใหม่กับฐานใหม่

class DbSettings
{
    public const FIELDS = ['driver', 'host', 'port', 'name', 'user', 'pass'];

    /** โฟลเดอร์เก็บไฟล์ null = api/keys · ชุดทดสอบตั้งเป็นโฟลเดอร์ชั่วคราว */
    public static ?string $dir = null;

    /** '' = ไม่ใช้ไฟล์ (ชุดทดสอบที่ชี้ฐานทดสอบด้วย CHECKUP_DB_NAME) */
    public static function dir(): string
    {
        if (self::$dir !== null) {
            return self::$dir;
        }
        return getenv('CHECKUP_DB_NAME') ? '' : dirname(__DIR__) . '/keys';
    }

    public static function path(): string
    {
        return self::dir() === '' ? '' : self::dir() . '/checkup_db.json';
    }

    private static function keyPath(): string
    {
        return self::dir() . '/checkup_db.key';
    }

    /** ทับค่า 'db' ของ config.php ด้วยค่าจากหน้าจอ (ถ้ามี) เรียกจาก App::config ห้ามเรียก App::config ในนี้ */
    public static function apply(array $db): array
    {
        $p = self::path();
        if ($p === '' || !is_file($p)) {
            return $db;
        }
        $j = json_decode((string)file_get_contents($p), true);
        if (!is_array($j) || ($j['host'] ?? '') === '' || ($j['name'] ?? '') === '') {
            return $db;
        }
        $key = self::readKey();
        foreach (self::FIELDS as $k) {
            if (array_key_exists($k, $j)) {
                $db[$k] = in_array($k, ['user', 'pass'], true) ? self::decrypt((string)$j[$k], $key) : $j[$k];
            }
        }
        if (empty($db['port'])) {
            $db['port'] = ($db['driver'] ?? 'mysql') === 'pgsql' ? 5432 : 3306;
        }
        $db['source'] = 'screen';
        $db['updated_by'] = $j['updated_by'] ?? null;
        $db['updated_at'] = $j['updated_at'] ?? null;
        return $db;
    }

    /** ค่าที่แสดงในฟอร์ม (ไม่มีรหัสผ่าน) */
    public static function form(): array
    {
        $c = App::config()['db'];
        return ['source' => ($c['source'] ?? '') === 'screen' ? 'screen' : 'config', 'driver' => ($c['driver'] ?? 'mysql') === 'pgsql' ? 'pgsql' : 'mysql',
                'host' => (string)($c['host'] ?? ''), 'port' => empty($c['port']) ? '' : (string)$c['port'], 'name' => (string)($c['name'] ?? ''),
                'user' => (string)($c['user'] ?? ''), 'has_pass' => (string)($c['pass'] ?? '') !== '', 'editable' => self::path() !== '',
                'updated_by' => $c['updated_by'] ?? null, 'updated_at' => $c['updated_at'] ?? null];
    }

    /** ค่าที่จะลองต่อ: ตรวจรูปแบบ เติมพอร์ต และรหัสผ่านเดิมเมื่อเว้นว่าง (เฉพาะเครื่องเดิม) */
    private static function candidate(array $in): array
    {
        if (self::path() === '') {
            throw new ApiError('DB_SETTINGS_OFF', 'โหมดนี้ตั้งค่าฐานจากหน้าจอไม่ได้', 400);
        }
        $c = DirectSettings::clean($in);
        $cur = App::config()['db'];
        if ($c['pass'] === '') {
            // รหัสเดิมใช้ได้เฉพาะเครื่องเดิม: กันเปลี่ยน host ไปเครื่องอื่นแล้วระบบส่งรหัสฐานเดิมไปให้
            $curPort = (int)($cur['port'] ?? 0);
            $port = $c['port'] ?? ($c['driver'] === 'pgsql' ? 5432 : 3306);
            if ($c['driver'] !== (($cur['driver'] ?? 'mysql') === 'pgsql' ? 'pgsql' : 'mysql') || strcasecmp($c['host'], (string)($cur['host'] ?? '')) !== 0 || $port !== $curPort) {
                throw new ApiError('VALIDATION', 'เปลี่ยนเครื่อง/พอร์ต/ชนิดฐาน ต้องใส่รหัสผ่านฐานใหม่', 422, ['fields' => ['pass' => 'ใส่รหัสผ่านฐาน']]);
            }
            $c['pass'] = (string)($cur['pass'] ?? '');
        }
        if ($c['port'] === null) {
            $c['port'] = $c['driver'] === 'pgsql' ? 5432 : 3306;
        }
        return $c;
    }

    /** READY = มีตารางและบัญชีเจ้าหน้าที่ · NO_TABLES / NO_STAFF = ต้องตั้งค่าครั้งแรกที่เครื่องเซิร์ฟเวอร์ก่อนใช้ · ต่อไม่ได้ = throw */
    private static function state(array $c): string
    {
        try {
            $pdo = Db::connect($c);
        } catch (PDOException $e) {
            $err = Db::connectError($e, $c);
            throw new ApiError($err->errCode, 'ต่อฐานด้วยค่านี้ไม่ได้ จึงยังไม่บันทึก: ' . str_replace(' (แก้ค่า db ใน api\\config.php แล้วลองใหม่)', '', $err->getMessage()), 422);
        }
        try {
            return (int)$pdo->query('SELECT COUNT(*) FROM checkup_staff WHERE active = 1')->fetchColumn() > 0 ? 'READY' : 'NO_STAFF';
        } catch (PDOException $e) {
            if (Db::explain($e)) {
                return 'NO_TABLES';
            }
            throw new ApiError('DB_READ', 'ต่อฐานได้ แต่อ่านตาราง checkup_staff ไม่ได้ ตรวจสิทธิ์ของผู้ใช้ฐาน จึงยังไม่บันทึก', 422);
        }
    }

    /** ทดสอบต่อด้วยค่าที่กรอก (ยังไม่บันทึก) ค่ากรอกผิดรูปแบบ = VALIDATION */
    public static function probe(array $in): array
    {
        $c = self::candidate($in);
        try {
            return ['connected' => true, 'name' => $c['name'], 'state' => self::state($c), 'error' => null];
        } catch (ApiError $e) {
            return ['connected' => false, 'name' => $c['name'], 'state' => null, 'error' => str_replace('ต่อฐานด้วยค่านี้ไม่ได้ จึงยังไม่บันทึก: ', '', $e->getMessage())];
        }
    }

    /** ฐานที่ยังไม่มีตาราง/บัญชี: เปลี่ยนไปแล้วล็อกอินไม่ได้จนกว่าจะตั้งค่าครั้งแรกที่เครื่องเซิร์ฟเวอร์ ต้องยืนยันก่อน */
    private static function requireReady(string $state, bool $allowEmpty): void
    {
        if ($state !== 'READY' && !$allowEmpty) {
            throw new ApiError('DB_NOT_READY', 'ฐานนี้ยังไม่มี' . ($state === 'NO_TABLES' ? 'ตารางของระบบ' : 'บัญชีเจ้าหน้าที่') . ' ถ้าจะใช้ฐานนี้ให้ติ๊กยืนยันก่อน', 409);
        }
    }

    /** เจ้าหน้าที่เปลี่ยนฐานจากแท็บการเชื่อมต่อ (ผู้เรียกตรวจรหัสผ่านแล้ว และต้องออกจากระบบให้หลังบันทึก) */
    public static function change(array $in, string $by): string
    {
        $state = self::state(self::candidate($in));
        self::requireReady($state, !empty($in['allow_empty']));
        self::save($in, $by);
        return $state;
    }

    /** ลบค่าจากหน้าจอ กลับไปใช้ config.php (ต้องต่อฐานใน config.php ได้ก่อน) · null = ไม่มีค่าให้ลบ */
    public static function clear(string $by, bool $allowEmpty = false, ?array $config = null): ?string
    {
        $p = self::path();
        if ($p === '' || !is_file($p)) {
            return null;
        }
        $c = $config ?? (App::readConfig(dirname(__DIR__) . '/config.php')['db'] ?? []);
        $state = self::state($c);
        self::requireReady($state, $allowEmpty);
        unlink($p);
        error_log('[checkup] db screen settings cleared by ' . $by . ' (back to config.php)');
        App::reset();
        Db::reset();
        return $state;
    }

    /** ทดสอบต่อแล้วบันทึก (ต่อไม่ได้ = ไม่บันทึก บอกสาเหตุแบบ Db::connectError) */
    public static function save(array $in, string $by): void
    {
        $c = self::candidate($in);
        self::state($c);
        $p = self::path();
        $cur = App::config()['db'];
        $key = self::key();
        $data = ['driver' => $c['driver'], 'host' => $c['host'], 'port' => $c['port'], 'name' => $c['name'],
                 'user' => self::encrypt($c['user'], $key), 'pass' => self::encrypt($c['pass'], $key),
                 'updated_by' => $by, 'updated_at' => date('Y-m-d H:i:s')];
        self::writeFile($p, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        error_log(sprintf('[checkup] db set from screen by %s: %s %s/%s -> %s %s/%s', $by,
            $cur['driver'] ?? 'mysql', $cur['host'] ?? '', $cur['name'] ?? '', $c['driver'], $c['host'], $c['name']));
        App::reset();
        Db::reset();
    }

    private static function readKey(): string
    {
        $kp = self::keyPath();
        $k = is_file($kp) ? base64_decode(trim((string)file_get_contents($kp)), true) : false;
        if ($k === false || strlen($k) !== 32) {
            throw new ApiError('DB_SETTINGS', 'อ่านไฟล์คีย์ api\\keys\\checkup_db.key ไม่ได้ ลบ checkup_db.json แล้วตั้งค่าฐานใหม่ที่หน้าตั้งค่าครั้งแรก', 503);
        }
        return $k;
    }

    private static function key(): string
    {
        if (is_file(self::keyPath())) {
            return self::readKey();
        }
        $k = random_bytes(32);
        self::writeFile(self::keyPath(), base64_encode($k));
        return $k;
    }

    private static function encrypt(string $plain, string $key): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ct === false) {
            throw new ApiError('DB_SETTINGS', 'เข้ารหัสค่าการเชื่อมต่อไม่สำเร็จ', 500);
        }
        return 'enc:v1:' . base64_encode($iv . $ct . $tag);
    }

    private static function decrypt(string $v, string $key): string
    {
        if (strncmp($v, 'enc:v1:', 7) !== 0) {
            return $v;
        }
        $blob = base64_decode(substr($v, 7), true);
        $out = ($blob !== false && strlen($blob) >= 28)
            ? openssl_decrypt(substr($blob, 12, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, -16))
            : false;
        if ($out === false) {
            throw new ApiError('DB_SETTINGS', 'ถอดรหัสค่าฐานใน api\\keys\\checkup_db.json ไม่สำเร็จ ลบไฟล์นี้แล้วตั้งค่าฐานใหม่', 503);
        }
        return $out;
    }

    private static function writeFile(string $path, string $data): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            throw new ApiError('DB_SETTINGS', 'สร้างโฟลเดอร์ ' . basename($dir) . ' ไม่ได้', 500);
        }
        $tmp = $path . '.tmp';
        if (file_put_contents($tmp, $data, LOCK_EX) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new ApiError('DB_SETTINGS', 'บันทึกไฟล์ ' . basename($path) . ' ไม่ได้', 500);
        }
    }
}
