<?php
// BmsSession::parallel(): อ่าน HOSxP ผ่าน /api/sql หลายคำสั่งพร้อมกัน (หน้า Slot นัด / ทะเบียนนัด / Package เคยช้า 10-35 วินาที)

/**
 * /api/sql ปลอมที่ตอบเมื่อมีคำสั่งค้างพร้อมกันครบ $need (หรือครบ 2 วินาที) แถวที่ตอบ = {q: คำสั่ง, together: จำนวนที่ค้างพร้อมกัน, conn: เลขการเชื่อมต่อ}
 * คำสั่งที่มีคำว่า bad ตอบ 409
 */
function withSqlServer(int $need, callable $fn): void
{
    $code = <<<'PHP'
$need = (int)$argv[1];
$srv = stream_socket_server('tcp://127.0.0.1:0');
fwrite(STDOUT, substr(strrchr(stream_socket_get_name($srv, false), ':'), 1) . "\n");
$conns = []; $buf = []; $wait = []; $n = 0; $since = 0; $end = microtime(true) + 30;
while (microtime(true) < $end) {
    $r = array_merge([$srv], $conns); $w = $e = null;
    stream_select($r, $w, $e, 0, 50000);
    foreach ($r as $s) {
        if ($s === $srv) { $c = stream_socket_accept($srv); $conns[(int)$c] = $c; $buf[(int)$c] = ''; $id[(int)$c] = ++$n; continue; }
        $d = fread($s, 65536);
        if ($d === '' || $d === false) { unset($conns[(int)$s], $wait[(int)$s]); fclose($s); continue; }
        $buf[(int)$s] .= $d;
        $p = strpos($buf[(int)$s], "\r\n\r\n");
        if ($p !== false && preg_match('/Content-Length: (\d+)/i', $buf[(int)$s], $m) && strlen($buf[(int)$s]) >= $p + 4 + (int)$m[1]) {
            $wait[(int)$s] = json_decode(substr($buf[(int)$s], $p + 4), true)['sql']; $buf[(int)$s] = '';
            if (count($wait) === 1) { $since = microtime(true); }
        }
    }
    if ($wait && (count($wait) >= $need || microtime(true) - $since > 2)) {
        $k = count($wait);
        foreach ($wait as $i => $q) {
            $out = json_encode(strpos($q, 'bad') !== false ? ['MessageCode' => 409, 'Message' => 'no table']
                : ['MessageCode' => 200, 'data' => [['q' => $q, 'together' => $k, 'conn' => $id[$i]]]]);
            fwrite($conns[$i], "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($out) . "\r\n\r\n" . $out);
        }
        $wait = [];
    }
}
PHP;
    $file = tempnam(sys_get_temp_dir(), 'sql');
    file_put_contents($file, '<?php ' . $code);
    $p = proc_open([PHP_BINARY, $file, (string)$need], [1 => ['pipe', 'w']], $pipes);
    try {
        $fn(['url' => 'http://127.0.0.1:' . trim(fgets($pipes[1])), 'token' => 't', 'until' => time() + 60]);
    } finally {
        proc_terminate($p);
        fclose($pipes[1]);
        proc_close($p);
        unlink($file);
    }
}

test('Parallel: คำสั่งอิสระไปถึงพร้อมกัน ผลตรงคีย์เดิม งานซ้อนและงานหลายคำสั่งใช้ได้', function () {
    withSqlServer(4, function ($conn) {
        $q = function (string $sql) use ($conn) { return BmsSession::query($conn, $sql)[0]; };
        $out = BmsSession::parallel([
            'a' => function () use ($q) { return $q('a'); },
            'none' => function () { return 'ไม่ถามฐาน'; },
            'b' => function () use ($q) { return $q('b'); },
            'nested' => function () use ($q) {
                return BmsSession::parallel(['c' => function () use ($q) { return $q('c'); }, 'd' => function () use ($q) { return $q('d'); }]);
            },
            'empty' => function () { return BmsSession::parallel([]); },
        ]);
        eq(array_keys($out), ['a', 'none', 'b', 'nested', 'empty']);
        eq([$out['a']['q'], $out['none'], $out['b']['q'], $out['nested']['c']['q'], $out['nested']['d']['q'], $out['empty']], ['a', 'ไม่ถามฐาน', 'b', 'c', 'd', []]);
        eq([$out['a']['together'], $out['nested']['d']['together']], [4, 4]); // ทั้ง 4 คำสั่งค้างที่เซิร์ฟเวอร์พร้อมกัน
    });
});

test('Parallel: งานผิดพลาดโยนข้อผิดพลาดเดิม แล้วยิงต่อได้ · ยิงทีละคำสั่งใช้การเชื่อมต่อเดิม', function () {
    withSqlServer(1, function ($conn) {
        $q = function (string $sql) use ($conn) { return BmsSession::query($conn, $sql)[0]; };
        throwsCode(function () use ($q) {
            BmsSession::parallel([function () use ($q) { return $q('bad'); }, function () use ($q) { return $q('ok'); }]);
        }, 'HOSXP_QUERY');
        eq(BmsSession::parallel([function () use ($q) { return $q('ok'); }])[0]['q'], 'ok');
        [$a, $b] = [$q('x'), $q('y')];
        eq([$a['q'], $b['q'], $a['conn'] === $b['conn']], ['x', 'y', true]);
    });
});

/** ตัวตอบ /api/sql แบบ PostgreSQL ที่เข้าใจคำสั่งรวม: คำสั่งย่อยตอบ [{sql, vals}] · $mode: ok / fail (409) / cut (JSON ขาด) */
function withBundleServer(string $mode, callable $fn): void
{
    $code = <<<'PHP'
<?php
$in = json_decode(file_get_contents('php://input'), true);
$sql = $in['sql'];
file_put_contents(__DIR__ . '/log.txt', json_encode($in) . "\n", FILE_APPEND | LOCK_EX);
$mode = trim(file_get_contents(__DIR__ . '/mode.txt'));
$row = function ($s) use ($in) {
    preg_match_all('/:(p\d+)/', $s, $m);
    $p = $in['params'] ?? [];
    return ['sql' => trim(preg_replace('/:p\d+/', '?', $s)), 'vals' => array_map(function ($k) use ($p) { return $p[$k]['value']; }, $m[1])];
};
header('Content-Type: application/json');
if (strpos($sql, 'bundle_row') === false) {
    echo json_encode(['MessageCode' => 200, 'data' => [$row($sql)]]);
} elseif ($mode === 'fail') {
    echo json_encode(['MessageCode' => 409, 'Message' => 'no table']);
} else {
    $out = [];
    foreach (explode(' UNION ALL ', $sql) as $i => $part) {
        preg_match('/json_agg\(bundle_row\) FROM \((.*)\) bundle_row\)/s', $part, $m);
        $j = json_encode([$row($m[1])]);
        $out[] = ['q' => $i, 'j' => strpos($m[1], 'holiday') !== false ? null : ($mode === 'cut' ? substr($j, 0, -4) : $j)];
    }
    echo json_encode(['MessageCode' => 200, 'data' => $out]);
}
PHP;
    $dir = sys_get_temp_dir() . '/bundle' . bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir . '/index.php', $code);
    file_put_contents($dir . '/mode.txt', $mode);
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $port = substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
    fclose($s);
    $p = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/index.php'], [1 => ['file', $dir . '/out.txt', 'w'], 2 => ['file', $dir . '/out.txt', 'a']], $pipes);
    for ($i = 0; $i < 100 && !($c = @fsockopen('127.0.0.1', (int)$port)); $i++) {
        usleep(50000);
    }
    if (!empty($c)) {
        fclose($c);
    }
    try {
        $sent = function () use ($dir) {
            $l = is_file($dir . '/log.txt') ? file($dir . '/log.txt', FILE_IGNORE_NEW_LINES) : [];
            @unlink($dir . '/log.txt');
            return array_map(function ($x) { return json_decode($x, true)['sql']; }, $l);
        };
        $fn(['url' => 'http://127.0.0.1:' . $port, 'token' => 't', 'until' => time() + 60, 'db_type' => 'PostgreSQL'], $sent);
    } finally {
        proc_terminate($p);
        proc_close($p);
        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);
    }
}

