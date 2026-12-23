<?php
// หน้าแรกเจ้าหน้าที่: Dashboard การจองนัดตรวจสุขภาพผ่านตู้ (ผู้ใช้ขอ 21/12/2569)
// อ่านเฉพาะตาราง checkup_ ของระบบนี้ (ไม่แตะ HOSxP): ใบนัดตู้ในระบบ checkup_booking + นัดที่ตู้ภายนอกส่งตรง (checkup_hosxp_visit_write source REST_DIRECT)
// ช่วง = เดือนปฏิทิน นับจากเดือนนี้ย้อนหลัง (เดือนนี้ / 3 / 6 / 12 เดือน) · นับตามวันที่จอง (booked) หรือวันนัด (appt)
// SQL ธรรมดาใช้ได้ทั้ง MySQL/PostgreSQL · จัดกลุ่มใน PHP (ไม่ใช้ฟังก์ชันวันที่ที่ต่างกันระหว่างฐาน)
final class Dashboard
{
    public const RANGES = ['month' => 1, '3m' => 3, '6m' => 6, '1y' => 12];
    public const OUTCOMES = [
        'VISITED' => 'มาตรวจแล้ว (เปิด visit)',
        'UPCOMING' => 'รอวันนัด',
        'WAIT_SEND' => 'ยังไม่ส่งเข้า HOSxP',
        'NO_SHOW' => 'ไม่มาตามนัด',
        'CANCELLED' => 'ยกเลิก',
    ];
    private const RIGHTS = ['UC' => 'บัตรทอง (UC)', 'SSS' => 'ประกันสังคม (SSS)', 'OFC' => 'ข้าราชการ (OFC)', 'OTHER' => 'อื่น ๆ'];
    private const DOW = ['อาทิตย์', 'จันทร์', 'อังคาร', 'พุธ', 'พฤหัสบดี', 'ศุกร์', 'เสาร์'];

    /** [from, to, bucket] เดือนนี้ = วันที่ 1 ถึงสิ้นเดือน (bucket วัน) · 3 เดือน = รายสัปดาห์ · 6/12 เดือน = รายเดือน */
    public static function window(string $range, string $today): array
    {
        $n = self::RANGES[$range] ?? 1;
        $first = new DateTimeImmutable(substr($today, 0, 7) . '-01');
        $from = $first->modify('-' . ($n - 1) . ' months')->format('Y-m-d');
        $to = $first->modify('last day of this month')->format('Y-m-d');
        return [$from, $to, $n === 1 ? 'day' : ($n === 3 ? 'week' : 'month')];
    }

