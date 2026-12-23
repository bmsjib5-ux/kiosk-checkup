<?php
// ล็อกอินเจ้าหน้าที่ เก็บใน PHP session ส่ง $session เป็น reference เพื่อทดสอบได้
//  - ชื่อผู้ใช้/รหัสผ่าน (checkup_staff) -> อ่าน HOSxP ฐานตรงเหมือนตู้
//  - BMS Session (เปิดจาก HOSxP) -> อ่าน HOSxP ผ่าน /api/sql ของ BMS Session

class Auth
{
    public static function login(string $username, #[\SensitiveParameter] string $password, array &$session): array
    {
        $row = Db::one('SELECT staff_id, username, password_hash, display_name FROM checkup_staff WHERE username = ? AND active = 1', [trim($username)]);
        if (!$row || !password_verify($password, $row['password_hash'])) {
            usleep(300000); // ชะลอการเดารหัสผ่าน
            throw new ApiError('AUTH_FAILED', 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง', 401);
        }
        unset($session['bms']);
        $session['staff'] = ['staff_id' => (int)$row['staff_id'], 'username' => $row['username'], 'display_name' => $row['display_name'], 'source' => 'password'];
        return $session['staff'];
    }

    /**
     * ยืนยันตัวซ้ำก่อนทำเรื่องที่กระทบทั้งระบบ (เปลี่ยนฐาน HOSxP ตรง) ด้วยรหัสผ่านบัญชีระบบของผู้ที่ล็อกอินอยู่
     * บัญชี BMS Session ไม่มีรหัสผ่านในระบบนี้ จึงทำไม่ได้
     */
    public static function confirmPassword(array $user, #[\SensitiveParameter] string $password): void
    {
        if (($user['source'] ?? '') !== 'password' || empty($user['staff_id'])) {
            throw new ApiError('NEED_PASSWORD_LOGIN', 'ต้องล็อกอินด้วยชื่อผู้ใช้/รหัสผ่านของระบบ (ไม่ใช่ BMS Session) จึงจะเปลี่ยนค่าฐานได้', 403);
        }
        // เทียบชื่อด้วย: หลังเปลี่ยนฐาน เลข staff_id เดียวกันในฐานใหม่อาจเป็นคนละคน
        $row = Db::one('SELECT password_hash FROM checkup_staff WHERE staff_id = ? AND username = ? AND active = 1', [(int)$user['staff_id'], (string)$user['username']]);
        if (!$row || !password_verify($password, $row['password_hash'])) {
            usleep(300000);
            throw new ApiError('BAD_PASSWORD', 'รหัสผ่านเจ้าหน้าที่ไม่ถูกต้อง', 403);
        }
    }

    /** ล็อกอินด้วย bms-session-id (หรือลิงก์ที่มี ?bms-session-id=) */
    public static function loginBms(string $sidOrLink, string $marketplaceToken, array &$session): array
    {
        $conn = BmsSession::lookup($sidOrLink, $marketplaceToken);
        $name = $conn['name'] !== '' ? $conn['name'] : 'ผู้ใช้ HOSxP';
        // updated_by ของกฎ/การผูก lab ยาวได้ 50 ตัว
        $username = mb_substr('HOSxP:' . ($conn['doctor_code'] !== '' ? $conn['doctor_code'] : $name), 0, 50);
        $session['bms'] = $conn;
        $session['staff'] = ['staff_id' => null, 'username' => $username, 'display_name' => $name, 'source' => 'bms'];
        return $session['staff'];
    }

    /** ผู้ใช้ที่ล็อกอินอยู่ $required = true จะ throw เมื่อยังไม่ล็อกอิน หรือ BMS Session หมดเวลา */
    public static function user(array &$session, bool $required = false): ?array
    {
        $u = $session['staff'] ?? null;
        if ($u && ($u['source'] ?? '') === 'bms' && (int)($session['bms']['until'] ?? 0) < time()) {
            unset($session['staff'], $session['bms']);
            if ($required) {
                throw new ApiError('BMS_SESSION_EXPIRED', 'BMS Session หมดเวลาแล้ว กรุณาเปิดหน้านี้ใหม่จาก HOSxP', 401);
            }
            return null;
        }
        if (!$u && $required) {
            throw new ApiError('UNAUTHORIZED', 'กรุณาเข้าสู่ระบบ', 401);
        }
        return $u;
    }

    /** ข้อมูลการเชื่อมต่อ BMS ที่ส่งให้หน้าเว็บได้ (ไม่มี token) */
    /**
     * ข้อมูลที่เบราว์เซอร์ใช้อ่าน HOSxP เองผ่าน /api/sql (staff/hosxp.js)
     * ส่งให้เฉพาะเจ้าหน้าที่ที่ล็อกอินด้วย session นั้น (เป็นคนส่ง session id มาเอง) ไม่ใส่ใน log
     */
    public static function bmsApi(array $session): ?array
    {
        $b = $session['bms'] ?? null;
        if (!$b) {
            return null;
        }
        return ['url' => $b['url'], 'token' => $b['token'], 'marketplace_token' => $b['marketplace_token'],
                'until' => (int)$b['until'], 'app' => BmsSession::config()['app'],
                'bundle' => preg_match('/post|pg/i', (string)$b['db_type']) ? BmsSession::BUNDLE_TABLES : []]; // ตารางที่รวมหลายคำสั่งเป็นคำสั่งเดียวได้
    }

    public static function bmsPublic(array $session): ?array
    {
        $b = $session['bms'] ?? null;
        if (!$b) {
            return null;
        }
        return [
            'host' => parse_url($b['url'], PHP_URL_HOST),
            'db_type' => $b['db_type'],
            'db_name' => $b['db_name'],
            'hospital_code' => $b['hospital_code'],
            'location' => $b['location'],
            'doctor_code' => $b['doctor_code'],
            'unmasked' => $b['marketplace_token'] !== '',
            'until' => date('Y-m-d H:i', (int)$b['until']),
        ];
    }
}
