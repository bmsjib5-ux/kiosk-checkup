<?php
// อ่าน/แก้กฎสิทธิ์ (checkup_rule) และการผูก lab (checkup_rule_lab)
// กฎ 1 แถว = เงื่อนไขของรายการ 1 รายการใน Package ของ HOSxP (package_id = ckup_prog_id, prog_detail_id = ckup_prog_detail_id)
// เงื่อนไขระดับ Package (checkup_pkg_rule) = ค่าตั้งต้นของรายการ Lab / Lab Group ใน Package ที่ไม่มีกฎของตัวเอง (active = 1)
// forEligibility() กางเงื่อนไข Package ออกเป็นกฎรายรายการ (rule_id ติดลบ) ให้ Eligibility ใช้เหมือนกฎปกติ

class Rules
{
    /** M = ทุก N เดือน · F = ทุก N ปีงบประมาณ (interval_month = N * 12) · O = ครั้งเดียว (interval_month = 0) */
    public const INTERVAL_KINDS = ['M', 'F', 'O'];

    private const SELECT = "SELECT r.*, (SELECT COUNT(*) FROM checkup_rule_lab m WHERE m.item_code = r.item_code) AS lab_count FROM checkup_rule r";

    /** ช่องที่ใช้ร่วมกันทั้งสองตาราง: แปลงชนิด (ฐานเก่าที่ยังไม่รัน 007 ได้ค่าตั้งต้นแบบเดิม) */
    private static function shapeExtra(array $r): array
    {
        $r['age_max'] = $r['age_max'] === null ? null : (int)$r['age_max'];
        $r['born_before_be'] = isset($r['born_before_be']) && $r['born_before_be'] !== null ? (int)$r['born_before_be'] : null;
        $r['interval_kind'] = in_array($r['interval_kind'] ?? 'M', self::INTERVAL_KINDS, true) ? ($r['interval_kind'] ?? 'M') : 'M';
        $r['rate'] = isset($r['rate']) && $r['rate'] !== null ? (float)$r['rate'] : null;
        $r['nhso_class_id'] = isset($r['nhso_class_id']) && $r['nhso_class_id'] !== '' ? (string)$r['nhso_class_id'] : null;
        foreach (['payer_fund', 'claim_system', 'source_note'] as $k) {
            $r[$k] = $r[$k] ?? null;
        }
        return $r;
    }

    private static function shape(array $r): array
    {
        foreach (['rule_id', 'package_id', 'age_min', 'interval_month', 'need_fasting', 'active', 'lab_count'] as $k) {
            $r[$k] = (int)$r[$k];
        }
        $r = self::shapeExtra($r);
        $r['prog_detail_id'] = isset($r['prog_detail_id']) && $r['prog_detail_id'] !== null ? (int)$r['prog_detail_id'] : null;
        $r['sex'] = $r['sex'] === null || $r['sex'] === '' ? null : (string)$r['sex'];
        $r['has_lab'] = $r['lab_count'] > 0;
        return $r;
    }

    /** item_code => [lab_items_code ...] จาก checkup_rule_lab */
    private static function labsByItem(): array
    {
        $labs = [];
        foreach (Db::all('SELECT item_code, lab_items_code FROM checkup_rule_lab ORDER BY item_code, lab_items_code') as $m) {
            $labs[$m['item_code']][] = (int)$m['lab_items_code'];
        }
        return $labs;
    }

    /**
     * กฎทั้งหมด (Eligibility กรอง active / ช่วงวันที่เอง) + กฎที่กางจากเงื่อนไข Package
     * ทุกแถวมี lab_codes (lab ใน HOSxP ที่ใช้หาประวัติรอบตรวจและแถวในรายงานเคลม)
     */
    public static function forEligibility(): array
    {
        $rules = array_map([self::class, 'shape'], Db::all(self::SELECT . ' ORDER BY r.rule_id'));
        $labs = self::labsByItem();
        foreach ($rules as &$r) {
            $r['lab_codes'] = $labs[$r['item_code']] ?? [];
        }
        unset($r);
        return array_merge($rules, self::expandPackageRules($rules, $labs));
    }

