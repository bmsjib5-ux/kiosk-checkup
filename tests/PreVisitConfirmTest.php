<?php
// ยืนยันนัดตรวจสุขภาพ (ช่องยืนยันของ oapp): เลือกหลายคน/ทีละคน · ยิงบาร์โค้ด HN · ยกเลิกการยืนยัน
// ใช้ตัวช่วยจาก HosxpVisitTest.php (visitConfig / visitBooking / visitCleanup) · ใบนัดทดสอบเป็นของ HN 0012345 วันที่ 2026-12-28

function pcOapp(int $oappId): array
{
    return Db::one('SELECT oapp_confirm_type_id, oapp_confirm_datetime, oapp_confirm_method, oapp_confirm_note FROM oapp WHERE oapp_id = ?', [$oappId]);
}

/** ส่งใบนัดทดสอบ $n ใบเข้า HOSxP (วันเดียวกัน) แล้วเรียก $fn(ผลการส่ง[]) ลบคืนทุกใบเสมอ */
function pcWithSent(int $n, callable $fn): void
{
    visitConfig([], [getenv('CHECKUP_DB_NAME')]);
    $ids = [];
    try {
        $sent = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = $id = visitBooking();
            $sent[] = HosxpDirect::sendBooking($id, 'test');
        }
        $fn($sent);
    } finally {
        foreach ($ids as $id) {
            visitCleanup($id);
        }
    }
}

test('ยืนยันนัดทีละคน: เขียนช่องยืนยันของ oapp จดค่าเดิม แล้วยกเลิกคืนค่าเดิมได้', function () {
    pcWithSent(1, function ($s) {
        $pv = $s[0]['ckup_pre_visit_id'];
        $oapp = $s[0]['oapp_id'];
        eq(pvRow(Hosxp::preVisits('2026-12-28'), $pv)['confirmed'], false, 'ก่อนยืนยัน');
        Db::exec("UPDATE oapp SET oapp_confirm_type_id = 2, oapp_confirm_method = 'tel' WHERE oapp_id = ?", [$oapp]);

        $r = PreVisit::confirm([$pv], 'staff:somchai');
        eq(count($r['confirmed']), 1);
        eq($r['skipped'], []);
        $o = pcOapp($oapp);
        eq([(int)$o['oapp_confirm_type_id'], $o['oapp_confirm_method']], [1, 'Kiosk-CheckUP']);
        ok(strpos($o['oapp_confirm_note'], 'somchai') !== false, 'จดผู้ยืนยันในหมายเหตุ');
        $row = pvRow(Hosxp::preVisits('2026-12-28'), $pv);
        eq($row['confirmed'], true);
        eq($row['confirmed_at'], $r['confirmed'][0]['confirmed_at']);
        $log = Db::one('SELECT * FROM checkup_previsit_confirm WHERE id = ?', [$r['confirmed'][0]['log_id']]);
        eq([(int)$log['ckup_pre_visit_id'], (int)$log['oapp_id'], $log['method'], (int)$log['prev_confirm_type_id'], $log['prev_confirm_method'], $log['created_by']],
           [$pv, $oapp, 'CLICK', 2, 'tel', 'staff:somchai']);

        eq(array_column(PreVisit::confirm([$pv], 'staff:x')['skipped'], 'reason'), ['ALREADY'], 'ยืนยันซ้ำไม่เขียนทับ');

        $u = PreVisit::undoConfirm([$r['confirmed'][0]['log_id']], 'staff:somchai');
        eq(array_column($u['undone'], 'pre_visit_id'), [$pv]);
        $o = pcOapp($oapp);
        eq([(int)$o['oapp_confirm_type_id'], $o['oapp_confirm_method'], $o['oapp_confirm_datetime'], $o['oapp_confirm_note']], [2, 'tel', null, null], 'คืนค่าเดิมทุกช่อง');
        eq(pvRow(Hosxp::preVisits('2026-12-28'), $pv)['confirmed'], false);
        eq(array_column(PreVisit::undoConfirm([$r['confirmed'][0]['log_id']], 'staff:x')['skipped'], 'reason'), ['NOT_FOUND'], 'ยกเลิกซ้ำไม่ได้');
        Db::exec('DELETE FROM checkup_previsit_confirm WHERE oapp_id = ?', [$oapp]);
    });
});

test('ยืนยันหลายคนพร้อมกัน: ข้ามเลขที่ไม่มี นัดที่เริ่มตรวจแล้ว และนัดที่ยกเลิก', function () {
    pcWithSent(4, function ($s) {
        [$a, $b, $c, $d] = array_column($s, 'ckup_pre_visit_id');
        Db::exec('UPDATE ckup_pre_visit SET ckup_visit_status_type_id = 2 WHERE ckup_pre_visit_id = ?', [$c]);
        Db::exec('UPDATE oapp SET oapp_status_id = 4 WHERE oapp_id = ?', [$s[3]['oapp_id']]);
        $r = PreVisit::confirm([$a, $b, $c, $d, 999999991, $a], 'staff:t');
        eq(array_column($r['confirmed'], 'pre_visit_id'), [$a, $b]);
        $why = array_column($r['skipped'], 'reason', 'pre_visit_id');
        eq([$why[$c], $why[$d], $why[999999991]], ['PRE_VISIT_STARTED', 'OAPP_CLOSED', 'NOT_FOUND']);
        eq(pcOapp($s[2]['oapp_id'])['oapp_confirm_type_id'], null, 'ที่ข้ามไม่ถูกเขียน');
        eq(pcOapp($s[3]['oapp_id'])['oapp_confirm_type_id'], null);
        PreVisit::undoConfirm(array_column($r['confirmed'], 'log_id'), 'staff:t');
        eq(pcOapp($s[0]['oapp_id'])['oapp_confirm_type_id'], null);
        Db::exec('DELETE FROM checkup_previsit_confirm WHERE oapp_id IN (?, ?)', [$s[0]['oapp_id'], $s[1]['oapp_id']]);
    });
});

