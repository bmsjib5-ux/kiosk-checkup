<?php
// ตัวช่วยทดสอบ Slot นัด (ตารางคิว HOSxP จำลองใน checkup_test) ใช้ร่วมหลายไฟล์ · โหลดจาก run.php

const T_DATE = '2027-03-15';      // จันทร์
const T_PERIOD = '08:00-08:59';   // opd_queue_slot_id 1

/** ล้างตารางคิวของวันในฐานทดสอบ (ตาราง HOSxP จำลอง) + ใบนัด/แถวจดของวันนั้น */
function qsReset(string $date): void
{
    $doc = HosxpSlots::settings()['doctor_code'];
    Db::exec("DELETE FROM checkup_booking WHERE slot_date = ? OR hn LIKE 'T%'", [$date]);
    Db::exec('DELETE FROM opd_qs_slot WHERE schedule_date = ? AND doctor_code = ?', [$date, $doc]);
    Db::exec('DELETE FROM opd_queue_schedule WHERE schedule_date = ? AND doctor_code = ?', [$date, $doc]);
    Db::exec('DELETE FROM opd_qs_slot_summary WHERE schedule_date = ? AND doctor_code = ?', [$date, $doc]);
    Db::exec('DELETE FROM checkup_hosxp_qs_write WHERE schedule_date = ?', [$date]);
    Db::exec('DELETE FROM checkup_slot_closed WHERE slot_date = ?', [$date]);
}

/** เปิดตารางวันเดียว ช่วงเดียว $limits = [type_id => จำนวน] */
function qsMake(string $date, int $gid, array $limits): array
{
    return HosxpSlots::create($date, $date, [(int)date('N', strtotime($date))], [['slot_id' => $gid, 'limits' => $limits]], 'test');
}

/** ตาราง T_DATE ช่วง T_PERIOD รับ $capacity คน (คิวนัดหมาย) */
function resetTestSlot(int $capacity): void
{
    qsReset(T_DATE);
    qsMake(T_DATE, 1, [2 => $capacity]);
}

function bookedCount(): int
{
    $doc = HosxpSlots::settings()['doctor_code'];
    return (int)Db::one("SELECT COUNT(*) AS n FROM opd_qs_slot WHERE schedule_date = ? AND doctor_code = ? AND slot_register = 'Y'", [T_DATE, $doc])['n'];
}

function anItem(): array { return [['rule_id' => 3, 'item_code' => 'CBC', 'item_name' => 'CBC', 'free' => true]]; }

/** ช่วงเวลาที่ยังว่างในช่วงที่ตู้จองได้ (ก่อน $before) ไม่มี = เปิดตารางใหม่ให้ [slot_date, slot_period] */
function testFreeSlot(string $before = '2027-03-01'): array
{
    [$from, $to] = Kiosk::window();
    $to = min($to, date('Y-m-d', strtotime($before . ' -1 day')));
    foreach (HosxpSlots::range($from, $to) as $s) {
        if ($s['left'] > 0 && !$s['closed']) {
            return ['slot_date' => $s['date'], 'slot_period' => $s['period']];
        }
    }
    for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
        if ((int)$d->format('N') <= 5) {
            qsMake($d->format('Y-m-d'), 2, [2 => 5]);
            return ['slot_date' => $d->format('Y-m-d'), 'slot_period' => '09:00-09:59'];
        }
    }
    throw new Exception('ไม่มีวันให้เปิดตารางทดสอบ');
}
