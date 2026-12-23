<?php
// ตัวช่วยทดสอบที่ใช้ร่วมกัน: HosxpVisitTest / RestAppointmentTest (ไม่ใช่ไฟล์ *Test.php จึงไม่ถูกรันเอง)

function visitConfig(array $o = [], ?array $writeDbs = null): void
{
    $ref = new ReflectionProperty(App::class, 'config');
    $ref->setAccessible(true);
    $cfg = App::config();
    $cfg['hosxp_visit'] = array_merge(['clinic' => '045', 'depcode' => 'CHK', 'doctor' => 'D01', 'staff' => 'kiosk', 'service_type_id' => 2], $o);
    if ($writeDbs !== null) {
        $cfg['hosxp_direct']['write_test_databases'] = $writeDbs;
    }
    $ref->setValue(null, $cfg);
}

/** ใบนัดทดสอบของ HN 0012345: กฎรายการ FBS / Lipid / CBC / Creatinine + กฎระดับ Package (Uric acid) + CXR + รายการเสริม */
function visitBooking(string $status = 'BOOKED', ?array $items = null): int
{
    $rid = function (int $detail) {
        return (int)Db::one('SELECT rule_id FROM checkup_rule WHERE prog_detail_id = ? ORDER BY rule_id LIMIT 1', [$detail])['rule_id'];
    };
    $items = $items ?? [
        ['rule_id' => $rid(11), 'item_code' => 'FBS', 'item_name' => 'FBS', 'free' => true],
        ['rule_id' => $rid(12), 'item_code' => 'LIPID', 'item_name' => 'Lipid', 'free' => true],
        ['rule_id' => $rid(13), 'item_code' => 'CBC', 'item_name' => 'CBC', 'free' => true],
        ['rule_id' => $rid(14), 'item_code' => 'CR', 'item_name' => 'Creatinine', 'free' => true],
        ['rule_id' => -(7 * 1000000000 + 15), 'item_code' => 'UA', 'item_name' => 'Uric acid', 'free' => true],
        ['rule_id' => -(7 * 1000000000 + 33), 'item_code' => 'CXR', 'item_name' => 'CXR', 'free' => true],
        ['item_code' => 'EXTRA1', 'item_name' => 'ตรวจเสริม', 'free' => false, 'price' => 100],
    ];
    Db::exec("INSERT INTO checkup_booking (hn, slot_date, slot_period, right_group, items, status) VALUES ('0012345', '2026-12-28', '08:00-12:00', 'UC', ?, ?)",
        [json_encode($items, JSON_UNESCAPED_UNICODE), $status]);
    return (int)Db::one('SELECT MAX(booking_id) AS id FROM checkup_booking')['id'];
}

function visitCleanup(int $bookingId): void
{
    foreach (Db::all('SELECT id FROM checkup_hosxp_visit_write WHERE booking_id = ? AND deleted_at IS NULL', [$bookingId]) as $r) {
        HosxpDirect::deleteVisitWrite((int)$r['id'], 'test');
    }
    Db::exec('DELETE FROM checkup_booking WHERE booking_id = ?', [$bookingId]);
}