    /** [lab_items_code => [item_code ...]] จากกฎ (ส่งให้ Hosxp แทนการอ่าน checkup_rule_lab อย่างเดียว) */
    public static function labMapOf(array $rules): array
    {
        $map = [];
        foreach ($rules as $r) {
            foreach ($r['lab_codes'] ?? [] as $c) {
                $map[(int)$c][$r['item_code']] = $r['item_code'];
            }
        }
        return array_map('array_values', $map);
    }

    /** item_code => [lab_items_code ...] จากกฎ */
    public static function labCodesOf(array $rules): array
    {
        $out = [];
        foreach ($rules as $r) {
            foreach ($r['lab_codes'] ?? [] as $c) {
                $out[$r['item_code']][(int)$c] = (int)$c;
            }
        }
        return array_map('array_values', $out);
    }

    private static function setKey(array $codes): string
    {
        $codes = array_values(array_unique(array_map('intval', $codes)));
        sort($codes);
        return implode(',', $codes);
    }

    /**
     * กางเงื่อนไข Package เป็นกฎรายรายการ
     * - ข้ามรายการที่มีกฎของตัวเอง (checkup_rule.prog_detail_id ตรง และ active = 1 แม้สิ้นสุดแล้ว: เลิกใช้ = ตั้งใจหยุด)
     * - ข้ามรายการที่ไม่มี lab (X-Ray / ค่าบริการ): นับรอบตรวจและตรวจเคลมไม่ได้
     * - รหัสรายการ: ถ้า lab ชุดเดียวกันมีรหัสรายการอยู่แล้ว (เช่น FBS) ใช้รหัสนั้น ไม่ให้ตู้แสดงซ้ำ ไม่งั้น LAB<รหัส> / LG<รหัสกลุ่ม>
     * - rule_id = -(pkg_rule_id * 1e9 + ckup_prog_detail_id) คงที่ทุกครั้งที่คำนวณ
     */
    private static function expandPackageRules(array $itemRules, array $labs): array
    {
        $byPkg = [];
        foreach (Db::all('SELECT * FROM checkup_pkg_rule WHERE active = 1 ORDER BY pkg_rule_id') as $pr) {
            $pr = self::shapePkg($pr);
            $byPkg[$pr['package_id']][] = $pr;
        }
        if (!$byPkg) {
            return [];
        }
        $own = [];
        foreach ($itemRules as $r) {
            if ($r['active'] && $r['prog_detail_id']) {
                $own[$r['prog_detail_id']] = true;
            }
        }
        $bySet = [];
        foreach ($labs as $item => $codes) {
            $bySet[self::setKey($codes)] = $bySet[self::setKey($codes)] ?? (string)$item;
        }
        $out = [];
        foreach (Hosxp::packages() as $p) {
            if (empty($byPkg[$p['prog_id']]) || !$p['active']) {
                continue;
            }
            foreach ($p['items'] as $i) {
                $codes = array_values(array_unique(array_map('intval', array_column($i['labs'], 'lab_items_code'))));
                if (isset($own[$i['detail_id']]) || !$codes || !in_array($i['type_id'], [2, 3], true)) {
                    continue;
                }
                $code = $bySet[self::setKey($codes)] ?? (($i['type_id'] === 3 ? 'LG' : 'LAB') . preg_replace('/[^A-Z0-9_]/', '', strtoupper((string)$i['items_code'])));
                foreach ($byPkg[$p['prog_id']] as $pr) {
                    $out[] = [
                        'rule_id' => -($pr['pkg_rule_id'] * 1000000000 + $i['detail_id']),
                        'pkg_rule_id' => $pr['pkg_rule_id'],
                        'package_id' => $p['prog_id'],
                        'package_name' => $pr['package_name'],
                        'prog_detail_id' => $i['detail_id'],
                        'item_code' => $code,
                        'item_name' => $i['name'],
                        'right_group' => $pr['right_group'],
                        'nhso_class_id' => $pr['nhso_class_id'],
                        'sex' => $pr['sex'],
                        'age_min' => $pr['age_min'],
                        'age_max' => $pr['age_max'],
                        'born_before_be' => $pr['born_before_be'],
                        'interval_kind' => $pr['interval_kind'],
                        'interval_month' => $pr['interval_month'],
                        'need_fasting' => $pr['need_fasting'],
                        'prep_note' => $pr['prep_note'],
                        'claim_code' => $pr['claim_code'],
                        'payer_fund' => $pr['payer_fund'],
                        'claim_system' => $pr['claim_system'],
                        'rate' => $pr['rate'],
                        'source_note' => $pr['source_note'],
                        'active' => 1,
                        'effective_from' => $pr['effective_from'],
                        'effective_to' => $pr['effective_to'],
                        'lab_count' => count($codes),
                        'has_lab' => true,
                        'lab_codes' => $codes,
                    ];
                }
            }
        }
        return $out;
    }

