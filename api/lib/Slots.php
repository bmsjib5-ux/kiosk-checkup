<?php
// Slot นัด: อยู่ที่ตารางคิวของ HOSxP (HosxpSlots) ตั้งแต่ 21/12/2569 · ไฟล์นี้เหลือส่วนของระบบตู้เอง
// - ปิดรับจองจากตู้ (checkup_slot_closed) เพราะตารางคิวของ HOSxP ไม่มีช่องปิดรับ
// - ตรวจรูปแบบเดือน/ช่วงเวลา

class Slots
{
    public static function validMonth(string $ym): bool
    {
        return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym);
    }

    /** ตารางคิวทั้งเดือน (จาก HOSxP) พร้อมจำนวนนัดค้างของตู้ */
    public static function month(string $ym): array
    {
        if (!self::validMonth($ym)) {
            throw new ApiError('BAD_REQUEST', 'เดือนไม่ถูกต้อง', 400);
        }
        return HosxpSlots::month($ym);
    }

    public static function validPeriod(string $p): bool
    {
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)-([01]\d|2[0-3]):([0-5]\d)$/', $p, $m)) {
            return false;
        }
        return $m[1] . $m[2] < $m[3] . $m[4];
    }

    /** ปิดรับจากตู้อยู่ไหม (ทั้งวันหรือเฉพาะช่วง) */
    public static function isClosed(string $date, string $period): bool
    {
        return (bool)Db::one("SELECT slot_date FROM checkup_slot_closed WHERE slot_date = ? AND (slot_period = 'ALL' OR slot_period = ?)", [$date, $period]);
    }

    /** ปิด/เปิดรับจากตู้เฉพาะช่วงเวลา (นัดเดิมยังอยู่) */
    public static function setClosed(string $date, string $period, bool $closed, string $by): void
    {
        if (!App::isDate($date) || ($period !== 'ALL' && !self::validPeriod($period))) {
            throw new ApiError('VALIDATION', 'วันที่หรือช่วงเวลาไม่ถูกต้อง', 422);
        }
        if ($closed) {
            Db::exec(Db::insertIgnore('checkup_slot_closed', ['slot_date', 'slot_period', 'closed_by']), [$date, $period, $by]);
        } else {
            Db::exec('DELETE FROM checkup_slot_closed WHERE slot_date = ? AND slot_period = ?', [$date, $period]);
        }
    }

    /** ปิด/เปิดรับทั้งวัน นัดเดิมยังอยู่ คืนจำนวนนัดค้าง · เปิดทั้งวัน = ล้างการปิดรายช่วงของวันนั้นด้วย */
    public static function closeDay(string $date, bool $closed, string $by = ''): array
    {
        if (!App::isDate($date)) {
            throw new ApiError('VALIDATION', 'วันที่ไม่ถูกต้อง', 422);
        }
        if ($closed) {
            self::setClosed($date, 'ALL', true, $by);
        } else {
            Db::exec('DELETE FROM checkup_slot_closed WHERE slot_date = ?', [$date]);
        }
        $pending = (int)Db::one("SELECT COUNT(*) c FROM checkup_booking WHERE slot_date = ? AND status = 'BOOKED'", [$date])['c'];
        return ['pending' => $pending];
    }
}
