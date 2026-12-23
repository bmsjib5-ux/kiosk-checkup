<?php
// ผู้ป่วยในมุมของระบบตรวจสุขภาพ: ข้อมูล HOSxP + สิทธิ์ + ผลตัดสินสิทธิ์

class Patients
{
    /** เลขบัตรประชาชน 13 หลักพร้อม checksum */
    public static function validCid(string $cid): bool
    {
        if (!preg_match('/^\d{13}$/', $cid)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int)$cid[$i] * (13 - $i);
        }
        return (11 - $sum % 11) % 10 === (int)$cid[12];
    }

    /** "นายสมชาย ใจ***" */
    public static function maskName(?string $pname, ?string $fname, ?string $lname): string
    {
        $ln = (string)$lname;
        $shown = mb_strlen($ln) > 2 ? mb_substr($ln, 0, 2) . '***' : $ln;
        return trim(($pname ?? '') . ($fname ?? '') . ' ' . $shown);
    }

    private static function fromRow(?array $row): ?array
    {
        if (!$row) {
            return null;
        }
        $right = Rights::forHipdata($row['hipdata_code']);
        return [
            'hn' => $row['hn'],
            'name' => self::maskName($row['pname'], $row['fname'], $row['lname']),
            'full_name' => trim($row['pname'] . $row['fname'] . ' ' . $row['lname']),
            'sex' => (string)$row['sex'],
            'birthday' => $row['birthday'],
            'right_group' => $right['right_group'],
            'right_name' => $right['right_name'],
            'right_source' => $right['source'],
        ];
    }

    /** เลขบัตรเดียวมีหลาย HN (ประวัติแยกกัน) -> ให้เจ้าหน้าที่ตรวจ ไม่ตัดสินสิทธิ์จาก HN ใด HN หนึ่ง */
    public static function byCid(string $cid): ?array
    {
        $rows = Hosxp::findPatientsByCid($cid);
        if (count($rows) > 1) {
            throw new ApiError('DUPLICATE_HN', 'พบเลขบัตรนี้มากกว่า 1 HN ในระบบโรงพยาบาล กรุณาติดต่อเจ้าหน้าที่', 409);
        }
        return self::fromRow($rows[0] ?? null);
    }

    public static function byHn(string $hn): ?array
    {
        return self::fromRow(Hosxp::findPatientByHn($hn));
    }

    /** สิทธิ์จาก สปสช. ทับสิทธิ์ HOSxP เมื่อเช็กได้และรหัส maininscl มีในตารางแปลง (checkup_right_map) */
    public static function withNhso(array $p, ?array $nhso): array
    {
        // กลุ่มสิทธิ์ สปสช. ของผู้ป่วย (เงื่อนไข nhso_class_id ของกฎ) · null = ไม่รู้ (เช็กไม่ได้ / รายงานเคลม) กฎผ่าน
        $p['nhso_classes'] = $nhso && !empty($nhso['checked']) ? ($nhso['classes'] ?? []) : null;
        $r = $nhso && !empty($nhso['checked']) ? Rights::forNhso($nhso['maininscl']) : null;
        if ($r) {
            $p['right_group'] = $r['right_group'];
            $p['right_name'] = $r['right_name'];
            $p['right_source'] = 'NHSO';
        }
        return $p;
    }

    /** ผลเช็ก สปสช. ที่ส่งให้ตู้/โปรแกรมภายนอก (ไม่มีข้อมูลรายบุคคลจาก สปสช.) */
    public static function nhsoPublic(?array $nhso, array $p): array
    {
        if (!$nhso || empty($nhso['checked'])) {
            return ['checked' => false, 'reason' => $nhso['reason'] ?? 'DISABLED', 'message' => $nhso['message'] ?? 'ยังไม่ได้เช็กสิทธิ์กับ สปสช.'];
        }
        return [
            'checked' => true,
            'maininscl' => $nhso['maininscl'],
            'maininscl_name' => $nhso['maininscl_name'],
            'subinscl' => $nhso['subinscl'],
            'subinscl_name' => $nhso['subinscl_name'],
            'hmain' => $nhso['hmain'],
            'hmain_name' => $nhso['hmain_name'],
            'right_applied' => ($p['right_source'] ?? '') === 'NHSO', // false = รหัสสิทธิ์ยังไม่มีใน checkup_right_map ใช้สิทธิ์ HOSxP
            'service_ids' => array_keys($nhso['services']),
            'class_ids' => $nhso['classes'] ?? [],
        ];
    }

    /**
     * ผลตัดสินสิทธิ์ ณ $onDate (ใช้ Eligibility ตัวเดียวกับรายงานเคลม)
     * $nhso = ผล NhsoCheck::check() (ตู้/REST) จะกรองรายการฟรีด้วยรหัสบริการ สปสช. · null = ไม่ใช้ (รายงานเคลม)
     */
    public static function evaluate(array $patient, string $onDate, ?array $nhso = null): array
    {
        Hosxp::checkupDepartments(); // ไม่ได้ตั้งค่า -> หยุดก่อน
        if (empty($patient['birthday'])) {
            throw new ApiError('BIRTHDAY_MISSING', 'ไม่พบวันเกิดในระบบโรงพยาบาล ตรวจสอบสิทธิ์ไม่ได้ กรุณาติดต่อเจ้าหน้าที่', 422);
        }
        $rules = Rules::forEligibility();
        $labs = Rules::labCodesOf($rules);
        $history = LabHistory::load([$patient['hn']], $onDate, $onDate, Rules::labMapOf($rules)); // null = ปิดการเช็ก
        $ev = Eligibility::evaluate($patient, $onDate, $rules, function (string $item) use ($patient, $onDate, $labs) {
            return Hosxp::lastCheckupLabDate($patient['hn'], $item, $onDate, $labs[$item] ?? []);
        }, function (string $item) use ($history, $patient, $onDate) {
            return LabHistory::of($history, $patient['hn'], $item, $onDate);
        });
        if ($nhso === null) {
            return $ev;
        }
        $services = !empty($nhso['checked']) ? $nhso['services'] : null;
        return Eligibility::applyNhso($ev, $services === null ? [] : NhsoServices::servicesByItem($labs), $services, $onDate);
    }

    /** ข้อมูลที่ส่งให้ตู้ (ไม่มีเลขบัตรและวันเกิด) */
    public static function forKiosk(array $p, int $age): array
    {
        return [
            'hn' => $p['hn'],
            'name' => $p['name'],
            'sex' => $p['sex'],
            'age' => $age,
            'right_group' => $p['right_group'],
            'right_name' => $p['right_name'],
            'right_source' => $p['right_source'],
        ];
    }
}
