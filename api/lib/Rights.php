<?php
// สิทธิ์การรักษาของผู้ป่วย
// ตอนนี้ใช้สิทธิ์จาก HOSxP (pttype.hipdata_code) แปลงผ่าน checkup_right_map
// เช็กสิทธิ์ออนไลน์กับ สปสช. (NhsoCheck) ได้ maininscl รหัสชุดเดียวกับ hipdata_code จึงแปลงผ่านตารางเดียวกัน: source = 'NHSO'

class Rights
{
    private static ?array $map = null;

    /** ตารางแปลงสิทธิ์ทั้งชุด (อ่านครั้งเดียวต่อคำขอ ตารางเล็ก) */
    private static function map(): array
    {
        if (self::$map === null) {
            self::$map = [];
            foreach (Db::all('SELECT hipdata_code, right_group, right_name FROM checkup_right_map') as $r) {
                self::$map[$r['hipdata_code']] = $r;
            }
        }
        return self::$map;
    }

    public static function forHipdata(?string $hipdataCode): array
    {
        $row = $hipdataCode ? (self::map()[$hipdataCode] ?? null) : null;
        if (!$row) {
            return ['right_group' => 'OTHER', 'right_name' => 'สิทธิ์อื่น / ชำระเงินเอง', 'source' => 'HOSXP'];
        }
        return ['right_group' => $row['right_group'], 'right_name' => $row['right_name'], 'source' => 'HOSXP'];
    }

    /** สิทธิ์จาก สปสช. (maininscl) · รหัสที่ยังไม่มีใน checkup_right_map = null (ผู้เรียกใช้สิทธิ์ HOSxP ต่อ) */
    public static function forNhso(?string $maininscl): ?array
    {
        $row = $maininscl ? (self::map()[strtoupper($maininscl)] ?? null) : null;
        return $row ? ['right_group' => $row['right_group'], 'right_name' => $row['right_name'], 'source' => 'NHSO'] : null;
    }

    /** ชื่อกลุ่มสิทธิ์สำหรับแสดงผล (หน้าเจ้าหน้าที่) */
    public static function groupNames(): array
    {
        $out = ['ALL' => 'ทุกสิทธิ์'];
        foreach (Db::all('SELECT right_group, MIN(right_name) AS right_name FROM checkup_right_map GROUP BY right_group') as $r) {
            $out[$r['right_group']] = $r['right_name'];
        }
        return $out;
    }
}
