<?php
// API หน้าเจ้าหน้าที่: ต้องล็อกอิน, คำขอที่ไม่ใช่ GET ต้องมี header X-Requested-With (กัน CSRF)

function &staffSession(): array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    return $_SESSION;
}

/**
 * ตรวจสิทธิ์ คืนผู้ใช้ที่ล็อกอิน · คำขอที่ไม่ใช่ GET = บันทึก: BMS Session ที่เป็นคนละฐานกับเครื่องนี้บันทึกไม่ได้ (ผู้ใช้ขอ 24/12/2569)
 * $readOnly = เส้น POST ที่อ่านอย่างเดียว ไม่ต้องกัน
 */
function staff(bool $readOnly = false): array
{
    if ($_SERVER['REQUEST_METHOD'] !== 'GET' && empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
        throw new ApiError('FORBIDDEN', 'คำขอไม่ถูกต้อง', 403);
    }
    $s = &staffSession();
    $u = Auth::user($s, true);
    // ล็อกอินด้วย BMS Session -> อ่าน HOSxP ผ่าน /api/sql ของ session นั้น, ล็อกอินด้วยรหัสผ่าน -> ฐานตรง
    Hosxp::useBms(($u['source'] ?? '') === 'bms' ? $s['bms'] : null);
    if (Hosxp::sessionOnly()) {
        Hosxp::useSessionOnly(($u['source'] ?? '') === 'bms' ? $s['bms'] : null);
    } elseif (Hosxp::directForced()) {
        Hosxp::useDirect();
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET' && !$readOnly && ($u['source'] ?? '') === 'bms') {
        $why = HosxpDirect::foreignSession($s['bms']);
        if ($why !== null) {
            throw new ApiError('SESSION_DB_MISMATCH', 'บันทึกไม่ได้ ดูข้อมูลได้อย่างเดียว: ' . $why, 409);
        }
    }
    return $u;
}

/** ผู้ใช้ของเส้นที่เขียนลง HOSxP: โหมด BMS Session ต้องอ่านและเขียนฐานเดียวกัน */
function hosxpWriter(): array
{
    $u = staff();
    HosxpDirect::assertSessionMatch();
    return $u;
}

/** ชื่อฐานตรงที่อ่านอยู่ ('' = ต่อไม่ได้) */
function directDbName(): string
{
    try {
        return (string)HosxpDirect::currentDatabase();
    } catch (Throwable $e) {
        return '';
    }
}

/** POST ทุกตัวที่ไม่ต้องล็อกอินก่อนก็ต้องมี X-Requested-With */
function requireXhr(): void
{
    if (empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
        throw new ApiError('FORBIDDEN', 'คำขอไม่ถูกต้อง', 403);
    }
}

function dateParam(string $key): string
{
    $v = (string)($_GET[$key] ?? '');
    if (!App::isDate($v)) {
        throw new ApiError('BAD_REQUEST', 'วันที่ไม่ถูกต้อง', 400);
    }
    return $v;
}

// ---------- Auth ----------
route('POST', 'staff/login', function () {
    requireXhr();
    $s = &staffSession();
    $b = App::body();
    $u = Auth::login(App::str($b, 'username'), App::str($b, 'password'), $s);
    session_regenerate_id(true);
    App::json($u);
});

// เปิดจาก HOSxP (?bms-session-id=...&marketplace-token=...) หรือวาง session id/ลิงก์เอง
route('POST', 'staff/login-bms', function () {
    requireXhr();
    $s = &staffSession();
    $b = App::body();
    $u = Auth::loginBms(App::str($b, 'session_id'), App::str($b, 'marketplace_token'), $s);
    session_regenerate_id(true);
    App::json($u);
});

// ตั้งค่าครั้งแรก (ยังไม่มีตาราง checkup_ / ยังไม่มีบัญชี) ไม่ต้องล็อกอิน แต่ต้องต่อจากเครื่องเซิร์ฟเวอร์เอง (Setup::guard)
route('GET', 'staff/setup', function () {
    App::json(Setup::status() + ['session_only' => Hosxp::sessionOnly()]); // หน้าล็อกอินใช้บอกว่าต้องเข้าทางไหน
});

route('GET', 'staff/setup/db', function () {
    App::json(Setup::dbForm());
});

route('POST', 'staff/setup/db', function () {
    requireXhr();
    App::json(Setup::saveDb(App::body()));
});

route('POST', 'staff/setup/tables', function () {
    requireXhr();
    App::json(Setup::createTables());
});

route('POST', 'staff/setup/staff', function () {
    requireXhr();
    $s = &staffSession();
    $u = Setup::createStaff(App::body(), $s);
    session_regenerate_id(true);
    App::json($u);
});

route('POST', 'staff/logout', function () {
    requireXhr();
    $s = &staffSession();
    unset($s['staff'], $s['bms']);
    App::json(true);
});

