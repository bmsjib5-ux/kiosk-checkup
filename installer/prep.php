<?php
// เตรียมไฟล์สำหรับชุดติดตั้ง (build-setup.bat เรียก): build\app = โค้ดที่ต้องใช้บนเครื่องปลายทาง, build\php = PHP พกพาแบบตัดเหลือเท่าที่ใช้
// ใช้ PHP ตัวที่รันสคริปต์นี้ (XAMPP บนเครื่อง build) เป็นต้นแบบ · ไม่ใส่ api\config.php / api\keys\* / tests / ไฟล์ทีเซอร์ ลงชุดติดตั้ง
// เขียน installer\version.iss (เวอร์ชัน = วันที่ build) และใส่ BOM ให้ .iss / README (Inno Setup อ่านไทยถูกเมื่อมี BOM)

$root = dirname(__DIR__);
$build = $root . DIRECTORY_SEPARATOR . 'build';
$fail = function (string $m) { fwrite(STDERR, "ERROR: $m\n"); exit(1); };

function rrmdir(string $d): void
{
    if (!is_dir($d)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($d);
}
function copyFile(string $from, string $to): void
{
    if (!is_dir(dirname($to))) {
        mkdir(dirname($to), 0777, true);
    }
    if (!copy($from, $to)) {
        fwrite(STDERR, "ERROR: copy failed $from\n");
        exit(1);
    }
}
function copyTree(string $from, string $to, callable $skip): int
{
    $n = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($from) + 1));
        if ($skip($rel) || $f->isDir()) {
            continue;
        }
        copyFile($f->getPathname(), $to . DIRECTORY_SEPARATOR . $rel);
        $n++;
    }
    return $n;
}
function withBom(string $path): void
{
    $s = file_get_contents($path);
    if (strncmp($s, "\xEF\xBB\xBF", 3) !== 0) {
        file_put_contents($path, "\xEF\xBB\xBF" . $s);
    }
}

rrmdir($build);
$app = $build . DIRECTORY_SEPARATOR . 'app';
$php = $build . DIRECTORY_SEPARATOR . 'php';

// ---------- 1) โค้ดระบบ ----------
$none = function () { return false; };
$n = 0;
// api: ไม่เอาค่าตั้งของเครื่องนี้ key ของตู้ และ log
$n += copyTree("$root/api", "$app/api", function ($rel) {
    return $rel === 'config.php' || strpos($rel, 'keys/') === 0 || strpos($rel, 'logs/') === 0;
});
foreach (['staff', 'kiosk', 'database'] as $d) {
    $n += copyTree("$root/$d", "$app/$d", $none);
}
foreach (['router.php', 'index.html', 'start.bat', 'app.ico'] as $f) {
    copyFile("$root/$f", "$app/$f");
    $n++;
}
// tools: เฉพาะที่ใช้บนเครื่องจริง (setup_db.php ลบ/สร้างฐานทดสอบ ไม่ใส่)
foreach (['init_db.php', 'allow_ips.php', 'open_visits.php', 'open_visits_task.ps1', 'new_api_key.php', 'pg_sql.php', 'hosxp_pre_visit_oapp.php'] as $f) {
    copyFile("$root/tools/$f", "$app/tools/$f");
    $n++;
}
foreach (['rest-api.html', 'rest-api.md'] as $f) {
    if (is_file("$root/docs/$f")) {
        copyFile("$root/docs/$f", "$app/docs/$f");
        $n++;
    }
}
if (!is_file("$app/api/config.example.php")) {
    $fail('api/config.example.php missing');
}
echo "  app: $n files\n";

// ---------- 1.1) Kiosk-CheckUP.exe (เปิดเป็นหน้าต่างโปรแกรม) คอมไพล์ด้วย csc ของ .NET Framework 4 ที่มีใน Windows ----------
$csc = getenv('WINDIR') . '\\Microsoft.NET\\Framework64\\v4.0.30319\\csc.exe';
if (!is_file($csc)) {
    $fail("$csc not found (.NET Framework 4)");
}
$exe = "$app\\Kiosk-CheckUP.exe";
exec('"' . $csc . '" -nologo -target:winexe -platform:anycpu -optimize+ -codepage:65001 -r:System.Windows.Forms.dll'
    . ' "-win32icon:' . $root . '\\app.ico" "-out:' . $exe . '" "' . __DIR__ . '\\KioskApp.cs" 2>&1', $cscOut, $cscCode);
