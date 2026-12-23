<?php
// ตั้งค่าครั้งแรกจากหน้าเว็บ (ผู้ใช้ขอ 22/12/2569 หลังลงเครื่องใหม่แล้วล็อกอินไม่ได้เพราะยังไม่มีตาราง checkup_)
// เปิดได้เฉพาะ 2 เงื่อนไขพร้อมกัน:
//   1. ต่อจากเครื่องเซิร์ฟเวอร์เอง (127.0.0.1 / ::1) ไม่ผ่าน proxy  -> เครื่องอื่นใน LAN สร้างบัญชีแอดมินแทนไม่ได้
//   2. ฐานยังไม่มีตาราง checkup_staff หรือยังไม่มีบัญชีเจ้าหน้าที่ที่ใช้งานได้  -> มีบัญชีแรกแล้วปิดถาวร
//   (ต่อฐานไม่ได้ก็เปิดได้ แต่ไม่ใช่ถ้าเคยตั้งค่าเสร็จแล้ว: ไฟล์ api/keys/setup_done กันฐานล่มชั่วคราวแล้วหน้าตั้งค่าเปิดให้เปลี่ยนฐาน)
// ทำได้แค่: ตั้งค่าฐาน 'db' (DbSettings ต้องต่อสำเร็จ) · สร้างตาราง checkup_ ในฐานนั้น (Schema::upgrade ตัวเดียวกับ init_db ไม่แตะตาราง HOSxP)
// และสร้างบัญชีเจ้าหน้าที่คนแรก (แล้วล็อกอินให้)