route('GET', 'staff/me', function () {
    $u = staff();
    $warnings = [];
    if (trim(App::setting('checkup_departments')) === '') {
        $warnings[] = 'ยังไม่ได้ตั้งค่าแผนกตรวจสุขภาพ (checkup_setting.checkup_departments) ตู้จะยังใช้งานไม่ได้';
    }
    if (App::demoAllowed()) {
        $warnings[] = 'เปิดโหมดสาธิตอยู่ ตู้แสดงแผงผู้ป่วยตัวอย่างพร้อมเลขบัตร (demo_mode ใน api/config.php)';
    } elseif (!empty(App::config()['demo_mode'])) {
        $warnings[] = 'ตั้ง demo_mode ไว้ แต่ฐานข้อมูลไม่ใช่ฐานทดสอบ (_dev/_test) ระบบจึงปิดโหมดสาธิตให้';
    }
    $s = &staffSession();
    $bms = Auth::bmsPublic($s);
    if ($bms && !$bms['unmasked'] && Hosxp::source() !== 'direct') {
        $warnings[] = 'อ่านข้อมูล HOSxP ผ่าน BMS Session: ชื่อและเลขบัตรผู้ป่วยจะถูกปิดบัง ถ้าไม่ได้เปิดหน้านี้จาก HOSxP dashboard (ไม่มี marketplace-token)';
    }
    if (!empty(App::config()['demo_today'])) {
        $warnings[] = 'ระบบใช้วันที่สาธิต ' . App::config()['demo_today'] . ' แทนวันที่จริง (demo_today ใน api/config.php)';
    }
    App::json(['user' => $u, 'today' => App::today(), 'closed_tabs' => Features::closedTabs(), 'hospital_name' => App::setting('hospital_name'), 'warnings' => $warnings,
        // อ่านฐานตรง: ไม่ส่ง bms_api ให้เบราว์เซอร์ หน้าเว็บจึงอ่านผ่าน API ของระบบตู้ (ฐานตรง) แทน /api/sql
        'hosxp_source' => Hosxp::source(), 'hosxp_db' => Hosxp::source() === 'direct' ? directDbName() : null,
        'bms' => $bms, 'bms_api' => Hosxp::source() === 'direct' ? null : Auth::bmsApi($s)]);
});

// BMS Session นี้บันทึกในเครื่องนี้ได้ไหม (หน้าเว็บถามหลังเปิดหน้าแรกเสร็จ เพื่อขึ้น "ดูอย่างเดียว" ที่แถบบน)
route('GET', 'staff/session-check', function () {
    staff();
    $s = &staffSession();
    HosxpDirect::recall($s);
    $why = HosxpDirect::foreignSession($s['bms'] ?? null);
    HosxpDirect::remember($s);
    App::json(['can_save' => $why === null, 'note' => $why]);
});

/**
 * แหล่ง Package ของคำขอนี้: 'direct' = ฐานตรงทดสอบ (แก้ Package ได้), อื่น ๆ = HOSxP ที่หน้านี้อ่านอยู่ (อ่านอย่างเดียว)
 * ต้องเรียกหลัง staff() เพราะ staff() ตั้งแหล่งอ่านตามวิธีล็อกอิน
 */
function packageSource(?string $src): string
{
    if ($src !== 'direct' || Hosxp::sessionOnly()) { // โหมด BMS Session ไม่มีแหล่งอ่านอื่นให้เลือก
        return Hosxp::source();
    }
    if (!HosxpDirect::configured()) {
        throw new ApiError('DIRECT_NOT_CONFIGURED', 'ยังไม่ได้ตั้งค่าฐานตรง (hosxp_direct ใน api/config.php)', 422);
    }
    Hosxp::useDirect();
    return 'direct';
}

// ---------- ตั้งค่า Package (ckup_prog ของ HOSxP + เงื่อนไขสิทธิ์ต่อรายการใน checkup_rule) ----------
route('GET', 'staff/packages', function () {
    staff();
    $src = packageSource($_GET['src'] ?? null);
    $out = ['source' => $src, 'can_edit' => false, 'database' => null, 'direct_available' => HosxpDirect::configured()];
    if ($src === 'direct') {
        $db = HosxpDirect::currentDatabase();
        $out['database'] = $db;
        $out['can_edit'] = HosxpDirect::writeAllowed($db);
    }
    $out['packages'] = Hosxp::packages();
    $out['item_types'] = Hosxp::ITEM_TYPES;
    $out['services'] = Hosxp::serviceCatalog();
    $out['paidst'] = Hosxp::paidstList();
    $out['rules'] = Rules::all();
    $out['pkg_rules'] = Rules::packageRules();
    $out['right_groups'] = Rights::groupNames();
    $out['nhso_classes'] = NhsoServices::classes(true);
    App::json($out);
});

// โหมด BMS Session: เบราว์เซอร์อ่าน Package เอง เส้นนี้บอกว่าแก้ได้ไหม + ตัวเลือกของฟอร์มแก้ Package
route('GET', 'staff/packages/edit-info', function () {
    staff();
    if (!Hosxp::sessionOnly()) {
        App::json(['can_edit' => false, 'write_note' => null, 'services' => [], 'paidst' => []]);
        return;
    }
    HosxpDirect::recall(staffSession());
    [$note, $services, $paidst] = BmsSession::parallel([
        function () { return HosxpDirect::writeBlock(); },
        function () { return Hosxp::serviceCatalog(); },
        function () { return Hosxp::paidstList(); },
    ]);
    HosxpDirect::remember(staffSession());
    App::json(['can_edit' => $note === null, 'write_note' => $note, 'services' => $note === null ? $services : [], 'paidst' => $note === null ? $paidst : []]);
});

// ---------- ทะเบียนนัด (นัดตรวจสุขภาพ ckup_pre_visit ของ HOSxP อ่านอย่างเดียว) ----------
route('GET', 'staff/registry', function () {
    staff();
    [$from, $to] = [dateParam('from'), dateParam('to')];
    if ($from > $to || (strtotime($to) - strtotime($from)) / 86400 > 92) {
        throw new ApiError('BAD_REQUEST', 'ช่วงวันที่ไม่ถูกต้อง (ดูได้ไม่เกิน 93 วันต่อครั้ง)', 400);
    }
    set_time_limit(90);
    App::json(['rows' => Hosxp::registry($from, $to), 'statuses' => Hosxp::STATUS_NAMES, 'source' => Hosxp::source()]);
});

