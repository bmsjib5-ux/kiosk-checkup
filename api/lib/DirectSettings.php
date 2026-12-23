<?php
// ตั้งค่าฐาน HOSxP ตรง (hosxp_direct) จากหน้าจอ แท็บการเชื่อมต่อ (ผู้ใช้ขอ 21/12/2569)
//  - เก็บใน api/keys/hosxp_direct.json (โฟลเดอร์ keys ไม่อยู่ใน git และชุดติดตั้ง) ใช้แทนค่าใน config.php
//  - user/pass เข้ารหัส enc:v1 (AES-256-GCM แบบเดียวกับ HosxpDirect::secret) คีย์สร้างเองใน api/keys/hosxp_direct.key
//  - ทับเฉพาะช่องการเชื่อมต่อ write_test_databases แก้จากหน้าจอไม่ได้ ยังต้องแก้ใน config.php
//    (ต่อฐานที่ไม่อยู่ในรายชื่อ = อ่านอย่างเดียว)
//  - ไม่ส่งรหัสผ่านกลับเบราว์เซอร์ · บันทึกได้เมื่อทดสอบต่อสำเร็จเท่านั้น · จด log ผู้เปลี่ยน (ไม่จดรหัสผ่าน)

class DirectSettings
{
    /** ช่องที่ค่าจากหน้าจอทับ config.php */
    public const CONN_FIELDS = ['driver', 'host', 'port', 'name', 'user', 'pass', 'key_file'];

    /** ไฟล์ค่าตั้ง null = ตำแหน่งปกติ · ชุดทดสอบตั้งเป็นไฟล์ชั่วคราว */
    public static ?string $file = null;

    /** ไฟล์ค่าตั้ง ('' = ไม่ใช้ค่าจากหน้าจอ) */
    public static function path(): string
    {
        if (self::$file !== null) {
            return self::$file;
        }
        // ชุดทดสอบ (CHECKUP_DB_NAME) ชี้ฐานทดสอบเสมอ ห้ามอ่านค่าจากหน้าจอที่อาจชี้ฐานอื่น
        if (getenv('CHECKUP_DB_NAME')) {
            return '';
        }
        return dirname(__DIR__) . '/keys/hosxp_direct.json';
    }

    private static function keyPath(): string
    {
        return dirname(self::path()) . '/hosxp_direct.key';
    }

    /** ค่าที่ตั้งจากหน้าจอ (null = ไม่มี ใช้ config.php) */
    public static function override(): ?array
    {
        $p = self::path();
        if ($p === '' || !is_file($p)) {
            return null;
        }
        $j = json_decode((string)file_get_contents($p), true);
        if (!is_array($j) || ($j['host'] ?? '') === '' || ($j['name'] ?? '') === '') {
            return null;
        }
        $j['key_file'] = self::keyPath();
        return $j;
    }

    /** ตรวจค่าที่กรอก คืนค่าที่ใช้ต่อได้ (user/pass เป็นข้อความธรรมดา) */
    public static function clean(array $in): array
    {
        $s = function (string $k, int $max) use ($in) {
            return mb_substr(trim((string)($in[$k] ?? '')), 0, $max);
        };
        $c = ['driver' => (string)($in['driver'] ?? ''), 'host' => $s('host', 100), 'port' => trim((string)($in['port'] ?? '')),
              'name' => $s('name', 64), 'user' => $s('user', 100), 'pass' => (string)($in['pass'] ?? '')];
        $err = [];
        if (!in_array($c['driver'], ['mysql', 'pgsql'], true)) {
            $err['driver'] = 'เลือก MySQL หรือ PostgreSQL';
        }
        if (!preg_match('/^[A-Za-z0-9._\-:\[\]]+$/', $c['host'])) {
            $err['host'] = 'ใส่ชื่อเครื่องหรือ IP';
        }
        if ($c['port'] !== '' && (!ctype_digit($c['port']) || (int)$c['port'] < 1 || (int)$c['port'] > 65535)) {
            $err['port'] = 'พอร์ต 1-65535';
        }
        if (!preg_match('/^[A-Za-z0-9_\-$]+$/', $c['name'])) {
            $err['name'] = 'ชื่อฐานใช้ได้เฉพาะ A-Z 0-9 _ - $';
        }
        if ($c['user'] === '') {
            $err['user'] = 'ใส่ชื่อผู้ใช้ฐาน';
        }
        if (strlen($c['pass']) > 200) {
            $err['pass'] = 'รหัสผ่านยาวเกินไป';
        }
        if ($err) {
            throw new ApiError('VALIDATION', 'ข้อมูลการเชื่อมต่อไม่ถูกต้อง', 422, ['fields' => $err]);
        }
        $c['port'] = $c['port'] === '' ? null : (int)$c['port'];
        return $c;
    }

