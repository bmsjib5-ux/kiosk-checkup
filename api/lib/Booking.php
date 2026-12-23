<?php
// จอง / ยกเลิก Slot นัด: Slot อยู่ที่ตารางคิวของ HOSxP (HosxpSlots) ตู้จอง 1 คิวใน opd_qs_slot ต่อใบนัด
// กันจองเกิน: HosxpSlots::claim = UPDATE opd_qs_slot ... WHERE opd_qs_slot_id = ? AND คิวยังว่าง (1 คิวจองได้ครั้งเดียว)
// ใบนัด (checkup_booking) กับการจองคิวอยู่คนละฐาน: จองคิวใน transaction ของใบนัด ล้มหลังจองคิว = คืนคิวทันที

class Booking
{
    /** วินาทีที่รอ lock ของ HN (อีกตู้/อีกแท็บกำลังจองให้ HN เดียวกัน) */
    public static int $lockTimeout = 5;

    /** ชื่อ named lock ต่อ HN ต่อฐาน (GET_LOCK ใช้ร่วมทั้งเซิร์ฟเวอร์ ยาวไม่เกิน 64 ตัว) */
    public static function lockName(string $hn): string
    {
        return 'checkup_book_' . substr(sha1(App::config()['db']['name'] . '|' . $hn), 0, 24);
    }

    /**
     * $items = [['rule_id'?, 'item_code', 'item_name', 'free' => bool, 'price'?, 'need_fasting'?, 'prep_note'?], ...]
     * throw ALREADY_BOOKED / SLOT_FULL
     */
    public static function book(string $hn, string $rightGroup, array $items, string $date, string $period): array
    {
        $today = App::today();
        // FOR UPDATE ล็อกไม่ได้เมื่อยังไม่มีแถว จึงใช้ named lock ต่อ HN กันจองซ้ำพร้อมกันจากสองตู้
        $lock = self::lockName($hn);
        if (!Db::lock($lock, self::$lockTimeout)) {
            throw new ApiError('BUSY', 'กำลังบันทึกนัดของท่านจากอีกเครื่อง กรุณารอสักครู่แล้วลองใหม่', 409);
        }
        try {
            $id = self::insertBooking($hn, $rightGroup, $items, $date, $period, $today);
        } finally {
            Db::unlock($lock);
        }

        // บันทึกนัดลง HOSxP (ปิดอยู่จนกว่าทีม HOSxP อนุมัติ)
        $oappId = Hosxp::writeAppointment(['booking_id' => $id, 'hn' => $hn, 'date' => $date, 'period' => $period]);
        if ($oappId !== null) {
            Db::exec('UPDATE checkup_booking SET oapp_id = ? WHERE booking_id = ?', [$oappId, $id]);
        }
        return self::get($id);
    }

    private static function insertBooking(string $hn, string $rightGroup, array $items, string $date, string $period, string $today): int
    {
        $claim = null;
        $id = 0;
        try {
            return Db::tx(function (PDO $pdo) use ($hn, $rightGroup, $items, $date, $period, $today, &$claim, &$id) {
                $st = $pdo->prepare("SELECT booking_id FROM checkup_booking WHERE hn = ? AND status = 'BOOKED' AND slot_date >= ? FOR UPDATE");
                $st->execute([$hn, $today]);
                if ($st->fetch()) {
                    throw new ApiError('ALREADY_BOOKED', 'คุณมีนัดตรวจสุขภาพอยู่แล้ว', 409);
                }
                if (Slots::isClosed($date, $period)) {
                    throw new ApiError('SLOT_FULL', 'ช่วงเวลานี้เต็มหรือปิดรับแล้ว กรุณาเลือกช่วงเวลาอื่น', 409);
                }
                $st = $pdo->prepare("INSERT INTO checkup_booking (hn, slot_date, slot_period, right_group, items, status) VALUES (?, ?, ?, ?, ?, 'BOOKED')");
                $st->execute([$hn, $date, $period, $rightGroup, json_encode(array_values($items), JSON_UNESCAPED_UNICODE)]);
                $id = (int)$pdo->lastInsertId();
                // จองคิวใน HOSxP (ไม่มีคิวว่าง = SLOT_FULL ใบนัดถูกย้อนทิ้ง)
                $claim = HosxpSlots::claim($date, $period, $id);
                $pdo->prepare('UPDATE checkup_booking SET qs_slot_id = ?, qs_db = ? WHERE booking_id = ?')->execute([$claim['qs_slot_id'], $claim['db'], $id]);
                return $id;
            });
        } catch (Throwable $e) {
            if ($claim !== null) {
                // จองคิวแล้วแต่บันทึกใบนัดไม่สำเร็จ: คืนคิว (ref_key ยังเป็นเลขใบนัดที่ถูกย้อน)
                try {
                    HosxpSlots::release($claim['qs_slot_id'], $id, $claim['db']);
                } catch (Throwable $x) {
                    error_log('[checkup] คืนคิว ' . $claim['qs_slot_id'] . ' ไม่สำเร็จ: ' . $x->getMessage());
                }
            }
            throw $e;
        }
    }

