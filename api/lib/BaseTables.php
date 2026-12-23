<?php
// เมนู "ตั้งค่า" (ผู้ใช้ขอ 23/12/2569): สร้างตารางพื้นฐาน checkup_ พร้อมข้อมูลตัวเลือกการจับคู่ (Map รหัส สปสช.)
// ใช้ migration ชุดเดียวกับ Schema::upgrade (รันซ้ำได้ แถวเดิมไม่ทับ) · แถวตั้งต้นอ่านจาก INSERT ... VALUES ในไฟล์ แล้วเทียบคีย์กับฐาน

class BaseTables
{
    /** ตาราง => [หมวด, คำอธิบาย] */
    private const LABELS = [
        'checkup_nhso_service' => ['option', 'รหัสบริการ สปสช.'],
        'checkup_nhso_service_group' => ['option', 'กลุ่มบริการของรหัส สปสช.'],
        'checkup_nhso_class' => ['option', 'กลุ่มสิทธิ์ สปสช. (AB, AC, SSS ...)'],
        'checkup_nhso_service_class' => ['option', 'รหัสบริการในแต่ละกลุ่มสิทธิ์'],
        'checkup_right_map' => ['option', 'สิทธิ HOSxP เป็นกลุ่มสิทธิ์ของกฎ'],
        'checkup_nhso_service_map' => ['map', 'รหัส สปสช. กับรายการ Lab / X-Ray / ค่าบริการ ของ HOSxP'],
        'checkup_rule_lab' => ['map', 'รายการตรวจกับรหัส Lab ของ HOSxP'],
        'checkup_rule' => ['rule', 'เงื่อนไขต่อรายการใน Package'],
        'checkup_pkg_rule' => ['rule', 'เงื่อนไขทั้ง Package'],
        'checkup_setting' => ['system', 'ค่าตั้งของระบบ'],
        'checkup_staff' => ['system', 'บัญชีเจ้าหน้าที่'],
        'checkup_hosxp_pkg_write' => ['system', 'ประวัติการแก้ Package'],
        'checkup_hosxp_qs_write' => ['system', 'บันทึกคิวที่ระบบนี้สร้าง'],
    ];

    /** คีย์ของแถวตั้งต้น = คอลัมน์แรก ๆ ของ INSERT (ลำดับตรงกับไฟล์) */
    private const SEED_KEYS = [
        'checkup_nhso_service' => ['service_id'],
        'checkup_nhso_service_group' => ['service_id', 'group_no', 'group_main'],
        'checkup_nhso_class' => ['class_id'],
        'checkup_nhso_service_class' => ['service_id', 'class_id'],
        'checkup_right_map' => ['hipdata_code'],
        'checkup_setting' => ['k'],
    ];

    /** แถวตั้งต้นในไฟล์ migration: ตาราง => [คีย์ต่อด้วย |] */
    public static function seeds(): array
    {
        $out = [];
        foreach (Schema::migrationFiles() as $f) {
            $sql = str_replace("\r", '', Schema::sql($f));
            foreach (self::SEED_KEYS as $table => $keys) {
                preg_match_all('/^INSERT (?:IGNORE )?INTO ' . $table . ' \([^)]*\) VALUES\n(.*?)(?:;$|\nON CONFLICT)/ms', $sql, $m);
                foreach ($m[1] as $body) {
                    preg_match_all('/^\s*\(' . implode(', ', array_fill(0, count($keys), "'([^']*)'")) . '/m', $body, $rows, PREG_SET_ORDER);
                    foreach ($rows as $r) {
                        $out[$table][implode('|', array_slice($r, 1))] = true;
                    }
                }
            }
        }
        return array_map('array_keys', $out);
    }

    /** สถานะทุกตาราง: จำนวนแถว แถวตั้งต้นที่ยังขาด · ok = ตาราง คอลัมน์ และตัวเลือกครบ */
    public static function status(): array
    {
        $c = Schema::checkupOnly();
        $seeds = self::seeds();
        $tables = [];
        $ok = $c['ok'];
        foreach ($c['tables'] as $t) {
            $name = $t['table'];
            $have = $t['status'] === 'missing' ? null : (int)Db::one("SELECT COUNT(*) AS n FROM $name")['n'];
            $want = $seeds[$name] ?? [];
            $miss = count($want);
            if ($want && $have !== null) {
                try {
                    $rows = Db::all('SELECT ' . implode(', ', self::SEED_KEYS[$name]) . " FROM $name");
                    $miss = count(array_diff($want, array_map(function ($r) { return implode('|', $r); }, $rows)));
                } catch (PDOException $e) {
                    $miss = count($want); // คอลัมน์คีย์ยังขาด = ต้องอัปเดตโครงสร้างก่อน
                }
            }
            $ok = $ok && $miss === 0;
            $tables[] = ['table' => $name, 'group' => self::LABELS[$name][0] ?? 'system', 'label' => self::LABELS[$name][1] ?? '',
                'status' => $t['status'], 'missing' => $t['missing'], 'rows' => $have, 'seed' => count($want), 'seed_missing' => $miss];
        }
        $order = array_flip(array_keys(self::LABELS));
        usort($tables, function ($a, $b) use ($order) { return [$order[$a['table']] ?? 99, $a['table']] <=> [$order[$b['table']] ?? 99, $b['table']]; });
        return ['database' => $c['database'], 'driver' => Db::driver(), 'ok' => $ok, 'tables' => $tables];
    }

    /** สร้างตารางที่ขาดและเติมข้อมูลตัวเลือก (แถวเดิมไม่ทับ ไม่ลบ) คืนสิ่งที่เปลี่ยน */
    public static function create(): array
    {
        $before = array_column(self::status()['tables'], null, 'table');
        $u = Schema::upgrade();
        $after = self::status();
        $added = [];
        foreach ($after['tables'] as $t) {
            $n = (int)$t['rows'] - (int)($before[$t['table']]['rows'] ?? 0);
            if ($n > 0) {
                $added[] = ['table' => $t['table'], 'label' => $t['label'], 'rows' => $n];
            }
        }
        return ['created_tables' => $u['created_tables'], 'added_columns' => $u['added_columns'], 'added_rows' => $added, 'errors' => $u['errors'], 'status' => $after];
    }
}