route('GET', 'staff/packages/search', function () {
    staff();
    packageSource($_GET['src'] ?? null);
    App::json(Hosxp::searchPackageItems((int)($_GET['type'] ?? 0), (string)($_GET['q'] ?? '')));
});

route('POST', 'staff/direct/packages', function () {
    $u = hosxpWriter();
    App::json(HosxpDirect::savePackage(App::body(), $u['username']));
});

route('PUT', 'staff/direct/packages/(\d+)', function ($m) {
    $u = hosxpWriter();
    App::json(HosxpDirect::savePackage(App::body(), $u['username'], (int)$m[0]));
});

route('POST', 'staff/direct/packages/(\d+)/items', function ($m) {
    $u = hosxpWriter();
    App::json(HosxpDirect::addPackageItem((int)$m[0], App::body(), $u['username']));
});

// เพิ่มหลายรายการในคำขอเดียว (เช็คบ็อกซ์) ผิดรายการเดียว = ไม่เพิ่มเลย
route('POST', 'staff/direct/packages/(\d+)/items/bulk', function ($m) {
    $u = hosxpWriter();
    App::json(HosxpDirect::addPackageItems((int)$m[0], App::body(), $u['username']));
});

route('POST', 'staff/direct/packages/(\d+)/items/(\d+)/delete', function ($m) {
    $u = hosxpWriter();
    App::json(HosxpDirect::removePackageItem((int)$m[0], (int)$m[1], $u['username']));
});

// ---------- จับคู่รหัสบริการ สปสช. (service_list) กับ ค่าบริการ / Lab / Lab Group / X-Ray ของ HOSxP ----------
route('GET', 'staff/nhso-services', function () {
    staff();
    // ?class_id=SSS กรองตามกลุ่มสิทธิ์ (class_id / class_name จาก สปสช.) · classes = รายชื่อกลุ่มสำหรับตัวเลือก
    $all = NhsoServices::all();
    $classes = [];
    foreach ($all as $s) {
        foreach ($s['class_ids'] as $k) {
            $classes[$k] = $classes[$k] ?? ['class_id' => $k, 'class_name' => $s['class_name'], 'count' => 0];
            $classes[$k]['count']++;
        }
    }
    $cls = strtoupper(trim((string)($_GET['class_id'] ?? '')));
    if ($cls !== '') {
        $all = array_values(array_filter($all, function ($s) use ($cls) { return in_array($cls, $s['class_ids'], true); }));
    }
    // ช่องค้นรายการในหน้าจับคู่ค้นจากฐานตรงเสมอ (18/12/2569 ผู้ใช้ขอ: บัญชีทดสอบเคยได้ตาราง lab จำลองใน checkup_dev) · ไม่ได้ตั้งฐานตรง = แหล่งที่หน้านี้อ่านอยู่
    $direct = !Hosxp::sessionOnly() && HosxpDirect::configured() ? directDbName() : null;
    App::json(['services' => $all, 'classes' => array_values($classes), 'class_list' => NhsoServices::classes(true), 'item_types' => NhsoServices::ITEM_TYPES,
        'search_src' => $direct === null ? Hosxp::source() : 'direct', 'search_db' => $direct]);
});

// เช็ก Package ของผู้ป่วยกับ สปสช. (API กรมธรรม์รายบุคคล PHR) อ่านอย่างเดียว ไม่เก็บผล
route('GET', 'staff/nhso-phr', function () {
    staff();
    App::json(['status' => NhsoPhr::status(), 'packages' => NhsoPhr::packageList(), 'statuses' => NhsoPhr::STATUS, 'today' => App::today(),
        'log' => !Features::settingsOnly()]);
});

route('POST', 'staff/nhso-phr/check', function () {
    $u = staff(true);
    set_time_limit(90); // ไม่ใช้ Package = ยิง สปสช. หลายชุดต่อกัน
    App::json(NhsoPhr::checkLogged(App::body(), (string)$u['username'], (string)($_SERVER['REMOTE_ADDR'] ?? '')));
});

// log การเช็กกับ สปสช. (1 ครั้ง = 1 แถว JSON) ?date=YYYY-MM-DD&hn=
route('GET', 'staff/nhso-phr/log', function () {
    staff();
    $hn = trim((string)($_GET['hn'] ?? ''));
    if ($hn !== '' && !preg_match('/^[0-9A-Za-z\/-]{1,20}$/', $hn)) {
        throw new ApiError('BAD_REQUEST', 'HN ไม่ถูกต้อง', 400);
    }
    App::json(NhsoPhr::logList(dateParam('date'), $hn));
});

route('GET', 'staff/nhso-phr/log/(\d+)', function ($m) {
    staff();
    App::json(NhsoPhr::logGet((int)$m[0]));
});

// กลุ่มสิทธิ์ สปสช. (class_id) = ตัวเลือกเงื่อนไขสิทธิ์ใน Package · เพิ่ม/แก้ชื่อ/ปิดใช้ได้ (ไม่ลบ)
route('GET', 'staff/nhso-classes', function () {
    staff();
    App::json(NhsoServices::classes(true));
});

route('POST', 'staff/nhso-classes', function () {
    $u = staff();
    App::json(NhsoServices::saveClass(App::body(), $u['username']));
});

// วาง/อัปโหลด JSON ผลเช็กสิทธิ์ เก็บเฉพาะ service_list (ไม่เก็บข้อมูลรายบุคคล)
route('POST', 'staff/nhso-services/import', function () {
    $u = staff();
    $body = App::body();
    $text = App::str($body, 'text');
    if (strlen($text) > 5 * 1024 * 1024) {
        throw new ApiError('VALIDATION', 'ไฟล์ใหญ่เกิน 5 MB', 422);
    }
    App::json(NhsoServices::import($text, $u['username']));
});