    /** $withNames = false: ไม่อ่าน HOSxP (lab_items_name เป็น null ให้ผู้เรียกเติมเอง) */
    public static function all(bool $withNames = true): array
    {
        $rules = array_map([self::class, 'shape'], Db::all(self::SELECT . ' ORDER BY r.package_id, r.rule_id'));
        $labs = [];
        foreach (Db::all('SELECT m.item_code, m.lab_items_code FROM checkup_rule_lab m ORDER BY m.lab_items_code') as $m) {
            $labs[$m['item_code']][] = (int)$m['lab_items_code'];
        }
        $names = $withNames ? Hosxp::labItemNames(array_unique(array_merge([], ...array_values($labs ?: [[]])))) : null;
        foreach ($rules as &$r) {
            $r['labs'] = array_map(function ($c) use ($names) {
                return ['lab_items_code' => $c, 'lab_items_name' => $names === null ? null : ($names[$c] ?? '(ไม่พบใน HOSxP)')];
            }, $labs[$r['item_code']] ?? []);
        }
        return $rules;
    }

    public static function get(int $id): ?array
    {
        $r = Db::one(self::SELECT . ' WHERE r.rule_id = ?', [$id]);
        return $r ? self::shape($r) : null;
    }

    /** ตัวตรวจค่าข้อความ/จำนวนเต็มจากฟอร์ม (โยน VALIDATION) */
    private static function readers(array $in): array
    {
        $str = function ($k, $max, $required = true) use ($in) {
            if (isset($in[$k]) && !is_scalar($in[$k])) {
                throw new ApiError('VALIDATION', "$k ไม่ถูกต้อง", 422, ['field' => $k]);
            }
            $v = isset($in[$k]) ? trim((string)$in[$k]) : '';
            if ($required && $v === '') {
                throw new ApiError('VALIDATION', "กรุณากรอก $k", 422, ['field' => $k]);
            }
            if (mb_strlen($v) > $max) {
                throw new ApiError('VALIDATION', "$k ยาวเกิน $max ตัวอักษร", 422, ['field' => $k]);
            }
            return $v === '' ? null : $v;
        };
        $int = function ($k, $min, $max, $nullable = false) use ($in) {
            $v = $in[$k] ?? null;
            if ($v === null || $v === '') {
                if ($nullable) {
                    return null;
                }
                throw new ApiError('VALIDATION', "กรุณากรอก $k", 422, ['field' => $k]);
            }
            if (!is_numeric($v) || (int)$v != $v || $v < $min || $v > $max) {
                throw new ApiError('VALIDATION', "$k ต้องเป็นจำนวนเต็ม {$min}–{$max}", 422, ['field' => $k]);
            }
            return (int)$v;
        };
        return [$str, $int];
    }

