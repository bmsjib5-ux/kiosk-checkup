<?php
// เปิด visit อัตโนมัติตามเวลานัด (ขั้นที่ 1) — งานตั้งเวลาเรียกทุก 5 นาที (tools/open_visits_task.ps1)
// php tools/open_visits.php                 รอบปกติ: ยกเลิกคนไม่มา (หลัง open_visit.close_day_at) แล้วเปิดนัดที่ถึงเวลา
// php tools/open_visits.php --dry-run       บอกว่าจะเปิดนัดไหน ไม่เขียน ไม่ขอเลข serial
// php tools/open_visits.php --force         รันแม้ open_visit.enabled = false (ทดสอบ)
// php tools/open_visits.php --now "2026-12-28 08:00:00"   แทนเวลาปัจจุบัน (ทดสอบเท่านั้น)
// เขียนได้เฉพาะฐานใน hosxp_direct.write_test_databases · พิมพ์เฉพาะ HN / VN ไม่พิมพ์ชื่อหรือเลขบัตร
require __DIR__ . '/../api/bootstrap.php';

if (Features::settingsOnly()) {
    echo "ปิดอยู่ (settings_only ใน api/config.php)\n";
    exit(0);
}
$dry = in_array('--dry-run', $argv, true);
$force = in_array('--force', $argv, true);
$i = array_search('--now', $argv, true);
$now = $i !== false && isset($argv[$i + 1]) ? (string)$argv[$i + 1] : date('Y-m-d H:i:s'); // เวลาจริงของเครื่อง ไม่ใช่ demo_today
if (strtotime($now) === false) {
    fwrite(STDERR, "--now ต้องเป็น Y-m-d H:i:s\n");
    exit(2);
}
if (!HosxpVisit::settings()['enabled'] && !$force) {
    echo "ปิดอยู่ (open_visit.enabled)\n";
    exit(0);
}
try {
    $db = HosxpDirect::currentDatabase();
    $r = HosxpVisit::run($now, $dry, 'auto');
    echo date('Y-m-d H:i:s', strtotime($now)), " ฐาน $db", $dry ? ' (dry-run ไม่เขียน)' : '', "\n";
    if ($r['busy']) {
        echo "อีกรอบกำลังทำงานอยู่ ข้ามรอบนี้\n";
        exit(0);
    }
    foreach ($r['no_show'] as $id) {
        echo "ยกเลิก visit คนไม่มา (log $id)\n";
    }
    foreach ($r['opened'] as $o) {
        echo ($dry ? 'จะเปิด' : 'เปิดแล้ว'), ' HN ', $o['hn'], isset($o['vn']) ? ' VN ' . $o['vn'] : ' นัด ' . $o['appt_time'], ' ใบ Lab ', $o['labs'], "\n";
    }
    foreach ($r['skipped'] as $o) {
        echo 'ข้าม HN ', $o['hn'], ': ', $o['reason'], "\n";
    }
    foreach ($r['failed'] as $o) {
        echo 'ไม่สำเร็จ HN ', $o['hn'], ': ', $o['reason'], "\n";
    }
    echo 'สรุป เปิด ', count($r['opened']), ' ข้าม ', count($r['skipped']), ' ไม่สำเร็จ ', count($r['failed']), ' ยกเลิกคนไม่มา ', count($r['no_show']), "\n";
    exit($r['failed'] ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
