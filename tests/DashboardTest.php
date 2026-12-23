<?php
// หน้าแรก Dashboard การจองผ่านตู้ (Dashboard::kiosk) · ใช้วันที่สมมติปี 2031 ไม่ชนข้อมูลชุดทดสอบอื่น ลบแถวที่สร้างด้วยเลข id

/** สร้างใบนัด/แถวส่งเข้า HOSxP สมมติ แล้วลบคืนเมื่อจบ */
function withDashRows(callable $fn): void
{
    // ckup_ovst / ckup_pre_visit = ตาราง HOSxP จำลองในฐานทดสอบ (ฐานตรงของชุดทดสอบคือฐานเดียวกัน) ใช้เลขสูงไม่ชนของเดิม
    $made = ['checkup_booking' => [], 'checkup_hosxp_visit_write' => [], 'checkup_visit_open' => [], 'checkup_previsit_confirm' => [], 'checkup_api_log' => [],
             'ckup_ovst' => [], 'ckup_pre_visit' => []];
    $pk = ['checkup_booking' => 'booking_id', 'checkup_api_log' => 'log_id', 'ckup_ovst' => 'ckup_ovst_id', 'ckup_pre_visit' => 'ckup_pre_visit_id'];
    $add = function (string $table, array $row) use (&$made, $pk): int {
        $cols = array_keys($row);
        Db::exec('INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')', array_values($row));
        $key = $pk[$table] ?? 'id';
        $id = (int)Db::one("SELECT MAX($key) AS id FROM $table")['id'];
        $made[$table][] = $id;
        return $id;
    };
    try {
        $fn($add);
    } finally {
        foreach ($made as $table => $ids) {
            foreach ($ids as $id) {
                Db::exec('DELETE FROM ' . $table . ' WHERE ' . ($pk[$table] ?? 'id') . ' = ?', [$id]);
            }
        }
    }
}

function dashBooking(callable $add, array $o): int
{
    $items = json_encode([['rule_id' => 1, 'item_code' => 'FBS', 'package_id' => 1, 'package_name' => $o['pkg'] ?? 'แพ็กเกจ ก']], JSON_UNESCAPED_UNICODE);
    return $add('checkup_booking', ['hn' => $o['hn'], 'slot_date' => $o['appt'], 'slot_period' => $o['period'] ?? '08:00-09:00',
        'right_group' => $o['right'] ?? 'UC', 'items' => $items, 'status' => $o['status'] ?? 'BOOKED', 'created_at' => $o['booked'] . ' 09:00:00']);
}

function dashWrite(callable $add, array $o): int
{
    return $add('checkup_hosxp_visit_write', ['booking_id' => $o['booking_id'] ?? null, 'source' => $o['source'] ?? 'BOOKING', 'client' => $o['client'] ?? null,
        'appt_date' => $o['appt'], 'db_name' => $o['db'] ?? 'dash_other_db', 'hn' => $o['hn'], 'oapp_id' => $o['oapp'], 'ckup_pre_visit_id' => $o['pv'],
        'created_at' => ($o['booked'] ?? $o['appt']) . ' 10:00:00', 'deleted_at' => $o['deleted'] ?? null]);
}

test('Dashboard: ช่วงเวลาเป็นเดือนปฏิทินย้อนหลังรวมเดือนนี้ + หน่วยกราฟ', function () {
    eq(Dashboard::window('month', '2031-03-15'), ['2031-03-01', '2031-03-31', 'day']);
    eq(Dashboard::window('3m', '2031-03-15'), ['2031-01-01', '2031-03-31', 'week']);
    eq(Dashboard::window('6m', '2031-03-15'), ['2030-10-01', '2031-03-31', 'month']);
    eq(Dashboard::window('1y', '2031-03-15'), ['2030-04-01', '2031-03-31', 'month']);
    eq(Dashboard::window('xx', '2031-03-15'), ['2031-03-01', '2031-03-31', 'day'], 'ค่าแปลก = เดือนนี้');
});