// จับคู่อัตโนมัติ: GET = เสนอคู่จากชื่อรายการ (ไม่บันทึก) ?src=direct เหมือนช่องค้นหา · POST = บันทึกคู่ที่ติ๊ก
route('GET', 'staff/nhso-services/auto-map', function () {
    staff();
    packageSource($_GET['src'] ?? null);
    App::json(NhsoAutoMap::preview());
});

route('POST', 'staff/nhso-services/auto-map', function () {
    $u = staff();
    App::json(NhsoAutoMap::save(App::body(), $u['username']));
});

route('PUT', 'staff/nhso-services/([A-Za-z0-9_.-]{1,20})', function ($m) {
    $u = staff();
    App::json(NhsoServices::setMap($m[0], App::body(), $u['username']));
});

// ---------- เช็กประวัติตรวจใน HOSxP (LabHistory) ----------
route('GET', 'staff/history-check', function () {
    staff();
    App::json(LabHistory::settings() + ['options' => Hosxp::chronicClinicOptions()]);
});

route('PUT', 'staff/history-check', function () {
    $u = staff();
    App::json(LabHistory::save(App::body(), 'staff:' . $u['username']));
});

// ---------- กฎสิทธิ์ ----------
// names=0: ไม่อ่านชื่อ lab จาก HOSxP (หน้าเจ้าหน้าที่ที่ล็อกอินด้วย BMS Session อ่านชื่อเองจากเบราว์เซอร์)
route('GET', 'staff/rules', function () {
    staff();
    App::json(['rules' => Rules::all(($_GET['names'] ?? '1') !== '0'), 'pkg_rules' => Rules::packageRules(), 'right_groups' => Rights::groupNames(),
        'nhso_classes' => NhsoServices::classes(true), 'direct_available' => HosxpDirect::configured() && !Hosxp::sessionOnly()]);
});

// src = 'direct' เมื่อแก้จากหน้า Package ที่อ่านฐานตรงทดสอบ: ตรวจรหัส lab กับฐานเดียวกับที่เลือกรายการมา
route('POST', 'staff/rules', function () {
    $u = staff();
    $b = App::body();
    packageSource($b['src'] ?? null);
    App::json(['rule_id' => Rules::save($b, $u['username'])]);
});

route('PUT', 'staff/rules/(\d+)', function ($m) {
    $u = staff();
    $b = App::body();
    packageSource($b['src'] ?? null);
    App::json(['rule_id' => Rules::save($b, $u['username'], (int)$m[0])]);
});

route('POST', 'staff/rules/(\d+)/active', function ($m) {
    $u = staff();
    Rules::setActive((int)$m[0], !empty(App::body()['active']), $u['username']);
    App::json(true);
});

route('POST', 'staff/rules/(\d+)/end', function ($m) {
    $u = staff();
    Rules::endDate((int)$m[0], App::str(App::body(), 'date'), $u['username']);
    App::json(true);
});

// ---------- เงื่อนไขระดับ Package (ค่าตั้งต้นของรายการที่ไม่ได้ตั้งเงื่อนไขเอง) ----------
route('POST', 'staff/pkg-rules', function () {
    $u = staff();
    App::json(['pkg_rule_id' => Rules::savePackageRule(App::body(), $u['username'])]);
});

route('PUT', 'staff/pkg-rules/(\d+)', function ($m) {
    $u = staff();
    App::json(['pkg_rule_id' => Rules::savePackageRule(App::body(), $u['username'], (int)$m[0])]);
});

route('DELETE', 'staff/pkg-rules/(\d+)', function ($m) {
    $u = staff();
    Rules::deletePackageRule((int)$m[0], $u['username']);
    App::json(true);
});

route('POST', 'staff/pkg-rules/(\d+)/active', function ($m) {
    $u = staff();
    Rules::setPackageRuleActive((int)$m[0], !empty(App::body()['active']), $u['username']);
    App::json(true);
});

route('POST', 'staff/pkg-rules/(\d+)/end', function ($m) {
    $u = staff();
    Rules::endPackageRule((int)$m[0], App::str(App::body(), 'date'), $u['username']);
    App::json(true);
});

route('POST', 'staff/rules/preview', function () {
    staff(true);
    $b = App::body();
    $cid = preg_replace('/\D/', '', App::str($b, 'cid'));
    $date = App::str($b, 'date', App::today());
    if (!Patients::validCid($cid)) {
        throw new ApiError('CID_INVALID', 'เลขบัตรประชาชนไม่ถูกต้อง', 400);
    }
    if (!App::isDate($date)) {
        throw new ApiError('BAD_REQUEST', 'วันที่ไม่ถูกต้อง', 400);
    }
    $p = Patients::byCid($cid);
    if (!$p) {
        throw new ApiError('PATIENT_NOT_FOUND', 'ไม่พบผู้ป่วยในระบบ', 404);
    }
    $ev = Patients::evaluate($p, $date);
    App::json(['patient' => Patients::forKiosk($p, $ev['age']), 'free' => $ev['free'], 'notDue' => $ev['notDue']]);
});

route('GET', 'staff/labs', function () {
    staff();
    packageSource($_GET['src'] ?? null);
    App::json(Hosxp::searchLabItems((string)($_GET['q'] ?? '')));
});

