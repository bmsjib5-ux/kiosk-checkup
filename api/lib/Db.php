<?php
// การเชื่อมต่อฐานข้อมูล (PDO) และ transaction
// รองรับ MySQL/MariaDB (ค่าตั้งต้น) และ PostgreSQL (db.driver = 'pgsql' สำหรับ HOSxP ที่ใช้ฐาน PG)
// SQL ที่เขียนต่างกันระหว่างสองฐานให้ใช้ตัวช่วยในไฟล์นี้: insertIgnore / upsert / lock / unlock

class Db
{
    private static ?PDO $pdo = null;

    /** จำนวนคิวรีที่รัน (ใช้ทดสอบว่ารายงานไม่ยิงคิวรีต่อแถว) */
    public static int $queries = 0;

    public static function driver(): string
    {
        return (App::config()['db']['driver'] ?? 'mysql') === 'pgsql' ? 'pgsql' : 'mysql';
    }

    public static function isPg(): bool
    {
        return self::driver() === 'pgsql';
    }

    /** ปิดการเชื่อมต่อ ครั้งถัดไปต่อใหม่ตามค่าตั้งล่าสุด */
    public static function reset(): void
    {
        self::$pdo = null;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $c = App::config()['db'];
            try {
                self::$pdo = self::connect($c);
            } catch (PDOException $e) {
                error_log('[checkup] db connect: ' . $e->getMessage()); // ข้อความ PDO ไม่มีรหัสผ่าน
                throw self::connectError($e, $c);
            }
        }
        return self::$pdo;
    }

    /**
     * แปลงข้อผิดพลาดตอนต่อฐาน checkup_ (ค่า 'db' ใน api/config.php) เป็นข้อความไทยที่บอกว่าต้องแก้อะไร
     * ไม่ใส่เครื่อง/พอร์ต/ผู้ใช้ในข้อความ (หน้าล็อกอินและตู้เห็นได้โดยไม่ล็อกอิน) ใส่แค่ชื่อฐาน
     */
    public static function connectError(Throwable $e, array $c): ApiError
    {
        $m = $e->getMessage();
        $name = (string)($c['name'] ?? '');
        $pg = ($c['driver'] ?? 'mysql') === 'pgsql';
        $eng = $pg ? 'PostgreSQL' : 'MySQL';
        $where = ' (แก้ค่า db ใน api\\config.php แล้วลองใหม่)';
        if (stripos($m, 'could not find driver') !== false) {
            return new ApiError('DB_DRIVER', "PHP ของเครื่องนี้ไม่มีตัวเชื่อม $eng (pdo_" . ($pg ? 'pgsql' : 'mysql') . ') ติดตั้งชุดโปรแกรมใหม่ หรือเปิด extension ใน php.ini', 503);
        }
        if (preg_match('/\[1049\]|database "[^"]*" does not exist/i', $m)) {
            return new ApiError('DB_NOT_FOUND', "ไม่พบฐานข้อมูล '$name' บนเซิร์ฟเวอร์ $eng ให้สร้างฐานนี้ก่อน หรือแก้ชื่อฐาน (db.name)" . $where, 503);
        }
        if (preg_match('/\[1045\]|\[1044\]|password authentication failed|no password supplied|authentication failed/i', $m)) {
            return new ApiError('DB_LOGIN', "ผู้ใช้หรือรหัสผ่านฐานข้อมูล $eng ไม่ถูกต้อง หรือผู้ใช้นี้ไม่มีสิทธิ์ใช้ฐาน '$name' (db.user / db.pass)" . $where, 503);
        }
        if (preg_match('/\[(2002|2003|2005|2006)\]|connection refused|could not translate host name|timeout expired|timed out|could not connect|no route to host/i', $m)) {
            return new ApiError('DB_UNREACHABLE', "ติดต่อเซิร์ฟเวอร์ฐานข้อมูล $eng ไม่ได้ ตรวจว่าเปิดบริการฐานข้อมูลอยู่ และเครื่อง/พอร์ตถูกต้อง (db.host / db.port)" . $where, 503);
        }
        return new ApiError('DB_CONNECT', "ต่อฐานข้อมูล $eng ไม่ได้ (" . self::errNo($e) . ')' . $where, 503);
    }

    /**
     * ข้อผิดพลาดระหว่างคิวรีที่บอกสาเหตุได้ชัด: ตาราง checkup_ ยังไม่ถูกสร้าง (ลงโปรแกรมใหม่แต่ยังไม่รัน init_db)
     * คืน null = ไม่รู้จัก ให้ผู้เรียกตอบข้อความกลาง (ตาราง HOSxP ที่ไม่มีไม่ใช่เรื่องที่แก้ด้วย init_db)
     */
    public static function explain(Throwable $e): ?ApiError
    {
        if (!$e instanceof PDOException) {
            return null;
        }
        $m = $e->getMessage();
        if (preg_match("/Table '(?:[^'.]*\\.)?(checkup_[A-Za-z0-9_]+)' doesn't exist|relation \"(?:[A-Za-z0-9_]+\\.)?(checkup_[A-Za-z0-9_]+)\" does not exist/i", $m, $mm)) {
            $t = $mm[1] !== '' ? $mm[1] : $mm[2];
            $name = (string)(App::config()['db']['name'] ?? '');
            return new ApiError('DB_NO_TABLES', "ฐานข้อมูล '$name' ยังไม่มีตารางของระบบ ($t) ให้สร้างตารางก่อน: ล็อกอินแล้วเข้าเมนูตั้งค่า กดสร้างตาราง หรือในโฟลเดอร์โปรแกรม รัน php\\php.exe tools\\init_db.php --staff <ชื่อผู้ใช้>", 503);
        }
        return null;
    }

    private static function errNo(Throwable $e): string
    {
        if (preg_match('/SQLSTATE\[([0-9A-Z]{5})\](?: \[(\d+)\])?/', $e->getMessage(), $mm)) {
            return isset($mm[2]) && $mm[2] !== '' ? $mm[1] . '/' . $mm[2] : $mm[1];
        }
        return (string)$e->getCode();
    }

    /** เปิดการเชื่อมต่อใหม่ตามค่าตั้ง (ใช้ในชุดทดสอบที่ต้องการการเชื่อมต่อที่สอง) */
    public static function connect(array $c): PDO
    {
        $opts = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        if (($c['driver'] ?? 'mysql') === 'pgsql') {
            // รหัสผ่านว่าง = ให้ libpq อ่านจาก PGPASSWORD / pgpass.conf
            $pass = isset($c['pass']) && $c['pass'] !== '' ? $c['pass'] : null;
            $pdo = new PDO(sprintf('pgsql:host=%s;port=%d;dbname=%s', $c['host'], (int)($c['port'] ?? 5432), $c['name']), $c['user'], $pass, $opts);
            // ฐาน HOSxP บางแห่งเป็น WIN874 ให้ PG แปลงเป็น UTF-8 ให้
            $pdo->exec("SET client_encoding TO 'UTF8'");
            return $pdo;
        }
        $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', $c['host'], $c['port'], $c['name']), $c['user'], $c['pass'], $opts);
        // server ของ HOSxP/BMS มักข้าม charset handshake (บังคับ tis620) ต้องสั่ง SET NAMES เอง
        $pdo->exec('SET NAMES utf8');
        return $pdo;
    }

    /** รัน $fn ใน transaction เดียว ถ้า throw จะ ROLLBACK */
    public static function tx(callable $fn)
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn($pdo); // อยู่ใน transaction ของผู้เรียกแล้ว
        }
        $pdo->beginTransaction();
        try {
            $result = $fn($pdo);
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function all(string $sql, array $params = []): array
    {
        self::$queries++;
        $st = self::pdo()->prepare($sql);
        $st->execute(self::params($params));
        return $st->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        self::$queries++;
        $st = self::pdo()->prepare($sql);
        $st->execute(self::params($params));
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    public static function exec(string $sql, array $params = []): int
    {
        self::$queries++;
        $st = self::pdo()->prepare($sql);
        $st->execute(self::params($params));
        return $st->rowCount();
    }

    /** PHP bool ส่งเป็น 1/0 (PG ไม่รับ '' เป็นตัวเลข) */
    public static function params(array $params): array
    {
        foreach ($params as $k => $v) {
            if (is_bool($v)) {
                $params[$k] = $v ? 1 : 0;
            }
        }
        return $params;
    }

    // ---------- SQL ที่ต่างกันระหว่าง MySQL / PostgreSQL ----------

    /** INSERT ที่ข้ามแถวซ้ำ (คีย์หลัก/unique ชน) rowCount = 0 เมื่อข้าม */
    public static function insertIgnore(string $table, array $cols): string
    {
        $values = implode(', ', array_fill(0, count($cols), '?'));
        return self::isPg()
            ? "INSERT INTO $table (" . implode(', ', $cols) . ") VALUES ($values) ON CONFLICT DO NOTHING"
            : "INSERT IGNORE INTO $table (" . implode(', ', $cols) . ") VALUES ($values)";
    }

    /**
     * INSERT หรือแก้แถวเดิมเมื่อคีย์ชน
     * $update = [คอลัมน์ => null (ใช้ค่าที่ส่งมา) | SQL ค่าคงที่ เช่น "'manual'"]
     */
    public static function upsert(string $table, array $cols, array $keys, array $update): string
    {
        $sql = "INSERT INTO $table (" . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')';
        $set = [];
        foreach ($update as $col => $expr) {
            $set[] = $col . ' = ' . ($expr ?? (self::isPg() ? "EXCLUDED.$col" : "VALUES($col)"));
        }
        return self::isPg()
            ? $sql . ' ON CONFLICT (' . implode(', ', $keys) . ') DO UPDATE SET ' . implode(', ', $set)
            : $sql . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $set);
    }

    /**
     * named lock ระดับการเชื่อมต่อ (MySQL GET_LOCK / PG advisory lock) รอได้ไม่เกิน $timeout วินาที
     * ใช้กันงานเดียวกันพร้อมกัน (เช่น HN เดียวจองจากสองตู้) ต้องเรียก unlock เสมอ
     */
    public static function lock(string $name, int $timeout): bool
    {
        if (!self::isPg()) {
            return (int)(self::one('SELECT GET_LOCK(?, ?) AS got', [$name, $timeout])['got'] ?? 0) === 1;
        }
        $until = microtime(true) + $timeout;
        do {
            if (self::one('SELECT pg_try_advisory_lock(hashtext(?)) AS got', [$name])['got'] === true) {
                return true;
            }
            usleep(100000);
        } while (microtime(true) < $until);
        return false;
    }

    public static function unlock(string $name): void
    {
        self::one(self::isPg() ? 'SELECT pg_advisory_unlock(hashtext(?)) AS r' : 'SELECT RELEASE_LOCK(?) AS r', [$name]);
    }
}
