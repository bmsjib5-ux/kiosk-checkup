<?php
// API ของตู้ (จำกัดตาม IP ใน config: kiosk_allow_ips)

function kioskGuard(): void
{
    $allow = App::config()['kiosk_allow_ips'] ?? [];
    if ($allow && !App::ipAllowed((string)($_SERVER['REMOTE_ADDR'] ?? ''), (array)$allow)) {
        throw new ApiError('FORBIDDEN', 'เครื่องนี้ไม่ได้รับอนุญาตให้ใช้งานตู้', 403);
    }
    if (Hosxp::kioskDirect()) {
        Hosxp::useDirect();
    }
}

function &kioskSession(): array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    if (!isset($_SESSION['kiosk']) || !is_array($_SESSION['kiosk'])) {
        $_SESSION['kiosk'] = [];
    }
    return $_SESSION['kiosk'];
}

route('GET', 'kiosk/config', function () {
    kioskGuard();
    App::json(Kiosk::config());
});

route('POST', 'kiosk/lookup', function () {
    kioskGuard();
    $s = &kioskSession();
    $body = App::body();
    App::json(Kiosk::lookup(App::str($body, 'cid'), $s));
});

route('GET', 'kiosk/slots', function () {
    kioskGuard();
    App::json(Kiosk::slots((string)($_GET['month'] ?? '')));
});

route('POST', 'kiosk/book', function () {
    kioskGuard();
    $s = &kioskSession();
    App::json(Kiosk::book($s, App::body()));
});

route('POST', 'kiosk/reset', function () {
    kioskGuard();
    $s = &kioskSession();
    $s = [];
    App::json(true);
});
