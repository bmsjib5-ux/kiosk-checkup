<?php
// ต่อฐาน HOSxP ตรง (config hosxp_direct): แก้ Package · ส่ง/ยกเลิก/ยืนยันนัด
//
// กันพลาด:
//  - เขียนได้เฉพาะฐานที่อยู่ใน hosxp_direct.write_test_databases และตรวจชื่อฐานจริง (DATABASE()/current_database())
//    ทุกครั้งก่อนเขียน ไม่เชื่อชื่อใน config อย่างเดียว
//  - ทุกนัดที่เขียนจดเลขทุกแถวไว้ใน checkup_hosxp_visit_write (ฝั่งระบบตู้) ลบคืนด้วยเลขที่จดไว้เท่านั้น
//  - เลข oapp_id ขอจาก get_serialnumber('oapp_id') แบบเดียวกับ HOSxP (ไม่มีฟังก์ชันนี้จึงใช้ MAX+1 และแจ้งเตือน)
//  - ตู้ยังไม่เรียกไฟล์นี้ (Hosxp::writeAppointment ยังปิดตาม oapp_write_enabled)
//  - แก้ Package (ckup_prog / ckup_prog_detail) ได้เฉพาะฐานทดสอบเช่นกัน ทุกการแก้จดแถวก่อน/หลังไว้ใน checkup_hosxp_pkg_write

class HosxpDirect
{
    private static ?PDO $pdo = null;
    private static array $colCache = [];

    /** สถานะนัดใหม่ในตาราง oapp_status ของ HOSxP (1 = รอให้ถึงวันนัด) */
    private const STATUS_NEW = 1;

    /** ค่าที่กำลังลองต่อ (DirectSettings::probe) ใช้แทนค่าที่บันทึกไว้ชั่วคราว */
    private static ?array $candidate = null;

    /**
     * ค่าการเชื่อมต่อ: config.php แล้วทับด้วยค่าที่ตั้งจากหน้าจอ (api/keys/hosxp_direct.json) ถ้ามี
     * ทับเฉพาะช่องการเชื่อมต่อ write_test_databases มาจาก config.php เท่านั้น (หน้าจอแก้ไม่ได้)
     */
    public static function config(): array
    {
        $c = array_merge([
            'driver' => 'mysql', 'host' => '', 'port' => null, 'name' => '', 'user' => '', 'pass' => '',
            'write_test_databases' => [], 'key_file' => '',
        ], App::config()['hosxp_direct'] ?? []);
        $o = self::$candidate ?? DirectSettings::override();
        $c['source'] = $o ? 'screen' : 'config';
        if ($o) {
            foreach (DirectSettings::CONN_FIELDS as $k) {
                $c[$k] = $o[$k] ?? null;
            }
        }
        return $c;
    }

    // ---------- โหมด hosxp_read = 'bms': อ่านผ่าน BMS Session เขียนทางฐานตรง ----------

    /** false = ไม่ได้อยู่ในโหมดนี้ · null = อยู่ในโหมดนี้แต่ยังไม่ได้เชื่อมต่อ session · array = การเชื่อมต่อของเจ้าหน้าที่ */
    private static $session = false;
    /** คำสั่งอ่าน (one/all/select) ของคำขอนี้ไปที่ BMS Session */
    private static bool $readSession = false;
    /** โครงสร้างตาราง/ชื่อฐานที่ถามผ่าน session แล้วในคำขอนี้ */
    private static array $sessionCols = [];
    private static ?string $sessionDb = null;
    private const SESSION_TABLES = ['opd_queue_slot', 'opd_queue_slot_type', 'opd_queue_schedule', 'opd_qs_slot', 'opd_qs_limit_type',
        'opd_qs_limit', 'opd_qs_clinic_doctor_prefix', 'kskdepartment', 'clinic', 'doctor'];
    /** ผลเทียบฐานของคำขอนี้ [ตรงกันไหม, ฐานของ session, ฐานตรง] */
    private static ?array $match = null;

    /** @param array|null|false $conn */
    public static function useSession($conn): void
    {
        self::$session = $conn;
        self::$readSession = false;
        self::$match = null;
        self::$sessionCols = [];
        self::$sessionDb = null;
    }

    private const MEMO_SECONDS = 600;

    /** ตัวระบุ session + ฐานตรง + รายชื่อฐานที่เขียนได้ เปลี่ยนอย่างใดอย่างหนึ่ง = ไม่ใช้ของที่จำไว้ */
    private static function memoKey(): string
    {
        $c = self::config();
        return hash('sha256', json_encode([self::$session['url'] ?? '', self::$session['token'] ?? '', $c['driver'] ?? '', $c['host'] ?? '', $c['port'] ?? '',
            $c['name'] ?? '', $c['write_test_databases'] ?? []]));
    }

    /**
     * จำผลเทียบฐานและโครงสร้างตารางไว้ใน PHP session ของเจ้าหน้าที่ 10 นาที ให้หน้าที่อ่านอย่างเดียวไม่ต้องถามซ้ำทุกครั้งที่เปิด
     * ใช้เฉพาะเส้น GET · เส้นที่เขียน (hosxpWriter) ห้ามเรียก: ต้องเทียบฐานจริงทุกครั้งก่อนบันทึก
     */
    public static function recall(array $store): void
    {
        $m = $store['hosxp_memo'] ?? null;
        if (is_array(self::$session) && is_array($m) && $m['until'] > time() && hash_equals($m['key'], self::memoKey())) {
            [self::$match, self::$sessionCols, self::$sessionDb] = [$m['match'], $m['cols'], $m['db']];
        }
    }

    /** เก็บผลของคำขอนี้ให้ recall() ครั้งถัดไป (เก็บเฉพาะเมื่อเทียบแล้วเป็นฐานเดียวกัน) */
    public static function remember(array &$store): void
    {
        if (!is_array(self::$session) || !(self::$match[0] ?? false)) {
            return;
        }
        $key = self::memoKey();
        $old = $store['hosxp_memo'] ?? null;
        $same = is_array($old) && $old['key'] === $key && $old['until'] > time();
        $store['hosxp_memo'] = ['key' => $key, 'until' => $same ? $old['until'] : time() + self::MEMO_SECONDS, 'match' => self::$match,
            'cols' => self::$sessionCols + ($same ? $old['cols'] : []), 'db' => self::$sessionDb ?? ($same ? $old['db'] : null)];
    }

    /** ถามโครงสร้างตาราง ชื่อฐาน และเทียบฐานพร้อมกันก่อนอ่านส่วนอื่นของแท็บ Slot (คำขอเดียวกันใช้ผลซ้ำ) */
    public static function warmSession(): void
    {
        if (self::$readSession) {
            BmsSession::parallel([
                function () { return self::sessionColumns('clinic'); },
                function () { return self::currentDatabase(); },
                function () { return self::matchSession(); },
            ]);
        }
    }

    /** คอลัมน์ของตารางตามที่ session เห็น ([] = ไม่มีตาราง) ถามตารางที่ใช้บ่อยในคำสั่งเดียว */
    private static function sessionColumns(string $table): array
    {
        if (!isset(self::$sessionCols[$table])) {
            $names = array_values(array_unique(array_merge(self::$sessionCols ? [] : self::SESSION_TABLES, [$table])));
            $in = implode(',', array_fill(0, count($names), '?'));
            $sql = 'SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_name IN (' . $in . ') AND '
                . (self::driver() === 'pgsql' ? "table_schema NOT IN ('pg_catalog','information_schema')" : 'table_schema = DATABASE()');
            $cols = array_fill_keys($names, []);
            foreach (self::all($sql, $names) as $r) {
                $cols[strtolower((string)$r['t'])][] = strtolower((string)$r['c']);
            }
            self::$sessionCols = $cols + self::$sessionCols;
        }
        return self::$sessionCols[$table];
    }

    /** หน้าที่อ่านอย่างเดียว (ตาราง Slot): อ่านผ่าน session แทนฐานตรง · นอกโหมดนี้ไม่มีผล */
    public static function readViaSession(): void
    {
        if (self::$session === null) {
            throw Hosxp::needSessionError();
        }
        self::$readSession = is_array(self::$session);
    }

    /** ตัวระบุเครื่องและฐาน: ชื่อฐานอย่างเดียวไม่พอ เพราะหลาย รพ. และฐานสำเนาใช้ชื่อเดียวกัน */
    private static function identitySql(string $driver): string
    {
        return $driver === 'pgsql'
            ? 'SELECT current_database() AS d, CAST(EXTRACT(EPOCH FROM pg_postmaster_start_time()) AS BIGINT) AS i'
            : "SELECT DATABASE() AS d, CONCAT(@@hostname, ':', @@port) AS i";
    }

    /** ฐานที่ session อ่านอยู่คือฐานเดียวกับฐานตรงไหม (ถามทั้งสองทางจริง ไม่เชื่อชื่อใน config/PasteJSON) */
    private static function matchSession(): array
    {
        if (self::$match !== null) {
            return self::$match;
        }
        if (!is_array(self::$session)) {
            return self::$match = [false, '', ''];
        }
        $viaSession = function (string $sql) { return BmsSession::query(self::$session, $sql)[0] ?? []; };
        try {
            $driver = self::driver();
            $mine = self::configured() ? self::directOne(self::identitySql($driver)) : [];
            $theirs = [];
            $strong = false;
            try {
                $theirs = $viaSession(self::identitySql($driver));
                $strong = trim((string)($theirs['i'] ?? '')) !== '';
            } catch (ApiError $e) {
                if ($e->errCode !== 'HOSXP_QUERY') {
                    throw $e;
                }
            }
            if (!$strong) { // /api/sql ไม่ให้ถามตัวระบุเครื่อง หรือเป็นฐานคนละชนิด
                $theirs = ['d' => self::sessionDatabase()];
            }
            $same = !empty($mine['d']) && trim((string)$mine['d']) === trim((string)($theirs['d'] ?? ''));
            if ($same && $strong) {
                $same = trim((string)$mine['i']) === trim((string)$theirs['i']);
            } elseif ($same) { // เทียบเนื้อหาของตารางที่จะเขียนแทน
                $same = self::sameContent() !== false;
            }
            return self::$match = [$same, trim((string)($theirs['d'] ?? '')), trim((string)($mine['d'] ?? ''))];
        } catch (PDOException $e) {
            error_log('[checkup] match session ' . $e->getMessage());
            return self::$match = [false, trim((string)(self::$session['db_name'] ?? '')), ''];
        } catch (ApiError $e) {
            if (strncmp($e->errCode, 'DIRECT_', 7) === 0) { // ฐานตรงต่อไม่ได้ = อ่านได้ เขียนไม่ได้
                return self::$match = [false, trim((string)(self::$session['db_name'] ?? '')), ''];
            }
            throw $e;
        }
    }

    /** จำนวนแถว/เลขสุดท้ายของ Package และตารางคิวตรงกันทั้งสองทางไหม (null = ตรงกันแต่ว่างทั้งคู่ บอกไม่ได้ว่าฐานเดียวกัน) */
    private static function sameContent(): ?bool
    {
        $rows = 0;
        foreach ([['ckup_prog_detail', 'ckup_prog_detail_id'], ['opd_queue_schedule', 'opd_queue_schedule_id']] as [$t, $pk]) {
            $sql = "SELECT COUNT(*) AS n, MAX($pk) AS m FROM $t";
            [$a, $b] = [self::directOne($sql), BmsSession::query(self::$session, $sql)[0] ?? []];
            if ((int)$a['n'] !== (int)($b['n'] ?? -1) || (int)$a['m'] !== (int)($b['m'] ?? -1)) {
                return false;
            }
            $rows += (int)$a['n'];
        }
        return $rows > 0 ? true : null;
    }

    /**
     * BMS Session นี้เป็นคนละฐานกับ HOSxP ของเครื่องนี้ไหม คืนเหตุผล (null = บันทึกค่าตั้งได้) ใช้ได้ทุกโหมดของ hosxp_read
     * ค่าตั้งในตาราง checkup_ อ้างรหัสของ HOSxP เครื่องนี้ จึงยอมฐานสำเนาที่ชื่อและข้อมูลตรงกัน (เช่น session อ่านจาก replica)
     * ยังไม่ได้ตั้งฐานตรง = ไม่มีฐานให้เทียบ ไม่กัน
     */
    public static function foreignSession(?array $conn): ?string
    {
        if (!$conn || !self::configured()) {
            return null;
        }
        [$oldSession, $oldMatch] = [self::$session, self::$match];
        if (!is_array($oldSession)) {
            [self::$session, self::$match] = [$conn, null];
        }
        try {
            [$same, $a, $b] = self::matchSession();
            if (!$same && $b !== '' && $a === $b) {
                try {
                    $same = self::sameContent() === true;
                } catch (ApiError $e) {
                    if ($e->errCode !== 'HOSXP_QUERY') {
                        throw $e;
                    }
                }
            }
        } finally {
            if (!is_array($oldSession)) {
                [self::$session, self::$match] = [$oldSession, $oldMatch];
            }
        }
        if ($same) {
            return null;
        }
        return $b === '' ? 'ต่อฐาน HOSxP ของเครื่องนี้ไม่ได้ จึงตรวจไม่ได้ว่าเป็นฐานเดียวกับ BMS Session'
            : 'BMS Session เป็นคนละฐานกับเครื่องนี้ (Session: ' . ($a !== '' ? $a : 'ไม่ทราบชื่อ') . ' · เครื่องนี้: ' . $b . ')';
    }

    private static function sessionDatabase(): string
    {
        foreach (['SELECT current_database() AS d', 'SELECT DATABASE() AS d'] as $sql) {
            try {
                $d = trim((string)(BmsSession::query(self::$session, $sql)[0]['d'] ?? ''));
                if ($d !== '') {
                    return $d;
                }
            } catch (ApiError $e) {
                if ($e->errCode !== 'HOSXP_QUERY') {
                    throw $e;
                }
            }
        }
        return '';
    }

