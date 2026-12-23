<?php
// ฐาน HOSxP ตรง (ชุดทดสอบชี้ hosxp_direct ไปที่ checkup_test ซึ่งมีตาราง oapp จำลอง)

test('ฐานตรง: ต่อได้ ชี้ฐานทดสอบ และอยู่ในรายชื่อที่เขียนได้', function () {
    $i = HosxpDirect::info();
    eq($i['connected'], true, $i['error'] ?? '');
    eq($i['database'], getenv('CHECKUP_DB_NAME'));
    eq($i['write_allowed'], true);
    eq($i['has_oapp'], true);
    eq(HosxpDirect::writeAllowed('hos'), false, 'ฐานจริงที่ไม่อยู่ในรายชื่อเขียนไม่ได้');
    eq(HosxpDirect::writeAllowed(''), false);
});

test('ฐานตรง: ตัดอักขระที่ฐาน WIN874 รับไม่ได้', function () {
    eq(HosxpDirect::cleanText('ทดสอบ · ระบบ – ≥ OK', 50), 'ทดสอบ ระบบ OK');
});
