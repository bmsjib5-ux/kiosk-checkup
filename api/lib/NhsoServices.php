<?php
// รหัสบริการจากผลเช็กสิทธิ์ สปสช. (service_list) และการจับคู่กับ ค่าบริการ / Lab / Lab Group / X-Ray ของ HOSxP
// นำเข้าจาก JSON ที่เจ้าหน้าที่วาง/อัปโหลด: เก็บเฉพาะรายการบริการ ไม่เก็บเลขบัตร ชื่อ วันเกิด (ข้อมูลรายบุคคล)

class NhsoServices
{
    /** ชนิดเดียวกับ ckup_prog_detail_type · 1 ค่าบริการ = nondrugitems.icode (ผู้ใช้ขอ 23/12/2569) */
    public const ITEM_TYPES = [1 => 'ค่าบริการ', 2 => 'Lab', 3 => 'Lab Group', 4 => 'X-Ray'];

    /** ช่องที่เก็บจาก service_list (คีย์ใน JSON => คอลัมน์) */
    private const FIELDS = [
        'class_id' => ['class_id', 10],
        'class_name' => ['class_name', 200],
        'package_target_group' => ['target_group', 100],
        'package_type' => ['package_type', 50],
        'service_type' => ['service_type', 50],
    ];

    /**
     * ดึง service_list จากข้อความ JSON: รับทั้งคำตอบเต็ม ({status, JsonContent: {service_list}}),
     * JsonContent อย่างเดียว, อาร์เรย์ service_list หรืออาร์เรย์ของคำตอบหลายคน
     */
    public static function parse(string $text): array
    {
        $text = trim(preg_replace('/^\xEF\xBB\xBF/', '', $text));
        if ($text === '') {
            throw new ApiError('VALIDATION', 'ยังไม่ได้ใส่ข้อมูล JSON', 422);
        }
        $data = json_decode($text, true);
        if (!is_array($data)) {
            throw new ApiError('VALIDATION', 'ข้อมูลไม่ใช่ JSON ที่ถูกต้อง', 422);
        }
        $rows = [];
        self::collect($data, $rows, 0);
        if (!$rows) {
            throw new ApiError('VALIDATION', 'ไม่พบ service_list (รายการที่มี service_id) ใน JSON นี้', 422);
        }
        $out = [];
        foreach ($rows as $r) {
            $id = strtoupper(trim((string)($r['service_id'] ?? '')));
            $name = trim((string)($r['service_name'] ?? ''));
            if (!preg_match('/^[A-Z0-9_.-]{1,20}$/', $id) || $name === '') {
                continue;
            }
            $row = ['service_id' => $id, 'service_name' => mb_substr($name, 0, 500)];
            foreach (self::FIELDS as $key => [$col, $len]) {
                $v = isset($r[$key]) && is_scalar($r[$key]) ? trim((string)$r[$key]) : '';
                $row[$col] = $v === '' ? null : mb_substr($v, 0, $len);
            }
            $out[$id] = $row; // รหัสซ้ำในไฟล์เดียว: ใช้ตัวท้าย
        }
        if (!$out) {
            throw new ApiError('VALIDATION', 'service_list ไม่มีรายการที่มี service_id และ service_name', 422);
        }
        return array_values($out);
    }

    /** หาอาร์เรย์ของรายการที่มี service_id (ลึกไม่เกิน 5 ชั้น) */
    private static function collect($node, array &$rows, int $depth): void
    {
        if (!is_array($node) || $depth > 5) {
            return;
        }
        if (isset($node['status']) && is_scalar($node['status']) && (string)$node['status'] !== '' && (string)$node['status'] !== '200' && !isset($node['JsonContent'])) {
            return; // คำตอบที่ไม่สำเร็จ
        }
        if (isset($node['service_id']) && is_scalar($node['service_id'])) {
            $rows[] = $node;
            return;
        }
        foreach ($node as $v) {
            self::collect($v, $rows, $depth + 1);
        }
    }