    /** เหตุผลที่ยังเขียนลง HOSxP ไม่ได้ (null = เขียนได้) ใช้แสดงบนหน้าจอ */
    public static function writeBlock(): ?string
    {
        if (self::$session !== false) {
            if (self::$session === null) {
                return 'ยังไม่ได้เชื่อมต่อ BMS Session';
            }
            [$same, $a, $b] = self::matchSession();
            if (!$same) {
                return $b === '' ? 'ต่อฐานตรงที่ใช้บันทึกไม่ได้'
                    : 'BMS Session อ่านฐาน ' . ($a !== '' ? $a : 'ที่ระบุไม่ได้') . ' แต่ฐานตรงที่ใช้บันทึกคือ ' . $b . ($a === $b ? ' คนละเครื่อง' : '');
            }
            $db = $b;
        } else {
            $db = self::currentDatabase();
        }
        return self::writeAllowed($db) ? null : 'ฐาน ' . $db . ' ไม่อยู่ใน write_test_databases';
    }

    /**
     * ฐาน HOSxP ที่หน้าเจ้าหน้าที่ใช้อยู่ (เมนูตั้งค่า) · ต่อไม่ได้ = บอกใน error ไม่ throw เพราะหน้านี้ต้องเปิดได้เสมอ
     * read = 'bms' | 'direct' | 'db' | 'none' · write_note = เหตุผลที่บันทึก Slot/Package ไม่ได้ (null = ได้)
     */
    public static function overview(?array $conn): array
    {
        $src = Hosxp::source();
        $out = ['read' => $src, 'database' => null, 'driver' => null, 'can_write' => false, 'write_note' => null, 'error' => null];
        try {
            if ($src === 'none') {
                $out['write_note'] = self::writeBlock();
                return $out;
            }
            if ($src === 'bms') {
                $t = (string)($conn['db_type'] ?? '');
                $out['driver'] = preg_match('/post|pg/i', $t) ? 'pgsql' : ($t !== '' ? 'mysql' : null);
                $out['database'] = (self::$session !== false ? self::matchSession()[1] : '') ?: (string)($conn['db_name'] ?? '');
            } elseif ($src === 'direct') {
                $out['driver'] = self::driver();
                $out['database'] = self::currentDatabase();
            } else {
                $out['driver'] = Db::isPg() ? 'pgsql' : 'mysql';
                $out['database'] = (string)(App::config()['db']['name'] ?? '');
            }
            $out['write_note'] = self::configured() ? self::writeBlock() : 'ยังไม่ได้ตั้งค่าฐานตรงสำหรับบันทึก';
            $out['can_write'] = $out['write_note'] === null;
        } catch (ApiError $e) {
            if ($e->status === 401) {
                throw $e; // session หมดอายุ = ให้ล็อกอินใหม่เหมือนหน้าอื่น
            }
            $out['error'] = $e->getMessage();
        } catch (PDOException $e) {
            error_log('[checkup] hosxp overview ' . $e->getMessage());
            $out['error'] = 'ต่อฐาน HOSxP ไม่ได้';
        }
        return $out;
    }

    /** เรียกก่อนทุกเส้นที่เขียน HOSxP จากหน้าเจ้าหน้าที่: session กับฐานตรงต้องเป็นฐานเดียวกัน */
    public static function assertSessionMatch(): void
    {
        if (self::$session === false) {
            return;
        }
        if (self::$session === null) {
            throw Hosxp::needSessionError();
        }
        if (!self::matchSession()[0]) {
            throw new ApiError('SESSION_DB_MISMATCH', 'บันทึกลง HOSxP ไม่ได้: ' . self::writeBlock(), 409);
        }
    }

    /** ปิดการเชื่อมต่อที่ค้างไว้ (หลังเปลี่ยนค่าการเชื่อมต่อ) */
    public static function reset(): void
    {
        self::$pdo = null;
    }

    /** สถานะการเชื่อมต่อด้วยค่าที่ส่งมา (ยังไม่บันทึก) แล้วคืนการเชื่อมต่อเดิม */
    public static function infoWith(array $candidate): array
    {
        [$oldPdo, $oldCand] = [self::$pdo, self::$candidate];
        self::$pdo = null;
        self::$candidate = $candidate;
        try {
            return self::info();
        } finally {
            self::$pdo = $oldPdo;
            self::$candidate = $oldCand;
        }
    }

    /**
     * ค่าลับใน config เข้ารหัสได้ด้วยรูปแบบเดียวกับ config.bat ของเครื่องมือ BMS (bmscrypt):
     * enc:v1:<base64(iv12 + ciphertext + tag16)> AES-256-GCM คีย์ 32 ไบต์ (base64) ในไฟล์ key_file
     * ค่าที่ไม่ขึ้นต้น enc:v1: ถือเป็นข้อความธรรมดา
     */
    public static function secret(string $v): string
    {
        if (strncmp($v, 'enc:v1:', 7) !== 0) {
            return $v;
        }
        $file = (string)self::config()['key_file'];
        $key = is_file($file) ? base64_decode(trim((string)file_get_contents($file)), true) : false;
        if ($key === false || strlen($key) !== 32) {
            throw new ApiError('DIRECT_CONFIG', 'อ่านไฟล์คีย์ถอดรหัส (hosxp_direct.key_file) ไม่ได้', 500);
        }
        $blob = base64_decode(substr($v, 7), true);
        $out = ($blob !== false && strlen($blob) >= 28) // 28 = iv+tag ของข้อความว่าง (รหัสผ่านว่าง)
            ? openssl_decrypt(substr($blob, 12, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, -16))
            : false;
        if ($out === false) {
            throw new ApiError('DIRECT_CONFIG', 'ถอดรหัสค่าใน hosxp_direct ไม่สำเร็จ (คีย์ไม่ตรงกับค่าที่เข้ารหัส?)', 500);
        }
        return $out;
    }

    public static function configured(): bool
    {
        $c = self::config();
        return $c['host'] !== '' && $c['name'] !== '';
    }