route('PUT', 'staff/labs/([A-Z0-9_]+)', function ($m) {
    $u = staff();
    $codes = App::body()['codes'] ?? [];
    if (!is_array($codes)) {
        throw new ApiError('BAD_REQUEST', 'ข้อมูลที่ส่งมาไม่ถูกต้อง (codes)', 400);
    }
    Rules::setLabs($m[0], $codes, $u['username']);
    App::json(true);
});

// ---------- Slot นัด (ตารางคิวของ HOSxP: HosxpSlots) ----------
// คลินิก(+แพทย์) ที่เลือกในแท็บ: ?clinic=&doctor= (GET) หรือ {clinic, doctor} ใน body · ว่าง = คลินิกของตู้
function slotClinic(array $b = []): void
{
    HosxpSlots::useClinic((string)($b['clinic'] ?? $_GET['clinic'] ?? ''), (string)($b['doctor'] ?? $_GET['doctor'] ?? ''));
}

route('GET', 'staff/slots', function () {
    staff();
    HosxpDirect::readViaSession();
    HosxpDirect::recall(staffSession());
    HosxpDirect::warmSession();
    slotClinic();
    $ym = (string)($_GET['month'] ?? '');
    if (!Slots::validMonth($ym)) {
        throw new ApiError('BAD_REQUEST', 'เดือนไม่ถูกต้อง', 400);
    }
    $to = date('Y-m-t', strtotime($ym . '-01'));
    $out = BmsSession::parallel([
        'slots' => function () use ($ym) { return Slots::month($ym); },
        'holidays' => function () use ($ym, $to) {
            return array_map([Hosxp::class, 'dateOnly'], array_column(HosxpDirect::select('SELECT holiday_date FROM holiday WHERE holiday_date BETWEEN ? AND ?', [$ym . '-01', $to]), 'holiday_date'));
        },
        'catalog' => function () { return HosxpSlots::catalog(); },
    ]);
    HosxpDirect::remember(staffSession());
    App::json($out);
});

route('POST', 'staff/slots/generate', function () {
    $u = hosxpWriter();
    $b = App::body();
    slotClinic($b);
    App::json(HosxpSlots::create(App::str($b, 'from'), App::str($b, 'to'), (array)($b['weekdays'] ?? []), (array)($b['lines'] ?? []), 'staff:' . $u['username']));
});

// เพิ่ม/ลดคิวของตาราง: {type_id, add} หรือ {type_id?, remove}
route('POST', 'staff/slots/schedules/(\d+)/queues', function ($m) {
    $u = hosxpWriter();
    $b = App::body();
    $by = 'staff:' . $u['username'];
    slotClinic($b);
    $type = isset($b['type_id']) && $b['type_id'] !== null && $b['type_id'] !== '' ? (int)$b['type_id'] : null;
    if (isset($b['add'])) {
        if ($type === null) {
            throw new ApiError('VALIDATION', 'กรุณาเลือกประเภทคิว', 422);
        }
        App::json(HosxpSlots::addQueues((int)$m[0], $type, (int)$b['add'], $by));
    } else {
        App::json(HosxpSlots::removeQueues((int)$m[0], $type, (int)($b['remove'] ?? 0), $by));
    }
});

route('DELETE', 'staff/slots/schedules/(\d+)', function ($m) {
    $u = hosxpWriter();
    slotClinic();
    App::json(HosxpSlots::deleteSchedule((int)$m[0], 'staff:' . $u['username']));
});

// อักษรนำเลขคิวของคลินิกที่ HOSxP ไม่ได้ตั้ง {clinic, doctor, prefix} เก็บใน checkup_setting · ว่าง = ล้าง
route('PUT', 'staff/slots/prefix', function () {
    $u = staff();
    HosxpDirect::readViaSession();
    $b = App::body();
    slotClinic($b);
    App::json(HosxpSlots::setPrefix(App::str($b, 'prefix'), 'staff:' . $u['username']));
});

// คลินิกของตู้ + แผนกในใบนัด {clinic, depcode} เก็บใน checkup_setting แยกตามฐาน HOSxP · clinic ว่าง = กลับไปใช้ config.php
route('GET', 'staff/slots/kiosk', function () {
    staff();
    HosxpDirect::readViaSession();
    App::json(HosxpSlots::kioskInfo());
});

route('PUT', 'staff/slots/kiosk', function () {
    $u = staff();
    HosxpDirect::readViaSession();
    $b = App::body();
    App::json(HosxpSlots::setKioskClinic(App::str($b, 'clinic'), App::str($b, 'depcode'), 'staff:' . $u['username']));
});

// เปิด/ปิดจองคิวผ่านแอปของคลินิก (clinic.use_app_qs_slot) {app_qs: true/false}
route('PUT', 'staff/slots/clinics/([0-9A-Za-z]{1,10})/app-qs', function ($m) {
    $u = hosxpWriter();
    App::json(HosxpSlots::setClinicAppQs($m[0], !empty(App::body()['app_qs']), 'staff:' . $u['username']));
});

// ปิด/เปิดรับจากตู้รายช่วงเวลา (HOSxP ไม่มีช่องปิดรับ จดที่ checkup_slot_closed)
route('PUT', 'staff/slots/(\d{4}-\d{2}-\d{2})/(\d{2}:\d{2}-\d{2}:\d{2})', function ($m) {
    $u = staff();
    Slots::setClosed($m[0], $m[1], !empty(App::body()['closed']), 'staff:' . $u['username']);
    App::json(true);
});

route('POST', 'staff/slots/(\d{4}-\d{2}-\d{2})/close', function ($m) {
    $u = staff();
    App::json(Slots::closeDay($m[0], !empty(App::body()['closed']), 'staff:' . $u['username']));
});