if ($cscCode !== 0 || !is_file($exe)) {
    $fail("compile KioskApp.cs failed\n" . implode("\n", $cscOut));
}
echo "  Kiosk-CheckUP.exe: " . filesize($exe) . " bytes\n";

// ---------- 2) PHP พกพา ----------
$src = dirname(PHP_BINARY);
$need = ['php.exe', 'php8ts.dll',
    // curl / openssl / pdo_pgsql ต้องใช้ DLL เหล่านี้ (อยู่ข้าง php.exe ของ XAMPP)
    'libcrypto-3-x64.dll', 'libssl-3-x64.dll', 'libssh2.dll', 'nghttp2.dll', 'libpq.dll', 'libsasl.dll', 'libsodium.dll'];
foreach ($need as $f) {
    if (!is_file("$src/$f")) {
        $fail("$src\\$f not found (build with XAMPP PHP 8.2 x64)");
    }
    copyFile("$src/$f", "$php/$f");
}
$ext = ['curl', 'mbstring', 'openssl', 'pdo_mysql', 'pdo_pgsql'];
foreach ($ext as $e) {
    $f = "$src/ext/php_$e.dll";
    if (!is_file($f)) {
        $fail("$f not found");
    }
    copyFile($f, "$php/ext/php_$e.dll");
}
// Visual C++ runtime แบบวางข้างโปรแกรม (เครื่องปลายทางอาจไม่มี VC++ Redistributable)
$sys = (getenv('SystemRoot') ?: 'C:\\Windows') . '\\System32';
foreach (['vcruntime140.dll', 'vcruntime140_1.dll', 'msvcp140.dll'] as $f) {
    if (!is_file("$sys\\$f")) {
        $fail("$sys\\$f not found (install the Visual C++ 2015-2022 x64 runtime on the build PC)");
    }
    copyFile("$sys\\$f", "$php/$f");
}
$ca = ini_get('curl.cainfo') ?: ini_get('openssl.cafile');
if (!$ca || !is_file($ca)) {
    $fail('CA bundle not found (curl.cainfo in the build PC php.ini)');
}
copyFile($ca, "$php/cacert.pem");
// php.ini ตั้งต้น · ช่องที่เป็น path (extension_dir, cacert, error_log) ตัวติดตั้งเขียนเพิ่มด้วยที่อยู่จริงของเครื่องปลายทาง
$ini = "[PHP]\r\n; Kiosk-CheckUP portable PHP. Paths below are written by the installer.\r\n"
    . "memory_limit = 256M\r\nmax_execution_time = 120\r\npost_max_size = 16M\r\nupload_max_filesize = 16M\r\n"
    . "display_errors = Off\r\nlog_errors = On\r\ndefault_charset = \"UTF-8\"\r\n"
    . implode('', array_map(function ($e) { return "extension=$e\r\n"; }, $ext))
    . "\r\n[Date]\r\ndate.timezone = Asia/Bangkok\r\n\r\n[curl]\r\n\r\n[openssl]\r\n";
file_put_contents("$php/php.ini", $ini);
echo "  php: " . PHP_VERSION . ' (' . (PHP_ZTS ? 'TS' : 'NTS') . ') + ' . implode(', ', $ext) . "\n";

// ---------- 3) เวอร์ชัน + BOM ----------
file_put_contents(__DIR__ . '/version.iss', "#define AppVer \"" . date('Y.m.d') . "\"\r\n");
withBom(__DIR__ . '/KioskCheckUP.iss');
withBom(__DIR__ . '/README-TH.txt');
echo "  version " . date('Y.m.d') . "\n";
