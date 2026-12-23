<?php
// IP ที่เรียก API ตู้ได้ (kiosk_allow_ips ใน api/config.php)
//   php tools/allow_ips.php                                   แสดงค่าปัจจุบัน
//   php tools/allow_ips.php "127.0.0.1, ::1, 10.91.114.0/24"  ตั้งค่าใหม่ (คั่นด้วยจุลภาค ใส่ช่วง CIDR ได้)
// ตัวติดตั้งเรียกตอนลงครั้งแรก · แก้เฉพาะบรรทัด 'kiosk_allow_ips' => [...] ไม่แตะส่วนอื่นของไฟล์ · ไม่ต่อฐานข้อมูล
// REST API (api/v1) ไม่ใช้รายการนี้: จำกัดด้วย API key และ ips ของแต่ละ key ใน rest_api.clients

$file = __DIR__ . '/../api/config.php';
if (!is_file($file)) {
    fwrite(STDERR, "ไม่พบ api/config.php\n");
    exit(1);
}
$src = file_get_contents($file);
$re = "/^([ \t]*'kiosk_allow_ips'\s*=>\s*)\[[^\]\r\n]*\](\s*,)/m";
if (!preg_match($re, $src, $m)) {
    fwrite(STDERR, "ไม่พบบรรทัด 'kiosk_allow_ips' => [...] ใน api/config.php (แก้เองในไฟล์)\n");
    exit(1);
}

/** ตรวจ IP เดี่ยวหรือช่วง CIDR (IPv4/IPv6) */
function validEntry(string $e): bool
{
    if (strpos($e, '/') === false) {
        return @inet_pton($e) !== false;
    }
    [$net, $bits] = explode('/', $e, 2);
    $bin = @inet_pton($net);
    return $bin !== false && ctype_digit($bits) && (int)$bits <= strlen($bin) * 8;
}

if ($argc < 2) {
    $cfg = require $file;
    $list = (array)($cfg['kiosk_allow_ips'] ?? []);
    echo $list ? implode(', ', $list) : '(ว่าง = ไม่จำกัด IP)', "\n";
    exit(0);
}

$list = [];
foreach (preg_split('/[\s,;]+/', $argv[1]) as $e) {
    $e = trim($e);
    if ($e === '') {
        continue;
    }
    if (!validEntry($e)) {
        fwrite(STDERR, "IP/ช่วงไม่ถูกต้อง: $e (ไม่ได้บันทึก)\n");
        exit(2);
    }
    if (!in_array($e, $list, true)) {
        $list[] = $e;
    }
}
if (!$list) {
    fwrite(STDERR, "ต้องมีอย่างน้อย 1 รายการ (เช่น 127.0.0.1)\n");
    exit(2);
}
$php = '[' . implode(', ', array_map(function ($e) { return "'" . $e . "'"; }, $list)) . ']';
$out = preg_replace($re, '${1}' . $php . '${2}', $src, 1);
if (file_put_contents($file, $out) === false) {
    fwrite(STDERR, "เขียน api/config.php ไม่ได้\n");
    exit(1);
}
echo 'kiosk_allow_ips = ', implode(', ', $list), "\n";