test('Bundle: ตารางตั้งค่ารวมเป็นคำสั่งเดียว ค่าผูกถูกตัว · ตารางผู้ป่วยส่งแยกเสมอ', function () {
    withBundleServer('ok', function ($conn, $sent) {
        $q = function (string $sql, array $p = []) use ($conn) { return function () use ($conn, $sql, $p) { return BmsSession::query($conn, $sql, $p); }; };
        $out = BmsSession::parallel([
            'a' => $q('SELECT name FROM clinic WHERE clinic = ? AND name = ?', ['010', 'x']),
            'hn' => $q('SELECT fname FROM patient WHERE hn = ?', ['1']),
            'none' => $q('SELECT holiday_date FROM holiday'),
            'b' => $q('SELECT name FROM pttype WHERE pttype = ?', ['A1']),
        ]);
        eq($out['a'], [['sql' => 'SELECT name FROM clinic WHERE clinic = ? AND name = ?', 'vals' => ['010', 'x']]]);
        eq([$out['b'][0]['vals'], $out['hn'][0]['vals'], $out['none']], [['A1'], ['1'], []]);
        $sql = $sent();
        eq(count($sql), 2);
        foreach ($sql as $s) {
            ok(strpos($s, 'bundle_row') === false || strpos($s, 'patient') === false, 'patient ต้องไม่อยู่ในคำสั่งรวม');
        }
        eq($q('SELECT name FROM clinic')()[0]['sql'], 'SELECT name FROM clinic'); // นอก parallel = ส่งตรง
    });
});