test('ยกเลิกการยืนยัน: HOSxP แก้ต่อไปแล้ว ไม่คืนค่า', function () {
    pcWithSent(1, function ($s) {
        $r = PreVisit::confirm([$s[0]['ckup_pre_visit_id']], 'staff:t');
        Db::exec("UPDATE oapp SET oapp_confirm_datetime = '2026-12-20 09:00:00' WHERE oapp_id = ?", [$s[0]['oapp_id']]);
        $u = PreVisit::undoConfirm([$r['confirmed'][0]['log_id']], 'staff:t');
        eq(array_column($u['skipped'], 'reason'), ['CHANGED_IN_HOSXP']);
        eq((int)pcOapp($s[0]['oapp_id'])['oapp_confirm_type_id'], 1, 'ค่าของ HOSxP ยังอยู่');
        Db::exec('UPDATE oapp SET oapp_confirm_type_id = NULL, oapp_confirm_datetime = NULL WHERE oapp_id = ?', [$s[0]['oapp_id']]);
        Db::exec('DELETE FROM checkup_previsit_confirm WHERE oapp_id = ?', [$s[0]['oapp_id']]);
    });
});

test('ยิงบาร์โค้ด HN: ยืนยันทันที (ไม่สน 0 นำหน้า) ยิงซ้ำบอกว่ายืนยันแล้ว ไม่พบ HN = 404', function () {
    pcWithSent(1, function ($s) {
        $r = PreVisit::confirmScan('12345', '2026-12-28', '2026-12-28', 'staff:t');
        eq(array_column($r['confirmed'], 'pre_visit_id'), [$s[0]['ckup_pre_visit_id']]);
        eq([$r['patient']['hn'], $r['patient']['appt_date']], ['0012345', '2026-12-28']);
        $log = Db::one('SELECT method FROM checkup_previsit_confirm WHERE id = ?', [$r['confirmed'][0]['log_id']]);
        eq($log['method'], 'SCAN');
        ok(strpos(pcOapp($s[0]['oapp_id'])['oapp_confirm_note'], 'บาร์โค้ด') !== false);
        $again = PreVisit::confirmScan('0012345', '2026-12-28', '2026-12-28', 'staff:t');
        eq([$again['confirmed'], $again['already']['hn']], [[], '0012345'], 'ยิงซ้ำ = ยืนยันไว้แล้ว ไม่เขียนอีก');
        throwsCode(function () { PreVisit::confirmScan('99999', '2026-12-28', '2026-12-28', 'staff:t'); }, 'NOT_FOUND');
        throwsCode(function () { PreVisit::confirmScan('12345', '2026-12-29', '2026-12-30', 'staff:t'); }, 'NOT_FOUND');
        throwsCode(function () { PreVisit::confirmScan('abc', '2026-12-28', '2026-12-28', 'staff:t'); }, 'BAD_REQUEST');
        PreVisit::undoConfirm([$r['confirmed'][0]['log_id']], 'staff:t');
        Db::exec('DELETE FROM checkup_previsit_confirm WHERE oapp_id = ?', [$s[0]['oapp_id']]);
    });
});

test('ยิงบาร์โค้ด HN: มีหลายนัดที่ยังไม่ยืนยัน ไม่ยืนยันอะไรเลย (ให้ติ๊กเลือกเอง)', function () {
    pcWithSent(2, function ($s) {
        throwsCode(function () { PreVisit::confirmScan('0012345', '2026-12-28', '2026-12-28', 'staff:t'); }, 'MULTIPLE');
        eq(pcOapp($s[0]['oapp_id'])['oapp_confirm_type_id'], null);
        eq(pcOapp($s[1]['oapp_id'])['oapp_confirm_type_id'], null);
    });
});

test('ยืนยันนัด: ฐานที่ไม่อนุญาตให้เขียน ไม่แตะ oapp · HN จากบาร์โค้ด', function () {
    pcWithSent(1, function ($s) {
        visitConfig([], []);
        try {
            throwsCode(function () use ($s) { PreVisit::confirm([$s[0]['ckup_pre_visit_id']], 'staff:t'); }, 'WRITE_NOT_ALLOWED');
            throwsCode(function () { PreVisit::confirmScan('12345', '2026-12-28', '2026-12-28', 'staff:t'); }, 'WRITE_NOT_ALLOWED');
            throwsCode(function () { PreVisit::undoConfirm([1], 'staff:t'); }, 'WRITE_NOT_ALLOWED');
        } finally {
            visitConfig([], [getenv('CHECKUP_DB_NAME')]);
        }
        eq(pcOapp($s[0]['oapp_id'])['oapp_confirm_type_id'], null);
        throwsCode(function () { PreVisit::confirm([], 'staff:t'); }, 'BAD_REQUEST');
    });
    ok(PreVisit::sameHn('000528266', '528266'));
    ok(PreVisit::sameHn(' 0012345 ', '12345'));
    ok(!PreVisit::sameHn('12345', '123456'));
    ok(!PreVisit::sameHn('000', '0'), 'ศูนย์ล้วนไม่นับว่าตรง');
});