    public static function kiosk(string $range, string $by, ?string $today = null): array
    {
        $range = isset(self::RANGES[$range]) ? $range : 'month';
        $by = $by === 'appt' ? 'appt' : 'booked';
        $today = $today ?? App::today();
        [$from, $to, $bucket] = self::window($range, $today);
        $recs = array_merge(self::bookings($from, $to, $by), self::direct($from, $to, $by));
        $hosxp = self::hosxpCheck($recs, $today);
        foreach ($recs as &$r) {
            // เช็ก HOSxP ได้ = ใช้ visit จริงใน HOSxP (รวม visit ที่เจ้าหน้าที่เปิดเองใน HOSxP และ visit ที่ถูกลบทิ้งใน HOSxP)
            // เช็กไม่ได้ = ใช้บันทึกการเปิด visit ของระบบนี้ (checkup_visit_open)
            $visited = $r['hx_visit'] ?? ($r['log_visit']);
            $r['outcome'] = self::outcome($r['cancelled'], $visited, $r['hx_visit'] === null && $r['log_noshow'], $r['sent'], $r['appt'], $today);
        }
        unset($r);

        $count = function (callable $f) use ($recs) { return count(array_filter($recs, $f)); };
        $outcome = array_fill_keys(array_keys(self::OUTCOMES), 0);
        foreach ($recs as $r) {
            $outcome[$r['outcome']]++;
        }
        $active = array_values(array_filter($recs, function ($r) { return $r['outcome'] !== 'CANCELLED'; }));
        $came = $outcome['VISITED'];
        $due = $came + $outcome['NO_SHOW'];

        return [
            'range' => $range, 'by' => $by, 'from' => $from, 'to' => $to, 'today' => $today, 'bucket' => $bucket, 'hosxp' => $hosxp,
            'totals' => [
                'all' => count($recs),
                'active' => count($active),
                'cancelled' => $outcome['CANCELLED'],
                'sent' => $count(function ($r) { return $r['sent']; }),
                'confirmed' => $count(function ($r) { return $r['confirmed'] && $r['outcome'] !== 'CANCELLED'; }),
                'visited' => $came,
                'no_show' => $outcome['NO_SHOW'],
                'show_rate' => $due ? round($came * 100 / $due, 1) : null,
                'patients' => count(array_unique(array_column($active, 'hn'))),
            ],
            'outcomes' => array_map(function ($k) use ($outcome) { return ['key' => $k, 'label' => self::OUTCOMES[$k], 'n' => $outcome[$k]]; },
                array_keys(self::OUTCOMES)),
            'trend' => self::trend($recs, $from, $to, $bucket, $by),
            'channels' => self::tally($active, function ($r) { return [$r['channel_label']]; }),
            'packages' => self::top(self::tally($active, function ($r) { return $r['packages'] ?: ['ไม่ระบุ Package']; }), 8),
            'rights' => self::tally($active, function ($r) { return [$r['right']]; }),
            // ช่วงเวลานัด: จัดตามชั่วโมงที่เริ่มนัด (ช่วงของตู้แต่ละแบบไม่เท่ากัน)
            'periods' => self::tally($active, function ($r) {
                return [preg_match('/^(\d{1,2}):/', $r['period'], $m) ? sprintf('%02d:00 น.', (int)$m[1]) : 'ไม่ระบุเวลา'];
            }, true),
            'weekdays' => self::weekdays($active),
        ];
    }