    /** ยกเลิกนัดและคืนคิวใน HOSxP คืน false ถ้านัดนี้ไม่ได้อยู่ในสถานะ BOOKED */
    public static function cancel(int $id): bool
    {
        return Db::tx(function (PDO $pdo) use ($id) {
            $st = $pdo->prepare('SELECT slot_date, slot_period, qs_slot_id, qs_db FROM checkup_booking WHERE booking_id = ? FOR UPDATE');
            $st->execute([$id]);
            $b = $st->fetch();
            if (!$b) {
                return false;
            }
            $st = $pdo->prepare("UPDATE checkup_booking SET status = 'CANCELLED' WHERE booking_id = ? AND status = 'BOOKED'");
            $st->execute([$id]);
            if ($st->rowCount() === 0) {
                return false;
            }
            // คืนคิวไม่ได้ (ต่อฐานไม่ได้/คนละฐาน) = throw ใบนัดยังไม่ถูกยกเลิก
            if ($b['qs_slot_id'] !== null) {
                HosxpSlots::release((int)$b['qs_slot_id'], $id, $b['qs_db']);
            }
            return true;
        });
    }

    public static function get(int $id): ?array
    {
        $r = Db::one('SELECT * FROM checkup_booking WHERE booking_id = ?', [$id]);
        if (!$r) {
            return null;
        }
        $r['booking_id'] = (int)$r['booking_id'];
        $r['items'] = json_decode($r['items'], true) ?: [];
        return $r;
    }

    /** นัดที่ยังไม่ถึงวัน (รวมวันนี้) ของ HN */
    public static function activeFor(string $hn, string $today): ?array
    {
        $r = Db::one("SELECT booking_id FROM checkup_booking WHERE hn = ? AND status = 'BOOKED' AND slot_date >= ? ORDER BY slot_date LIMIT 1", [$hn, $today]);
        return $r ? self::get((int)$r['booking_id']) : null;
    }

    /** รายชื่อผู้จองของวัน (หน้าเจ้าหน้าที่) */
    public static function forDate(string $date): array
    {
        $rows = Db::all('SELECT * FROM checkup_booking WHERE slot_date = ? ORDER BY slot_period, booking_id', [$date]);
        $names = Hosxp::namesByHn(array_unique(array_column($rows, 'hn')));
        return array_map(function ($r) use ($names) {
            $items = json_decode($r['items'], true) ?: [];
            return [
                'booking_id' => (int)$r['booking_id'],
                'hn' => $r['hn'],
                'name' => $names[$r['hn']] ?? '(ข้อมูลตัวอย่าง)',
                'slot_period' => $r['slot_period'],
                'right_group' => $r['right_group'],
                'items' => array_column($items, 'item_name'),
                'status' => $r['status'],
                'oapp_id' => $r['oapp_id'] === null ? null : (int)$r['oapp_id'],
                'created_at' => $r['created_at'],
            ];
        }, $rows);
    }

    /** ข้อมูลใบนัด (พิมพ์ที่ตู้) */
    public static function slip(array $booking, array $patient): array
    {
        $prep = [];
        $hasExtra = false;
        foreach ($booking['items'] as $it) {
            if (!empty($it['prep_note'])) {
                $prep[] = $it['prep_note'];
            }
            if (empty($it['free'])) {
                $hasExtra = true;
            }
        }
        $prep[] = 'นำบัตรประชาชนมาด้วย';
        if ($hasExtra) {
            $prep[] = 'รายการเสริมชำระเงินที่การเงินในวันนัด';
        }
        return [
            'booking_id' => $booking['booking_id'],
            'hn' => $booking['hn'],
            'name' => $patient['name'],
            'right_name' => $patient['right_name'],
            'date' => $booking['slot_date'],
            'period' => $booking['slot_period'],
            'hospital_name' => App::setting('hospital_name'),
            'location' => App::setting('location'),
            'items' => $booking['items'],
            'prep' => array_values(array_unique($prep)),
        ];
    }
}
