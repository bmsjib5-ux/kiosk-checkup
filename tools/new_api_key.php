<?php
// สร้าง API key ใหม่ของ REST API v1: php tools/new_api_key.php <ชื่อเครื่อง>
// พิมพ์ key ตัวจริง (ให้ผู้ดูแลโปรแกรมตู้เก็บไว้) และบรรทัดที่ต้องเพิ่มใน api/config.php (เก็บเฉพาะ sha256)
// ข้อความที่พิมพ์เป็น ASCII เพราะคอนโซล Windows (cp874) แสดง UTF-8 เพี้ยน

$name = $argv[1] ?? '';
if (!preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $name)) {
    fwrite(STDERR, "usage: php tools/new_api_key.php <client-name, e.g. kiosk-opd-1>\n");
    exit(1);
}
$key = 'ck_' . bin2hex(random_bytes(24));
$hash = hash('sha256', $key);

echo "API key for '$name' (give it to the kiosk program; it is not stored anywhere):\n";
echo "  $key\n\n";
echo "Add this line inside 'rest_api' => ['clients' => [ ... ]] in api/config.php:\n";
echo "  '$name' => ['key_sha256' => '$hash', 'ips' => []],\n";
echo "(put the kiosk IP in 'ips' to lock the key to that machine)\n";