route('GET', 'staff/bookings', function () {
    staff();
    App::json(Booking::forDate(dateParam('date')));
});

route('POST', 'staff/bookings/(\d+)/cancel', function ($m) {
    staff();
    if (!Booking::cancel((int)$m[0])) {
        throw new ApiError('NOT_FOUND', 'นัดนี้ถูกยกเลิกไปแล้วหรือไม่พบ', 404);
    }
    App::json(true);
});

// ---------- ตรวจเคลม ----------
function claimsQuery(): array
{
    $from = dateParam('from');
    $to = dateParam('to');
    if ($to < $from || (strtotime($to) - strtotime($from)) / 86400 > 400) {
        throw new ApiError('BAD_REQUEST', 'ช่วงวันที่ต้องไม่เกิน 13 เดือน', 400);
    }
    $rows = Claims::check($from, $to);
    if (!empty($_GET['onlyFail'])) {
        $rows = array_values(array_filter($rows, function ($r) { return !$r['pass']; }));
    }
    return $rows;
}

route('GET', 'staff/claims', function () {
    staff();
    App::json(claimsQuery());
});

route('GET', 'staff/claims\.csv', function () {
    staff();
    $rows = claimsQuery();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="claim-check-' . $_GET['from'] . '-' . $_GET['to'] . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM ให้ Excel อ่านภาษาไทยได้
    $yn = function ($b) { return $b ? 'ผ่าน' : 'ไม่ผ่าน'; };
    fputcsv($out, ['วันรับบริการ', 'VN', 'HN', 'ชื่อ', 'รายการ', 'Package', 'รหัสเคลม', 'สิทธิ์', 'อายุ (ปี)',
        'ตรวจ: อายุ', 'ตรวจ: เพศ', 'ตรวจ: สิทธิ์', 'ตรวจ: รอบความถี่', 'ตรวจ: รหัสเคลม', 'ตรวจ: ผล lab', 'ตรวจครั้งก่อน', 'เหตุผลรอบ', 'สรุป']);
    foreach ($rows as $r) {
        fputcsv($out, [$r['service_date'], $r['vn'], $r['hn'], $r['patient_name'], $r['item_name'], $r['package_name'], $r['claim_code'],
            $r['right_group'], $r['age'], $yn($r['ok_age']), $yn($r['ok_sex']), $yn($r['ok_right']), $yn($r['ok_interval']),
            $yn($r['ok_claim_code']), $yn($r['ok_result']), $r['last_claimed'], $r['reason_text'], $r['pass'] ? 'ส่งเคลมได้' : 'ต้องแก้ไข']);
    }
    fclose($out);
});

// ---------- การเชื่อมต่อ (BMS Session / ฐาน HOSxP ตรง) ----------
route('GET', 'staff/connection', function () {
    staff();
    $s = &staffSession();
    $kiosk = !Features::settingsOnly(); // การ์ดของตู้ขึ้นเฉพาะเมื่อเปิด API ตู้
    App::json(['source' => Hosxp::source(), 'bms' => Auth::bmsPublic($s), 'direct' => HosxpDirect::info(), 'direct_form' => DirectSettings::form(), 'db_form' => DbSettings::form(),
               'rest_api' => $kiosk ? RestApi::clientsPublic() : [], 'nhso_check' => $kiosk ? NhsoCheck::status() : null, 'kiosk_api' => $kiosk ? ApiInfo::info() : null]);
});

// ตั้งค่าฐาน HOSxP ตรงจากหน้าจอ (เก็บ api/keys/hosxp_direct.json ทับ config.php · write_test_databases แก้ไม่ได้)
route('POST', 'staff/direct/config/test', function () {
    staff();
    App::json(DirectSettings::probe(App::body()));
});

route('POST', 'staff/direct/config', function () {
    $u = staff();
    $b = App::body();
    Auth::confirmPassword($u, (string)($b['staff_password'] ?? ''));
    App::json(['direct' => DirectSettings::save($b, $u['username']), 'direct_form' => DirectSettings::form()]);
});

route('POST', 'staff/direct/config/reset', function () {
    $u = staff();
    Auth::confirmPassword($u, (string)(App::body()['staff_password'] ?? ''));
    App::json(['cleared' => DirectSettings::clear($u['username'])]);
});

// ตั้งค่าฐานของระบบตู้ (ตาราง checkup_) จากหน้าจอ เก็บ api/keys/checkup_db.json ทับ config.php
// เปลี่ยนแล้วออกจากระบบ: บัญชีเจ้าหน้าที่อยู่ในฐานนี้ ต้องล็อกอินใหม่กับฐานใหม่
route('POST', 'staff/db/config/test', function () {
    staff();
    App::json(DbSettings::probe(App::body()));
});

route('POST', 'staff/db/config', function () {
    $u = staff();
    $b = App::body();
    Auth::confirmPassword($u, App::str($b, 'staff_password'));
    $state = DbSettings::change($b, $u['username']);
    $s = &staffSession();
    unset($s['staff'], $s['bms']);
    App::json(['state' => $state, 'db' => DbSettings::form()['name']]);
});

route('POST', 'staff/db/config/reset', function () {
    $u = staff();
    $b = App::body();
    Auth::confirmPassword($u, App::str($b, 'staff_password'));
    $state = DbSettings::clear($u['username'], !empty($b['allow_empty']));
    if ($state !== null) {
        $s = &staffSession();
        unset($s['staff'], $s['bms']);
    }
    App::json(['state' => $state, 'db' => DbSettings::form()['name']]);
});