class Setup
{
    /** ต่อจากเครื่องเซิร์ฟเวอร์เองหรือไม่ (มี header ของ proxy = ไม่นับ) */
    public static function isLocal(?array $server = null): bool
    {
        $s = $server ?? $_SERVER;
        if (!empty($s['HTTP_X_FORWARDED_FOR']) || !empty($s['HTTP_FORWARDED']) || !empty($s['HTTP_X_REAL_IP'])) {
            return false;
        }
        return in_array((string)($s['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true);
    }

    /** ไฟล์บอกว่าตั้งค่าครั้งแรกเสร็จแล้ว ('' = ไม่ใช้ ชุดทดสอบ) */
    public static function donePath(): string
    {
        return DbSettings::dir() === '' ? '' : DbSettings::dir() . '/setup_done';
    }

    public static function isDone(): bool
    {
        $p = self::donePath();
        return $p !== '' && is_file($p);
    }

    private static function markDone(): void
    {
        $p = self::donePath();
        if ($p === '' || is_file($p)) {
            return;
        }
        if (!is_dir(dirname($p))) {
            @mkdir(dirname($p), 0700, true);
        }
        @file_put_contents($p, date('Y-m-d H:i:s') . "\n");
    }

    /**
     * needed = ต้องตั้งค่าครั้งแรก · step = DB (ต่อฐานไม่ได้) / TABLES (ยังไม่มีตาราง) / STAFF (มีตารางแต่ยังไม่มีบัญชี) / null
     * เคยตั้งค่าเสร็จแล้ว (setup_done) + ต่อฐานไม่ได้ = needed false + error (ฐานล่ม ไม่ใช่ตั้งค่าใหม่)
     */
    public static function status(?array $server = null): array
    {
        $c = App::config()['db'];
        $out = ['needed' => false, 'step' => null, 'local' => self::isLocal($server),
            'db' => (string)($c['name'] ?? ''), 'driver' => Db::isPg() ? 'PostgreSQL' : 'MySQL', 'error' => null,
            'source' => ($c['source'] ?? '') === 'screen' ? 'screen' : 'config'];
        try {
            Db::pdo();
        } catch (ApiError $e) {
            $out['error'] = $e->getMessage();
            if (!self::isDone() && DbSettings::path() !== '') {
                $out['needed'] = true;
                $out['step'] = 'DB';
                // หน้าตั้งค่าครั้งแรกมีฟอร์มแก้ค่าฐานให้แล้ว ไม่ต้องบอกให้ไปแก้ config.php
                $out['error'] = str_replace(' (แก้ค่า db ใน api\\config.php แล้วลองใหม่)', '', $out['error']);
            }
            return $out;
        }
        if (!self::staffTableExists()) {
            $out['needed'] = true;
            $out['step'] = 'TABLES';
        } elseif ((int)(Db::one('SELECT COUNT(*) AS n FROM checkup_staff WHERE active = 1')['n'] ?? 0) === 0) {
            $out['needed'] = true;
            $out['step'] = 'STAFF';
        } else {
            self::markDone(); // ระบบที่ใช้งานอยู่แล้ว (ลงก่อนมีไฟล์นี้) ก็ปิดถาวรเหมือนกัน
        }
        return $out;
    }

    /** ค่าฐานปัจจุบันสำหรับฟอร์ม (ไม่มีรหัสผ่าน) เฉพาะเครื่องเซิร์ฟเวอร์ที่ยังตั้งค่าไม่เสร็จ */
    public static function dbForm(): array
    {
        self::guard(true);
        return DbSettings::form();
    }

    /** ตั้งค่าฐาน 'db' ต้องต่อได้ก่อนบันทึก คืนสถานะใหม่ (ขั้นต่อไป TABLES / STAFF) */
    public static function saveDb(array $in): array
    {
        self::guard(true);
        DbSettings::save($in, 'setup@localhost');
        return self::status();
    }

    /** สร้างตาราง checkup_ ที่ยังไม่มี (ทำซ้ำได้) */
    public static function createTables(): array
    {
        self::guard(false);
        try {
            $r = Schema::upgrade();
        } catch (PDOException $e) {
            throw new ApiError('SCHEMA_UPGRADE', 'สร้างตารางไม่สำเร็จ ผู้ใช้ฐานข้อมูลอาจไม่มีสิทธิ์สร้างตาราง: ' . $e->getMessage(), 500);
        }
        error_log('[checkup] setup: created tables ' . implode(',', $r['created_tables']) . ' in ' . (App::config()['db']['name'] ?? ''));
        return ['result' => $r, 'status' => self::status()];
    }

    /** สร้างบัญชีเจ้าหน้าที่คนแรก แล้วล็อกอินให้ (หลังจากนี้หน้าตั้งค่าครั้งแรกปิด) */
    public static function createStaff(array $in, array &$session): array
    {
        $st = self::guard(false);
        if ($st['step'] !== 'STAFF') {
            throw new ApiError('SETUP_TABLES_FIRST', 'ต้องสร้างตารางของระบบก่อน', 409);
        }
        $username = trim(App::str($in, 'username'));
        $password = (string)($in['password'] ?? '');
        $confirm = (string)($in['password_confirm'] ?? '');
        $name = trim(App::str($in, 'display_name'));
        $errors = [];
        if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
            $errors['username'] = 'ชื่อผู้ใช้ใช้ได้เฉพาะ A-Z a-z 0-9 . _ - ยาว 3-50 ตัว';
        }
        if (strlen($password) < 8) {
            $errors['password'] = 'รหัสผ่านอย่างน้อย 8 ตัว';
        } elseif ($password !== $confirm) {
            $errors['password_confirm'] = 'พิมพ์รหัสผ่านซ้ำไม่ตรงกัน';
        }
        if (mb_strlen($name) > 100) {
            $errors['display_name'] = 'ชื่อที่แสดงยาวได้ไม่เกิน 100 ตัว';
        }
        if ($errors) {
            throw new ApiError('VALIDATION', reset($errors), 422, ['fields' => $errors]);
        }
        if (!Db::lock('checkup_setup', 5)) {
            throw new ApiError('BUSY', 'มีการตั้งค่าอยู่ กรุณาลองใหม่', 409);
        }
        try {
            // ตรวจซ้ำหลังได้ล็อก กันสองหน้าต่างสร้างบัญชีแรกพร้อมกัน
            if ((int)(Db::one('SELECT COUNT(*) AS n FROM checkup_staff WHERE active = 1')['n'] ?? 0) > 0) {
                throw new ApiError('SETUP_CLOSED', 'มีบัญชีเจ้าหน้าที่แล้ว ให้เข้าสู่ระบบตามปกติ', 409);
            }
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $row = Db::one('SELECT staff_id FROM checkup_staff WHERE username = ?', [$username]);
            if ($row) { // บัญชีเดิมที่ถูกปิด: เปิดใหม่ด้วยรหัสนี้
                Db::exec('UPDATE checkup_staff SET password_hash = ?, display_name = ?, active = 1 WHERE staff_id = ?', [$hash, $name !== '' ? $name : $username, (int)$row['staff_id']]);
                $id = (int)$row['staff_id'];
            } else {
                Db::exec('INSERT INTO checkup_staff (username, password_hash, display_name) VALUES (?, ?, ?)', [$username, $hash, $name !== '' ? $name : $username]);
                $id = (int)Db::one('SELECT staff_id FROM checkup_staff WHERE username = ?', [$username])['staff_id'];
            }
        } finally {
            Db::unlock('checkup_setup');
        }
        error_log('[checkup] setup: first staff account ' . $username);
        self::markDone();
        unset($session['bms']);
        $session['staff'] = ['staff_id' => $id, 'username' => $username, 'display_name' => $name !== '' ? $name : $username, 'source' => 'password'];
        return $session['staff'];
    }

    /** เปิดได้เมื่อ ต่อจากเครื่องเซิร์ฟเวอร์ + ยังต้องตั้งค่าครั้งแรก · $dbStep = ตั้งค่าฐาน (ทำได้แม้ต่อฐานไม่ได้) */
    private static function guard(bool $dbStep): array
    {
        $st = self::status();
        if ($st['error'] !== null && !($dbStep && $st['needed'])) {
            throw new ApiError('DB_CONNECT', $st['error'], 503);
        }
        if (!$st['needed']) {
            throw new ApiError('SETUP_CLOSED', 'ตั้งค่าครั้งแรกเสร็จแล้ว ให้เข้าสู่ระบบตามปกติ', 409);
        }
        if (!$st['local']) {
            throw new ApiError('SETUP_LOCAL_ONLY', 'ตั้งค่าครั้งแรกได้จากเครื่องเซิร์ฟเวอร์เท่านั้น (เปิด http://localhost:<พอร์ต>/ ที่เครื่องที่ลงโปรแกรม)', 403);
        }
        return $st;
    }

    private static function staffTableExists(): bool
    {
        try {
            Db::one('SELECT staff_id FROM checkup_staff WHERE 1 = 0');
            return true;
        } catch (PDOException $e) {
            if (Db::explain($e)) { // ตาราง checkup_ ไม่มี
                return false;
            }
            throw $e;
        }
    }
}
