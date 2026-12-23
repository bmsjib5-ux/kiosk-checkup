<?php
// เตรียมฐาน checkup_ บนเครื่องใหม่ (หลังกรอก 'db' ใน api/config.php):
//   php tools/init_db.php                      สร้างตาราง checkup_ ที่ยังไม่มี / เพิ่มคอลัมน์ที่ขาด (Schema::upgrade ตัวเดียวกับปุ่มในแท็บการเชื่อมต่อ)
//   php tools/init_db.php --staff <ชื่อผู้ใช้>   + สร้าง/เปลี่ยนรหัสบัญชีเจ้าหน้าที่ (พิมพ์รหัสผ่านตอนรัน ไม่รับทาง argument)
// ไม่ลบฐาน ไม่แตะตาราง HOSxP · รันซ้ำได้
require __DIR__ . '/../api/bootstrap.php';

$staff = null;
for ($i = 1; $i < $argc; $i++) {
    if ($argv[$i] === '--staff' && isset($argv[$i + 1])) {
        $staff = trim($argv[++$i]);
    } else {
        fwrite(STDERR, "usage: php tools/init_db.php [--staff <username>]\n");
        exit(2);
    }
}

$cfg = App::config()['db'];
echo 'ฐาน checkup_: ', ($cfg['driver'] ?? 'mysql'), ' ', $cfg['host'] ?? '', '/', $cfg['name'] ?? '', "\n";
try {
    Db::pdo();
} catch (Throwable $e) {
    fwrite(STDERR, "ต่อฐานไม่ได้: " . $e->getMessage() . "\nแก้ 'db' ใน api\\config.php แล้วรันใหม่\n");
    exit(1);
}

$r = Schema::upgrade();
echo 'สร้างตาราง: ', $r['created_tables'] ? implode(', ', $r['created_tables']) : '-', "\n";
echo 'เพิ่มคอลัมน์: ', $r['added_columns'] ? implode(', ', $r['added_columns']) : '-', "\n";
if (!empty($r['errors'])) {
    echo 'ยังไม่ครบ: ', implode(' | ', $r['errors']), "\n";
}

if ($staff !== null) {
    if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $staff)) {
        fwrite(STDERR, "ชื่อผู้ใช้ใช้ได้เฉพาะ A-Z a-z 0-9 . _ - ยาว 3-50 ตัว\n");
        exit(2);
    }
    echo "รหัสผ่านสำหรับ $staff (อย่างน้อย 8 ตัว): ";
    $p1 = rtrim((string)fgets(STDIN), "\r\n");
    echo 'พิมพ์อีกครั้ง: ';
    $p2 = rtrim((string)fgets(STDIN), "\r\n");
    if (strlen($p1) < 8 || $p1 !== $p2) {
        fwrite(STDERR, "รหัสผ่านสั้นไปหรือพิมพ์ไม่ตรงกัน ไม่ได้บันทึก\n");
        exit(1);
    }
    $hash = password_hash($p1, PASSWORD_DEFAULT);
    $row = Db::one('SELECT staff_id FROM checkup_staff WHERE username = ?', [$staff]);
    if ($row) {
        Db::exec('UPDATE checkup_staff SET password_hash = ?, active = 1 WHERE staff_id = ?', [$hash, (int)$row['staff_id']]);
        echo "เปลี่ยนรหัสผ่าน $staff แล้ว\n";
    } else {
        Db::exec('INSERT INTO checkup_staff (username, password_hash, display_name) VALUES (?, ?, ?)', [$staff, $hash, $staff]);
        echo "สร้างบัญชี $staff แล้ว\n";
    }
}
echo "เสร็จ\n";