// audit log ของ REST API v1 (เครื่องตู้ภายนอกเปิดดู/จองให้ HN ใด) ?date=YYYY-MM-DD&hn=
route('GET', 'staff/api-log', function () {
    staff();
    $hn = trim((string)($_GET['hn'] ?? ''));
    if ($hn !== '' && !preg_match('/^[0-9A-Za-z]{1,20}$/', $hn)) {
        throw new ApiError('BAD_REQUEST', 'HN ไม่ถูกต้อง', 400);
    }
    App::json(RestApi::logList(dateParam('date'), $hn));
});

// เครื่องที่มี key (ชื่อ + IP ที่ล็อกไว้ ไม่มี hash) สำหรับแท็บ Log REST API
route('GET', 'staff/api-log/clients', function () {
    staff();
    App::json(RestApi::clientsPublic());
});

route('GET', 'staff/api-log/(\d+)', function ($m) {
    staff();
    App::json(RestApi::logGet((int)$m[0]));
});

route('POST', 'staff/connection/test-read', function () {
    staff(true);
    App::json(Hosxp::ping());
});

// ตรวจโครงสร้างตาราง: checkup_ (ฐานของระบบ) และตาราง HOSxP ที่ระบบอ่าน (อ่านอย่างเดียว)
route('GET', 'staff/schema', function () {
    staff();
    App::json(Schema::check());
});

// เมนูตั้งค่า: ตารางพื้นฐาน + ข้อมูลตัวเลือกการจับคู่ (BaseTables ไม่แตะตาราง HOSxP แถวเดิมไม่ทับ)
route('GET', 'staff/base-tables', function () {
    staff();
    App::json(BaseTables::status());
});

// ฐาน HOSxP ที่ใช้อยู่ แยกเส้นจาก base-tables: HOSxP ช้าหรือต่อไม่ได้ หน้าตั้งค่ายังสร้างตารางได้
route('GET', 'staff/base-tables/hosxp', function () {
    staff();
    $s = &staffSession();
    App::json(HosxpDirect::overview($s['bms'] ?? null));
});

route('POST', 'staff/base-tables', function () {
    $u = staff();
    try {
        $r = BaseTables::create();
    } catch (PDOException $e) {
        error_log('[checkup] base tables: ' . $e->getMessage());
        throw new ApiError('SCHEMA_UPGRADE', 'สร้างตารางไม่สำเร็จ ผู้ใช้ฐานอาจไม่มีสิทธิ์สร้างหรือแก้ตาราง: ' . $e->getMessage(), 500);
    }
    error_log('[checkup] base tables by ' . ($u['username'] ?? '?') . ': ' . implode(',', $r['created_tables']) . ' rows ' . array_sum(array_column($r['added_rows'], 'rows')));
    App::json($r);
});

// สร้างตาราง checkup_ ที่ยังไม่มี / เพิ่มคอลัมน์ที่ขาด (ไม่แตะตาราง HOSxP)
route('POST', 'staff/schema/upgrade', function () {
    $u = staff();
    try {
        $r = Schema::upgrade();
    } catch (PDOException $e) {
        throw new ApiError('SCHEMA_UPGRADE', 'อัปเดตโครงสร้างไม่สำเร็จ (ผู้ใช้ฐานอาจไม่มีสิทธิ์สร้าง/แก้ตาราง): ' . $e->getMessage(), 500);
    }
    error_log('[checkup] schema upgrade by ' . ($u['username'] ?? '?') . ': tables ' . implode(',', $r['created_tables']) . ' columns ' . implode(',', $r['added_columns']));
    App::json($r);
});

// ใบนัดที่ตู้ส่งเข้า HOSxP (oapp + ckup_pre_*) ผ่าน REST POST v1/bookings/{id}/hosxp · ลบคืนด้วยเลขที่จดไว้เท่านั้น
route('GET', 'staff/direct/visit-writes', function () {
    staff();
    App::json(HosxpDirect::visitWriteLog());
});

route('POST', 'staff/direct/visit-writes/(\d+)/delete', function ($m) {
    $u = staff();
    App::json(HosxpDirect::deleteVisitWrite((int)$m[0], $u['username']));
});

// ---------- นัดตรวจสุขภาพ (ckup_pre_* ของ HOSxP) · spec 2026-12-18-checkup-pre-visit-booking-screen-design ----------
/** ชื่อฐานที่ PHP อ่านรายการนัดมา (BMS Session ฝั่งเซิร์ฟเวอร์ไม่รู้ชื่อฐาน = null) */
function preVisitReadDb(string $src): ?string
{
    if ($src === 'direct') {
        return HosxpDirect::currentDatabase();
    }
    return $src === 'db' ? (string)App::config()['db']['name'] : null;
}

/** ช่วงวันที่ของแท็บนัดตรวจสุขภาพ: from/to (หรือ date วันเดียว) ไม่เกิน 92 วัน กันอ่านทั้งปีจาก HOSxP */
function preVisitRange(): array
{
    $from = dateParam(isset($_GET['from']) ? 'from' : 'date');
    $to = isset($_GET['to']) ? dateParam('to') : $from;
    if ($to < $from) {
        throw new ApiError('BAD_REQUEST', 'วันที่สิ้นสุดต้องไม่ก่อนวันที่เริ่ม', 400);
    }
    if ((new DateTime($from))->diff(new DateTime($to))->days > 92) {
        throw new ApiError('BAD_REQUEST', 'เลือกช่วงวันที่ได้ไม่เกิน 3 เดือน', 400);
    }
    return [$from, $to];
}

