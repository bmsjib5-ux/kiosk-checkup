<?php
// ส่วนงานที่เปิดใช้ (ผู้ใช้ขอ 23/12/2569: ปิด API ของตู้ไว้ก่อน เหลือเฉพาะการตั้งค่ากับ Slot นัด)
// config 'settings_only' ไม่ตั้ง = true: ปิดเส้น API ในรายการ CLOSED ซ่อนแท็บของส่วนนั้น และไม่สร้าง/ไม่ใช้ตารางใน OFF_TABLES
// เปิดกลับทั้งหมด: ตั้ง 'settings_only' => false ใน api/config.php แล้วกดอัปเดตโครงสร้างในแท็บการเชื่อมต่อ (ตารางที่ขาดถูกสร้างคืน)
// เปิดเฉพาะเมนูการเชื่อมต่อ: 'show_connection' => true (เมนูนี้ซ่อนอย่างเดียว เส้น API ของหน้านี้ไม่ได้ปิด)

class Features
{
    /** ตาราง checkup_ ของส่วนที่ปิด */
    public const OFF_TABLES = ['checkup_booking', 'checkup_slot_closed', 'checkup_extra', 'checkup_hosxp_visit_write',
        'checkup_visit_open', 'checkup_previsit_confirm', 'checkup_api_log', 'checkup_job_run'];

    /** แท็บหน้าเจ้าหน้าที่ของส่วนที่ปิด (data-tab ใน staff/index.html) */
    public const OFF_TABS = ['dash', 'pre', 'claims', 'apilog'];

    /** แท็บที่ต้องซ่อนตามค่าตั้งปัจจุบัน */
    public static function closedTabs(): array
    {
        if (!self::settingsOnly()) {
            return [];
        }
        return array_merge(self::OFF_TABS, empty(App::config()['show_connection']) ? ['conn'] : []);
    }

    /** เส้น API ของส่วนที่ปิด (path หลัง /api/) */
    private const CLOSED = '#^(kiosk|v1|staff/(dashboard|pre-visits|bookings|claims|claims\.csv|api-log|nhso-phr/log|direct/visit-writes'
        . '|slots/\d{4}-\d{2}-\d{2}))(/|$)#';

    public static function settingsOnly(): bool
    {
        return (bool)(App::config()['settings_only'] ?? true);
    }

    public static function closedPath(string $path): bool
    {
        return (bool)preg_match(self::CLOSED, $path);
    }

    /** เรียกก่อนหา route: เส้นที่ปิดตอบ FEATURE_CLOSED ทันที ไม่แตะฐาน */
    public static function guard(string $path): void
    {
        if (self::settingsOnly() && self::closedPath($path)) {
            throw new ApiError('FEATURE_CLOSED', 'ส่วนนี้ปิดใช้งานชั่วคราว ระบบเปิดเฉพาะการตั้งค่าและ Slot นัด', 503);
        }
    }

    /** ตัดคำสั่งของตารางในส่วนที่ปิดออกจากไฟล์ migration (ทั้งฉบับ MySQL และ PostgreSQL คำสั่งเริ่มต้นบรรทัดเสมอ) */
    public static function activeSql(string $sql): string
    {
        $t = '(?:' . implode('|', self::OFF_TABLES) . ')';
        return preg_replace('/^(?:CREATE TABLE IF NOT EXISTS|ALTER TABLE|INSERT(?: IGNORE)? INTO|CREATE (?:UNIQUE )?INDEX IF NOT EXISTS \w+ ON)\s+'
            . $t . '\b.*?;[ \t]*(?:--[^\n]*)?\r?$/ms', '', $sql);
    }
}
