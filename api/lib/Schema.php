<?php
// ตรวจโครงสร้างตาราง (แท็บการเชื่อมต่อ) และสร้าง/อัปเดตตาราง checkup_ ของระบบ
// - ตาราง checkup_: เทียบกับ migration (MySQL database/0xx, PostgreSQL database/pg/001) สร้าง/เพิ่มคอลัมน์ได้
// - ตาราง HOSxP: เทียบกับคอลัมน์ที่ระบบอ่าน (database/dev/900_hosxp_mock.sql) ตรวจอย่างเดียว ห้ามสร้างหรือแก้ (กติกา AGENTS.md)

class Schema
{
    private const DIR = __DIR__ . '/../../database/';

    /** ไฟล์ที่ใช้สร้าง/อัปเดตตาราง checkup_ ของฐานที่ต่ออยู่ */
    public static function migrationFiles(): array
    {
        return Db::isPg() ? ['pg/001_checkup_pg.sql', 'pg/002_defaults_pg.sql'] : App::MYSQL_MIGRATIONS;
    }

    /** เนื้อไฟล์ migration ที่ใช้จริง (โหมดตั้งค่าอย่างเดียวตัดตารางของส่วนที่ปิดออก) */
    public static function sql(string $f): string
    {
        $sql = file_get_contents(self::DIR . $f);
        return Features::settingsOnly() ? Features::activeSql($sql) : $sql;
    }

