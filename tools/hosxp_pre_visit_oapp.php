<?php
// เพิ่มช่อง ckup_pre_visit.oapp_id (จับคู่ชุดเตรียมตรวจกับใบนัด oapp) ในฐาน HOSxP ที่ต่อตรง (hosxp_direct)
// php tools/hosxp_pre_visit_oapp.php          แสดง SQL อย่างเดียว (ส่งให้ทีม HOSxP พิจารณา)
// php tools/hosxp_pre_visit_oapp.php --apply  เพิ่มช่องจริง ได้เฉพาะฐานใน write_test_databases แล้วเติมเลขนัดให้ชุดที่ระบบตู้เคยส่ง
// ckup_pre_visit เป็นตารางของ HOSxP: ห้ามใช้ --apply กับฐานจริงจนกว่าทีม HOSxP อนุมัติ (AGENTS.md)
require __DIR__ . '/../api/bootstrap.php';

$apply = in_array('--apply', $argv, true);
try {
    $db = HosxpDirect::currentDatabase();
    echo "-- ฐาน: $db (" . HosxpDirect::driver() . ")\n";
    foreach (HosxpDirect::preVisitOappSql(HosxpDirect::driver()) as $sql) {
        echo $sql, ";\n";
    }
    if (!$apply) {
        echo "-- ยังไม่ได้เพิ่ม ใส่ --apply เพื่อเพิ่มในฐานทดสอบ\n";
        exit(0);
    }
    $r = HosxpDirect::addPreVisitOappColumn();
    echo $r['column_added'] ? "เพิ่มช่อง oapp_id แล้ว\n" : "มีช่อง oapp_id อยู่แล้ว\n";
    echo "เติมเลขนัด {$r['filled']} แถว จากชุดที่ส่งไว้ {$r['sent_sets']} ชุด\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