    /** ใบนัดตู้ในระบบ (ตู้ของ รพ. + REST จองผ่าน bookFor) */
    private static function bookings(string $from, string $to, string $by): array
    {
        $rows = $by === 'appt'
            ? Db::all('SELECT booking_id, hn, slot_date, slot_period, right_group, items, status, created_at FROM checkup_booking WHERE slot_date >= ? AND slot_date <= ?', [$from, $to])
            : Db::all('SELECT booking_id, hn, slot_date, slot_period, right_group, items, status, created_at FROM checkup_booking WHERE created_at >= ? AND created_at < ?',
                [$from . ' 00:00:00', self::nextDay($to) . ' 00:00:00']);
        if (!$rows) {
            return [];
        }
        $ids = array_map(function ($r) { return (int)$r['booking_id']; }, $rows);
        $clients = [];
        foreach (self::inChunks('SELECT booking_id, client FROM checkup_api_log WHERE client IS NOT NULL AND booking_id IN ({in})', $ids) as $l) {
            $clients[(int)$l['booking_id']] = (string)$l['client'];
        }
        $writes = [];
        foreach (self::inChunks("SELECT id, booking_id, db_name, ckup_pre_visit_id FROM checkup_hosxp_visit_write WHERE source = 'BOOKING' AND deleted_at IS NULL AND booking_id IN ({in})", $ids) as $w) {
            $writes[(int)$w['booking_id']] = $w;
        }
        [$opens, $confirms] = self::followUps(array_values($writes));
        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['booking_id'];
            $w = $writes[$id] ?? null;
            $client = $clients[$id] ?? null;
            $items = json_decode((string)$r['items'], true) ?: [];
            $pk = [];
            foreach ($items as $it) {
                $name = trim((string)($it['package_name'] ?? ''));
                if ($name !== '') {
                    $pk[$name] = true;
                }
            }
            $open = $w ? ($opens[(int)$w['id']] ?? null) : null;
            $appt = substr((string)$r['slot_date'], 0, 10);
            $out[] = [
                'hn' => (string)$r['hn'], 'booked' => substr((string)$r['created_at'], 0, 10), 'appt' => $appt,
                'period' => (string)$r['slot_period'],
                'channel' => $client === null ? 'KIOSK' : 'API', 'channel_label' => $client === null ? 'ตู้ Kiosk ของโรงพยาบาล' : 'ตู้ภายนอก (API) · ' . $client,
                'right' => self::RIGHTS[(string)$r['right_group']] ?? ((string)$r['right_group'] ?: 'ไม่ระบุสิทธิ์'),
                'packages' => array_keys($pk),
                'sent' => $w !== null, 'confirmed' => $w !== null && isset($confirms[$w['db_name'] . '|' . $w['ckup_pre_visit_id']]),
                'cancelled' => $r['status'] === 'CANCELLED', 'log_visit' => $r['status'] === 'VISITED' || $open === 'OPENED', 'log_noshow' => $open === 'NO_SHOW',
                'pv_db' => $w ? (string)$w['db_name'] : null, 'pv' => $w ? (int)$w['ckup_pre_visit_id'] : null, 'direct' => false,
            ];
        }
        return $out;
    }

    /** นัดที่ตู้ภายนอกส่งเข้า HOSxP เอง (POST /v1/appointments) · ลบแล้ว = ยกเลิก */
    private static function direct(string $from, string $to, string $by): array
    {
        $rows = $by === 'appt'
            ? Db::all("SELECT id, client, hn, appt_date, db_name, ckup_pre_visit_id, created_at, deleted_at FROM checkup_hosxp_visit_write WHERE source = 'REST_DIRECT' AND appt_date >= ? AND appt_date <= ?", [$from, $to])
            : Db::all("SELECT id, client, hn, appt_date, db_name, ckup_pre_visit_id, created_at, deleted_at FROM checkup_hosxp_visit_write WHERE source = 'REST_DIRECT' AND created_at >= ? AND created_at < ?",
                [$from . ' 00:00:00', self::nextDay($to) . ' 00:00:00']);
        [$opens, $confirms, $pttypes] = self::followUps($rows);
        $out = [];
        foreach ($rows as $r) {
            $open = $opens[(int)$r['id']] ?? null;
            $appt = substr((string)$r['appt_date'], 0, 10);
            $pt = $pttypes[(int)$r['id']] ?? '';
            // Package / สิทธิ์ / เวลานัด เติมจาก ckup_pre_visit ใน hosxpCheck (ตาราง checkup_ ไม่ได้จดไว้)
            $out[] = [
                'hn' => (string)$r['hn'], 'booked' => substr((string)$r['created_at'], 0, 10), 'appt' => $appt, 'period' => '',
                'channel' => 'DIRECT', 'channel_label' => 'ตู้ภายนอก (API) · ' . ($r['client'] ?: '-'),
                'right' => $pt !== '' ? 'สิทธิ์ HOSxP ' . $pt : 'ไม่ระบุสิทธิ์',
                'packages' => [],
                'sent' => $r['deleted_at'] === null, 'confirmed' => $r['deleted_at'] === null && isset($confirms[$r['db_name'] . '|' . $r['ckup_pre_visit_id']]),
                'cancelled' => $r['deleted_at'] !== null, 'log_visit' => $open === 'OPENED', 'log_noshow' => $open === 'NO_SHOW',
                'pv_db' => (string)$r['db_name'], 'pv' => (int)$r['ckup_pre_visit_id'], 'direct' => true,
            ];
        }
        return $out;
    }

    /**
     * อ่าน HOSxP (ฐานตรง read-only) ครั้งเดียวต่อหน้า:
     *  1) ckup_pre_visit ของใบนัดที่ส่งเข้าฐานนี้ (เลข ckup_pre_visit_id ชนข้ามฐาน จึงเฉพาะฐานเดียวกัน): ผูก visit แล้ว (ckup_ovst_id)
     *     หรือสถานะเลยรอส่งตรวจ = มาตรวจ · นัดส่งตรงได้ Package / สิทธิ์ / เวลานัด จากที่นี่
     *  2) ckup_ovst ของ HN ในวันนัด (นัดที่ถึงวันแล้ว) = มาตรวจ แม้ไม่ได้เปิดผ่านระบบนี้หรือใบนัดไม่ได้ผูก
     * ตั้ง $r['hx_visit'] true/false · อ่านไม่ได้ = null ทุกแถว (ใช้บันทึกของระบบนี้แทน) และหน้า Dashboard ยังแสดงได้
     */
    private static function hosxpCheck(array &$recs, string $today): array
    {
        $st = ['checked' => false, 'database' => null, 'error' => null, 'found' => 0, 'missing' => 0];
        foreach ($recs as &$r) {
            $r['hx_visit'] = null;
        }
        unset($r);
        if (!$recs) {
            return $st;
        }
        try {
            $db = HosxpDirect::currentDatabase();
            Hosxp::useDirect();
            $ids = [];
            $hns = [];
            $lo = null;
            $hi = null;
            foreach ($recs as $r) {
                if ($r['pv'] && $r['pv_db'] === $db) {
                    $ids[] = $r['pv'];
                }
                if (!$r['cancelled'] && $r['appt'] !== '' && $r['appt'] <= $today) {
                    $hns[] = $r['hn'];
                    $lo = $lo === null || $r['appt'] < $lo ? $r['appt'] : $lo;
                    $hi = $hi === null || $r['appt'] > $hi ? $r['appt'] : $hi;
                }
            }
            $pv = [];
            foreach ($ids ? Hosxp::preVisitsByIds($ids) : [] as $v) {
                $pv[(int)$v['pre_visit_id']] = $v;
            }
            $days = $hns ? Hosxp::checkupVisitDays($hns, $lo, $hi) : [];
            foreach ($recs as &$r) {
                $v = $r['pv'] && $r['pv_db'] === $db ? ($pv[$r['pv']] ?? null) : null;
                if ($v && $r['direct']) {
                    if (!empty($v['time_from'])) $r['period'] = $v['time_from'] . (!empty($v['time_to']) ? '-' . $v['time_to'] : '');
                    if (!empty($v['pttype_name'])) $r['right'] = $v['pttype_name'];
                    if (!empty($v['prog_name'])) $r['packages'] = [$v['prog_name']];
                }
                if ($r['cancelled']) {
                    continue;
                }
                $hit = ($v && (!empty($v['ovst_id']) || (int)($v['status_id'] ?? 0) >= 2))
                    || isset($days[ltrim(trim($r['hn']), '0') . '|' . $r['appt']]);
                $r['hx_visit'] = $hit;
                if ($hit && !$r['log_visit']) {
                    $st['found']++; // มาตรวจตาม HOSxP แต่ระบบนี้ไม่ได้เป็นคนเปิด visit
                } elseif (!$hit && $r['log_visit']) {
                    $st['missing']++; // ระบบนี้เคยเปิด visit แต่ใน HOSxP ไม่มีแล้ว
                }
            }
            unset($r);
            $st['checked'] = true;
            $st['database'] = $db;
        } catch (Throwable $e) {
            foreach ($recs as &$r) {
                $r['hx_visit'] = null;
            }
            unset($r);
            $st['error'] = $e->getMessage();
        }
        return $st;
    }

    /** การเปิด visit ล่าสุดต่อแถวที่ส่ง + การยืนยันนัดที่ยังไม่ถูกยกเลิก */
    private static function followUps(array $writes): array
    {
        $opens = [];
        $pttypes = [];
        $confirms = [];
        if (!$writes) {
            return [$opens, $confirms, $pttypes];
        }
        $ids = array_map(function ($w) { return (int)$w['id']; }, $writes);
        foreach (self::inChunks('SELECT id, write_id, status, pttype FROM checkup_visit_open WHERE write_id IN ({in}) ORDER BY id', $ids) as $o) {
            $opens[(int)$o['write_id']] = (string)$o['status']; // แถวหลังสุดชนะ
            if (trim((string)$o['pttype']) !== '') {
                $pttypes[(int)$o['write_id']] = trim((string)$o['pttype']);
            }
        }
        $pv = array_values(array_unique(array_map(function ($w) { return (int)$w['ckup_pre_visit_id']; }, $writes)));
        foreach (self::inChunks('SELECT db_name, ckup_pre_visit_id FROM checkup_previsit_confirm WHERE undone_at IS NULL AND ckup_pre_visit_id IN ({in})', $pv) as $c) {
            $confirms[$c['db_name'] . '|' . $c['ckup_pre_visit_id']] = true;
        }
        return [$opens, $confirms, $pttypes];
    }

    private static function outcome(bool $cancelled, bool $visited, bool $noShow, bool $sent, string $appt, string $today): string
    {
        if ($cancelled) return 'CANCELLED';
        if ($visited) return 'VISITED';
        if ($noShow || ($appt !== '' && $appt < $today)) return 'NO_SHOW';
        return $sent ? 'UPCOMING' : 'WAIT_SEND';
    }

    /** จำนวนต่อช่วง (วัน/สัปดาห์/เดือน) แยกช่องทาง ตู้ในระบบ / ตู้ภายนอก · นับเฉพาะที่ไม่ยกเลิก + จำนวนยกเลิก */
    private static function trend(array $recs, string $from, string $to, string $bucket, string $by): array
    {
        $buckets = [];
        $d = new DateTimeImmutable($from);
        $end = new DateTimeImmutable($to);
        while ($d <= $end) {
            $k = self::bucketKey($d->format('Y-m-d'), $bucket);
            if (!isset($buckets[$k])) {
                $buckets[$k] = ['key' => $k, 'label' => self::bucketLabel($k, $bucket), 'kiosk' => 0, 'api' => 0, 'cancelled' => 0];
            }
            $d = $d->modify('+1 day');
        }
        foreach ($recs as $r) {
            $k = self::bucketKey($by === 'appt' ? $r['appt'] : $r['booked'], $bucket);
            if (!isset($buckets[$k])) {
                continue;
            }
            if ($r['outcome'] === 'CANCELLED') {
                $buckets[$k]['cancelled']++;
            } else {
                $buckets[$k][$r['channel'] === 'KIOSK' ? 'kiosk' : 'api']++;
            }
        }
        return array_values($buckets);
    }

    private static function bucketKey(string $date, string $bucket): string
    {
        if ($bucket === 'month') return substr($date, 0, 7);
        if ($bucket === 'day') return $date;
        $d = new DateTimeImmutable($date);
        return $d->modify('-' . (((int)$d->format('N')) - 1) . ' days')->format('Y-m-d'); // วันจันทร์ของสัปดาห์
    }

    private static function bucketLabel(string $k, string $bucket): string
    {
        $m = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
        $y = (int)substr($k, 0, 4) + 543;
        if ($bucket === 'month') return $m[(int)substr($k, 5, 2)] . ' ' . substr((string)$y, 2);
        return (int)substr($k, 8, 2) . ' ' . $m[(int)substr($k, 5, 2)];
    }

    /** นับตามกลุ่ม (เรคคอร์ดหนึ่งนับได้หลายกลุ่ม เช่นหลาย Package) เรียงมากไปน้อย หรือตามชื่อ ($byName) */
    private static function tally(array $recs, callable $keys, bool $byName = false): array
    {
        $n = [];
        foreach ($recs as $r) {
            foreach ($keys($r) as $k) {
                $n[$k] = ($n[$k] ?? 0) + 1;
            }
        }
        $byName ? ksort($n) : arsort($n);
        $out = [];
        foreach ($n as $k => $v) {
            $out[] = ['label' => (string)$k, 'n' => $v];
        }
        return $out;
    }

    /** เกิน $max กลุ่ม รวมที่เหลือเป็น "อื่น ๆ" */
    private static function top(array $rows, int $max): array
    {
        if (count($rows) <= $max) {
            return $rows;
        }
        $head = array_slice($rows, 0, $max - 1);
        $rest = array_sum(array_column(array_slice($rows, $max - 1), 'n'));
        $head[] = ['label' => 'อื่น ๆ (' . (count($rows) - $max + 1) . ' Package)', 'n' => $rest];
        return $head;
    }

    private static function weekdays(array $recs): array
    {
        $n = array_fill(0, 7, 0);
        foreach ($recs as $r) {
            if ($r['appt'] !== '') {
                $n[(int)(new DateTimeImmutable($r['appt']))->format('w')]++;
            }
        }
        $out = [];
        foreach ([1, 2, 3, 4, 5, 6, 0] as $i) {
            $out[] = ['label' => self::DOW[$i], 'n' => $n[$i]];
        }
        return $out;
    }

    private static function nextDay(string $d): string
    {
        return (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d');
    }

    /** IN (...) ทีละ 500 ตัว */
    private static function inChunks(string $sql, array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $out = array_merge($out, Db::all(str_replace('{in}', implode(',', array_fill(0, count($chunk), '?')), $sql), $chunk));
        }
        return $out;
    }
}