test('Bundle: รวมไม่ได้หรือคำตอบขาด = ถามทีละคำสั่ง ได้ผลครบ', function () {
    foreach (['fail', 'cut'] as $mode) {
        withBundleServer($mode, function ($conn, $sent) use ($mode) {
            $out = BmsSession::parallel([
                function () use ($conn) { return BmsSession::query($conn, 'SELECT name FROM clinic WHERE clinic = ?', ['1']); },
                function () use ($conn) { return BmsSession::query($conn, 'SELECT name FROM pttype WHERE pttype = ?', ['2']); },
            ]);
            eq([$out[0][0]['vals'], $out[1][0]['vals'], count($sent())], [['1'], ['2'], 3], $mode);
        });
    }
});

test('Bundle: รวมได้เฉพาะ PostgreSQL + ตารางในรายการ · รายการไม่มีตารางผู้ป่วย/บุคลากร', function () {
    $pg = ['db_type' => 'PostgreSQL'];
    foreach (['SELECT a FROM clinic', 'SELECT a FROM lab_items i JOIN lab_items_sub_group g ON g.x = i.x WHERE i.c IN (SELECT c FROM ckup_prog_detail)'] as $s) {
        eq(BmsSession::bundleable($pg, $s), true, $s);
        eq(BmsSession::bundleable(['db_type' => 'MySQL'], $s), false);
    }
    foreach (['SELECT hn FROM patient', 'SELECT a FROM clinic, patient', 'SELECT a FROM clinic c, patient p', 'SELECT a FROM clinic c JOIN patient p ON p.x = c.x',
        'SELECT a FROM clinic WHERE x IN (SELECT hn FROM patient)', 'SELECT a FROM (SELECT hn FROM patient) z', 'SELECT a FROM "patient"',
        'SELECT a FROM clinic UNION SELECT hn FROM patient', 'SELECT a FROM clinic; SELECT 1', 'UPDATE clinic SET name = 1', 'SELECT 1'] as $s) {
        eq(BmsSession::bundleable($pg, $s) && $s !== 'SELECT 1', false, $s);
    }
    foreach (['patient', 'oapp', 'ovst', 'doctor', 'opduser', 'officer', 'ckup_ovst', 'ckup_pre_visit', 'opd_qs_slot', 'person', 'clinicmember', 'lab_head', 'lab_order'] as $t) {
        eq(in_array($t, BmsSession::BUNDLE_TABLES, true), false, $t);
    }
});

test('Memo: หน้าอ่านไม่ถามเทียบฐานซ้ำ · เส้นที่เขียนถามจริงทุกครั้ง · session อื่น/หมดเวลา = ไม่ใช้ของเดิม', function () {
    withSessionMode(function () {
        $log = sqlOverBms();
        $open = function (array &$store, array $conn) use ($log) {
            Hosxp::useSessionOnly($conn);
            HosxpDirect::readViaSession();
            HosxpDirect::recall($store);
            $n = count($log);
            HosxpDirect::warmSession();
            HosxpSlots::catalog();
            HosxpDirect::remember($store);
            return count($log) - $n;
        };
        $store = [];
        $first = $open($store, sessConn());
        ok($open($store, sessConn()) < $first, 'รอบสองต้องถามน้อยลง');
        Hosxp::useSessionOnly(sessConn()); // แบบ hosxpWriter(): ไม่ recall
        $n = count($log);
        HosxpDirect::assertSessionMatch();
        ok(count($log) > $n, 'ก่อนเขียนต้องเทียบฐานจริง');
        eq($open($store, ['token' => 'other'] + sessConn()), $first);
        $store['hosxp_memo']['until'] = time() - 1;
        eq($open($store, ['token' => 'other'] + sessConn()), $first);
    });
});

test('Parallel: แท็บ Slot ผ่าน session ถามโครงสร้างตารางครั้งเดียว ไม่ถามซ้ำ และได้ผลเท่าอ่านฐานตรง', function () {
    withSessionMode(function () {
        $log = sqlOverBms();
        $read = function () {
            HosxpDirect::warmSession();
            return BmsSession::parallel([function () { return Slots::month(date('Y-m')); }, function () { return HosxpSlots::catalog(); }]);
        };
        HosxpDirect::useSession(false);
        $direct = json_encode($read());
        Hosxp::useSessionOnly(sessConn());
        HosxpDirect::readViaSession();
        eq(json_encode($read()), $direct);
        $sql = array_map(function ($r) { return json_encode($r['body']); }, $log->getArrayCopy());
        eq(count($sql), count(array_unique($sql)));
        eq(count(preg_grep('/information_schema/', $sql)), 1);
    });
});