    /** นำเข้า/อัปเดตรายการรหัสบริการ คืนจำนวนใหม่ / มีอยู่แล้ว */
    public static function import(string $text, string $user): array
    {
        $rows = self::parse($text);
        $now = date('Y-m-d H:i:s');
        $existing = [];
        foreach (Db::all('SELECT service_id FROM checkup_nhso_service') as $r) {
            $existing[$r['service_id']] = true;
        }
        $new = [];
        Db::tx(function (PDO $pdo) use ($rows, $now, $user, $existing, &$new) {
            $ins = $pdo->prepare('INSERT INTO checkup_nhso_service (service_id, service_name, class_id, class_name, target_group, package_type, service_type, first_seen, last_seen, updated_by)
                                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $upd = $pdo->prepare('UPDATE checkup_nhso_service SET service_name = ?, class_id = ?, class_name = ?, target_group = ?, package_type = ?, service_type = ?, last_seen = ?, updated_by = ?
                                   WHERE service_id = ?');
            // กลุ่มสิทธิ์: ใหม่ = เพิ่ม (source import) · มีอยู่แล้วจากไฟล์ = อัปเดตชื่อ · เจ้าหน้าที่ตั้งเอง (manual) = ไม่แตะ
            $classes = [];
            foreach ($rows as $r) {
                if ($r['class_id'] !== null) {
                    $classes[strtoupper($r['class_id'])] = $r['class_name'] ?? $r['class_id'];
                }
            }
            $link = $pdo->prepare(Db::upsert('checkup_nhso_service_class', ['service_id', 'class_id', 'first_seen', 'last_seen'],
                                             ['service_id', 'class_id'], ['last_seen' => null]));
            foreach ($rows as $r) {
                if ($r['class_id'] !== null) {
                    $link->execute([$r['service_id'], strtoupper($r['class_id']), $now, $now]);
                }
            }
            $cIns = $pdo->prepare(Db::insertIgnore('checkup_nhso_class', ['class_id', 'class_name', 'source', 'updated_by']));
            $cUpd = $pdo->prepare("UPDATE checkup_nhso_class SET class_name = ?, updated_by = ? WHERE class_id = ? AND source = 'import' AND class_name <> ?");
            foreach ($classes as $cid => $cname) {
                $cIns->execute([$cid, mb_substr($cname, 0, 200), 'import', $user]);
                $cUpd->execute([mb_substr($cname, 0, 200), $user, $cid, mb_substr($cname, 0, 200)]);
            }
            foreach ($rows as $r) {
                $vals = [$r['service_name'], $r['class_id'], $r['class_name'], $r['target_group'], $r['package_type'], $r['service_type']];
                if (isset($existing[$r['service_id']])) {
                    $upd->execute(array_merge($vals, [$now, $user, $r['service_id']]));
                } else {
                    $ins->execute(array_merge([$r['service_id']], $vals, [$now, $now, $user]));
                    $new[] = $r['service_id'];
                }
            }
        });
        return ['total' => count($rows), 'new' => count($new), 'existing' => count($rows) - count($new), 'new_ids' => $new];
    }

    /** กลุ่มบริการตามไฟล์ สปสช. (PCHECK_PHR_BENEFIT) service_id => [{no, main, name, sort}] · ฐานที่ยังไม่อัปเดตตาราง = ไม่มีกลุ่ม */
    private static function groups(): array
    {
        try {
            $rows = Db::all('SELECT service_id, group_no, group_main, group_name, sort_no FROM checkup_nhso_service_group ORDER BY sort_no, service_id');
        } catch (PDOException $e) {
            if (Db::explain($e)) {
                return [];
            }
            throw $e;
        }
        $out = [];
        foreach ($rows as $r) {
            $out[$r['service_id']][] = ['no' => $r['group_no'], 'main' => $r['group_main'], 'name' => $r['group_name'], 'sort' => (int)$r['sort_no']];
        }
        return $out;
    }

    /** รหัสบริการทั้งหมดพร้อมรายการ HOSxP ที่จับคู่แล้ว */
    public static function all(): array
    {
        $maps = [];
        foreach (Db::all('SELECT service_id, item_type, item_code, item_name, updated_by, updated_at FROM checkup_nhso_service_map ORDER BY service_id, item_type, item_name') as $m) {
            $type = (int)$m['item_type'];
            $maps[$m['service_id']][] = [
                'type' => $type,
                'type_name' => self::ITEM_TYPES[$type] ?? ('ชนิด ' . $type),
                'code' => (int)$m['item_code'],
                'name' => $m['item_name'],
                'updated_by' => $m['updated_by'],
                'updated_at' => $m['updated_at'],
            ];
        }
        $links = [];
        foreach (Db::all('SELECT service_id, class_id FROM checkup_nhso_service_class ORDER BY service_id, class_id') as $l) {
            $links[$l['service_id']][] = $l['class_id'];
        }
        $groups = self::groups();
        return array_map(function ($s) use ($maps, $links, $groups) {
            $s['ignored'] = (int)$s['ignored'] === 1;
            $s['items'] = $maps[$s['service_id']] ?? [];
            $s['groups'] = $groups[$s['service_id']] ?? [];
            // ทุกกลุ่มสิทธิ์ที่เคยพบรหัสนี้ (class_id / class_name ของแถว = กลุ่มที่พบล่าสุด)
            $s['class_ids'] = $links[$s['service_id']] ?? ($s['class_id'] ? [strtoupper($s['class_id'])] : []);
            return $s;
        }, Db::all('SELECT service_id, service_name, class_id, class_name, target_group, package_type, service_type, ignored, first_seen, last_seen, updated_by
                       FROM checkup_nhso_service ORDER BY class_id, class_name, service_id'));
    }

    /** ตรวจรายการที่ส่งมา [{type, code, name}] คืน ['type:code' => [type, code, name]] */
    public static function cleanItems(array $list): array
    {
        $items = [];
        foreach ($list as $it) {
            if (!is_array($it)) {
                throw new ApiError('VALIDATION', 'รายการไม่ถูกต้อง', 422);
            }
            $type = (int)($it['type'] ?? 0);
            $code = $it['code'] ?? null;
            $name = trim((string)(is_scalar($it['name'] ?? null) ? $it['name'] : ''));
            if (!isset(self::ITEM_TYPES[$type])) {
                throw new ApiError('VALIDATION', 'ชนิดรายการต้องเป็น ค่าบริการ, Lab, Lab Group หรือ X-Ray', 422);
            }
            if (!is_numeric($code) || (int)$code <= 0 || (string)(int)$code !== trim((string)$code)) {
                throw new ApiError('VALIDATION', 'รหัสรายการ HOSxP ไม่ถูกต้อง', 422);
            }
            if ($name === '') {
                throw new ApiError('VALIDATION', 'ไม่มีชื่อรายการ (รหัส ' . (int)$code . ')', 422);
            }
            $items[$type . ':' . (int)$code] = [$type, (int)$code, mb_substr($name, 0, 200)];
        }
        return $items;
    }

    /** เพิ่มแถวจับคู่ ($items จาก cleanItems) ใน transaction ของผู้เรียก */
    public static function insertItems(PDO $pdo, string $serviceId, array $items, string $user): void
    {
        $ins = $pdo->prepare('INSERT INTO checkup_nhso_service_map (service_id, item_type, item_code, item_name, updated_by) VALUES (?, ?, ?, ?, ?)');
        foreach ($items as [$type, $code, $name]) {
            $ins->execute([$serviceId, $type, $code, $name, $user]);
        }
    }

    /**
     * ตั้งรายการ HOSxP ของรหัสบริการ (แทนชุดเดิมทั้งหมด) และสถานะ "ไม่เกี่ยวกับตู้"
     * $items = [['type' => 1|2|3|4, 'code' => int, 'name' => string], ...]
     */
    public static function setMap(string $serviceId, array $in, string $user): array
    {
        $serviceId = strtoupper($serviceId);
        if (!Db::one('SELECT service_id FROM checkup_nhso_service WHERE service_id = ?', [$serviceId])) {
            throw new ApiError('NOT_FOUND', 'ไม่พบรหัสบริการ ' . $serviceId, 404);
        }
        $ignored = !empty($in['ignored']);
        $items = self::cleanItems((array)($in['items'] ?? []));
        if ($ignored && $items) {
            throw new ApiError('VALIDATION', 'รหัสที่ตั้งว่า "ไม่เกี่ยวกับตู้" ต้องไม่มีรายการ HOSxP', 422);
        }
        Db::tx(function (PDO $pdo) use ($serviceId, $items, $ignored, $user) {
            $pdo->prepare('DELETE FROM checkup_nhso_service_map WHERE service_id = ?')->execute([$serviceId]);
            self::insertItems($pdo, $serviceId, $items, $user);
            $pdo->prepare('UPDATE checkup_nhso_service SET ignored = ?, updated_by = ? WHERE service_id = ?')->execute([$ignored ? 1 : 0, $user, $serviceId]);
        });
        foreach (self::all() as $s) {
            if ($s['service_id'] === $serviceId) {
                return $s;
            }
        }
        return [];
    }

    /**
     * กลุ่มสิทธิ์ สปสช. (checkup_nhso_class) พร้อมจำนวนรหัสบริการ · $all = false เฉพาะที่เปิดใช้
     * ตัวเลือกเงื่อนไขสิทธิ์ใน Package และ REST /nhso/classes
     */
    public static function classes(bool $all = false): array
    {
        $count = [];
        foreach (Db::all('SELECT class_id, COUNT(*) AS n FROM checkup_nhso_service_class GROUP BY class_id') as $r) {
            $count[strtoupper((string)$r['class_id'])] = (int)$r['n'];
        }
        $rows = Db::all('SELECT class_id, class_name, note, active, source, updated_by, updated_at FROM checkup_nhso_class' . ($all ? '' : ' WHERE active = 1') . ' ORDER BY class_id');
        return array_map(function ($r) use ($count, $all) {
            $out = ['class_id' => $r['class_id'], 'class_name' => $r['class_name'], 'count' => $count[strtoupper($r['class_id'])] ?? 0];
            if ($all) {
                $out += ['note' => $r['note'], 'active' => (int)$r['active'] === 1, 'source' => $r['source'], 'updated_by' => $r['updated_by'], 'updated_at' => $r['updated_at']];
            }
            return $out;
        }, $rows);
    }

    /** เพิ่ม/แก้กลุ่มสิทธิ์จากหน้าเจ้าหน้าที่ (ตั้งเองแล้ว source = manual นำเข้าไฟล์ใหม่จะไม่ทับชื่อ) */
    public static function saveClass(array $in, string $user): array
    {
        $id = strtoupper(trim((string)(is_scalar($in['class_id'] ?? null) ? $in['class_id'] : '')));
        $name = trim((string)(is_scalar($in['class_name'] ?? null) ? $in['class_name'] : ''));
        $note = trim((string)(is_scalar($in['note'] ?? null) ? $in['note'] : ''));
        if (!preg_match('/^[A-Z0-9_-]{1,10}$/', $id)) {
            throw new ApiError('VALIDATION', 'รหัสกลุ่ม (class_id) ใช้ A–Z 0–9 _ - ไม่เกิน 10 ตัว', 422, ['field' => 'class_id']);
        }
        if ($name === '' || mb_strlen($name) > 200) {
            throw new ApiError('VALIDATION', 'กรุณากรอกชื่อกลุ่มสิทธิ์ (ไม่เกิน 200 ตัวอักษร)', 422, ['field' => 'class_name']);
        }
        if (mb_strlen($note) > 250) {
            throw new ApiError('VALIDATION', 'หมายเหตุยาวเกิน 250 ตัวอักษร', 422, ['field' => 'note']);
        }
        $active = !array_key_exists('active', $in) || !empty($in['active']) ? 1 : 0;
        Db::exec(Db::upsert('checkup_nhso_class', ['class_id', 'class_name', 'note', 'active', 'source', 'updated_by'], ['class_id'],
                             ['class_name' => null, 'note' => null, 'active' => null, 'source' => null, 'updated_by' => null]),
            [$id, $name, $note === '' ? null : $note, $active, 'manual', $user]);
        foreach (self::classes(true) as $c) {
            if ($c['class_id'] === $id) {
                return $c;
            }
        }
        return [];
    }

    /** รหัสกลุ่มที่มีในตาราง (ใช้ตรวจเงื่อนไขกฎ) */
    public static function classExists(string $id): bool
    {
        return (bool)Db::one('SELECT class_id FROM checkup_nhso_class WHERE class_id = ?', [strtoupper($id)]);
    }

    /**
     * รหัสบริการทั้งหมดในกลุ่มสิทธิ์ที่ถาม (ส่งได้หลายกลุ่ม "SSS,AC") พร้อมรายการ HOSxP ที่จับคู่ไว้
     * ใช้กับ REST API v1 (ตู้ภายนอก) · กลุ่มที่ไม่มี = CLASS_NOT_FOUND
     */
    public static function byClass($classIds): array
    {
        [$want, $known] = self::askedClasses($classIds);
        $services = [];
        foreach (self::all() as $s) {
            $hit = array_values(array_filter($s['class_ids'], function ($c) use ($want) { return isset($want[$c]); }));
            if (!$hit) {
                continue;
            }
            $services[] = [
                'service_id' => $s['service_id'],
                'service_name' => $s['service_name'],
                'class_id' => $hit[0], // กลุ่มที่ถามซึ่งรหัสนี้อยู่
                'class_name' => $known[$hit[0]]['class_name'] ?? $s['class_name'],
                'class_ids' => $s['class_ids'], // ทุกกลุ่มที่รหัสนี้อยู่
                'target_group' => $s['target_group'],
                'package_type' => $s['package_type'],
                'service_type' => $s['service_type'],
                'ignored' => $s['ignored'],
                'items' => array_map(function ($i) {
                    return ['type' => $i['type'], 'type_name' => $i['type_name'], 'code' => $i['code'], 'name' => $i['name']];
                }, $s['items']),
            ];
        }
        return [
            'classes' => array_values(array_intersect_key($known, $want)),
            'count' => count($services),
            'services' => $services,
        ];
    }

    /**
     * Package ของ HOSxP (ckup_prog ที่เปิดใช้) พร้อมรายการ (ckup_prog_detail) ที่อยู่ในกลุ่มสิทธิ์ที่ถาม
     * รายการตรงกลุ่มเมื่อ (ก) จับคู่กับรหัสบริการของกลุ่มในแท็บ Map รหัส สปสช. (เทียบระดับ lab: Lab Group ตรงด้วย lab ข้างใน · X-Ray และค่าบริการเทียบรหัส)
     * หรือ (ข) มีเงื่อนไขสิทธิ์ที่ตั้ง "กลุ่มสิทธิ์ สปสช." เป็นกลุ่มนี้และยังใช้อยู่วันนี้ (ของรายการเอง หรือของทั้ง Package)
     * ไม่มีข้อมูลผู้ป่วย · ใช้กับ REST API v1
     */
    public static function packagesByClass($classIds): array
    {
        [$want, $known] = self::askedClasses($classIds);
        $services = array_values(array_filter(self::all(), function ($s) use ($want) {
            return (bool)array_intersect($s['class_ids'], array_keys($want));
        }));

        // lab / x-ray ของแต่ละรหัสบริการในกลุ่ม (Lab Group กางเป็น lab ข้างในจาก HOSxP)
        $groups = [];
        foreach ($services as $s) {
            foreach ($s['items'] as $i) {
                if ($i['type'] === 3) {
                    $groups[$i['code']] = $i['code'];
                }
            }
        }
        $groupLabs = [];
        if ($groups) {
            foreach (Hosxp::labGroups(array_values($groups)) as $code => $g) {
                $groupLabs[(int)$code] = array_map('intval', array_column($g['labs'], 'lab_items_code'));
            }
        }
        $labOwners = [];   // lab_items_code => [service_id ...]
        $groupOwners = []; // lab group code => [service_id ...]
        $xrayOwners = [];  // xray code => [service_id ...]
        $chargeOwners = []; // nondrugitems.icode => [service_id ...]
        foreach ($services as $s) {
            foreach ($s['items'] as $i) {
                if ($i['type'] === 4) {
                    $xrayOwners[$i['code']][] = $s['service_id'];
                    continue;
                }
                if ($i['type'] === 1) {
                    $chargeOwners[$i['code']][] = $s['service_id'];
                    continue;
                }
                if ($i['type'] === 3) {
                    $groupOwners[$i['code']][] = $s['service_id'];
                }
                foreach ($i['type'] === 2 ? [$i['code']] : ($groupLabs[$i['code']] ?? []) as $lab) {
                    $labOwners[$lab][] = $s['service_id'];
                }
            }
        }

        // เงื่อนไขสิทธิ์ที่ตั้งกลุ่มนี้ (กฎของรายการ + กฎที่กางจากเงื่อนไข Package) ที่ยังใช้อยู่วันนี้
        $today = App::today();
        $ruleOf = []; // ckup_prog_detail_id => [rule_id ...]
        foreach (Rules::forEligibility() as $r) {
            $cls = strtoupper((string)($r['nhso_class_id'] ?? ''));
            if ($cls === '' || !isset($want[$cls]) || !(int)$r['active'] || empty($r['prog_detail_id'])
                || ($r['effective_from'] && $r['effective_from'] > $today) || ($r['effective_to'] && $r['effective_to'] < $today)) {
                continue;
            }
            $ruleOf[(int)$r['prog_detail_id']][] = (int)$r['rule_id'];
        }

        $packages = [];
        foreach (Hosxp::packages() as $p) {
            if (!$p['active']) {
                continue;
            }
            $items = [];
            foreach ($p['items'] as $i) {
                $sids = [];
                if ($i['type_id'] === 4 && $i['items_code'] !== null) {
                    $sids = $xrayOwners[$i['items_code']] ?? [];
                } elseif ($i['type_id'] === 1 && $i['nondrug_icode'] !== null) {
                    $sids = $chargeOwners[$i['nondrug_icode']] ?? [];
                } elseif (in_array($i['type_id'], [2, 3], true)) {
                    if ($i['type_id'] === 3 && $i['items_code'] !== null) {
                        $sids = $groupOwners[$i['items_code']] ?? [];
                    }
                    foreach ($i['labs'] as $l) {
                        $sids = array_merge($sids, $labOwners[(int)$l['lab_items_code']] ?? []);
                    }
                }
                $sids = array_values(array_unique($sids));
                sort($sids);
                $rules = $ruleOf[$i['detail_id']] ?? [];
                if (!$sids && !$rules) {
                    continue;
                }
                $via = [];
                if ($sids) {
                    $via[] = 'map';
                }
                if (array_filter($rules, function ($id) { return $id > 0; })) {
                    $via[] = 'rule';
                }
                if (array_filter($rules, function ($id) { return $id < 0; })) {
                    $via[] = 'package_rule';
                }
                $items[] = [
                    'detail_id' => $i['detail_id'],
                    'type_id' => $i['type_id'],
                    'type_name' => $i['type_name'],
                    'items_code' => $i['items_code'],
                    'name' => $i['name'],
                    'qty' => $i['qty'],
                    'price' => $i['price'],
                    'service_ids' => $sids, // รหัสบริการ สปสช. ของกลุ่มที่ตรงกับรายการนี้
                    'rule_ids' => $rules,   // เงื่อนไขสิทธิ์ที่ตั้งกลุ่มนี้ (ติดลบ = จากเงื่อนไข Package)
                    'via' => $via,
                ];
            }
            if ($items) {
                $packages[] = [
                    'package_id' => $p['prog_id'],
                    'package_name' => $p['name'],
                    'price' => $p['price'],
                    'year' => $p['year'],
                    'item_count' => count($p['items']), // รายการทั้งหมดใน Package
                    'items' => $items,                  // เฉพาะรายการที่อยู่ในกลุ่มที่ถาม
                ];
            }
        }

        $unmapped = [];
        foreach ($services as $s) {
            if (!$s['ignored'] && !$s['items']) {
                $unmapped[] = $s['service_id'];
            }
        }
        return [
            'classes' => array_values(array_intersect_key($known, $want)),
            'count' => count($packages),
            'packages' => $packages,
            'unmapped_service_ids' => $unmapped, // รหัสบริการในกลุ่มที่ยังไม่จับคู่รายการ HOSxP
        ];
    }

    /** ตรวจ class_id ที่ส่งมา ("SSS,AC" หรือ ["SSS","AC"]) คืน [กลุ่มที่ถาม => true, กลุ่มที่มี => แถว] · ไม่มีในระบบ = CLASS_NOT_FOUND */
    private static function askedClasses($classIds): array
    {
        $want = [];
        foreach (is_array($classIds) ? $classIds : explode(',', (string)$classIds) as $c) {
            if (!is_scalar($c)) {
                throw new ApiError('BAD_REQUEST', 'class_id ไม่ถูกต้อง', 400);
            }
            $c = strtoupper(trim((string)$c));
            if ($c === '') {
                continue;
            }
            if (!preg_match('/^[A-Z0-9_-]{1,10}$/', $c)) {
                throw new ApiError('BAD_REQUEST', 'class_id ไม่ถูกต้อง: ' . mb_substr($c, 0, 20), 400);
            }
            $want[$c] = true;
        }
        if (!$want) {
            throw new ApiError('BAD_REQUEST', 'กรุณาส่ง class_id เช่น SSS หรือ SSS,AC', 400);
        }
        if (count($want) > 20) {
            throw new ApiError('BAD_REQUEST', 'ส่ง class_id ได้ไม่เกิน 20 กลุ่มต่อครั้ง', 400);
        }
        $known = [];
        foreach (self::classes() as $c) {
            $known[strtoupper((string)$c['class_id'])] = $c;
        }
        $missing = array_values(array_diff(array_keys($want), array_keys($known)));
        if ($missing) {
            throw new ApiError('CLASS_NOT_FOUND', 'ไม่พบกลุ่มสิทธิ์ ' . implode(', ', $missing) . ' ในระบบ', 404,
                ['missing' => $missing, 'classes' => array_values($known)]);
        }
        return [$want, $known];
    }

    /**
     * รหัสบริการที่ตรงกับแต่ละรายการตรวจ: [item_code => [service_id ...]]
     * ตรง = lab ที่จับคู่ (Lab หรือ lab ในกลุ่ม Lab Group) ซ้อนกับ lab ของรายการ ($labCodesByItem จาก Rules::labCodesOf)
     * X-Ray / ค่าบริการ ยังไม่มีกฎสิทธิ์ (กฎต้องมี lab) จึงไม่ถูกใช้ที่นี่
     */
    public static function servicesByItem(array $labCodesByItem): array
    {
        $rows = Db::all('SELECT m.service_id, m.item_type, m.item_code FROM checkup_nhso_service_map m WHERE m.item_type IN (2, 3) ORDER BY m.service_id');
        if (!$rows) {
            return [];
        }
        $groups = array_values(array_unique(array_map(function ($r) { return (int)$r['item_code']; }, array_filter($rows, function ($r) { return (int)$r['item_type'] === 3; }))));
        $groupLabs = [];
        if ($groups) {
            try {
                foreach (Hosxp::labGroups($groups) as $code => $g) {
                    $groupLabs[$code] = array_column($g['labs'], 'lab_items_code');
                }
            } catch (Throwable $e) {
                error_log('[checkup] nhso map lab groups: ' . $e->getMessage()); // กลุ่มที่อ่านไม่ได้ = ไม่ตรง (ใช้กฎ HOSxP)
            }
        }
        $labsOf = []; // service_id => [lab code => true]
        foreach ($rows as $r) {
            $codes = (int)$r['item_type'] === 2 ? [(int)$r['item_code']] : ($groupLabs[(int)$r['item_code']] ?? []);
            foreach ($codes as $c) {
                $labsOf[$r['service_id']][(int)$c] = true;
            }
        }
        $out = [];
        foreach ($labCodesByItem as $item => $codes) {
            foreach ($labsOf as $sid => $set) {
                foreach ($codes as $c) {
                    if (isset($set[(int)$c])) {
                        $out[$item][] = $sid;
                        break;
                    }
                }
            }
        }
        return $out;
    }

    /** รายการ HOSxP ของรหัสบริการที่ส่งมา (ให้ตู้/รายงานใช้ต่อ: รหัสบริการ -> lab/xray) */
    public static function itemsFor(array $serviceIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map(function ($x) { return strtoupper(trim((string)$x)); }, $serviceIds))));
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        foreach (Db::all("SELECT service_id, item_type, item_code, item_name FROM checkup_nhso_service_map WHERE service_id IN ($in) ORDER BY service_id, item_type, item_code", $ids) as $r) {
            $out[$r['service_id']][] = ['type' => (int)$r['item_type'], 'code' => (int)$r['item_code'], 'name' => $r['item_name']];
        }
        return $out;
    }
}