    /** ค่าที่จะลองต่อ: รหัสผ่านว่าง = ใช้รหัสของการเชื่อมต่อที่ใช้อยู่ */
    private static function candidate(array $in): array
    {
        $c = self::clean($in);
        if ($c['pass'] === '') {
            // รหัสเดิมใช้ได้เฉพาะเครื่องเดิม: กันกรอก host ของตัวเองแล้วให้ระบบส่งรหัสฐานจริงไปให้
            $cur = HosxpDirect::config();
            $curPort = (int)($cur['port'] ?: 0);
            if ($c['driver'] !== HosxpDirect::driver() || strcasecmp($c['host'], (string)$cur['host']) !== 0 || (int)($c['port'] ?? 0) !== $curPort) {
                throw new ApiError('VALIDATION', 'เปลี่ยนเครื่อง/พอร์ต/ชนิดฐาน ต้องใส่รหัสผ่านฐานใหม่', 422, ['fields' => ['pass' => 'ใส่รหัสผ่านฐาน']]);
            }
            $c['pass'] = HosxpDirect::secret((string)$cur['pass']);
        }
        $c['key_file'] = '';
        return $c;
    }

    /** ทดสอบต่อด้วยค่าที่กรอก (ยังไม่บันทึก ไม่กระทบการเชื่อมต่อที่ใช้อยู่) */
    public static function probe(array $in): array
    {
        $r = HosxpDirect::infoWith(self::candidate($in));
        unset($r['source']);
        return $r;
    }

    /** บันทึกค่าจากหน้าจอ ต้องต่อสำเร็จก่อน คืนสถานะการเชื่อมต่อใหม่ */
    public static function save(array $in, string $by): array
    {
        $p = self::path();
        if ($p === '') {
            throw new ApiError('DIRECT_SETTINGS_OFF', 'โหมดนี้ตั้งค่าฐานจากหน้าจอไม่ได้', 400);
        }
        $c = self::candidate($in);
        $test = HosxpDirect::infoWith($c);
        if (!$test['connected']) {
            throw new ApiError('DIRECT_TEST_FAILED', 'ต่อฐานด้วยค่านี้ไม่ได้ จึงยังไม่บันทึก: ' . ($test['error'] ?? ''), 422);
        }
        $old = HosxpDirect::config();
        $key = self::key();
        $data = ['driver' => $c['driver'], 'host' => $c['host'], 'port' => $c['port'], 'name' => $c['name'],
                 'user' => self::encrypt($c['user'], $key), 'pass' => self::encrypt($c['pass'], $key),
                 'updated_by' => $by, 'updated_at' => date('Y-m-d H:i:s')];
        self::writeFile($p, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        error_log(sprintf('[checkup] hosxp_direct set from screen by %s: %s %s/%s -> %s %s/%s (db %s)', $by,
            $old['driver'], $old['host'], $old['name'], $c['driver'], $c['host'], $c['name'], $test['database'] ?? '?'));
        HosxpDirect::reset();
        return HosxpDirect::info();
    }

    /** ลบค่าจากหน้าจอ กลับไปใช้ config.php · false = ไม่มีค่าให้ลบ */
    public static function clear(string $by): bool
    {
        $p = self::path();
        if ($p === '' || !is_file($p)) {
            return false;
        }
        unlink($p);
        error_log('[checkup] hosxp_direct screen settings cleared by ' . $by . ' (back to config.php)');
        HosxpDirect::reset();
        return true;
    }

    /** ค่าที่แสดงในฟอร์ม (ไม่มีรหัสผ่าน) */
    public static function form(): array
    {
        $c = HosxpDirect::config();
        try {
            $user = HosxpDirect::secret((string)$c['user']);
            $hasPass = HosxpDirect::secret((string)$c['pass']) !== '';
        } catch (ApiError $e) {
            [$user, $hasPass] = ['', false];
        }
        $o = $c['source'] === 'screen' ? self::override() : null;
        return ['source' => $c['source'], 'driver' => HosxpDirect::driver(), 'host' => (string)$c['host'],
                'port' => $c['port'] ? (string)$c['port'] : '', 'name' => (string)$c['name'], 'user' => $user, 'has_pass' => $hasPass,
                'write_test_databases' => array_values((array)$c['write_test_databases']),
                'updated_by' => $o['updated_by'] ?? null, 'updated_at' => $o['updated_at'] ?? null,
                'editable' => self::path() !== ''];
    }

    private static function key(): string
    {
        $kp = self::keyPath();
        if (is_file($kp)) {
            $k = base64_decode(trim((string)file_get_contents($kp)), true);
            if ($k !== false && strlen($k) === 32) {
                return $k;
            }
            throw new ApiError('DIRECT_CONFIG', 'ไฟล์คีย์ hosxp_direct.key เสีย ลบไฟล์นี้และ hosxp_direct.json แล้วตั้งค่าใหม่', 500);
        }
        $k = random_bytes(32);
        self::writeFile($kp, base64_encode($k));
        return $k;
    }

    /** enc:v1:<base64(iv12 + ciphertext + tag16)> ถอดด้วย HosxpDirect::secret */
    private static function encrypt(string $plain, string $key): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ct === false) {
            throw new ApiError('DIRECT_CONFIG', 'เข้ารหัสค่าการเชื่อมต่อไม่สำเร็จ', 500);
        }
        return 'enc:v1:' . base64_encode($iv . $ct . $tag);
    }

    private static function writeFile(string $path, string $data): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            throw new ApiError('DIRECT_CONFIG', 'สร้างโฟลเดอร์ ' . basename($dir) . ' ไม่ได้', 500);
        }
        $tmp = $path . '.tmp';
        if (file_put_contents($tmp, $data, LOCK_EX) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new ApiError('DIRECT_CONFIG', 'บันทึกไฟล์ ' . basename($path) . ' ไม่ได้', 500);
        }
        @chmod($path, 0600);
    }
}