    /** เงื่อนไขที่ใช้ร่วมกันทั้งกฎรายรายการและกฎระดับ Package */
    private static function conditions(array $in): array
    {
        [$str, $int] = self::readers($in);
        $row = [
            'right_group' => $str('right_group', 10),
            // กลุ่มสิทธิ์ สปสช. (class_id) ว่าง = ไม่จำกัด
            'nhso_class_id' => $str('nhso_class_id', 10, false),
            'sex' => $str('sex', 1, false),
            'age_min' => $int('age_min', 0, 120),
            'age_max' => $int('age_max', 0, 120, true),
            'born_before_be' => $int('born_before_be', 2400, 2700, true),
            'interval_kind' => $str('interval_kind', 1, false) ?? 'M',
            'interval_month' => 0,
            'need_fasting' => empty($in['need_fasting']) ? 0 : 1,
            'prep_note' => $str('prep_note', 200, false),
            'claim_code' => $str('claim_code', 30, false),
            'payer_fund' => $str('payer_fund', 10, false),
            'claim_system' => $str('claim_system', 20, false),
            'rate' => null,
            'source_note' => $str('source_note', 250, false),
            'effective_from' => $str('effective_from', 10),
            'effective_to' => $str('effective_to', 10, false),
        ];
        if (!in_array($row['interval_kind'], self::INTERVAL_KINDS, true)) {
            throw new ApiError('VALIDATION', 'วิธีนับรอบต้องเป็น M (เดือน) F (ปีงบประมาณ) หรือ O (ครั้งเดียว)', 422, ['field' => 'interval_kind']);
        }
        // M: จำนวนเดือน · F: ส่งมาเป็น interval_years (หรือ interval_month ที่หาร 12 ลงตัว) เก็บเป็นเดือน · O: 0
        if ($row['interval_kind'] === 'M') {
            $row['interval_month'] = $int('interval_month', 1, 600);
        } elseif ($row['interval_kind'] === 'F') {
            if (isset($in['interval_years']) && $in['interval_years'] !== '') {
                $row['interval_month'] = $int('interval_years', 1, 50) * 12;
            } else {
                $m = $int('interval_month', 12, 600);
                if ($m % 12) {
                    throw new ApiError('VALIDATION', 'นับรอบตามปีงบประมาณต้องเป็นจำนวนปีเต็ม', 422, ['field' => 'interval_month']);
                }
                $row['interval_month'] = $m;
            }
        }
        $rate = $in['rate'] ?? null;
        if ($rate !== null && $rate !== '') {
            if (!is_scalar($rate) || !is_numeric($rate) || $rate < 0 || $rate > 99999999) {
                throw new ApiError('VALIDATION', 'อัตราจ่ายต้องเป็นตัวเลข 0 ขึ้นไป', 422, ['field' => 'rate']);
            }
            $row['rate'] = round((float)$rate, 2);
        }
        if ($row['nhso_class_id'] !== null) {
            $row['nhso_class_id'] = strtoupper($row['nhso_class_id']);
            if (!NhsoServices::classExists($row['nhso_class_id'])) {
                throw new ApiError('VALIDATION', 'ไม่พบกลุ่มสิทธิ์ สปสช. ' . $row['nhso_class_id'] . ' (เพิ่มได้ที่แท็บ Map รหัส สปสช.)', 422, ['field' => 'nhso_class_id']);
            }
        }
        if ($row['sex'] !== null && !in_array($row['sex'], ['1', '2'], true)) {
            throw new ApiError('VALIDATION', 'เพศต้องเป็น 1 (ชาย) 2 (หญิง) หรือว่าง', 422, ['field' => 'sex']);
        }
        if ($row['age_max'] !== null && $row['age_max'] < $row['age_min']) {
            throw new ApiError('VALIDATION', 'อายุสูงสุดต้องไม่น้อยกว่าอายุต่ำสุด', 422, ['field' => 'age_max']);
        }
        if (!App::isDate($row['effective_from'])) {
            throw new ApiError('VALIDATION', 'วันที่เริ่มใช้ไม่ถูกต้อง', 422, ['field' => 'effective_from']);
        }
        if ($row['effective_to'] !== null && (!App::isDate($row['effective_to']) || $row['effective_to'] < $row['effective_from'])) {
            throw new ApiError('VALIDATION', 'วันที่สิ้นสุดต้องไม่ก่อนวันที่เริ่มใช้', 422, ['field' => 'effective_to']);
        }
        return $row;
    }

