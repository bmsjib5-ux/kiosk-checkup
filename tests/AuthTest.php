<?php
// ทดสอบล็อกอินเจ้าหน้าที่ (บัญชีทดสอบจาก config dev_staff)

test('ล็อกอินผิด -> AUTH_FAILED, ถูก -> ได้ผู้ใช้ใน session', function () {
    $s = [];
    throwsCode(function () use (&$s) { Auth::login('admin', 'wrong', $s); }, 'AUTH_FAILED');
    throwsCode(function () use (&$s) { Auth::login('nobody', 'x', $s); }, 'AUTH_FAILED');
    eq(isset($s['staff']), false);
    $u = Auth::login('admin', App::config()['dev_staff']['password'], $s);
    eq($u['username'], 'admin');
    eq(Auth::user($s)['username'], 'admin');
});

test('ไม่ล็อกอิน -> UNAUTHORIZED', function () {
    $s = [];
    throwsCode(function () use (&$s) { Auth::user($s, true); }, 'UNAUTHORIZED');
});