    public static function driver(): string
    {
        if (self::$readSession) {
            $t = (string)(self::$session['db_type'] ?? '');
            if (preg_match('/post|pg/i', $t)) {
                return 'pgsql';
            }
            if (preg_match('/my|maria/i', $t)) {
                return 'mysql';
            }
        }
        return self::config()['driver'] === 'pgsql' ? 'pgsql' : 'mysql';
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            if (!self::configured()) {
                throw new ApiError('DIRECT_NOT_CONFIGURED', 'ยังไม่ได้ตั้งค่าฐาน HOSxP ตรง (hosxp_direct ใน api/config.php)', 400);
            }
            $c = self::config();
            $pg = self::driver() === 'pgsql';
            $port = (int)($c['port'] ?: ($pg ? 5432 : 3306));
            $dsn = $pg
                ? sprintf('pgsql:host=%s;port=%d;dbname=%s', $c['host'], $port, $c['name'])
                : sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', $c['host'], $port, $c['name']);
            try {
                $pdo = new PDO($dsn, self::secret((string)$c['user']), self::secret((string)$c['pass']), [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_TIMEOUT => 5,
                ]);
            } catch (PDOException $e) {
                error_log('[checkup] hosxp_direct ' . $e->getMessage());
                throw new ApiError('DIRECT_CONNECT', 'ต่อฐาน HOSxP ตรงไม่ได้: ' . self::safeMessage($e), 502);
            }
            // HOSxP MySQL มักบังคับ tis620 / PostgreSQL ของ HOSxP เป็น WIN874 ต้องสั่งให้คุยเป็น UTF-8 เอง
            $pdo->exec($pg ? "SET client_encoding TO 'UTF8'" : 'SET NAMES utf8');
            self::$pdo = $pdo;
        }
        return self::$pdo;
    }

    /** ข้อความ error ที่แสดงได้ (ตัดรหัสผ่าน/DSN ทิ้ง) */
    protected static function safeMessage(Throwable $e): string
    {
        $m = preg_replace('/\s+/', ' ', $e->getMessage());
        try {
            $pass = self::secret((string)self::config()['pass']);
        } catch (ApiError $x) {
            $pass = '';
        }
        if ($pass !== '') {
            $m = str_replace($pass, '***', $m);
        }
        return mb_substr($m, 0, 200);
    }

    protected static function one(string $sql, array $params = []): ?array
    {
        if (self::$readSession) {
            return BmsSession::query(self::$session, $sql, $params)[0] ?? null;
        }
        return self::directOne($sql, $params);
    }

    /** แถวแรกจากฐานตรงเสมอ แม้คำขอนี้อ่านผ่าน session */
    private static function directOne(string $sql, array $params = []): ?array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    protected static function all(string $sql, array $params = []): array
    {
        if (self::$readSession) {
            return BmsSession::query(self::$session, $sql, $params);
        }
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    /** อ่านอย่างเดียวสำหรับ Hosxp::rows() เมื่อเลือกแหล่งข้อมูล "ฐานตรงทดสอบ" */
    public static function select(string $sql, array $params = []): array
    {
        try {
            return self::all($sql, $params);
        } catch (PDOException $e) {
            error_log('[checkup] hosxp_direct select ' . $e->getMessage());
            throw new ApiError('HOSXP_QUERY', 'อ่านฐานตรงไม่สำเร็จ: ' . self::safeMessage($e), 502);
        }
    }

    /** ชื่อฐานที่ต่ออยู่จริง */
    public static function currentDatabase(): string
    {
        if (self::$readSession && self::$sessionDb !== null) {
            return self::$sessionDb;
        }
        $r = self::one(self::driver() === 'pgsql' ? 'SELECT current_database() AS d' : 'SELECT DATABASE() AS d');
        $d = (string)($r['d'] ?? '');
        if (self::$readSession) {
            self::$sessionDb = $d;
        }
        return $d;
    }

    public static function writeAllowed(string $actualDb): bool
    {
        $list = array_map('strval', (array)self::config()['write_test_databases']);
        return $actualDb !== '' && in_array($actualDb, $list, true)
            && (self::$session === false || self::matchSession()[0]); // อ่านผ่าน session: ต้องเป็นฐานเดียวกับที่เห็นบนจอ
    }

    protected static function hasTable(string $table): bool
    {
        if (self::$readSession) {
            return self::sessionColumns($table) !== [];
        }
        $sql = self::driver() === 'pgsql'
            ? "SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_name = ? AND table_schema NOT IN ('pg_catalog','information_schema')"
            : 'SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?';
        return (int)(self::one($sql, [$table])['n'] ?? 0) > 0;
    }

    protected static function columns(string $table): array
    {
        if (self::$readSession) {
            return self::sessionColumns($table);
        }
        $sql = self::driver() === 'pgsql'
            ? "SELECT column_name AS c FROM information_schema.columns WHERE table_name = ? AND table_schema NOT IN ('pg_catalog','information_schema')"
            : 'SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?';
        return array_map('strtolower', array_column(self::all($sql, [$table]), 'c'));
    }

    protected static function hasSerialFunction(): bool
    {
        $sql = self::driver() === 'pgsql'
            ? "SELECT COUNT(*) AS n FROM pg_proc WHERE proname = 'get_serialnumber'"
            : "SELECT COUNT(*) AS n FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'get_serialnumber'";
        try {
            return (int)(self::one($sql)['n'] ?? 0) > 0;
        } catch (PDOException $e) {
            return false;
        }
    }

    /** สถานะการเชื่อมต่อ (ไม่ throw: ต่อไม่ได้คืน error เป็นข้อความ) */
    public static function info(): array
    {
        $c = self::config();
        $out = [
            'configured' => self::configured(),
            'source' => $c['source'],
            'driver' => self::driver(),
            'host' => $c['host'],
            'name' => $c['name'],
            'write_test_databases' => array_values((array)$c['write_test_databases']),
            'connected' => false,
        ];
        if (!$out['configured']) {
            return $out;
        }
        try {
            $actual = self::currentDatabase();
            $ver = self::one('SELECT version() AS v');
            $out += [
                'connected' => true,
                'database' => $actual,
                'version' => mb_substr((string)($ver['v'] ?? ''), 0, 80),
                'write_allowed' => self::writeAllowed($actual),
                'has_oapp' => self::hasTable('oapp'),
                'has_serial_function' => self::hasSerialFunction(),
            ];
            $out['connected'] = true;
        } catch (ApiError $e) {
            $out['error'] = $e->getMessage();
        } catch (PDOException $e) {
            $out['error'] = self::safeMessage($e);
        }
        return $out;
    }

    /** ข้อความที่ฐาน WIN874/tis620 รับได้: ASCII + ไทย (อักขระอื่นเช่น · – ≥ ทำ INSERT ล้ม) */
    public static function cleanText(string $s, int $max): string
    {
        $s = preg_replace('/[^\x20-\x7E\x{0E01}-\x{0E5B}]/u', ' ', $s);
        return mb_substr(trim(preg_replace('/ {2,}/', ' ', $s)), 0, $max);
    }

    /**
     * เลข PK ถัดไปแบบ HOSxP คืน [id, วิธีที่ได้เลข]
     * ใช้เลขจากตัวนับของ HOSxP ถ้ายังไม่มีแถวใช้เลขนั้น (ไม่เทียบกับ MAX: hosxp4_test มีแถว oapp_id 99xxxxxx
     * ที่เครื่องมืออื่นเขียนไว้ ถ้าเทียบ MAX จะเผาเลขตัวนับทิ้งทุกครั้งแล้วตกไปใช้ MAX+1)
     */
    protected static function nextId(string $table, string $pk, string $serialName): array
    {
        if (!preg_match('/^[a-z_]+$/', $table . $pk . $serialName)) {
            throw new LogicException('bad identifier'); // ชื่อมาจากโค้ดเท่านั้น
        }
        if (self::hasSerialFunction()) {
            for ($i = 0; $i < 20; $i++) {
                // ใส่ชื่อตัวนับเป็นข้อความตรง (แบบเดียวกับ HOSxP) ไม่ผูกพารามิเตอร์ กันชนิด unknown บน PostgreSQL
                $v = (int)(self::one("SELECT get_serialnumber('$serialName') AS v")['v'] ?? 0);
                if ($v > 0 && !self::one("SELECT $pk FROM $table WHERE $pk = ?", [$v])) {
                    return [$v, 'get_serialnumber'];
                }
            }
        }
        $max = (int)(self::one("SELECT COALESCE(MAX($pk), 0) AS m FROM $table")['m'] ?? 0);
        return [$max + 1, 'max+1'];
    }

    /** เลขจากตัวนับของ HOSxP (get_serialnumber) ชื่อตัวนับยอม [a-z0-9_-] · ฐานไม่มีฟังก์ชัน = null */
    protected static function serialNumber(string $name): ?int
    {
        if (!preg_match('/^[a-z0-9_-]+$/', $name)) {
            throw new LogicException('bad serial name');
        }
        if (!self::hasSerialFunction()) {
            return null;
        }
        $v = (int)(self::one("SELECT get_serialnumber('$name') AS v")['v'] ?? 0);
        return $v > 0 ? $v : null;
    }

    // ====================== Package ตรวจสุขภาพ (ckup_prog) — ฐานทดสอบเท่านั้น ======================

    /** ชนิดรายการที่เพิ่มเข้า Package ได้: [ตาราง, รหัส, ราคา, icode, หน่วย] */
    private const PKG_ITEM_SOURCE = [
        2 => ['lab_items', 'lab_items_code', 'service_price', 'icode', 'test'],
        3 => ['lab_items_sub_group', 'lab_items_sub_group_code', 'group_price', 'group_icode', 'test'],
        4 => ['xray_items', 'xray_items_code', 'service_price', 'icode', null],
    ];

    /** ต่อฐานที่อนุญาตให้เขียนเท่านั้น คืนชื่อฐานจริง */
    protected static function requireWritable(): string
    {
        $db = self::currentDatabase();
        if (!self::writeAllowed($db)) {
            throw new ApiError('WRITE_NOT_ALLOWED', 'ฐาน ' . $db . ' ไม่อยู่ในรายชื่อฐานทดสอบที่อนุญาตให้เขียน (hosxp_direct.write_test_databases)', 403);
        }
        foreach (['ckup_prog', 'ckup_prog_detail'] as $t) {
            if (!self::hasTable($t)) {
                throw new ApiError('NO_CKUP_PROG', 'ฐาน ' . $db . ' ไม่มีตาราง ' . $t, 422);
            }
        }
        return $db;
    }

    /** INSERT เฉพาะคอลัมน์ที่ตารางมี (HOSxP แต่ละรุ่นต่างกัน) */
    protected static function insertRow(string $table, array $row, array $required): array
    {
        // ใบนัด 1 ใบเขียนหลายสิบแถว: อ่านคอลัมน์ครั้งเดียวต่อตารางต่อคำขอ
        $cols = self::$colCache[$table] ?? (self::$colCache[$table] = self::columns($table));
        $row = array_filter($row, function ($k) use ($cols) { return in_array($k, $cols, true); }, ARRAY_FILTER_USE_KEY);
        foreach ($required as $need) {
            if (!array_key_exists($need, $row)) {
                throw new ApiError('NO_CKUP_PROG', 'ตาราง ' . $table . ' ของฐานนี้ไม่มีคอลัมน์ ' . $need, 422);
            }
        }
        $names = array_keys($row);
        self::pdo()->prepare("INSERT INTO $table (" . implode(', ', $names) . ') VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')')
            ->execute(array_values($row));
        return $row;
    }

    private static function pkgLog(string $db, string $table, int $pk, string $action, ?array $before, ?array $after, string $by): void
    {
        $j = function ($r) { return $r === null ? null : json_encode($r, JSON_UNESCAPED_UNICODE); };
        Db::exec('INSERT INTO checkup_hosxp_pkg_write (db_name, table_name, pk, action, row_before, row_after, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$db, $table, $pk, $action, $j($before), $j($after), $by]);
    }

    /** ทำงานใน transaction ของฐานตรง แปลง PDOException เป็นข้อความที่ไม่มีรหัสผ่าน */
    protected static function tx(callable $fn, string $what)
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $r = $fn();
            $pdo->commit();
            return $r;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException) {
                error_log('[checkup] ' . $what . ' ' . $e->getMessage());
                throw new ApiError('WRITE_FAILED', $what . ' ไม่สำเร็จ: ' . self::safeMessage($e), 500);
            }
            throw $e;
        }
    }

    public static function validatePackage(array $in): array
    {
        $errors = [];
        $name = self::cleanText(App::str($in, 'name'), 200);
        $price = $in['price'] ?? 0;
        $year = trim(App::str($in, 'year'));
        if ($name === '') {
            $errors['name'] = 'กรุณากรอกชื่อ Package';
        }
        if ($price === '' || $price === null) {
            $price = 0;
        }
        if (!is_numeric($price) || $price < 0 || $price > 9999999) {
            $errors['price'] = 'ราคาต้องเป็นตัวเลข 0 ขึ้นไป';
        }
        if ($year !== '' && !preg_match('/^25\d\d$/', $year)) {
            $errors['year'] = 'ปีงบประมาณเป็น พ.ศ. 4 หลัก เช่น 2570';
        }
        if ($errors) {
            throw new ApiError('VALIDATION', 'ข้อมูลไม่ถูกต้อง', 422, ['fields' => $errors]);
        }
        $out = ['name' => $name, 'price' => round((float)$price, 2), 'year' => $year, 'active' => empty($in['active']) ? 'N' : 'Y'];
        if (isset($in['settings']) && is_array($in['settings'])) {
            $out['settings'] = self::validateSettings($in['settings']);
        }
        return $out;
    }

    /**
     * ค่าตั้ง Package แบบหน้าจอ HOSxP -> คอลัมน์ ckup_prog (ส่งมาเฉพาะช่องที่จะแก้)
     * split_lab_option รู้ความหมายแน่นอนแค่ SEV (แยกตามบริการตรวจ) จึงรับ SEV หรือว่างเท่านั้น
     */
    public static function validateSettings(array $s): array
    {
        $yn = function ($v) { return $v === true || $v === 1 || $v === '1' || $v === 'Y' ? 'Y' : 'N'; };
        $map = ['check_order' => 'ckup_check_order', 'split_lab_form' => 'ckup_split_lab_form', 'split_detail' => 'ckup_split_detail',
                'receive_charge' => 'ckup_receive_charge', 'use_sex' => 'ckup_prog_use_sex', 'use_paidst' => 'ckup_prog_use_paidst'];
        $out = [];
        foreach ($map as $k => $col) {
            if (array_key_exists($k, $s)) {
                $out[$col] = $yn($s[$k]);
            }
        }
        if (array_key_exists('split_lab_option', $s)) {
            $v = strtoupper(trim((string)$s['split_lab_option']));
            if (!in_array($v, ['', 'SEV'], true)) {
                throw new ApiError('VALIDATION', 'วิธีแยกใบ Lab ไม่ถูกต้อง', 422, ['field' => 'split_lab_option']);
            }
            $out['ckup_split_lab_option'] = $v === '' ? null : $v;
        }
        if (array_key_exists('sex_id', $s)) {
            $v = trim((string)$s['sex_id']);
            if (!in_array($v, ['', '1', '2'], true)) {
                throw new ApiError('VALIDATION', 'เพศที่สั่งได้ต้องเป็นชาย หรือหญิง', 422, ['field' => 'sex_id']);
            }
            $out['ckup_prog_sex_id'] = $v === '' ? null : $v;
        }
        if (($out['ckup_prog_use_sex'] ?? 'N') === 'Y' && empty($out['ckup_prog_sex_id'])) {
            throw new ApiError('VALIDATION', 'เลือกตรวจสอบเพศแล้ว กรุณาเลือกเพศที่สั่งได้', 422, ['field' => 'sex_id']);
        }
        if (array_key_exists('paidst', $s)) {
            $v = trim((string)$s['paidst']);
            if ($v !== '' && !preg_match('/^\d{2}$/', $v)) {
                throw new ApiError('VALIDATION', 'ประเภทการชำระเงินไม่ถูกต้อง', 422, ['field' => 'paidst']);
            }
            $out['paidst'] = $v === '' ? null : $v;
        }
        if (($out['ckup_prog_use_paidst'] ?? 'N') === 'Y' && empty($out['paidst'])) {
            throw new ApiError('VALIDATION', 'เลือกประเภทการชำระเงินแล้ว กรุณาเลือกประเภท', 422, ['field' => 'paidst']);
        }
        if (array_key_exists('icode', $s)) {
            $v = trim((string)$s['icode']);
            if ($v !== '' && !preg_match('/^[0-9A-Za-z]{1,7}$/', $v)) {
                throw new ApiError('VALIDATION', 'รหัสค่าใช้จ่ายยาวไม่เกิน 7 ตัว (ตัวเลข/อักษร)', 422, ['field' => 'icode']);
            }
            $out['ckup_prog_icode'] = $v === '' ? null : $v;
        }
        return $out;
    }

    /** เพิ่ม (id = null) หรือแก้หัว Package คืน ckup_prog_id */
    public static function savePackage(array $in, string $by, ?int $id = null): array
    {
        $d = self::validatePackage($in);
        $db = self::requireWritable();
        $now = date('Y-m-d H:i:s');
        return self::tx(function () use ($d, $db, $id, $now, $by) {
            if ($id === null) {
                [$id, $method] = self::nextId('ckup_prog', 'ckup_prog_id', 'ckup_prog_id');
                $row = self::insertRow('ckup_prog', [
                    'ckup_prog_id' => $id, 'ckup_prog_name' => $d['name'], 'ckup_prog_price' => $d['price'],
                    'ckup_prog_year' => $d['year'] !== '' ? $d['year'] : null, 'ckup_prog_active' => $d['active'],
                    'ckup_prog_date' => App::today(), 'last_update' => $now,
                ] + ($d['settings'] ?? []), ['ckup_prog_id', 'ckup_prog_name']);
                self::pkgLog($db, 'ckup_prog', $id, 'insert', null, $row, $by);
                return ['prog_id' => $id, 'id_method' => $method, 'database' => $db];
            }
            $before = self::one('SELECT * FROM ckup_prog WHERE ckup_prog_id = ?', [$id]);
            if (!$before) {
                throw new ApiError('NOT_FOUND', 'ไม่พบ Package ' . $id . ' ในฐาน ' . $db, 404);
            }
            $set = ['ckup_prog_name' => $d['name'], 'ckup_prog_price' => $d['price'], 'ckup_prog_year' => $d['year'] !== '' ? $d['year'] : null,
                    'ckup_prog_active' => $d['active'], 'last_update' => $now] + ($d['settings'] ?? []);
            $cols = self::columns('ckup_prog');
            $set = array_filter($set, function ($k) use ($cols) { return in_array($k, $cols, true); }, ARRAY_FILTER_USE_KEY);
            $st = self::pdo()->prepare('UPDATE ckup_prog SET ' . implode(', ', array_map(function ($c) { return "$c = ?"; }, array_keys($set))) . ' WHERE ckup_prog_id = ?');
            $st->execute(array_merge(array_values($set), [$id]));
            if ($st->rowCount() > 1) {
                throw new ApiError('UPDATE_MISMATCH', 'จำนวนแถวที่จะแก้ไม่ตรง ยกเลิก', 409);
            }
            self::pkgLog($db, 'ckup_prog', $id, 'update', $before, $set, $by);
            return ['prog_id' => $id, 'database' => $db];
        }, 'บันทึก Package');
    }

    /**
     * เพิ่มรายการ (Lab / Lab Group / X-Ray) เข้า Package แบบหน้าจอ HOSxP: เลือกจากแคตตาล็อกของจุดบริการ (ckup_service_detail)
     * เขียน ckup_prog_detail พร้อม ckup_service_id + nondrug_icode ของแคตตาล็อก และผูกจุดบริการกับ Package (ckup_prog_service) ถ้ายังไม่ผูก
     * ฐานที่ไม่มีตาราง ckup_service: เพิ่มแบบเดิม (ไม่มีจุดบริการ)
     */
    public static function addPackageItem(int $progId, array $in, string $by): array
    {
        $r = self::addPackageItems($progId, ['items' => [$in], 'hl7' => $in['hl7'] ?? true], $by);
        return $r['items'][0] + ['id_method' => $r['id_method'], 'database' => $r['database']];
    }

    /**
     * เพิ่มหลายรายการในคำขอเดียว (เช็คบ็อกซ์ในหน้าจอเลือกรายการ) ตรวจทุกรายการก่อน แล้วเขียนใน transaction เดียว:
     * รายการใดผิด = ไม่เพิ่มอะไรเลย · in = {items: [{service_id, type_id, items_code, price?}], hl7}
     */
    public static function addPackageItems(int $progId, array $in, string $by): array
    {
        $list = $in['items'] ?? null;
        if (!is_array($list) || !$list || count($list) > 100) {
            throw new ApiError('VALIDATION', 'กรุณาเลือกรายการ (ครั้งละไม่เกิน 100 รายการ)', 422, ['field' => 'items']);
        }
        $db = self::requireWritable();
        if (!self::one('SELECT ckup_prog_id FROM ckup_prog WHERE ckup_prog_id = ?', [$progId])) {
            throw new ApiError('NOT_FOUND', 'ไม่พบ Package ' . $progId . ' ในฐาน ' . $db, 404);
        }
        $useService = self::hasTable('ckup_service') && self::hasTable('ckup_service_detail');
        $rows = [];
        $seen = [];
        foreach (array_values($list) as $n => $it) {
            $label = count($list) > 1 ? 'รายการที่ ' . ($n + 1) . ': ' : '';
            try {
                $row = self::prepareItem($db, $progId, is_array($it) ? $it : [], $useService);
            } catch (ApiError $e) {
                throw new ApiError($e->errCode, $label . $e->getMessage(), $e->status, $e->extra + ['index' => $n]);
            }
            $key = $row['type'] . ':' . $row['code'];
            if (isset($seen[$key])) {
                throw new ApiError('DUPLICATE', $label . 'เลือกรายการเดียวกันซ้ำ', 409, ['index' => $n]);
            }
            $seen[$key] = true;
            $rows[] = $row;
        }
        $hl7 = !array_key_exists('hl7', $in) || !empty($in['hl7']) ? 'Y' : 'N';
        return self::tx(function () use ($db, $progId, $rows, $by, $hl7) {
            $out = [];
            $method = null;
            $linked = [];
            $now = date('Y-m-d H:i:s');
            foreach ($rows as $r) {
                [$id, $method] = self::nextId('ckup_prog_detail', 'ckup_prog_detail_id', 'ckup_prog_detail_id');
                $row = self::insertRow('ckup_prog_detail', [
                    'ckup_prog_detail_id' => $id, 'ckup_prog_id' => $progId, 'ckup_prog_detail_type_id' => $r['type'],
                    'ckup_prog_detail_items_code' => $r['code'], 'ckup_prog_detail_qty' => 1, 'ckup_prog_detail_price' => $r['price'],
                    'ckup_prog_detail_unit' => $r['unit'], 'nondrug_icode' => $r['icode'] !== '' ? $r['icode'] : null, 'last_update' => $now,
                    'ckup_service_id' => $r['service_id'], 'item_link_code' => $r['service_id'] !== null ? '' : null,
                ], ['ckup_prog_detail_id', 'ckup_prog_id', 'ckup_prog_detail_type_id', 'ckup_prog_detail_items_code']);
                self::pkgLog($db, 'ckup_prog_detail', $id, 'insert', null, $row, $by);
                $sid = $r['service_id'];
                $lid = null;
                if ($sid !== null && !array_key_exists($sid, $linked) && self::hasTable('ckup_prog_service')
                    && !self::one('SELECT ckup_prog_service_id FROM ckup_prog_service WHERE ckup_prog_id = ? AND ckup_service_id = ?', [$progId, $sid])) {
                    [$lid] = self::nextId('ckup_prog_service', 'ckup_prog_service_id', 'ckup_prog_service_id');
                    $link = self::insertRow('ckup_prog_service', ['ckup_prog_service_id' => $lid, 'ckup_service_id' => $sid, 'ckup_prog_id' => $progId,
                        'ckup_mobile_link' => $hl7], ['ckup_prog_service_id', 'ckup_service_id', 'ckup_prog_id']);
                    self::pkgLog($db, 'ckup_prog_service', $lid, 'insert', null, $link, $by);
                }
                if ($sid !== null && !array_key_exists($sid, $linked)) {
                    $linked[$sid] = $lid;
                }
                $out[] = ['detail_id' => $id, 'type_id' => $r['type'], 'items_code' => $r['code'], 'service_id' => $sid, 'prog_service_id' => $lid];
            }
            return ['items' => $out, 'added' => count($out), 'prog_service_ids' => array_values(array_filter($linked)), 'id_method' => $method, 'database' => $db];
        }, 'เพิ่มรายการใน Package');
    }

    /** ตรวจรายการหนึ่งรายการ (ไม่เขียน) คืนค่าที่จะ INSERT */
    private static function prepareItem(string $db, int $progId, array $in, bool $useService): array
    {
        $type = (int)($in['type_id'] ?? 0);
        $code = $in['items_code'] ?? null;
        $src = self::PKG_ITEM_SOURCE[$type] ?? null;
        if (!$src) {
            throw new ApiError('VALIDATION', 'ชนิดรายการต้องเป็น Lab, Lab Group หรือ X-Ray', 422, ['field' => 'type_id']);
        }
        if (!is_numeric($code) || (int)$code != $code || (int)$code <= 0) {
            throw new ApiError('VALIDATION', 'กรุณาเลือกรายการ', 422, ['field' => 'items_code']);
        }
        $code = (int)$code;
        $priceIn = $in['price'] ?? '';
        if ($priceIn !== '' && $priceIn !== null && (!is_numeric($priceIn) || $priceIn < 0 || $priceIn > 9999999)) {
            throw new ApiError('VALIDATION', 'ราคาต้องเป็นตัวเลข 0 ขึ้นไป', 422, ['field' => 'price']);
        }
        [$table, $codeCol, $priceCol, $icodeCol, $unit] = $src;
        $cols = self::columns($table);
        $pick = [$codeCol . ' AS code'];
        $pick[] = in_array($priceCol, $cols, true) ? "$priceCol AS price" : 'NULL AS price';
        $pick[] = in_array($icodeCol, $cols, true) ? "$icodeCol AS icode" : 'NULL AS icode';
        $item = self::one('SELECT ' . implode(', ', $pick) . " FROM $table WHERE $codeCol = ?", [$code]);
        if (!$item) {
            throw new ApiError('NOT_FOUND', 'ไม่พบรายการรหัส ' . $code . ' ใน ' . $table . ' ของฐาน ' . $db, 404);
        }
        $dup = self::one('SELECT ckup_prog_detail_id FROM ckup_prog_detail WHERE ckup_prog_id = ? AND ckup_prog_detail_type_id = ? AND ckup_prog_detail_items_code = ?',
            [$progId, $type, $code]);
        if ($dup) {
            throw new ApiError('DUPLICATE', 'Package นี้มีรายการรหัส ' . $code . ' อยู่แล้ว (ckup_prog_detail_id ' . $dup['ckup_prog_detail_id'] . ')', 409);
        }
        $price = ($priceIn !== '' && $priceIn !== null) ? round((float)$priceIn, 2) : ($item['price'] === null ? 0 : (float)$item['price']);
        $icode = $item['icode'] === null ? '' : trim((string)$item['icode']);
        $serviceId = null;
        if ($useService) {
            $sid = $in['service_id'] ?? null;
            if (!is_numeric($sid) || (int)$sid <= 0) {
                throw new ApiError('VALIDATION', 'กรุณาเลือกจุดบริการ', 422, ['field' => 'service_id']);
            }
            $serviceId = (int)$sid;
            if (!self::one('SELECT ckup_service_id FROM ckup_service WHERE ckup_service_id = ?', [$serviceId])) {
                throw new ApiError('NOT_FOUND', 'ไม่พบจุดบริการ ' . $serviceId . ' ในฐาน ' . $db, 404);
            }
            $cat = self::one('SELECT nondrug_icode FROM ckup_service_detail WHERE ckup_service_id = ? AND ckup_prog_detail_type_id = ? AND ckup_service_items_code = ?',
                [$serviceId, $type, $code]);
            if (!$cat) {
                throw new ApiError('NOT_IN_SERVICE', 'รายการรหัส ' . $code . ' ไม่อยู่ในแคตตาล็อกของจุดบริการที่เลือก (ckup_service_detail) เพิ่มที่หน้าจอจุดบริการของ HOSxP ก่อน', 422);
            }
            if (trim((string)$cat['nondrug_icode']) !== '') {
                $icode = trim((string)$cat['nondrug_icode']); // รหัสค่าใช้จ่ายตามแคตตาล็อกจุดบริการ (แบบ HOSxP)
            }
        }
        return ['type' => $type, 'code' => $code, 'price' => $price, 'icode' => $icode, 'unit' => $unit, 'service_id' => $serviceId];
    }

    /** ลบรายการออกจาก Package (ลบด้วย ckup_prog_detail_id + ckup_prog_id เท่านั้น จดแถวเดิมไว้) */
    public static function removePackageItem(int $progId, int $detailId, string $by): array
    {
        $db = self::requireWritable();
        $before = self::one('SELECT * FROM ckup_prog_detail WHERE ckup_prog_detail_id = ? AND ckup_prog_id = ?', [$detailId, $progId]);
        if (!$before) {
            throw new ApiError('NOT_FOUND', 'ไม่พบรายการนี้ใน Package ' . $progId . ' ของฐาน ' . $db, 404);
        }
        return self::tx(function () use ($db, $progId, $detailId, $before, $by) {
            $st = self::pdo()->prepare('DELETE FROM ckup_prog_detail WHERE ckup_prog_detail_id = ? AND ckup_prog_id = ?');
            $st->execute([$detailId, $progId]);
            if ($st->rowCount() !== 1) {
                throw new ApiError('DELETE_MISMATCH', 'จำนวนแถวที่จะลบไม่ตรง (' . $st->rowCount() . ') ยกเลิกการลบ', 409);
            }
            self::pkgLog($db, 'ckup_prog_detail', $detailId, 'delete', $before, null, $by);
            return ['deleted' => 1, 'detail_id' => $detailId, 'database' => $db];
        }, 'ลบรายการใน Package');
    }
    // ============ ส่งใบนัดจากตู้เข้า HOSxP: oapp + ckup_pre_visit + ckup_pre_lab_head/order/order_service — ฐานทดสอบเท่านั้น ============
    //
    // - รายการที่ส่งมาจากใบนัดที่ระบบตู้จองไว้เท่านั้น (กฎสิทธิ์คิดตอนจองแล้ว ไม่คิดซ้ำ ไม่รับรายการจากตู้ตรง)
    // - รายการ -> ckup_prog_detail ผ่าน checkup_rule.prog_detail_id (กฎระดับ Package: เลขอยู่ใน rule_id ติดลบ)
    // - ใบสั่ง Lab แยกใบตามจุดบริการของรายการ (ckup_prog_detail.ckup_service_id) แบบหน้าจอ HOSxP: form_name = CHECKUP-<ชื่อจุดบริการ>
    //   Lab Group (ชนิด 3) = 1 บริการ PROFILE + Lab ย่อยใน group · Lab (ชนิด 2) = 1 บริการ ITEM + 1 Lab · X-Ray/อื่น ๆ ไม่อยู่ในใบ Lab (แจ้งใน skipped)
    // - เลข PK ขอจาก get_serialnumber แบบ HOSxP (oapp_id / lab_order_number / ckup_pre_visit_id / ckup_pre_lab_order_service_id)
    // - เขียนทุกตารางใน transaction เดียว แล้วจดเลขทุกแถวใน checkup_hosxp_visit_write ไว้ลบคืนด้วยเลขเท่านั้น

    private const VISIT_TABLES = ['patient', 'ovst', 'oapp', 'ckup_prog_detail', 'lab_items', 'lab_items_sub_group',
        'ckup_pre_visit', 'ckup_pre_lab_head', 'ckup_pre_lab_order', 'ckup_pre_lab_order_service'];

    /** ชื่อค่าตั้งคลินิกของตู้ แยกตามฐาน HOSxP (รหัสคลินิกแต่ละฐานไม่เหมือนกัน แต่ใช้ฐานระบบร่วมกันได้) */
    protected static function kioskClinicKey(): string
    {
        $k = 'kiosk_clinic:' . self::currentDatabase();
        return strlen($k) <= 50 ? $k : 'kiosk_clinic:' . md5(self::currentDatabase());
    }

    /** คลินิก/แผนกของตู้ที่ตั้งจากแท็บ Slot นัด [clinic, depcode] · null = ยังไม่ได้ตั้ง (ใช้ api/config.php) */
    public static function kioskChoice(): ?array
    {
        $v = json_decode(App::setting(self::kioskClinicKey()), true);
        return is_array($v) && trim((string)($v['clinic'] ?? '')) !== ''
            ? ['clinic' => trim((string)$v['clinic']), 'depcode' => trim((string)($v['depcode'] ?? ''))] : null;
    }

    /** ค่าตั้งที่ใส่ในแถว HOSxP (api/config.php: hosxp_visit · คลินิก/แผนกที่ตั้งจากแท็บ Slot นัดทับ) */
    public static function visitSettings(): array
    {
        $c = array_merge(['clinic' => '', 'depcode' => '', 'doctor' => '', 'staff' => 'kiosk', 'service_type_id' => 2,
            'hospital_department_id' => null], (array)(App::config()['hosxp_visit'] ?? []), self::kioskChoice() ?? []);
        $bad = [];
        if (!preg_match('/^[0-9A-Za-z]{1,3}$/', (string)$c['clinic'])) {
            $bad[] = 'clinic (รหัสคลินิกตรวจสุขภาพ ไม่เกิน 3 ตัว)';
        }
        if (!preg_match('/^[0-9A-Za-z]{0,3}$/', (string)$c['depcode'])) {
            $bad[] = 'depcode (ไม่เกิน 3 ตัว)';
        }
        if (!preg_match('/^[0-9A-Za-z-]{0,6}$/', (string)$c['doctor'])) {
            $bad[] = 'doctor (รหัสแพทย์ไม่เกิน 6 ตัว)';
        }
        if (!preg_match('/^[0-9A-Za-z._-]{1,30}$/', (string)$c['staff'])) {
            $bad[] = 'staff (loginname ของ HOSxP)';
        }
        if ($bad) {
            throw new ApiError('VISIT_CONFIG', 'ค่าตั้งใบนัดยังไม่ครบ (คลินิกของตู้ในแท็บ Slot นัด หรือ hosxp_visit ใน api/config.php): ' . implode(', ', $bad), 503);
        }
        return $c;
    }

    /**
     * คืน [ckup_prog_detail_id => ชื่อรายการ, รายการที่ส่งไม่ได้, ckup_prog_detail_id => package_id ที่ใบนัดจำไว้]
     * package_id ใช้กันเขียนผิด Package เมื่อฐานที่อ่านกฎกับฐานที่เขียนเป็นคนละฐาน (เลขรายการชนกันแต่คนละ Package)
     */
    public static function detailIdsOf(array $items): array
    {
        $byDetail = [];
        $skipped = [];
        $ruleIds = [];
        $pkgOf = [];
        $rulePkg = [];
        foreach ($items as $it) {
            $name = (string)($it['item_name'] ?? $it['item_code'] ?? '');
            $rid = isset($it['rule_id']) ? (int)$it['rule_id'] : 0;
            $pkg = isset($it['package_id']) && $it['package_id'] !== null ? (int)$it['package_id'] : null;
            if ($rid < 0) {
                $byDetail[(-$rid) % 1000000000] = $name;
                if ($pkg !== null) {
                    $pkgOf[(-$rid) % 1000000000] = $pkg;
                }
            } elseif ($rid > 0) {
                $ruleIds[$rid] = $name;
                $rulePkg[$rid] = $pkg;
            } else {
                $skipped[] = ['item_name' => $name, 'reason' => 'รายการเสริม ไม่อยู่ใน Package ของ HOSxP'];
            }
        }
        if ($ruleIds) {
            $in = implode(',', array_fill(0, count($ruleIds), '?'));
            $map = [];
            foreach (Db::all("SELECT rule_id, prog_detail_id FROM checkup_rule WHERE rule_id IN ($in)", array_keys($ruleIds)) as $r) {
                $map[(int)$r['rule_id']] = (int)$r['prog_detail_id'];
            }
            foreach ($ruleIds as $rid => $name) {
                if (!empty($map[$rid])) {
                    $byDetail[$map[$rid]] = $name;
                    if ($rulePkg[$rid] !== null) {
                        $pkgOf[$map[$rid]] = $rulePkg[$rid];
                    }
                } else {
                    $skipped[] = ['item_name' => $name, 'reason' => 'กฎนี้ยังไม่ผูกกับรายการใน Package ของ HOSxP'];
                }
            }
        }
        return [$byDetail, $skipped, $pkgOf];
    }

    /** SELECT ... WHERE $col IN (...) แบบผูกพารามิเตอร์ คืนแถวตามค่าใน $col */
    protected static function rowsIn(string $sql, string $col, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach (self::all(str_replace('{in}', implode(',', array_fill(0, count($ids), '?')), $sql), $ids) as $r) {
            $out[$r[$col]][] = $r;
        }
        return $out;
    }

    /** ใบสั่ง Lab ที่จะเขียน (ยังไม่เขียน) คืน [ใบ[], Package ที่ใช้[], skipped[]] */
    private static function planLabSheets(array $byDetail, array $skipped, array $pkgOf = []): array
    {
        $first = function (array $rows) { return $rows[0]; };
        $details = array_map($first, self::rowsIn(
            'SELECT ckup_prog_detail_id, ckup_prog_id, ckup_prog_detail_type_id, ckup_prog_detail_items_code, ckup_prog_detail_price,
                    nondrug_icode, ckup_service_id FROM ckup_prog_detail WHERE ckup_prog_detail_id IN ({in})',
            'ckup_prog_detail_id', array_keys($byDetail)));
        $progs = [];
        $groups = [];
        $mismatch = [];
        foreach ($byDetail as $did => $name) {
            $d = $details[$did] ?? null;
            if (!$d) {
                $skipped[] = ['item_name' => $name, 'reason' => 'ไม่พบรายการนี้ใน Package ของ HOSxP (ckup_prog_detail ' . $did . ')'];
                continue;
            }
            if (isset($pkgOf[$did]) && $pkgOf[$did] !== (int)$d['ckup_prog_id']) {
                $mismatch[] = $name . ' (ใบนัด Package ' . $pkgOf[$did] . ' แต่ HOSxP เป็น Package ' . $d['ckup_prog_id'] . ')';
                continue;
            }
            $progs[(int)$d['ckup_prog_id']] = true;
            $type = (int)$d['ckup_prog_detail_type_id'];
            if ($type !== 2 && $type !== 3) {
                $skipped[] = ['item_name' => $name, 'reason' => $type === 4 ? 'X-Ray ไม่อยู่ในใบสั่ง Lab' : 'ไม่ใช่รายการ Lab'];
                continue;
            }
            $groups[(int)($d['ckup_service_id'] ?? 0)][] = $d + ['item_name' => $name];
        }
        if ($mismatch) {
            // ไม่เขียนเลยดีกว่าเขียน Lab ผิดตัว: กฎผูกกับ Package ของอีกฐาน
            throw new ApiError('PACKAGE_MISMATCH', 'รายการในใบนัดไม่ตรงกับ Package ใน HOSxP ฐานนี้: ' . implode(', ', $mismatch), 409, ['items' => $mismatch]);
        }

        $itemCodes = $subCodes = [];
        foreach ($groups as $list) {
            foreach ($list as $d) {
                if ((int)$d['ckup_prog_detail_type_id'] === 2) {
                    $itemCodes[] = (int)$d['ckup_prog_detail_items_code'];
                } else {
                    $subCodes[] = (int)$d['ckup_prog_detail_items_code'];
                }
            }
        }
        $labItems = array_map($first, self::rowsIn(
            'SELECT lab_items_code, lab_items_name, lab_items_normal_value, service_price, icode FROM lab_items WHERE lab_items_code IN ({in})',
            'lab_items_code', $itemCodes));
        $subs = array_map($first, self::rowsIn(
            'SELECT lab_items_sub_group_code, lab_items_sub_group_name, group_price, group_icode FROM lab_items_sub_group
              WHERE lab_items_sub_group_code IN ({in})', 'lab_items_sub_group_code', $subCodes));
        $subItems = self::rowsIn(
            "SELECT lab_items_code, lab_items_name, lab_items_normal_value, lab_items_sub_group_code FROM lab_items
              WHERE lab_items_sub_group_code IN ({in}) AND COALESCE(active_status, 'Y') <> 'N' ORDER BY lab_items_code",
            'lab_items_sub_group_code', $subCodes);
        // สมาชิกกลุ่มอีกทาง: lab_items_sub_group_list (Lab ที่กลุ่มหลักใน lab_items เป็นกลุ่มอื่นหรือว่าง) แบบ Hosxp::labGroups
        if ($subCodes && self::hasTable('lab_items_sub_group_list')) {
            $listed = self::rowsIn(
                "SELECT s.lab_items_sub_group_code AS grp, l.lab_items_code, l.lab_items_name, l.lab_items_normal_value
                   FROM lab_items_sub_group_list s JOIN lab_items l ON l.lab_items_code = s.lab_items_code
                  WHERE s.lab_items_sub_group_code IN ({in}) AND COALESCE(l.active_status, 'Y') <> 'N'",
                'grp', $subCodes);
            foreach ($listed as $grp => $rows) {
                $have = array_flip(array_map('intval', array_column($subItems[$grp] ?? [], 'lab_items_code')));
                foreach ($rows as $row) {
                    if (!isset($have[(int)$row['lab_items_code']])) {
                        $have[(int)$row['lab_items_code']] = true;
                        $subItems[$grp][] = ['lab_items_code' => $row['lab_items_code'], 'lab_items_name' => $row['lab_items_name'],
                            'lab_items_normal_value' => $row['lab_items_normal_value'], 'lab_items_sub_group_code' => $grp];
                    }
                }
                usort($subItems[$grp], function ($a, $b) { return (int)$a['lab_items_code'] <=> (int)$b['lab_items_code']; });
            }
        }
        $svcNames = [];
        $svcIds = array_values(array_filter(array_keys($groups)));
        if ($svcIds && self::hasTable('ckup_service')) {
            foreach (self::rowsIn('SELECT ckup_service_id, ckup_service_name FROM ckup_service WHERE ckup_service_id IN ({in})',
                'ckup_service_id', $svcIds) as $id => $r) {
                $svcNames[$id] = (string)$r[0]['ckup_service_name'];
            }
        }

        $money = function ($detailPrice, $catalogPrice) {
            $v = $detailPrice !== null && $detailPrice !== '' ? $detailPrice : $catalogPrice;
            return $v === null || $v === '' ? null : round((float)$v, 3);
        };
        $icode = function ($detailIcode, $catalogIcode) {
            $v = trim((string)$detailIcode) !== '' ? $detailIcode : $catalogIcode;
            return trim((string)$v) === '' ? null : substr(trim((string)$v), 0, 7);
        };
        $sheets = [];
        ksort($groups);
        foreach ($groups as $svc => $list) {
            $sheet = ['form_name' => 'CHECKUP' . (isset($svcNames[$svc]) ? '-' . $svcNames[$svc] : ''), 'profiles' => [], 'services' => [], 'orders' => []];
            foreach ($list as $d) {
                $code = (int)$d['ckup_prog_detail_items_code'];
                if ((int)$d['ckup_prog_detail_type_id'] === 3) {
                    $g = $subs[$code] ?? null;
                    if (!$g || empty($subItems[$code])) {
                        $skipped[] = ['item_name' => $d['item_name'], 'reason' => $g ? 'Lab Group ' . $code . ' ไม่มี Lab ที่เปิดใช้' : 'ไม่พบ Lab Group ' . $code . ' ใน HOSxP'];
                        continue;
                    }
                    $sheet['profiles'][] = $code;
                    $sheet['services'][] = ['PROFILE', $code, $g['lab_items_sub_group_name'], $money($d['ckup_prog_detail_price'], $g['group_price']), $icode($d['nondrug_icode'], $g['group_icode'])];
                    foreach ($subItems[$code] as $it) {
                        $sheet['orders'][(int)$it['lab_items_code']] = [(int)$it['lab_items_code'], $code, $it['lab_items_name'], $it['lab_items_normal_value']];
                    }
                } else {
                    $it = $labItems[$code] ?? null;
                    if (!$it) {
                        $skipped[] = ['item_name' => $d['item_name'], 'reason' => 'ไม่พบ Lab ' . $code . ' ใน HOSxP'];
                        continue;
                    }
                    $sheet['services'][] = ['ITEM', $code, $it['lab_items_name'], $money($d['ckup_prog_detail_price'], $it['service_price']), $icode($d['nondrug_icode'], $it['icode'])];
                    // Lab เดี่ยวที่อยู่ใน Lab Group ของใบเดียวกันแล้ว ไม่สั่งซ้ำ (PK = เลขใบ + lab_items_code)
                    $sheet['orders'] += [$code => [$code, null, $it['lab_items_name'], $it['lab_items_normal_value']]];
                }
            }
            if ($sheet['services']) {
                $sheets[] = $sheet;
            }
        }
        return [$sheets, array_keys($progs), $skipped];
    }

    /** ส่งใบนัดเข้า HOSxP (ฐานทดสอบ) ใบละครั้ง: ส่งซ้ำได้เมื่อลบชุดเดิมแล้ว */
    public static function sendBooking(int $bookingId, string $by): array
    {
        $lock = 'checkup_hxw_' . substr(sha1(App::config()['db']['name'] . '|' . $bookingId), 0, 24);
        if (!Db::lock($lock, 5)) {
            throw new ApiError('BUSY', 'กำลังส่งใบนัดนี้จากอีกเครื่อง กรุณารอสักครู่แล้วลองใหม่', 409);
        }
        try {
            return self::sendBookingLocked($bookingId, $by);
        } finally {
            Db::unlock($lock);
        }
    }

    private static function sendBookingLocked(int $bookingId, string $by): array
    {
        self::$colCache = [];
        $b = Booking::get($bookingId);
        if (!$b) {
            throw new ApiError('BOOKING_NOT_FOUND', 'ไม่พบใบนัดนี้', 404);
        }
        if ($b['status'] !== 'BOOKED') {
            throw new ApiError('BOOKING_NOT_ACTIVE', 'ใบนัดนี้ถูกยกเลิกหรือมารับบริการแล้ว', 409);
        }
        $sent = Db::one('SELECT oapp_id, ckup_pre_visit_id, db_name FROM checkup_hosxp_visit_write WHERE booking_id = ? AND deleted_at IS NULL', [$bookingId]);
        if ($sent) {
            throw new ApiError('ALREADY_SENT', 'ใบนัดนี้ส่งเข้า HOSxP แล้ว (oapp_id ' . $sent['oapp_id'] . ')', 409,
                ['oapp_id' => (int)$sent['oapp_id'], 'ckup_pre_visit_id' => (int)$sent['ckup_pre_visit_id'], 'database' => $sent['db_name']]);
        }
        $db = self::requireVisitWritable();
        [$p, $visit] = self::patientAndVisit((string)$b['hn'], $db);

        [$byDetail, $skipped, $pkgOf] = self::detailIdsOf($b['items']);
        [$sheets, $progs, $skipped] = self::planLabSheets($byDetail, $skipped, $pkgOf);
        if (!$progs) {
            throw new ApiError('NOTHING_TO_SEND', 'ไม่มีรายการในใบนัดที่ผูกกับ Package ของ HOSxP', 422, ['skipped' => $skipped]);
        }

        [$start, $end] = explode('-', (string)$b['slot_period']);
        $w = ['hn' => $b['hn'], 'date' => (string)$b['slot_date'], 'start' => $start . ':00', 'end' => $end . ':00'];
        // คิวใน opd_qs_slot ที่ใบนัดจองไว้ -> oapp.opd_qs_slot_id / opd_queue_slot_id (ใส่เมื่อฐานมีช่อง)
        $w['qs'] = HosxpSlots::oappFields(isset($b['qs_slot_id']) ? (int)$b['qs_slot_id'] : null, $b['qs_db'] ?? null);
        $out = self::writePreVisit($w, $sheets, $progs, $p, $visit, 'จองจากตู้ตรวจสุขภาพ เลขที่ใบนัด ' . $bookingId);

        self::logVisitWrite(['booking_id' => $bookingId, 'source' => 'BOOKING', 'hn' => $b['hn'], 'appt_date' => $w['date']], $db, $out, $by);
        Db::exec('UPDATE checkup_booking SET oapp_id = ? WHERE booking_id = ?', [$out['oapp_id'], $bookingId]);
        unset($out['nums'], $out['sids']);
        return ['booking_id' => $bookingId, 'database' => $db] + $out + ['skipped' => $skipped];
    }

    /** ค่าตั้งครบ + ฐานที่ต่ออยู่เขียนได้ + มีตารางครบ คืนชื่อฐาน */
    private static function requireVisitWritable(): string
    {
        self::visitSettings();
        // ตารางจดเลข (ฐานระบบตู้) ต้องมีช่องของ migration 015 ก่อนเขียน HOSxP ไม่งั้นเขียนแล้วจดไม่ได้ = ลบคืนไม่ได้
        try {
            Db::one('SELECT source, client, ref, appt_date FROM checkup_hosxp_visit_write WHERE 1 = 0');
        } catch (PDOException $e) {
            throw new ApiError('SCHEMA_OUTDATED', 'ฐานระบบตู้ยังไม่ได้อัปเดตโครงสร้าง (database/015_visit_write_direct.sql) กดอัปเดตโครงสร้างในแท็บการเชื่อมต่อก่อน', 503);
        }
        $db = self::currentDatabase();
        if (!self::writeAllowed($db)) {
            throw new ApiError('WRITE_NOT_ALLOWED', 'ฐาน ' . $db . ' ไม่อยู่ในรายชื่อฐานทดสอบที่อนุญาตให้เขียน (hosxp_direct.write_test_databases)', 403);
        }
        foreach (self::VISIT_TABLES as $t) {
            if (!self::hasTable($t)) {
                throw new ApiError('NO_TABLE', 'ฐาน ' . $db . ' ไม่มีตาราง ' . $t, 422);
            }
        }
        return $db;
    }

    /** ผู้ป่วยในฐานที่เขียน + visit ล่าสุด (oapp.vn ห้ามว่าง) */
    private static function patientAndVisit(string $hn, string $db): array
    {
        $p = self::one('SELECT hn, pttype FROM patient WHERE hn = ?', [$hn]);
        if (!$p) {
            throw new ApiError('PATIENT_NOT_FOUND', 'ไม่พบ HN ' . $hn . ' ในฐาน ' . $db, 404);
        }
        // oapp.vn ห้ามว่าง: ผูกกับ visit ล่าสุดของผู้ป่วย
        $visit = self::one('SELECT vn, vstdate FROM ovst WHERE hn = ? ORDER BY vstdate DESC, vn DESC LIMIT 1', [$hn]);
        if (!$visit) {
            throw new ApiError('NO_VISIT', 'HN ' . $hn . ' ยังไม่มี visit ใน ovst จึงผูกนัดไม่ได้', 422);
        }

        return [$p, $visit];
    }

    /**
     * เขียน oapp + ใบ Lab ล่วงหน้า + ckup_pre_visit ใน transaction เดียว (ใช้ร่วมทาง booking และ REST appointments)
     * $w = [hn, date Y-m-d, start H:i:s, end H:i:s] · คืน oapp_id, ckup_pre_visit_id, id_method (ของ oapp_id), id_methods (ทุกเลข), lab_orders, nums, sids
     */
    private static function writePreVisit(array $w, array $sheets, array $progs, array $p, array $visit, string $note): array
    {
        $cfg = self::visitSettings();
        $today = App::today();
        $time = date('H:i:s');
        $now = $today . ' ' . $time;
        $txt = function ($s, int $max) { return ($s = self::cleanText((string)$s, $max)) === '' ? null : $s; };
        $labNames = [];
        foreach ($sheets as $s) {
            foreach ($s['services'] as $sv) {
                $labNames[] = $sv[2];
            }
        }
        $w += ['depcode' => $cfg['depcode'] !== '' ? $cfg['depcode'] : null, 'doctor' => $cfg['doctor'] !== '' ? $cfg['doctor'] : null];

        return self::tx(function () use ($w, $cfg, $visit, $p, $sheets, $progs, $today, $time, $now, $txt, $note, $labNames) {
            // วิธีได้เลขของทุกช่อง (get_serialnumber / max+1) ช่องที่มีหลายเลขและได้ต่างวิธี = รวมด้วยจุลภาค
            $methods = ['oapp_id' => [], 'ckup_pre_lab_order_number' => [], 'ckup_pre_lab_order_service_id' => [], 'ckup_pre_visit_id' => []];
            [$oappId, $method] = self::nextId('oapp', 'oapp_id', 'oapp_id');
            $methods['oapp_id'][$method] = true;
            self::insertRow('oapp', [
                'oapp_id' => $oappId, 'hn' => $w['hn'], 'vn' => (string)$visit['vn'], 'vstdate' => substr((string)$visit['vstdate'], 0, 10),
                'nextdate' => $w['date'], 'nexttime' => $w['start'], 'nexttime_end' => $w['end'],
                'clinic' => $cfg['clinic'], 'depcode' => $w['depcode'], 'doctor' => $w['doctor'], 'app_user' => $cfg['staff'],
                'app_cause' => 'ตรวจสุขภาพตามสิทธิ์', 'note' => $note, 'lab_list_text' => $txt(implode(', ', $labNames), 2000),
                'oapp_status_id' => self::STATUS_NEW, 'entry_date' => $today, 'entry_time' => $time, 'update_datetime' => $now,
            ] + ($w['qs'] ?? []), ['oapp_id', 'hn', 'vn', 'nextdate', 'clinic']);

            $nums = $sids = $sheetOut = [];
            foreach ($sheets as $s) {
                [$num, $numMethod] = self::nextId('ckup_pre_lab_head', 'ckup_pre_lab_order_number', 'lab_order_number');
                $methods['ckup_pre_lab_order_number'][$numMethod] = true;
                self::insertRow('ckup_pre_lab_head', [
                    'ckup_pre_lab_order_number' => $num, 'hn' => $w['hn'], 'vn' => null, 'doctor_code' => $w['doctor'],
                    'order_date' => $today, 'order_time' => $time, 'department' => 'OPD', 'order_department' => $w['depcode'],
                    'form_name' => $txt($s['form_name'], 200), 'sub_group_list' => $s['profiles'] ? implode(',', $s['profiles']) : null,
                    'confirm_report' => 'N', 'oapp_id' => $oappId, 'nextdate' => $w['date'],
                    'hospital_department_id' => $cfg['hospital_department_id'] !== null ? (int)$cfg['hospital_department_id'] : null,
                ], ['ckup_pre_lab_order_number', 'hn']);
                foreach ($s['services'] as [$type, $code, $name, $price, $icode]) {
                    [$sid, $sidMethod] = self::nextId('ckup_pre_lab_order_service', 'ckup_pre_lab_order_service_id', 'ckup_pre_lab_order_service_id');
                    $methods['ckup_pre_lab_order_service_id'][$sidMethod] = true;
                    self::insertRow('ckup_pre_lab_order_service', [
                        'ckup_pre_lab_order_service_id' => $sid, 'ckup_pre_lab_order_number' => $num, 'lab_order_type' => $type,
                        'lab_code' => $code, 'lab_name' => $txt($name, 250), 'price' => $price, 'icode' => $icode, 'vn' => null, 'department' => 'OPD',
                    ], ['ckup_pre_lab_order_service_id', 'ckup_pre_lab_order_number']);
                    $sids[] = $sid;
                }
                foreach ($s['orders'] as [$code, $sub, $name, $normal]) {
                    self::insertRow('ckup_pre_lab_order', [
                        'ckup_pre_lab_order_number' => $num, 'lab_items_code' => $code, 'lab_items_sub_group_code' => $sub,
                        'confirm' => 'N', 'order_type' => 'A', 'staff' => $cfg['staff'],
                        'lab_items_name_ref' => $txt($name, 150), 'lab_items_normal_value_ref' => $txt($normal, 200),
                    ], ['ckup_pre_lab_order_number', 'lab_items_code']);
                }
                $nums[] = $num;
                $sheetOut[] = ['ckup_pre_lab_order_number' => $num, 'id_method' => $numMethod, 'form_name' => $txt($s['form_name'], 200),
                               'services' => count($s['services']), 'orders' => count($s['orders'])];
            }

            [$pvId, $pvMethod] = self::nextId('ckup_pre_visit', 'ckup_pre_visit_id', 'ckup_pre_visit_id');
            $methods['ckup_pre_visit_id'][$pvMethod] = true;
            self::insertRow('ckup_pre_visit', [
                'ckup_pre_visit_id' => $pvId, 'patient_hn' => $w['hn'], 'pttype' => trim((string)$p['pttype']) !== '' ? trim((string)$p['pttype']) : null,
                'ckup_pre_visit_vstdate' => $w['date'], 'ckup_pre_visit_vsttime' => $w['start'],
                'ckup_pre_visit_prog_id' => $progs[0], 'ckup_pre_visit_prog_list' => implode(',', $progs),
                'ckup_service_type_id' => (int)$cfg['service_type_id'], 'ckup_visit_status_type_id' => 1, // 1 = รอส่งตรวจ
                'ckup_pre_visit_add_date' => $today, 'ckup_pre_visit_depcode' => $w['depcode'], 'ckup_pre_visit_doctor' => $w['doctor'],
                'ckup_pre_visit_note' => $note, 'staff' => $cfg['staff'], 'last_update' => $now,
                'ckup_pre_lab_order_number' => $nums ? end($nums) : null, 'ckup_pre_lab_order_num_list' => $nums ? implode(',', $nums) : null,
                // ช่องเสริม (ไม่มีใน HOSxP มาตรฐาน เพิ่มด้วย tools/hosxp_pre_visit_oapp.php) ฐานที่ไม่มีช่องนี้ insertRow ข้ามให้เอง
                'oapp_id' => $oappId,
            ], ['ckup_pre_visit_id', 'patient_hn']);

            $idMethods = array_map(function (array $m) { return $m ? implode(',', array_keys($m)) : null; }, $methods);
            return ['oapp_id' => $oappId, 'ckup_pre_visit_id' => $pvId, 'id_method' => $method, 'id_methods' => $idMethods, 'lab_orders' => $sheetOut,
                    'nums' => $nums, 'sids' => $sids];
        }, 'บันทึกใบนัดลง HOSxP');
    }

    /** จดเลขทุกแถวที่เขียน (ลบคืนด้วยเลขเหล่านี้เท่านั้น) */
    private static function logVisitWrite(array $meta, string $db, array $out, string $by): void
    {
        Db::exec('INSERT INTO checkup_hosxp_visit_write (booking_id, source, client, ref, appt_date, db_name, hn, oapp_id, ckup_pre_visit_id,
                  lab_order_numbers, service_ids, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$meta['booking_id'] ?? null, $meta['source'], $meta['client'] ?? null, $meta['ref'] ?? null, $meta['appt_date'],
             $db, $meta['hn'], $out['oapp_id'], $out['ckup_pre_visit_id'], implode(',', $out['nums']), implode(',', $out['sids']), substr($by, 0, 50)]);
    }

    // ---------- ตู้ภายนอกส่งนัดด้วย JSON (REST POST /v1/appointments, v1.7.0 ผู้ใช้อนุมัติ 18/12/2569) ----------
    // ไม่ผ่านใบนัดของระบบตู้ ไม่ตรวจสิทธิ์ ไม่ตัดที่ว่าง (ตู้ภายนอกรับผิดชอบเอง) · รายการอ้างด้วย ckup_prog_detail_id
    // ราคา/icode จาก Package ของ HOSxP · เขียนชุดเดียวกับทาง booking (writePreVisit) จดแถว source = REST_DIRECT

    /**
     * $a = [hn, date Y-m-d, start H:i:s, end H:i:s, items int[], ref ?string, note ?string] (RestApi::appointment ตรวจรูปแบบแล้ว)
     */
    public static function sendAppointment(array $a, string $client): array
    {
        $db = self::currentDatabase();
        $lock = 'checkup_hxa_' . substr(sha1($db . '|' . $a['hn'] . '|' . $a['date']), 0, 24);
        if (!Db::lock($lock, 5)) {
            throw new ApiError('BUSY', 'กำลังส่งนัดของผู้ป่วยรายนี้จากอีกคำขอ กรุณารอสักครู่แล้วลองใหม่', 409);
        }
        try {
            return self::sendAppointmentLocked($a, $client);
        } finally {
            Db::unlock($lock);
        }
    }

    private static function sendAppointmentLocked(array $a, string $client): array
    {
        self::$colCache = [];
        $db = self::requireVisitWritable();
        $ref = $a['ref'] ?? null;
        if ($ref !== null) {
            $old = Db::one("SELECT oapp_id, ckup_pre_visit_id, db_name, hn, appt_date FROM checkup_hosxp_visit_write
                             WHERE source = 'REST_DIRECT' AND client = ? AND ref = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1", [$client, $ref]);
            if ($old && ((string)$old['hn'] !== (string)$a['hn'] || substr((string)$old['appt_date'], 0, 10) !== $a['date'])) {
                // ref ซ้ำแต่คนละนัด (เช่นตู้ตั้งเลขใหม่) ห้ามตอบ ALREADY_SENT เพราะตู้จะถือว่าสำเร็จ ทั้งที่ผู้ป่วยรายนี้ไม่มีนัด
                throw new ApiError('REF_CONFLICT', 'เลขอ้างอิง ' . $ref . ' ถูกใช้กับนัดอื่นของตู้เครื่องนี้แล้ว (ผู้ป่วยหรือวันนัดไม่ตรง) กรุณาใช้เลขอ้างอิงใหม่', 409);
            }
            if ($old) {
                throw new ApiError('ALREADY_SENT', 'เลขอ้างอิง ' . $ref . ' ส่งเข้า HOSxP แล้ว (oapp_id ' . $old['oapp_id'] . ')', 409,
                    ['oapp_id' => (int)$old['oapp_id'], 'ckup_pre_visit_id' => (int)$old['ckup_pre_visit_id'], 'database' => $old['db_name']]);
            }
        }
        $dup = Db::one("SELECT oapp_id FROM checkup_hosxp_visit_write
                         WHERE source = 'REST_DIRECT' AND db_name = ? AND hn = ? AND appt_date = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1",
            [$db, $a['hn'], $a['date']]);
        if ($dup) {
            throw new ApiError('DUPLICATE_APPOINTMENT', 'ผู้ป่วยรายนี้มีนัดวันที่ ' . $a['date'] . ' ที่ส่งจากตู้ภายนอกอยู่แล้ว (oapp_id ' . $dup['oapp_id'] . ')', 409,
                ['oapp_id' => (int)$dup['oapp_id']]);
        }
        [$p, $visit] = self::patientAndVisit((string)$a['hn'], $db);

        $ids = array_values(array_unique(array_map('intval', $a['items'])));
        $rows = self::rowsIn('SELECT d.ckup_prog_detail_id, d.ckup_prog_detail_type_id, d.ckup_prog_detail_items_code, g.ckup_prog_active
                                FROM ckup_prog_detail d LEFT JOIN ckup_prog g ON g.ckup_prog_id = d.ckup_prog_id
                               WHERE d.ckup_prog_detail_id IN ({in})', 'ckup_prog_detail_id', $ids);
        $bad = [];
        foreach ($ids as $id) {
            $r = $rows[$id][0] ?? null;
            if (!$r || strtoupper(trim((string)$r['ckup_prog_active'])) === 'N') {
                $bad[] = $id;
            }
        }
        if ($bad) {
            throw new ApiError('ITEM_NOT_IN_PACKAGE', 'รหัสรายการต่อไปนี้ไม่อยู่ใน Package ที่เปิดใช้ของ HOSxP ฐานนี้: ' . implode(', ', $bad), 422, ['items' => $bad]);
        }
        $names = self::catalogNames(array_map(function ($id) use ($rows) { return $rows[$id][0]; }, $ids));
        $byDetail = [];
        $first = [];
        $dupSkipped = [];
        foreach ($ids as $id) {
            $name = $names[$id] ?? ('รายการ ' . $id);
            // รายการเดียวกัน (ชนิด + รหัส) จากหลาย Package สั่ง/คิดเงินครั้งเดียว ใช้ตัวแรกที่ส่งมา
            $key = (int)$rows[$id][0]['ckup_prog_detail_type_id'] . ':' . (int)$rows[$id][0]['ckup_prog_detail_items_code'];
            if (isset($first[$key])) {
                $dupSkipped[] = ['item_name' => $name, 'reason' => 'ซ้ำกับรายการ ' . $first[$key] . ' (Package อื่น) สั่งครั้งเดียว'];
                continue;
            }
            $first[$key] = $id;
            $byDetail[$id] = $name;
        }
        [$sheets, $progs, $skipped] = self::planLabSheets($byDetail, $dupSkipped);
        if (!$sheets) {
            throw new ApiError('NOTHING_TO_SEND', 'ไม่มีรายการ Lab ที่สั่งได้ (X-Ray และค่าใช้จ่ายยังไม่ส่งทางนี้)', 422, ['skipped' => $skipped]);
        }

        // ทั้งข้อความผ่าน cleanText (ASCII + ไทยเท่านั้น ฐาน WIN874/tis620 รับได้) และไม่เกิน oapp.note varchar(250)
        $note = 'ส่งจากตู้ภายนอก ' . $client . ($ref !== null ? ' อ้างอิง ' . $ref : '');
        $extra = trim((string)($a['note'] ?? ''));
        $note = self::cleanText($extra !== '' ? $note . ' - ' . $extra : $note, 250);
        $w = ['hn' => $a['hn'], 'date' => $a['date'], 'start' => $a['start'], 'end' => $a['end']];
        $out = self::writePreVisit($w, $sheets, $progs, $p, $visit, $note);
        self::logVisitWrite(['source' => 'REST_DIRECT', 'client' => $client, 'ref' => $ref, 'hn' => $a['hn'], 'appt_date' => $a['date']],
            $db, $out, 'api:' . $client);
        unset($out['nums'], $out['sids']);
        return ['database' => $db, 'hn' => $a['hn'], 'date' => $a['date'], 'time_from' => substr($a['start'], 0, 5), 'time_to' => substr($a['end'], 0, 5)]
            + $out + ['skipped' => $skipped];
    }

    /** ชื่อรายการตามชนิดจากแคตตาล็อก HOSxP (ckup_prog_detail ไม่มีช่องชื่อ) คืน [ckup_prog_detail_id => ชื่อ] */
    private static function catalogNames(array $details): array
    {
        $def = [2 => ['lab_items', 'lab_items_code', 'lab_items_name'], 3 => ['lab_items_sub_group', 'lab_items_sub_group_code', 'lab_items_sub_group_name'],
                4 => ['xray_items', 'xray_items_code', 'xray_items_name']];
        $byType = [];
        foreach ($details as $d) {
            $byType[(int)$d['ckup_prog_detail_type_id']][] = (int)$d['ckup_prog_detail_items_code'];
        }
        $name = [];
        foreach ($byType as $type => $codes) {
            if (!isset($def[$type]) || !self::hasTable($def[$type][0])) {
                continue;
            }
            [$t, $c, $n] = $def[$type];
            foreach (self::rowsIn("SELECT $c, $n FROM $t WHERE $c IN ({in})", $c, $codes) as $code => $r) {
                $name[$type][(int)$code] = trim((string)$r[0][$n]);
            }
        }
        $out = [];
        foreach ($details as $d) {
            $v = $name[(int)$d['ckup_prog_detail_type_id']][(int)$d['ckup_prog_detail_items_code']] ?? '';
            if ($v !== '') {
                $out[(int)$d['ckup_prog_detail_id']] = $v;
            }
        }
        return $out;
    }

    /** ยกเลิกนัดที่ตู้ภายนอกเครื่องนี้ส่ง (เลขนัด + HN ต้องตรง) เฉพาะเมื่อ HOSxP ยังไม่เริ่มตรวจ ลบด้วยเลขที่จดไว้ */
    public static function cancelAppointment(int $oappId, string $hn, string $client): array
    {
        $log = Db::one("SELECT id FROM checkup_hosxp_visit_write
                         WHERE source = 'REST_DIRECT' AND client = ? AND oapp_id = ? AND hn = ? AND db_name = ? AND deleted_at IS NULL
                         ORDER BY id DESC LIMIT 1", [$client, $oappId, $hn, self::currentDatabase()]);
        if (!$log) {
            throw new ApiError('APPOINTMENT_NOT_FOUND', 'ไม่พบนัดนี้ที่ตู้เครื่องนี้ส่งให้ผู้ป่วยรายนี้ หรือยกเลิกไปแล้ว', 404);
        }
        try {
            $r = self::deleteVisitWrite((int)$log['id'], 'api:' . $client, true);
        } catch (ApiError $e) {
            if ($e->errCode === 'PRE_VISIT_STARTED') {
                throw new ApiError('VISIT_STARTED', 'HOSxP เริ่มตรวจหรือลงทะเบียนนัดนี้แล้ว ยกเลิกทาง API ไม่ได้ กรุณาติดต่อเจ้าหน้าที่', 409);
            }
            throw $e;
        }
        return ['oapp_id' => $oappId] + $r;
    }


    /** SQL เพิ่มช่อง ckup_pre_visit.oapp_id (ให้ทีม HOSxP พิจารณาก่อนใช้กับฐานจริง) */
    public static function preVisitOappSql(string $driver): array
    {
        return $driver === 'pgsql'
            ? ['ALTER TABLE ckup_pre_visit ADD COLUMN IF NOT EXISTS oapp_id integer NULL',
               'CREATE INDEX IF NOT EXISTS ix_ckup_pre_visit_oapp_id ON ckup_pre_visit (oapp_id)']
            : ['ALTER TABLE ckup_pre_visit ADD COLUMN oapp_id INT NULL, ADD INDEX ix_ckup_pre_visit_oapp_id (oapp_id)'];
    }

    /**
     * เพิ่มช่อง ckup_pre_visit.oapp_id ในฐานทดสอบ (write_test_databases เท่านั้น) แล้วเติมเลขนัดให้ชุดที่ระบบตู้เคยส่ง
     * เติมตามเลขที่จดไว้ใน checkup_hosxp_visit_write เท่านั้น (ckup_pre_visit_id + hn และช่องยังว่าง)
     */
    public static function addPreVisitOappColumn(): array
    {
        $db = self::currentDatabase();
        if (!self::writeAllowed($db)) {
            throw new ApiError('WRITE_NOT_ALLOWED', 'ฐาน ' . $db . ' ไม่อยู่ใน write_test_databases ไม่เพิ่มช่องให้', 403);
        }
        if (!self::hasTable('ckup_pre_visit')) {
            throw new ApiError('NO_TABLE', 'ฐานนี้ไม่มีตาราง ckup_pre_visit', 422);
        }
        $added = false;
        if (!in_array('oapp_id', self::columns('ckup_pre_visit'), true)) {
            foreach (self::preVisitOappSql(self::driver()) as $sql) {
                self::pdo()->exec($sql);
            }
            $added = true;
        }
        $logs = Db::all('SELECT hn, oapp_id, ckup_pre_visit_id FROM checkup_hosxp_visit_write WHERE db_name = ? AND deleted_at IS NULL ORDER BY id', [$db]);
        $filled = self::tx(function () use ($logs) {
            $n = 0;
            $st = self::pdo()->prepare('UPDATE ckup_pre_visit SET oapp_id = ? WHERE ckup_pre_visit_id = ? AND patient_hn = ? AND oapp_id IS NULL');
            foreach ($logs as $l) {
                $st->execute([(int)$l['oapp_id'], (int)$l['ckup_pre_visit_id'], $l['hn']]);
                $n += $st->rowCount();
            }
            return $n;
        }, 'เติมเลขนัดใน ckup_pre_visit');
        self::$colCache = [];
        return ['database' => $db, 'column_added' => $added, 'filled' => $filled, 'sent_sets' => count($logs)];
    }

    /** ลบชุดที่ส่งไว้ (ตามเลขที่จดไว้เท่านั้น) แล้วส่งใบนัดเดิมใหม่ได้ */
    /**
     * $onlyIfNotStarted (ยกเลิกจากหน้านัดตรวจสุขภาพ): ลบเฉพาะเมื่อ HOSxP ยังไม่ทำต่อ เช็กในธุรกรรมเดียวกับการลบ
     * ใบเตรียมตรวจต้องยังอยู่และสถานะรอตรวจ ไม่มี ckup_ovst_id · ใบ Lab ไม่มี vn · oapp ยังไม่มี visit_vn (ถ้าฐานมีช่องนี้)
     * ไม่ครบตามที่จดไว้ = ถือว่าเริ่มตรวจแล้ว ย้อนทั้งหมด (PRE_VISIT_STARTED)
     */
    public static function deleteVisitWrite(int $logId, string $by, bool $onlyIfNotStarted = false): array
    {
        $log = Db::one('SELECT id, booking_id, db_name, hn, oapp_id, ckup_pre_visit_id, lab_order_numbers, service_ids, deleted_at
                          FROM checkup_hosxp_visit_write WHERE id = ?', [$logId]);
        if (!$log || $log['deleted_at'] !== null) {
            throw new ApiError('NOT_FOUND', 'ไม่พบรายการที่ส่งเข้า HOSxP นี้ หรือถูกลบไปแล้ว', 404);
        }
        $db = self::currentDatabase();
        if ($db !== $log['db_name'] || !self::writeAllowed($db)) {
            throw new ApiError('WRITE_NOT_ALLOWED', 'ชุดนี้เขียนไว้ในฐาน ' . $log['db_name'] . ' แต่ตอนนี้ต่อฐาน ' . $db . ' อยู่ จึงไม่ลบ', 403);
        }
        $ints = function ($csv) { return array_values(array_filter(array_map('intval', explode(',', (string)$csv)))); };
        $nums = $ints($log['lab_order_numbers']);
        $sids = $ints($log['service_ids']);
        $hn = (string)$log['hn'];
        $oappVisitVn = $onlyIfNotStarted && in_array('visit_vn', self::columns('oapp'), true);
        $n = self::tx(function () use ($log, $nums, $sids, $hn, $onlyIfNotStarted, $oappVisitVn) {
            $run = function (string $sql, array $p) {
                $st = self::pdo()->prepare($sql);
                $st->execute($p);
                return $st->rowCount();
            };
            $q = function (array $ids) { return implode(',', array_fill(0, count($ids), '?')); };
            if ($onlyIfNotStarted) {
                $started = function () { throw new ApiError('PRE_VISIT_STARTED', 'HOSxP เริ่มตรวจ ลงทะเบียน หรือเปิด visit ของนัดนี้แล้ว ยกเลิกจากหน้านี้ไม่ได้ กรุณาดำเนินการในหน้าจอ HOSxP', 409); };
                $sel = function (string $sql, array $p) {
                    $st = self::pdo()->prepare($sql);
                    $st->execute($p);
                    return $st->fetchAll();
                };
                // เช็กทั้งหมดก่อนลบแถวแรก: ตาราง HOSxP บน MySQL มักเป็น MyISAM ย้อนธุรกรรมไม่ได้ (FOR UPDATE ล็อกได้บน PG/InnoDB)
                $pv = $sel('SELECT ckup_visit_status_type_id, ckup_ovst_id FROM ckup_pre_visit WHERE ckup_pre_visit_id = ? AND patient_hn = ? FOR UPDATE',
                    [(int)$log['ckup_pre_visit_id'], $hn]);
                if (count($pv) !== 1 || (int)$pv[0]['ckup_visit_status_type_id'] > 1 || (int)$pv[0]['ckup_ovst_id'] > 0) {
                    $started(); // ใบเตรียมตรวจหาย = HOSxP ลงทะเบียน/ลบไปแล้ว ไม่แตะนัด oapp
                }
                if ($nums) {
                    $heads = $sel('SELECT vn FROM ckup_pre_lab_head WHERE ckup_pre_lab_order_number IN (' . $q($nums) . ') AND hn = ? FOR UPDATE', array_merge($nums, [$hn]));
                    if (count($heads) !== count($nums) || array_filter($heads, function ($h) { return trim((string)$h['vn']) !== ''; })) {
                        $started();
                    }
                }
                if ($oappVisitVn && $sel("SELECT oapp_id FROM oapp WHERE oapp_id = ? AND visit_vn IS NOT NULL AND visit_vn <> ''", [(int)$log['oapp_id']])) {
                    $started();
                }
                // ลบพร้อมเงื่อนไขซ้ำใน WHERE: ถ้า HOSxP เปิด visit ระหว่างนี้ แถวนั้นไม่ถูกลบ (และย้อนทั้งชุดเมื่อฐานรองรับ)
                if ($run('DELETE FROM ckup_pre_visit WHERE ckup_pre_visit_id = ? AND patient_hn = ? AND COALESCE(ckup_visit_status_type_id, 1) <= 1 AND COALESCE(ckup_ovst_id, 0) = 0',
                        [(int)$log['ckup_pre_visit_id'], $hn]) !== 1) {
                    $started();
                }
                if ($nums && $run("DELETE FROM ckup_pre_lab_head WHERE ckup_pre_lab_order_number IN (" . $q($nums) . ") AND hn = ? AND (vn IS NULL OR vn = '')",
                        array_merge($nums, [$hn])) !== count($nums)) {
                    $started();
                }
            }
            $n = ['ckup_pre_lab_order_service' => 0, 'ckup_pre_lab_order' => 0, 'ckup_pre_lab_head' => 0];
            if ($nums) {
                if ($sids) {
                    $n['ckup_pre_lab_order_service'] = $run('DELETE FROM ckup_pre_lab_order_service WHERE ckup_pre_lab_order_service_id IN (' . $q($sids)
                        . ') AND ckup_pre_lab_order_number IN (' . $q($nums) . ')', array_merge($sids, $nums));
                }
                $n['ckup_pre_lab_order'] = $run('DELETE FROM ckup_pre_lab_order WHERE ckup_pre_lab_order_number IN (' . $q($nums) . ')', $nums);
                $n['ckup_pre_lab_head'] = $onlyIfNotStarted ? count($nums) : $run('DELETE FROM ckup_pre_lab_head WHERE ckup_pre_lab_order_number IN (' . $q($nums) . ') AND hn = ?', array_merge($nums, [$hn]));
            }
            $n['ckup_pre_visit'] = $onlyIfNotStarted ? 1 : $run('DELETE FROM ckup_pre_visit WHERE ckup_pre_visit_id = ? AND patient_hn = ?', [(int)$log['ckup_pre_visit_id'], $hn]);
            $n['oapp'] = $run('DELETE FROM oapp WHERE oapp_id = ? AND hn = ?', [(int)$log['oapp_id'], $hn]);
            if ($n['ckup_pre_lab_head'] > count($nums) || $n['ckup_pre_lab_order_service'] > count($sids) || $n['ckup_pre_visit'] > 1 || $n['oapp'] > 1) {
                throw new ApiError('DELETE_MISMATCH', 'จำนวนแถวที่จะลบไม่ตรงกับที่จดไว้ ยกเลิกการลบ', 409, ['rows' => $n]);
            }
            return $n;
        }, 'ลบใบนัดที่ส่งเข้า HOSxP');
        Db::exec('UPDATE checkup_hosxp_visit_write SET deleted_at = NOW(), deleted_by = ? WHERE id = ?', [substr($by, 0, 50), $logId]);
        if ($log['booking_id'] === null) { // ส่งจากตู้ภายนอก (REST appointments) ไม่มีใบนัดในระบบตู้
            return ['deleted' => $n, 'booking_id' => null];
        }
        Db::exec('UPDATE checkup_booking SET oapp_id = NULL WHERE booking_id = ? AND oapp_id = ?', [(int)$log['booking_id'], (int)$log['oapp_id']]);
        return ['deleted' => $n, 'booking_id' => (int)$log['booking_id']];
    }

    // ---------- ยืนยันนัดตรวจสุขภาพ: ช่องยืนยันของ oapp (ผู้ใช้อนุมัติ 18/12/2569) เฉพาะ write_test_databases ----------

    public const CONFIRM_METHOD = 'Kiosk-CheckUP'; // oapp_confirm_method varchar(15)

    /**
     * ยืนยันนัดของ ckup_pre_visit_id ใน $rows (รูปแบบ Hosxp::preVisits ที่อ่านจากฐานเดียวกับที่เขียน)
     * เขียน oapp.oapp_confirm_type_id = 1 + เวลา + วิธี + ผู้ยืนยัน แล้วจดค่าเดิมใน checkup_previsit_confirm (ธุรกรรมเดียวกันต่อนัด)
     * ข้าม: ไม่มีใบนัด oapp · ยืนยันแล้ว · นัดยกเลิก/มารับบริการแล้ว · HOSxP เริ่มตรวจแล้ว
     * $method = CLICK (กดในหน้าจอ) | SCAN (ยิงบาร์โค้ด HN)
     */
    public static function confirmPreVisits(array $rows, string $by, string $method): array
    {
        $db = self::currentDatabase();
        if (!self::writeAllowed($db)) {
            throw new ApiError('WRITE_NOT_ALLOWED', 'ฐาน ' . $db . ' ยังไม่อนุมัติให้ระบบตู้บันทึกนัด (ไม่อยู่ใน write_test_databases)', 403);
        }
        $cols = self::columns('oapp');
        foreach (['oapp_confirm_type_id', 'oapp_confirm_datetime'] as $need) {
            if (!in_array($need, $cols, true)) {
                throw new ApiError('NO_CONFIRM_FIELDS', 'ตาราง oapp ของฐาน ' . $db . ' ไม่มีช่อง ' . $need . ' จึงยืนยันนัดไม่ได้', 422);
            }
        }
        $hasMethod = in_array('oapp_confirm_method', $cols, true);
        $hasNote = in_array('oapp_confirm_note', $cols, true);
        $now = date('Y-m-d H:i:s');
        $note = self::cleanText('ยืนยันโดย ' . preg_replace('/^staff:/', '', $by) . ($method === 'SCAN' ? ' (ยิงบาร์โค้ด HN)' : ''), 150);
        $done = [];
        $skipped = [];
        foreach ($rows as $r) {
            $skip = function (string $code, string $msg) use ($r, &$skipped) {
                $skipped[] = ['pre_visit_id' => $r['pre_visit_id'], 'hn' => $r['hn'], 'reason' => $code, 'message' => $msg];
            };
            if (!$r['oapp_id']) {
                $skip('NO_OAPP', 'นัดนี้ไม่มีใบนัด oapp ใน HOSxP');
                continue;
            }
            if ($r['confirmed'] === true) {
                $skip('ALREADY', 'ยืนยันไว้แล้ว');
                continue;
            }
            if (in_array($r['oapp_status_id'], [2, 3, 4], true)) {
                $skip('OAPP_CLOSED', $r['oapp_status_id'] === 4 ? 'นัดถูกยกเลิกแล้ว' : ($r['oapp_status_id'] === 2 ? 'มารับบริการแล้ว' : 'ไม่มาตามนัด'));
                continue;
            }
            if (($r['status_id'] ?? 1) > 1 || $r['ovst_id']) {
                $skip('PRE_VISIT_STARTED', 'HOSxP เริ่มตรวจแล้ว');
                continue;
            }
            $logId = self::tx(function () use ($r, $db, $by, $method, $now, $note, $hasMethod, $hasNote) {
                $pdo = self::pdo();
                $sel = $pdo->prepare('SELECT oapp_confirm_type_id, oapp_confirm_datetime' . ($hasMethod ? ', oapp_confirm_method' : '') . ($hasNote ? ', oapp_confirm_note' : '')
                    . ' FROM oapp WHERE oapp_id = ? AND hn = ? FOR UPDATE');
                $sel->execute([(int)$r['oapp_id'], $r['hn']]);
                $old = $sel->fetch();
                if (!$old || (int)$old['oapp_confirm_type_id'] === 1) {
                    return null; // ใบนัดหาย / มีคนยืนยันไปก่อนระหว่างนี้
                }
                $set = 'oapp_confirm_type_id = 1, oapp_confirm_datetime = ?' . ($hasMethod ? ', oapp_confirm_method = ?' : '') . ($hasNote ? ', oapp_confirm_note = ?' : '');
                $p = array_merge([$now], $hasMethod ? [self::CONFIRM_METHOD] : [], $hasNote ? [$note] : [], [(int)$r['oapp_id'], $r['hn']]);
                $up = $pdo->prepare("UPDATE oapp SET $set WHERE oapp_id = ? AND hn = ? AND COALESCE(oapp_confirm_type_id, 0) <> 1");
                $up->execute($p);
                if ($up->rowCount() !== 1) {
                    return null;
                }
                Db::exec('INSERT INTO checkup_previsit_confirm (db_name, ckup_pre_visit_id, oapp_id, hn, method, set_datetime, prev_confirm_type_id, prev_confirm_datetime,
                                 prev_confirm_method, prev_confirm_note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$db, (int)$r['pre_visit_id'], (int)$r['oapp_id'], $r['hn'], $method, $now,
                     $old['oapp_confirm_type_id'] === null ? null : (int)$old['oapp_confirm_type_id'], $old['oapp_confirm_datetime'] ?: null,
                     $old['oapp_confirm_method'] ?? null, $old['oapp_confirm_note'] ?? null, $by]);
                return (int)Db::pdo()->lastInsertId();
            }, 'ยืนยันนัด');
            if ($logId === null) {
                $skip('ALREADY', 'ยืนยันไว้แล้ว หรือใบนัดเปลี่ยนไประหว่างนี้');
                continue;
            }
            $done[] = ['pre_visit_id' => $r['pre_visit_id'], 'hn' => $r['hn'], 'oapp_id' => $r['oapp_id'], 'log_id' => (int)$logId, 'confirmed_at' => substr($now, 0, 16)];
        }
        return ['database' => $db, 'confirmed' => $done, 'skipped' => $skipped];
    }

    /** ยกเลิกการยืนยันตามเลขที่จด: คืนค่าเดิมเฉพาะเมื่อช่องยืนยันใน oapp ยังเป็นค่าที่ระบบตู้เขียน (HOSxP ยังไม่ได้แก้ต่อ) */
    public static function undoConfirm(array $logIds, string $by): array
    {
        $db = self::currentDatabase();
        if (!self::writeAllowed($db)) {
            throw new ApiError('WRITE_NOT_ALLOWED', 'ฐาน ' . $db . ' ยังไม่อนุมัติให้ระบบตู้บันทึกนัด (ไม่อยู่ใน write_test_databases)', 403);
        }
        $cols = self::columns('oapp');
        $hasMethod = in_array('oapp_confirm_method', $cols, true);
        $hasNote = in_array('oapp_confirm_note', $cols, true);
        $undone = [];
        $skipped = [];
        foreach (array_values(array_unique(array_map('intval', $logIds))) as $id) {
            $log = Db::one('SELECT * FROM checkup_previsit_confirm WHERE id = ?', [$id]);
            if (!$log || $log['undone_at'] !== null) {
                $skipped[] = ['log_id' => $id, 'reason' => 'NOT_FOUND', 'message' => 'ไม่พบการยืนยันนี้ หรือยกเลิกไปแล้ว'];
                continue;
            }
            if ($log['db_name'] !== $db) {
                $skipped[] = ['log_id' => $id, 'reason' => 'WRITE_NOT_ALLOWED', 'message' => 'ยืนยันไว้ในฐาน ' . $log['db_name'] . ' ไม่ใช่ฐานที่ต่ออยู่'];
                continue;
            }
            $ok = self::tx(function () use ($log, $by, $hasMethod, $hasNote) {
                $set = 'oapp_confirm_type_id = ?, oapp_confirm_datetime = ?' . ($hasMethod ? ', oapp_confirm_method = ?' : '') . ($hasNote ? ', oapp_confirm_note = ?' : '');
                $p = array_merge([$log['prev_confirm_type_id'], $log['prev_confirm_datetime']], $hasMethod ? [$log['prev_confirm_method']] : [], $hasNote ? [$log['prev_confirm_note']] : [],
                    [(int)$log['oapp_id'], $log['hn'], $log['set_datetime']]);
                $up = self::pdo()->prepare("UPDATE oapp SET $set WHERE oapp_id = ? AND hn = ? AND oapp_confirm_type_id = 1 AND oapp_confirm_datetime = ?");
                $up->execute($p);
                if ($up->rowCount() !== 1) {
                    return false;
                }
                Db::exec('UPDATE checkup_previsit_confirm SET undone_at = CURRENT_TIMESTAMP, undone_by = ? WHERE id = ?', [$by, (int)$log['id']]);
                return true;
            }, 'ยกเลิกการยืนยันนัด');
            if ($ok) {
                $undone[] = ['log_id' => (int)$log['id'], 'pre_visit_id' => (int)$log['ckup_pre_visit_id'], 'hn' => (string)$log['hn']];
            } else {
                $skipped[] = ['log_id' => (int)$log['id'], 'reason' => 'CHANGED_IN_HOSXP', 'message' => 'HOSxP แก้การยืนยันของนัดนี้ไปแล้ว จึงไม่คืนค่า'];
            }
        }
        return ['database' => $db, 'undone' => $undone, 'skipped' => $skipped];
    }

    public static function visitWriteLog(): array
    {
        return Db::all('SELECT id, booking_id, db_name, hn, oapp_id, ckup_pre_visit_id, lab_order_numbers, created_by, created_at, deleted_at, deleted_by
                          FROM checkup_hosxp_visit_write ORDER BY id DESC LIMIT 50');
    }
}
