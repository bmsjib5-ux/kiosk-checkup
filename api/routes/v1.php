<?php
// REST API v1 สำหรับโปรแกรมตู้ภายนอก: เอกสาร docs/rest-api.md และ GET /api/v1/openapi.json
// ทุก path ยกเว้น openapi.json ต้องส่ง header X-API-Key · ตรวจ key และ audit log อยู่ใน RestApi::handle

/** ส่ง header CORS (เฉพาะ origin ที่อนุญาต) */
function v1Cors(): void
{
    foreach (RestApi::corsHeaders(RestApi::settings(), (string)($_SERVER['HTTP_ORIGIN'] ?? '')) as $k => $v) {
        header("$k: $v");
    }
}

/** ตรวจ key แล้วตอบ JSON · $audit = true บันทึกลง checkup_api_log (คำขอที่แตะข้อมูลผู้ป่วย) */
function v1(bool $audit, int $status, callable $fn): void
{
    v1Cors();
    if (RestApi::settings()['hosxp_read'] === 'direct' || Hosxp::kioskDirect()) {
        Hosxp::useDirect();
    }
    $req = [
        'method' => $_SERVER['REQUEST_METHOD'],
        'path' => (string)$GLOBALS['path'],
        'ip' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        'key' => trim((string)($_SERVER['HTTP_X_API_KEY'] ?? '')),
        'body' => (string)file_get_contents('php://input'),
    ];
    App::json(RestApi::handle($req, $audit, $status, $fn), $status);
}

// preflight ของเบราว์เซอร์ (ไม่ต้องมี key)
route('OPTIONS', 'v1/.*', function () {
    v1Cors();
    http_response_code(204);
});

route('GET', 'v1/openapi\.json', function () {
    v1Cors();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache');
    readfile(__DIR__ . '/../openapi-v1.json');
});

route('GET', 'v1/health', function () {
    v1(false, 200, function ($client) { return RestApi::health($client); });
});

route('GET', 'v1/config', function () {
    v1(false, 200, function () { return RestApi::config(); });
});

// เลขบัตรส่งใน body เสมอ (ห้ามใส่ใน URL)
route('POST', 'v1/patients/lookup', function () {
    v1(true, 200, function () { return RestApi::lookup(App::body()); });
});

route('GET', 'v1/slots', function () {
    v1(false, 200, function () { return RestApi::slots((string)($_GET['month'] ?? '')); });
});

// รหัสบริการ สปสช. ตามกลุ่มสิทธิ์: GET ?class_id=SSS หรือ POST {"class_id": "SSS"} (หลายกลุ่ม "SSS,AC" หรือ ["SSS","AC"])
route('GET', 'v1/nhso/classes', function () {
    v1(false, 200, function () { return RestApi::nhsoClasses(); });
});

route('GET', 'v1/nhso/services', function () {
    v1(false, 200, function () { return RestApi::nhsoServices((string)($_GET['class_id'] ?? '')); });
});

route('POST', 'v1/nhso/services', function () {
    v1(false, 200, function () { return RestApi::nhsoServices(App::body()['class_id'] ?? ''); });
});

// Package ของ HOSxP + รายการที่อยู่ในกลุ่มสิทธิ์: GET ?class_id=AC หรือ POST {"class_id": "AC"}
route('GET', 'v1/nhso/packages', function () {
    v1(false, 200, function () { return RestApi::nhsoPackages((string)($_GET['class_id'] ?? '')); });
});

route('POST', 'v1/nhso/packages', function () {
    v1(false, 200, function () { return RestApi::nhsoPackages(App::body()['class_id'] ?? ''); });
});

route('POST', 'v1/bookings', function () {
    v1(true, 201, function () { return RestApi::book(App::body()); });
});

route('POST', 'v1/bookings/(\d+)/hosxp', function ($m) {
    v1(true, 201, function ($client) use ($m) { return RestApi::sendToHosxp((int)$m[0], App::body(), $client); });
});

// ตู้ภายนอกส่งนัดพร้อมรายการ (ckup_prog_detail_id) เอง ไม่ผ่านใบนัดของระบบตู้ (v1.7.0)
route('POST', 'v1/appointments', function () {
    v1(true, 201, function ($client) { return RestApi::appointment(App::body(), $client); });
});

// ยืนยันนัด (+ เปิด visit ทันทีสำหรับนัดวันนี้) v1.8.0
route('POST', 'v1/appointments/confirm', function () {
    v1(true, 200, function ($client) { return RestApi::confirmAppointment(App::body(), $client); });
});

route('DELETE', 'v1/appointments/(\d+)', function ($m) {
    v1(true, 200, function ($client) use ($m) { return RestApi::cancelAppointment((int)$m[0], App::body(), $client); });
});