    /** ตรวจและเพิ่ม/แก้กฎ คืน rule_id */
    public static function save(array $in, string $user, ?int $id = null): int
    {
        [$str, $int] = self::readers($in);
        $row = [
            'package_id' => $int('package_id', 1, 999999),
            'package_name' => $str('package_name', 200),
            // รายการใน Package ของ HOSxP (ckup_prog_detail_id) ว่าง = ยังไม่ผูก
            'prog_detail_id' => $int('prog_detail_id', 1, 2147483647, true),
            'item_code' => $str('item_code', 20),
            'item_name' => $str('item_name', 200),
        ];
        if (!preg_match('/^[A-Z0-9_]+$/', $row['item_code'])) {
            throw new ApiError('VALIDATION', 'รหัสรายการตรวจใช้ได้เฉพาะ A–Z 0–9 และ _', 422, ['field' => 'item_code']);
        }
        $row += self::conditions($in);
        $row['updated_by'] = $user;
        if (array_key_exists('lab_codes', $in) && !is_array($in['lab_codes'])) {
            throw new ApiError('VALIDATION', 'lab_codes ต้องเป็นรายการรหัส lab', 422, ['field' => 'lab_codes']);
        }

        // กฎ + lab ที่ผูก บันทึกใน transaction เดียว (ไม่ค้างครึ่งทาง)
        return Db::tx(function () use ($row, $id, $in, $user) {
            if ($id === null) {
                $cols = array_keys($row);
                Db::exec('INSERT INTO checkup_rule (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', array_values($row));
                $id = (int)Db::pdo()->lastInsertId();
            } else {
                if (!self::get($id)) {
                    throw new ApiError('NOT_FOUND', 'ไม่พบกฎนี้', 404);
                }
                $set = implode(',', array_map(function ($c) { return "$c = ?"; }, array_keys($row)));
                Db::exec("UPDATE checkup_rule SET $set WHERE rule_id = ?", array_merge(array_values($row), [$id]));
            }
            if (array_key_exists('lab_codes', $in)) {
                self::setLabs($row['item_code'], $in['lab_codes'], $user);
            }
            return $id;
        });
    }

    /** เลิกใช้กฎตั้งแต่วันที่ (ใส่วันสิ้นสุด) รายงานเคลมย้อนหลังไม่เปลี่ยน */
    public static function endDate(int $id, string $date, string $user): void
    {
        $r = self::get($id);
        if (!$r) {
            throw new ApiError('NOT_FOUND', 'ไม่พบกฎนี้', 404);
        }
        if (!App::isDate($date) || $date < $r['effective_from']) {
            throw new ApiError('VALIDATION', 'วันที่สิ้นสุดต้องไม่ก่อนวันที่เริ่มใช้', 422);
        }
        Db::exec('UPDATE checkup_rule SET effective_to = ?, updated_by = ? WHERE rule_id = ?', [$date, $user, $id]);
    }

    /** active = 0 ใช้ซ่อนกฎที่ใส่ผิด (หายจากทั้งตู้และรายงานเคลม) */
    public static function setActive(int $id, bool $on, string $user): void
    {
        if (!Db::exec('UPDATE checkup_rule SET active = ?, updated_by = ? WHERE rule_id = ?', [$on ? 1 : 0, $user, $id]) && !self::get($id)) {
            throw new ApiError('NOT_FOUND', 'ไม่พบกฎนี้', 404);
        }
    }

    /** ผูกรายการตรวจกับ lab ใน HOSxP (แทนที่ทั้งชุด) */
    public static function setLabs(string $itemCode, array $codes, string $user): void
    {
        foreach ($codes as $c) {
            if (!is_numeric($c)) {
                throw new ApiError('VALIDATION', 'รหัส lab ต้องเป็นตัวเลข', 422, ['field' => 'lab_codes']);
            }
        }
        $codes = array_values(array_unique(array_map('intval', $codes)));
        $known = Hosxp::labItemNames($codes);
        foreach ($codes as $c) {
            if (!isset($known[$c])) {
                throw new ApiError('VALIDATION', "ไม่พบ lab รหัส $c ใน HOSxP", 422);
            }
        }
        Db::tx(function () use ($itemCode, $codes, $user) {
            Db::exec('DELETE FROM checkup_rule_lab WHERE item_code = ?', [$itemCode]);
            foreach ($codes as $c) {
                Db::exec('INSERT INTO checkup_rule_lab (item_code, lab_items_code, updated_by) VALUES (?, ?, ?)', [$itemCode, $c, $user]);
            }
        });
    }

