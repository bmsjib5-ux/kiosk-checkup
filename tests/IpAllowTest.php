<?php
// รายการ IP ที่อนุญาต (kiosk_allow_ips, rest_api.clients[].ips): IP ตรงตัว หรือช่วงแบบ CIDR เช่น 10.91.114.0/24

test('IP: ตรงตัวและช่วง CIDR (IPv4/IPv6)', function () {
    $list = ['127.0.0.1', '::1', '10.91.114.0/24'];
    eq(App::ipAllowed('127.0.0.1', $list), true);
    eq(App::ipAllowed('::1', $list), true);
    eq(App::ipAllowed('10.91.114.1', $list), true);
    eq(App::ipAllowed('10.91.114.254', $list), true);
    eq(App::ipAllowed('10.91.115.1', $list), false, 'นอกช่วง /24');
    eq(App::ipAllowed('192.168.1.5', $list), false);
    eq(App::ipAllowed('', $list), false, 'ไม่มี IP');
    eq(App::ipAllowed('10.91.114.5', ['10.91.114.0/abc', '10.91.114.0/33']), false, 'ช่วงเขียนผิด = ไม่ผ่าน');
    eq(App::ipAllowed('fd00::5', ['fd00::/64']), true);
    eq(App::ipAllowed('10.0.0.1', ['fd00::/64']), false, 'คนละตระกูล IP');
    eq(App::ipAllowed('10.1.2.3', ['10.0.0.0/8']), true);
    eq(App::ipAllowed('anything', ['0.0.0.0/0']), false, 'ไม่ใช่ IP');
});
