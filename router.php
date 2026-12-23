<?php
// router สำหรับเครื่องพัฒนา: php -S localhost:8080 router.php
// ระบบจริงใช้ Apache (ดู README) โดย api/.htaccess ส่งทุกคำขอเข้า api/index.php

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// หน้าแรก = หน้าเจ้าหน้าที่ (ตู้อยู่ที่ /kiosk/) ส่งต่อ query ด้วย เพราะ HOSxP เปิดลิงก์พร้อม ?bms-session-id=
if ($path === '/' || $path === '' || $path === '/index.html') {
    $qs = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY);
    header('Location: /staff/' . ($qs !== '' ? '?' . $qs : ''));
    return true;
}
if ($path === '/favicon.ico') {
    header('Content-Type: image/x-icon');
    header('Cache-Control: max-age=86400');
    readfile(__DIR__ . '/app.ico');
    return true;
}
if (strpos($path, '/api/') === 0) {
    require __DIR__ . '/api/index.php';
    return true;
}
// ไม่เปิดไฟล์ภายในผ่านเว็บ
if (preg_match('#^/(api|tools|tests|database|docs|teaser-art|teaser-video|\.claude)(/|$)#', $path) || preg_match('#\.(php|sql|md)$#', $path)) {
    http_response_code(404);
    echo 'Not found';
    return true;
}
return false; // ให้ built-in server ส่งไฟล์ static (kiosk/, staff/)
