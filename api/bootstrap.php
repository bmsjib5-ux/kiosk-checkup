<?php
// โหลดไลบรารีทั้งหมดของ API (ไม่มี composer)
// stack trace ใน log ห้ามมีค่าอาร์กิวเมนต์ (รหัสผ่านตอนล็อกอิน เลขบัตรประชาชน) ไม่งั้น error_log จะจดลงไฟล์
ini_set('zend.exception_ignore_args', '1');
foreach (['App', 'Features', 'Db', 'BmsSession', 'DirectSettings', 'HosxpDirect', 'HosxpSlots', 'HosxpVisit', 'Eligibility', 'LabHistory', 'Hosxp', 'Rights', 'Patients', 'Rules', 'Claims', 'Slots', 'Booking', 'Kiosk', 'Auth', 'RestApi', 'NhsoServices', 'NhsoAutoMap', 'NhsoCheck', 'Schema', 'BaseTables', 'PreVisit', 'Dashboard', 'NhsoPhr', 'DbSettings', 'Setup', 'ApiInfo'] as $cls) {
    $file = __DIR__ . '/lib/' . $cls . '.php';
    if (is_file($file)) {
        require_once $file;
    }
}
try {
    App::config();
} catch (ApiError $e) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $e->getMessage() . PHP_EOL);
        exit(1);
    }
    App::error($e->errCode, $e->getMessage(), $e->status);
    exit;
}