    /** ตาราง => [คอลัมน์ => นิยามคอลัมน์] จาก CREATE TABLE IF NOT EXISTS และ ALTER TABLE ... ADD COLUMN IF NOT EXISTS */
    public static function parse(array $files): array
    {
        $out = [];
        foreach ($files as $f) {
            $sql = preg_replace('/--[^\n]*/', '', self::sql($f));
            preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+) \((.*?)\)\s*(?:ENGINE[^;]*|DEFAULT CHARSET[^;]*)?;/s', $sql, $m, PREG_SET_ORDER);
            foreach ($m as [, $table, $body]) {
                foreach (preg_split('/\n/', $body) as $line) {
                    $line = rtrim(trim($line), ',');
                    if (preg_match('/^(\w+)\s+([A-Z].*)$/', $line, $c) && !preg_match('/^(KEY|PRIMARY|UNIQUE|CHECK|CONSTRAINT|INDEX)\b/', $line)) {
                        $out[strtolower($table)][strtolower($c[1])] = trim($c[2]);
                    }
                }
            }
            preg_match_all('/ALTER TABLE (\w+) ADD COLUMN IF NOT EXISTS (\w+) (.*?)(?:\s+AFTER\s+\w+)?;/s', $sql, $m, PREG_SET_ORDER);
            foreach ($m as [, $table, $col, $def]) {
                $out[strtolower($table)][strtolower($col)] = trim($def);
            }
        }
        ksort($out);
        return $out;
    }

    /** ผลตรวจเฉพาะตาราง checkup_ (ไม่อ่าน HOSxP) */
    public static function checkupOnly(): array
    {
        $want = self::parse(self::migrationFiles());
        return self::compare($want, self::actualCheckup(array_keys($want))) + ['database' => self::currentDatabase()];
    }

    /** ผลตรวจ: ตาราง checkup_ (ฐานของระบบ) และตาราง HOSxP ที่ระบบอ่าน */
    public static function check(): array
    {
        $checkup = self::checkupOnly();
        $db = $checkup['database'];
        unset($checkup['database']);

        $hosxpWant = self::parse(['dev/900_hosxp_mock.sql']);
        $hosxp = ['source' => Hosxp::source()];
        try {
            $hosxp += self::compare($hosxpWant, Hosxp::tableColumns(array_keys($hosxpWant)));
        } catch (Throwable $e) {
            $hosxp += ['ok' => false, 'tables' => [], 'error' => 'ตรวจตาราง HOSxP ไม่ได้: ' . $e->getMessage()];
        }
        return [
            'driver' => Db::driver(),
            'database' => $db,
            'checkup' => $checkup,
            'hosxp' => $hosxp,
        ];
    }

    /**
     * สร้างตารางที่ยังไม่มีและเพิ่มคอลัมน์ที่ขาด (เฉพาะตาราง checkup_) ด้วย migration ที่รันซ้ำได้
     * คอลัมน์ที่ยังขาดหลังรัน migration (ตารางรุ่นเก่ามาก) เพิ่มด้วยนิยามจากไฟล์ทีละคอลัมน์
     */
    public static function upgrade(): array
    {
        $files = self::migrationFiles();
        foreach ($files as $f) {
            self::assertCheckupOnly(file_get_contents(self::DIR . $f), $f);
        }
        $before = self::check()['checkup'];
        $pdo = Db::pdo();
        $ran = [];
        foreach ($files as $f) {
            $sql = self::sql($f);
            if (Db::isPg()) {
                $pdo->exec($sql); // ฉบับ PG มี $$ ของฟังก์ชัน trigger แยกด้วย ; ไม่ได้ ส่งทั้งไฟล์
            } else {
                $sql = preg_replace('/^\s*--.*$/m', '', $sql);
                foreach (preg_split('/;\s*(\r?\n|$)/', $sql) as $stmt) {
                    if (trim($stmt) !== '') {
                        $pdo->exec(trim($stmt));
                    }
                }
            }
            $ran[] = $f;
        }


        $errors = [];
        $want = self::parse($files);
        $have = self::actualCheckup(array_keys($want));
        foreach ($want as $table => $cols) {
            if (!isset($have[$table])) {
                $errors[] = "สร้างตาราง $table ไม่สำเร็จ";
                continue;
            }
            foreach ($cols as $col => $def) {
                if (isset($have[$table][$col])) {
                    continue;
                }
                if (preg_match('/PRIMARY KEY|AUTO_INCREMENT|IDENTITY/i', $def)) {
                    $errors[] = "$table.$col เป็นคีย์หลัก เพิ่มอัตโนมัติไม่ได้ ต้องให้ผู้ดูแลฐานแก้";
                    continue;
                }
                try {
                    $pdo->exec("ALTER TABLE $table ADD COLUMN $col $def");

                } catch (PDOException $e) {
                    $errors[] = "เพิ่ม $table.$col ไม่สำเร็จ: " . $e->getMessage();
                }
            }
        }
        $after = self::check();
        return [
            'ran' => $ran,
            'created_tables' => array_values(array_diff(self::tablesWithStatus($before, 'missing'), self::tablesWithStatus($after['checkup'], 'missing'))),
            'added_columns' => self::addedColumns($before, $after['checkup']),
            'errors' => $errors,
            'check' => $after,
        ];
    }

    /** กันไฟล์ migration แตะตารางที่ไม่ใช่ checkup_ (ตาราง HOSxP ห้ามแก้) */
    public static function assertCheckupOnly(string $sql, string $file): void
    {
        $sql = preg_replace('/--[^\n]*/', '', $sql);
        // คำสั่งเริ่มต้นบรรทัดเสมอในไฟล์ migration (ไม่จับ ON UPDATE CURRENT_TIMESTAMP / BEFORE UPDATE ON ...)
        preg_match_all('/^\s*(?:CREATE TABLE(?: IF NOT EXISTS)?|ALTER TABLE|INSERT(?: IGNORE)? INTO|UPDATE|DELETE FROM|DROP TABLE(?: IF EXISTS)?|TRUNCATE(?: TABLE)?|CREATE (?:UNIQUE )?INDEX(?: IF NOT EXISTS)? \w+ ON)\s+(\w+)/im', $sql, $m);
        preg_match_all('/\b(?:CREATE|DROP) TRIGGER\s+(?:IF EXISTS\s+)?\w+\s+(?:\w+\s+\w+\s+)?ON\s+(\w+)/i', $sql, $t);
        foreach (array_merge($m[1], $t[1]) as $table) {
            if (stripos($table, 'checkup_') !== 0) {
                throw new ApiError('SCHEMA_UNSAFE', "ไฟล์ $file แตะตาราง $table ที่ไม่ใช่ของระบบ (checkup_) ยกเลิกการอัปเดต", 500);
            }
        }
    }

    /** คอลัมน์ที่ขาดก่อนอัปเดตแต่มีแล้วหลังอัปเดต (ทั้งที่ migration เติมและที่เพิ่มจากนิยาม) ไม่นับตารางที่สร้างใหม่ */
    private static function addedColumns(array $before, array $after): array
    {
        $now = [];
        foreach ($after['tables'] as $t) {
            $now[$t['table']] = $t;
        }
        $out = [];
        foreach ($before['tables'] as $t) {
            if ($t['status'] !== 'columns' || !isset($now[$t['table']])) {
                continue;
            }
            foreach (array_diff($t['missing'], $now[$t['table']]['missing']) as $col) {
                $out[] = $t['table'] . '.' . $col;
            }
        }
        return $out;
    }

    private static function tablesWithStatus(array $part, string $status): array
    {
        $out = [];
        foreach ($part['tables'] as $t) {
            if ($t['status'] === $status) {
                $out[] = $t['table'];
            }
        }
        return $out;
    }

    /** [ok, tables => [[table, status ok|missing|columns, missing => [...], columns => n]]] */
    private static function compare(array $want, array $have): array
    {
        $tables = [];
        $ok = true;
        foreach ($want as $table => $cols) {
            if (!isset($have[$table])) {
                $tables[] = ['table' => $table, 'status' => 'missing', 'missing' => array_keys($cols), 'columns' => count($cols)];
                $ok = false;
                continue;
            }
            $missing = array_values(array_diff(array_keys($cols), array_keys($have[$table])));
            $tables[] = ['table' => $table, 'status' => $missing ? 'columns' : 'ok', 'missing' => $missing, 'columns' => count($cols)];
            $ok = $ok && !$missing;
        }
        return ['ok' => $ok, 'tables' => $tables];
    }

    private static function actualCheckup(array $tables): array
    {
        $in = implode(',', array_fill(0, count($tables), '?'));
        $sql = Db::isPg()
            ? "SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = current_schema() AND table_name IN ($in)"
            : "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($in)";
        $out = [];
        foreach (Db::all($sql, $tables) as $r) {
            $r = array_change_key_case($r, CASE_LOWER);
            $out[strtolower((string)$r['t'])][strtolower((string)$r['c'])] = true;
        }
        return $out;
    }

    private static function currentDatabase(): string
    {
        return (string)(Db::one(Db::isPg() ? 'SELECT current_database() AS d' : 'SELECT DATABASE() AS d')['d'] ?? '');
    }
}
