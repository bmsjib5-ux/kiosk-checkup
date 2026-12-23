<?php
// Front controller ของ API: /api/<กลุ่ม>/<path>
// ห้ามพิมพ์ warning/notice ปนคำตอบ JSON (มี path ของเซิร์ฟเวอร์) แปลงเป็น exception ให้ตอบ JSON แทน
ini_set('display_errors', '0');
set_error_handler(function (int $no, string $msg, string $file, int $line) {
    if (!(error_reporting() & $no)) {
        return false;
    }
    throw new ErrorException($msg, 0, $no, $file, $line);
});
require __DIR__ . '/bootstrap.php';

session_name('CHECKUPSID');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'path' => '/']);

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = preg_replace('#^.*?/api/#', '', $path);
$path = trim($path, '/');

/** ตาราง route: [method, regex, handler] handler รับ array ของกลุ่มที่ match */
$routes = [];
function route(string $method, string $pattern, callable $handler): void
{
    $GLOBALS['routes'][] = [$method, '#^' . $pattern . '$#', $handler];
}

require __DIR__ . '/routes/kiosk.php';
require __DIR__ . '/routes/staff.php';
require __DIR__ . '/routes/v1.php';

try {
    if (strpos($path, 'v1/') === 0 && Features::settingsOnly()) {
        v1Cors(); // ตู้ที่เรียกจากเบราว์เซอร์ต้องอ่านข้อความปิดใช้งานได้
    }
    if ($method !== 'OPTIONS') { // preflight ต้องผ่าน เบราว์เซอร์จึงอ่านข้อความของคำขอจริงได้
        Features::guard($path);
    }
    foreach ($routes as [$m, $re, $handler]) {
        if (preg_match($re, $path, $mm)) {
            if ($m !== $method) {
                continue;
            }
            $handler(array_slice($mm, 1));
            exit;
        }
    }
    throw new ApiError('NOT_FOUND', 'ไม่พบ API นี้', 404);
} catch (ApiError $e) {
    App::error($e->errCode, $e->getMessage(), $e->status, $e->extra);
} catch (Throwable $e) {
    error_log('[checkup] ' . $e);
    $known = Db::explain($e); // ตาราง checkup_ ยังไม่ได้สร้าง = บอกวิธีแก้ ไม่ใช่ข้อความกลาง
    if ($known) {
        App::error($known->errCode, $known->getMessage(), $known->status);
        exit;
    }
    App::error('SERVER_ERROR', 'ระบบขัดข้องชั่วคราว กรุณาลองใหม่หรือติดต่อเจ้าหน้าที่', 500);
}