    // ---------- เงื่อนไขระดับ Package (checkup_pkg_rule) ----------

    private static function shapePkg(array $r): array
    {
        foreach (['pkg_rule_id', 'package_id', 'age_min', 'interval_month', 'need_fasting', 'active'] as $k) {
            $r[$k] = (int)$r[$k];
        }
        $r = self::shapeExtra($r);
        $r['sex'] = $r['sex'] === null || $r['sex'] === '' ? null : (string)$r['sex'];
        return $r;
    }

    public static function packageRules(): array
    {
        return array_map([self::class, 'shapePkg'], Db::all('SELECT * FROM checkup_pkg_rule ORDER BY package_id, pkg_rule_id'));
    }

    public static function getPackageRule(int $id): ?array
    {
        $r = Db::one('SELECT * FROM checkup_pkg_rule WHERE pkg_rule_id = ?', [$id]);
        return $r ? self::shapePkg($r) : null;
    }

    /** เพิ่ม/แก้เงื่อนไขระดับ Package คืน pkg_rule_id */
    public static function savePackageRule(array $in, string $user, ?int $id = null): int
    {
        [$str, $int] = self::readers($in);
        $row = ['package_id' => $int('package_id', 1, 999999), 'package_name' => $str('package_name', 200)] + self::conditions($in);
        $row['updated_by'] = $user;
        if ($id === null) {
            $cols = array_keys($row);
            Db::exec('INSERT INTO checkup_pkg_rule (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', array_values($row));
            return (int)Db::pdo()->lastInsertId();
        }
        if (!self::getPackageRule($id)) {
            throw new ApiError('NOT_FOUND', 'ไม่พบเงื่อนไข Package นี้', 404);
        }
        $set = implode(',', array_map(function ($c) { return "$c = ?"; }, array_keys($row)));
        Db::exec("UPDATE checkup_pkg_rule SET $set WHERE pkg_rule_id = ?", array_merge(array_values($row), [$id]));
        return $id;
    }

    public static function endPackageRule(int $id, string $date, string $user): void
    {
        $r = self::getPackageRule($id);
        if (!$r) {
            throw new ApiError('NOT_FOUND', 'ไม่พบเงื่อนไข Package นี้', 404);
        }
        if (!App::isDate($date) || $date < $r['effective_from']) {
            throw new ApiError('VALIDATION', 'วันที่สิ้นสุดต้องไม่ก่อนวันที่เริ่มใช้', 422);
        }
        Db::exec('UPDATE checkup_pkg_rule SET effective_to = ?, updated_by = ? WHERE pkg_rule_id = ?', [$date, $user, $id]);
    }

    /**
     * ลบเงื่อนไขระดับ Package ทิ้งจริง (ผู้ใช้ขอ 22/12/2569) คืนแถวที่ลบ
     * ใบนัดเดิมเก็บรายการเป็นสำเนา (checkup_booking.items) ไม่เสีย แต่รายงานเคลมคำนวณใหม่จะไม่ใช้เงื่อนไขนี้แล้ว
     * จดแถวเดิมลง log เพื่อกู้คืนเองได้
     */
    public static function deletePackageRule(int $id, string $user): array
    {
        $r = self::getPackageRule($id);
        if (!$r) {
            throw new ApiError('NOT_FOUND', 'ไม่พบเงื่อนไข Package นี้', 404);
        }
        Db::exec('DELETE FROM checkup_pkg_rule WHERE pkg_rule_id = ?', [$id]);
        error_log('[checkup] pkg rule deleted by ' . $user . ': ' . json_encode($r, JSON_UNESCAPED_UNICODE));
        return $r;
    }

    public static function setPackageRuleActive(int $id, bool $on, string $user): void
    {
        if (!self::getPackageRule($id)) {
            throw new ApiError('NOT_FOUND', 'ไม่พบเงื่อนไข Package นี้', 404);
        }
        Db::exec('UPDATE checkup_pkg_rule SET active = ?, updated_by = ? WHERE pkg_rule_id = ?', [$on ? 1 : 0, $user, $id]);
    }
}