test('Dashboard: ผลของการจอง ช่องทาง Package และกราฟ นับถูก (ตู้ในระบบ + ตู้ภายนอกส่งตรง) + visit จริงจาก HOSxP', function () {
    withDashRows(function ($add) {
        // 1 มาตรวจแล้ว (ส่งแล้ว ยืนยัน เปิด visit และมี ckup_ovst วันนัดใน HOSxP) · จองผ่าน REST bookFor ของ client dash-k
        $b1 = dashBooking($add, ['hn' => 'D0001', 'appt' => '2031-03-10', 'booked' => '2031-03-02', 'pkg' => 'แพ็กเกจ ก']);
        $add('checkup_api_log', ['created_at' => '2031-03-02 09:00:00', 'client' => 'dash-k', 'ip' => '127.0.0.1', 'method' => 'POST', 'path' => 'v1/bookings', 'status' => 200, 'hn' => 'D0001', 'booking_id' => $b1]);
        $w1 = dashWrite($add, ['booking_id' => $b1, 'hn' => 'D0001', 'appt' => '2031-03-10', 'oapp' => 1, 'pv' => 901]);
        $add('checkup_visit_open', ['db_name' => 'dash_other_db', 'ckup_pre_visit_id' => 901, 'write_id' => $w1, 'hn' => 'D0001', 'appt_date' => '2031-03-10', 'status' => 'OPENED']);
        $add('checkup_previsit_confirm', ['db_name' => 'dash_other_db', 'ckup_pre_visit_id' => 901, 'oapp_id' => 1, 'hn' => 'D0001', 'method' => 'API', 'set_datetime' => '2031-03-10 07:00:00']);
        $add('ckup_ovst', ['ckup_ovst_id' => 990001, 'vn' => '310310080001', 'patient_hn' => 'D0001', 'vstdate' => '2031-03-10']);
        // 2 ไม่มาตามนัด (ส่งแล้ว วันนัดผ่านไปแล้ว ไม่ได้เปิด visit) · ตู้ของ รพ.
        $b2 = dashBooking($add, ['hn' => 'D0002', 'appt' => '2031-03-11', 'booked' => '2031-03-03', 'right' => 'SSS', 'pkg' => 'แพ็กเกจ ข']);
        dashWrite($add, ['booking_id' => $b2, 'hn' => 'D0002', 'appt' => '2031-03-11', 'oapp' => 2, 'pv' => 902]);
        // 3 ยังไม่ส่งเข้า HOSxP (นัดหลังวันนี้) · 4 ยกเลิก
        dashBooking($add, ['hn' => 'D0003', 'appt' => '2031-03-20', 'booked' => '2031-03-03']);
        dashBooking($add, ['hn' => 'D0004', 'appt' => '2031-03-20', 'booked' => '2031-03-04', 'status' => 'CANCELLED']);
        // 5 ตู้ภายนอกส่งตรง รอวันนัด · 6 ตู้ภายนอกส่งตรงแล้วยกเลิก (ลบแล้ว) · 7 จองเดือนก่อน (อยู่นอกช่วงเดือนนี้)
        dashWrite($add, ['source' => 'REST_DIRECT', 'client' => 'dash-x', 'hn' => 'D0005', 'appt' => '2031-03-25', 'booked' => '2031-03-05', 'oapp' => 5, 'pv' => 905]);
        dashWrite($add, ['source' => 'REST_DIRECT', 'client' => 'dash-x', 'hn' => 'D0006', 'appt' => '2031-03-25', 'booked' => '2031-03-05', 'oapp' => 6, 'pv' => 906, 'deleted' => '2031-03-06 08:00:00']);
        dashBooking($add, ['hn' => 'D0007', 'appt' => '2031-03-02', 'booked' => '2031-02-20']);
        // 8 เปิด visit ใน HOSxP เอง (ระบบนี้ไม่ได้เปิด): ใบนัดในฐานตรงผูก ckup_ovst_id แล้ว = มาตรวจ (found)
        $b8 = dashBooking($add, ['hn' => 'D0008', 'appt' => '2031-03-12', 'booked' => '2031-03-06']);
        $add('ckup_pre_visit', ['ckup_pre_visit_id' => 990008, 'patient_hn' => 'D0008', 'ckup_pre_visit_vstdate' => '2031-03-12', 'ckup_visit_status_type_id' => 2, 'ckup_ovst_id' => 990008]);
        dashWrite($add, ['booking_id' => $b8, 'hn' => 'D0008', 'appt' => '2031-03-12', 'oapp' => 8, 'pv' => 990008, 'db' => getenv('CHECKUP_DB_NAME')]);
        // 9 ระบบนี้เคยเปิด visit แต่ใน HOSxP ไม่มีแล้ว (ถูกยกเลิกใน HOSxP) = ไม่มาตามนัด (missing)
        $b9 = dashBooking($add, ['hn' => 'D0009', 'appt' => '2031-03-13', 'booked' => '2031-03-06']);
        $w9 = dashWrite($add, ['booking_id' => $b9, 'hn' => 'D0009', 'appt' => '2031-03-13', 'oapp' => 9, 'pv' => 909]);
        $add('checkup_visit_open', ['db_name' => 'dash_other_db', 'ckup_pre_visit_id' => 909, 'write_id' => $w9, 'hn' => 'D0009', 'appt_date' => '2031-03-13', 'status' => 'OPENED']);

        $d = Dashboard::kiosk('month', 'booked', '2031-03-15');
        eq($d['totals']['all'], 8, 'นับตามวันที่จอง: ใบที่จองเดือนก่อนไม่นับ');
        eq([$d['totals']['active'], $d['totals']['cancelled'], $d['totals']['sent'], $d['totals']['confirmed']], [6, 2, 5, 1]);
        eq([$d['totals']['visited'], $d['totals']['no_show'], $d['totals']['show_rate'], $d['totals']['patients']], [2, 2, 50.0, 6]);
        eq([$d['hosxp']['checked'], $d['hosxp']['database'], $d['hosxp']['found'], $d['hosxp']['missing']], [true, getenv('CHECKUP_DB_NAME'), 1, 1]);
        $oc = array_column($d['outcomes'], 'n', 'key');
        eq($oc, ['VISITED' => 2, 'UPCOMING' => 1, 'WAIT_SEND' => 1, 'NO_SHOW' => 2, 'CANCELLED' => 2]);
        $ch = array_column($d['channels'], 'n', 'label');
        eq([$ch['ตู้ Kiosk ของโรงพยาบาล'] ?? 0, $ch['ตู้ภายนอก (API) · dash-k'] ?? 0, $ch['ตู้ภายนอก (API) · dash-x'] ?? 0], [4, 1, 1]);
        $pk = array_column($d['packages'], 'n', 'label');
        eq([$pk['แพ็กเกจ ก'] ?? 0, $pk['แพ็กเกจ ข'] ?? 0, $pk['ไม่ระบุ Package'] ?? 0], [4, 1, 1], 'นัดส่งตรงฐานอื่น = ไม่ระบุ Package');
        $rt = array_column($d['rights'], 'n', 'label');
        eq([$rt['บัตรทอง (UC)'] ?? 0, $rt['ประกันสังคม (SSS)'] ?? 0], [4, 1]);
        eq(count($d['trend']), 31);
        $day = array_column($d['trend'], null, 'key');
        eq([$day['2031-03-02']['api'], $day['2031-03-03']['kiosk'], $day['2031-03-04']['cancelled'], $day['2031-03-05']['api'], $day['2031-03-05']['cancelled'], $day['2031-03-06']['kiosk']], [1, 2, 1, 1, 1, 2]);

        $a = Dashboard::kiosk('month', 'appt', '2031-03-15');
        eq($a['totals']['all'], 9, 'นับตามวันนัด: ใบที่จองเดือนก่อนแต่นัดเดือนนี้นับด้วย');
        eq(array_column($a['trend'], null, 'key')['2031-03-02']['kiosk'], 1);
        $w = array_column($a['weekdays'], 'n', 'label');
        eq($w['จันทร์'], 1, '10 มี.ค. 2031 = วันจันทร์ (ไม่นับที่ยกเลิก)');

        eq(Dashboard::kiosk('3m', 'booked', '2031-03-15')['totals']['all'], 9);
        eq(Dashboard::kiosk('3m', 'booked', '2031-03-15')['trend'][0]['key'], '2030-12-30', 'สัปดาห์เริ่มวันจันทร์ (1 ม.ค. 2031 = วันพุธ)');
    });
});
