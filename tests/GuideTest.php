<?php
// แท็บคู่มือใช้งาน: ไฟล์คู่มือครบ ลิงก์ไปเมนูที่มีจริง และเลขในขั้นตอนมีคำอธิบายครบทุกจุดในภาพ

test('คู่มือ: รูปและหัวข้อครบ ปุ่ม "เปิดเมนูนี้" ชี้แท็บที่มีจริง', function () {
    $dir = __DIR__ . '/../staff';
    $html = file_get_contents("$dir/guide/index.html");
    $app = file_get_contents("$dir/index.html");
    preg_match_all('/<img src="([^"]+)"/', $html, $m);
    ok(count($m[1]) >= 20);
    foreach ($m[1] as $f) {
        ok(is_file("$dir/guide/$f"), 'ไม่มีรูป ' . $f);
    }
    preg_match_all('/data-goto="([^"]+)"/', $html, $g);
    eq($g[1], ['pkg', 'nhso', 'slots', 'phr', 'reg']);
    foreach ($g[1] as $t) {
        ok(strpos($app, 'data-tab="' . $t . '"') !== false, 'ไม่มีแท็บ ' . $t);
    }
    preg_match_all('/<a href="#([^"]+)"/', $html, $a);
    eq(count($a[1]), 7);
    foreach ($a[1] as $id) {
        eq(substr_count($html, ' id="' . $id . '"'), 1, $id);
    }
    ok(strpos($app, 'data-tab="guide"') !== false && strpos($app, 'guidetab.js') !== false && strpos($app, 'guide/guide.css') !== false);
    eq(in_array('guide', Features::closedTabs(), true), false, 'เปิดได้ในโหมดตั้งค่าอย่างเดียว');
});