/** กรองตามวันไหน: appt = วันนัด (ตั้งต้น) · reg = วันที่ลงทะเบียน (ckup_pre_visit_add_date) */
function preVisitBy(?string $v): string
{
    $v = trim((string)$v);
    if ($v === '' || $v === 'appt') {
        return 'appt';
    }
    if ($v === 'reg') {
        return 'reg';
    }
    throw new ApiError('BAD_REQUEST', 'by ต้องเป็น appt (วันนัด) หรือ reg (วันที่ลงทะเบียน)', 400);
}

// หน้าแรก: Dashboard การจองนัดตรวจสุขภาพผ่านตู้ (range = month|3m|6m|1y, by = booked|appt) อ่านตาราง checkup_ อย่างเดียว
route('GET', 'staff/dashboard', function () {
    staff();
    App::json(Dashboard::kiosk((string)($_GET['range'] ?? 'month'), (string)($_GET['by'] ?? 'booked')));
});

route('GET', 'staff/pre-visits', function () {
    staff();
    [$from, $to] = preVisitRange();
    $by = preVisitBy($_GET['by'] ?? null);
    $src = packageSource($_GET['src'] ?? null);
    $db = preVisitReadDb($src);
    $rows = Hosxp::preVisits($from, $to, $by);
    App::json(['source' => $src, 'database' => $db, 'from' => $from, 'to' => $to, 'by' => $by, 'rows' => $rows]
        + PreVisit::kioskInfo($from, $to, $db, $by, array_column($rows, 'pre_visit_id')));
});

// โหมด BMS Session: เบราว์เซอร์อ่านนัดเอง แล้วขอเฉพาะข้อมูลฝั่งระบบตู้ (ส่งชื่อฐานที่อ่านได้มาเทียบ)
route('GET', 'staff/pre-visits/kiosk', function () {
    staff();
    $db = trim((string)($_GET['db'] ?? ''));
    [$from, $to] = preVisitRange();
    $by = preVisitBy($_GET['by'] ?? null);
    // กรองตามวันที่ลงทะเบียน: เบราว์เซอร์ส่งเลขนัดที่อ่านได้มา (ids=1,2,3)
    $ids = $by === 'reg' ? explode(',', (string)($_GET['ids'] ?? '')) : null;
    App::json(PreVisit::kioskInfo($from, $to, $db !== '' ? $db : null, $by, $ids));
});

route('GET', 'staff/pre-visits/(\d+)', function ($m) {
    staff();
    packageSource($_GET['src'] ?? null);
    $d = Hosxp::preVisitDetail((int)$m[0]);
    if (!$d) {
        throw new ApiError('NOT_FOUND', 'ไม่พบนัดนี้ใน HOSxP', 404);
    }
    App::json($d);
});

// จอง / ส่ง / ยกเลิก: เขียนฐาน hosxp_direct (เฉพาะ write_test_databases) อ่านผู้ป่วย/Package จากฐานเดียวกัน
route('POST', 'staff/pre-visits/lookup', function () {
    staff(true);
    App::json(PreVisit::lookup(App::body()));
});

route('POST', 'staff/pre-visits/book', function () {
    $u = staff();
    App::json(PreVisit::book(App::body(), 'staff:' . $u['username']), 201);
});

// ยืนยันนัด: เลือกหลายคน/ทีละคน · ยิงบาร์โค้ด HN · ยกเลิกการยืนยัน (ช่องยืนยันของ oapp เฉพาะ write_test_databases)
route('POST', 'staff/pre-visits/confirm', function () {
    $u = staff();
    $in = App::body();
    App::json(PreVisit::confirm(is_array($in['ids'] ?? null) ? $in['ids'] : [], 'staff:' . $u['username'], ($in['open_visit'] ?? false) === true));
});

route('POST', 'staff/pre-visits/confirm-scan', function () {
    $u = staff();
    $in = App::body();
    $_GET['from'] = App::str($in, 'from');
    $_GET['to'] = App::str($in, 'to', $_GET['from']);
    [$from, $to] = preVisitRange();
    App::json(PreVisit::confirmScan(App::str($in, 'hn'), $from, $to, 'staff:' . $u['username'], preVisitBy($in['by'] ?? null), ($in['open_visit'] ?? false) === true));
});

route('POST', 'staff/pre-visits/confirm/undo', function () {
    $u = staff();
    $in = App::body();
    App::json(PreVisit::undoConfirm(is_array($in['log_ids'] ?? null) ? $in['log_ids'] : [], 'staff:' . $u['username']));
});

// เปิด visit อัตโนมัติ: ปุ่ม "เปิด visit ที่ถึงเวลาแล้วตอนนี้" (รอบเดียวกับงานตั้งเวลา ใช้เวลาจริงของเครื่อง) / "ยกเลิก visit นี้"
route('POST', 'staff/pre-visits/open-visits/run', function () {
    $u = staff();
    App::json(HosxpVisit::run(date('Y-m-d H:i:s'), false, 'staff:' . $u['username']));
});

route('POST', 'staff/pre-visits/open-visits/undo', function () {
    $u = staff();
    $in = App::body();
    $id = (int)($in['log_id'] ?? 0);
    if ($id <= 0) {
        throw new ApiError('BAD_REQUEST', 'ต้องระบุ log_id', 400);
    }
    App::json(HosxpVisit::undo($id, 'staff:' . $u['username']));
});

route('POST', 'staff/pre-visits/bookings/(\d+)/send', function ($m) {
    $u = staff();
    App::json(PreVisit::send((int)$m[0], 'staff:' . $u['username']));
});

route('POST', 'staff/pre-visits/bookings/(\d+)/cancel', function ($m) {
    $u = staff();
    App::json(PreVisit::cancel((int)$m[0], 'staff:' . $u['username']));
});
