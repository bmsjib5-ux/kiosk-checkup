; ============================================================
;  Kiosk-CheckUP API - ชุดติดตั้งไฟล์เดียว (Inno Setup 6)
;
;  สร้างด้วย build-setup.bat (installer\prep.php เตรียม build\app + build\php แล้ว ISCC ไฟล์นี้)
;  ได้:  dist\Kiosk-CheckUP-Setup-<เวอร์ชัน>.exe
;
;  ติดตั้งแบบผู้ใช้คนเดียว ไม่ต้องใช้สิทธิ์แอดมิน -> %LOCALAPPDATA%\Programs\Kiosk-CheckUP
;    - PHP พกพาในโฟลเดอร์ php\ (ไม่ต้องมี XAMPP) · API + หน้าเจ้าหน้าที่ + หน้าตู้ พอร์ต 8082 ทุกการ์ดเครือข่าย
;    - ฐาน checkup_ อยู่ที่ MySQL/PostgreSQL ที่มีอยู่แล้ว (กรอกใน api\config.php) ชุดนี้ไม่ลงฐานข้อมูล
;    - เปิดเองตอนผู้ใช้ล็อกอิน (ทางลัดใน Startup) ติ๊กออกได้ตอนติดตั้ง
;    - ลงครั้งแรก: หน้า "IP ที่ใช้ API ตู้ได้" (ตั้งต้น = เครื่องนี้ + วง LAN /24) -> tools\allow_ips.php เขียน kiosk_allow_ips
;      ลงเงียบ: /ALLOWIPS="127.0.0.1, ::1, 10.91.114.0/24" (ใส่แล้วใช้ทั้งลงใหม่และลงทับ)
;    - งานเลือก "เปิด Firewall" = netsh เพิ่มกฎขาเข้าพอร์ตนี้ เฉพาะ IP ที่อนุญาต (ขอสิทธิ์แอดมินผ่าน UAC)
;  ไม่มีในชุดติดตั้ง และไม่ถูกลบตอนถอน/ลงทับ: api\config.php, api\keys\*, logs\
;
;  ไฟล์นี้ต้องเป็น UTF-8 แบบมี BOM (installer\prep.php ใส่ให้ตอน build) ไม่งั้นภาษาไทยเพี้ยน
; ============================================================

#define AppName "Kiosk-CheckUP"
#include "version.iss"
#define Port "8082"

[Setup]
; AppId ห้ามเปลี่ยน — ใช้จำว่าเป็นโปรแกรมเดิมตอนลงทับ/ถอนการติดตั้ง
AppId={{6E2C4B1A-3F7D-4C2E-9A61-58D0B7C4E913}
AppName={#AppName}
AppVersion={#AppVer}
AppVerName={#AppName} API {#AppVer}
AppPublisher=BMS
AppComments=API ตรวจสุขภาพตามสิทธิ์ + หน้าเจ้าหน้าที่ + หน้าตู้ (เชื่อม HOSxP)
DefaultDirName={autopf}\{#AppName}
DisableProgramGroupPage=yes
PrivilegesRequired=lowest
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
OutputDir=..\dist
OutputBaseFilename=Kiosk-CheckUP-Setup-{#AppVer}
UninstallDisplayName={#AppName} API
Compression=lzma2/max
SolidCompression=yes
WizardStyle=modern
; ไอคอนสร้างจาก installer\make_icon.py
SetupIconFile=..\app.ico
WizardSmallImageFile=wizard-55.bmp,wizard-83.bmp,wizard-110.bmp,wizard-138.bmp
UninstallDisplayIcon={app}\app.ico
; ลงทับตอนเซิร์ฟเวอร์เปิดอยู่: ตัวติดตั้งถามให้ปิด php.exe ของโฟลเดอร์นี้ก่อน
CloseApplications=yes
RestartApplications=no

[Languages]
Name: "en"; MessagesFile: "compiler:Default.isl"

[CustomMessages]
en.TaskAutostart=เปิด API เองตอนเปิดเครื่อง/ล็อกอิน (แนะนำ)
en.TaskDesktop=สร้างไอคอน Kiosk-CheckUP บนหน้าจอ (Desktop)
en.TaskFirewall=เปิด Firewall พอร์ต {#Port} ให้เครื่องตู้ใน IP ที่อนุญาต (ต้องกดยืนยันสิทธิ์แอดมิน)
en.IpTitle=IP ที่ใช้ API ตู้ได้
en.IpDesc=เครื่องตู้ที่เรียก API ตู้ (/api/kiosk) ได้
en.IpHelp=คั่นแต่ละรายการด้วยจุลภาค ใส่ IP เดี่ยวหรือช่วงแบบ CIDR ได้ เช่น 10.91.114.0/24 (ทั้งวง) หรือ 10.91.114.50 (เครื่องเดียว)%n127.0.0.1 และ ::1 = เครื่องนี้ ควรคงไว้%n%nREST API ของโปรแกรมตู้ภายนอก (/api/v1) ใช้ API key แทน ไม่ขึ้นกับรายการนี้%nแก้ภายหลัง: php\php.exe tools\allow_ips.php "..."
en.IpLabel=IP / ช่วง IP ที่อนุญาต:
en.IpFail=บันทึก IP ที่อนุญาตไม่สำเร็จ (รหัส %1) ให้แก้ kiosk_allow_ips ใน api\config.php เอง
en.FwFail=ยังไม่ได้เปิด Firewall (ไม่ได้ยืนยันสิทธิ์แอดมิน) ดูคำสั่งใน README-TH.txt
en.EditConfig=แก้ค่าตั้ง api\config.php ตอนนี้ (ฐานข้อมูล checkup_ และ HOSxP)
en.RunApp=เปิด Kiosk-CheckUP เดี๋ยวนี้
en.RunReadme=อ่านวิธีติดตั้ง (README-TH.txt)
en.StartName=Kiosk-CheckUP
en.StopName=หยุดเซิร์ฟเวอร์ Kiosk-CheckUP
en.ConfigName=แก้ค่าตั้ง Kiosk-CheckUP
en.ReadmeName=วิธีติดตั้ง Kiosk-CheckUP

[Tasks]
Name: "autostart"; Description: "{cm:TaskAutostart}"
Name: "desktopicon"; Description: "{cm:TaskDesktop}"
Name: "firewall"; Description: "{cm:TaskFirewall}"

[Dirs]
Name: "{app}\logs"
Name: "{app}\api\logs"
Name: "{app}\api\keys"

[Files]
Source: "..\build\app\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs
Source: "..\build\php\*"; DestDir: "{app}\php"; Flags: ignoreversion recursesubdirs createallsubdirs
Source: "README-TH.txt"; DestDir: "{app}"; Flags: ignoreversion
; ค่าตั้งของเครื่องนี้: สร้างจากตัวอย่างครั้งแรกเท่านั้น ลงทับ/ถอนการติดตั้งไม่แตะ
Source: "..\build\app\api\config.example.php"; DestDir: "{app}\api"; DestName: "config.php"; Flags: onlyifdoesntexist uninsneveruninstall

[InstallDelete]
; ทางลัดชื่อเดิม (เปิด start.bat ขึ้นหน้าต่างดำ) ก่อนรุ่น 2026.12.23
Type: files; Name: "{autoprograms}\เปิด Kiosk-CheckUP API.lnk"
Type: files; Name: "{autodesktop}\เปิด Kiosk-CheckUP API.lnk"

[INI]
; ที่อยู่จริงบนเครื่องนี้ (php.ini อยู่ข้าง php.exe PHP อ่านเองทุกครั้ง รวมงานตั้งเวลาเปิด visit)
Filename: "{app}\php\php.ini"; Section: "PHP"; Key: "extension_dir"; String: """{app}\php\ext"""
Filename: "{app}\php\php.ini"; Section: "PHP"; Key: "error_log"; String: """{app}\logs\php_error.log"""
Filename: "{app}\php\php.ini"; Section: "curl"; Key: "curl.cainfo"; String: """{app}\php\cacert.pem"""
Filename: "{app}\php\php.ini"; Section: "openssl"; Key: "openssl.cafile"; String: """{app}\php\cacert.pem"""

[Icons]
Name: "{autoprograms}\{cm:StartName}"; Filename: "{app}\Kiosk-CheckUP.exe"; Parameters: "{#Port} lan"; WorkingDir: "{app}"
Name: "{autoprograms}\{cm:StopName}"; Filename: "{app}\Kiosk-CheckUP.exe"; Parameters: "{#Port} stop"; WorkingDir: "{app}"
Name: "{autoprograms}\{cm:ConfigName}"; Filename: "{sys}\notepad.exe"; Parameters: """{app}\api\config.php"""
Name: "{autoprograms}\{cm:ReadmeName}"; Filename: "{app}\README-TH.txt"
Name: "{autodesktop}\{cm:StartName}"; Filename: "{app}\Kiosk-CheckUP.exe"; Parameters: "{#Port} lan"; WorkingDir: "{app}"; Tasks: desktopicon
; เปิดเองตอนล็อกอิน: เซิร์ฟเวอร์อย่างเดียว ไม่มีหน้าต่าง
Name: "{userstartup}\Kiosk-CheckUP API"; Filename: "{app}\Kiosk-CheckUP.exe"; Parameters: "{#Port} lan nobrowser"; WorkingDir: "{app}"; Tasks: autostart

[Run]
Filename: "{sys}\notepad.exe"; Parameters: """{app}\api\config.php"""; Description: "{cm:EditConfig}"; Flags: postinstall skipifsilent
Filename: "{app}\Kiosk-CheckUP.exe"; Parameters: "{#Port} lan"; WorkingDir: "{app}"; Description: "{cm:RunApp}"; Flags: postinstall nowait skipifsilent
Filename: "{app}\README-TH.txt"; Description: "{cm:RunReadme}"; Flags: postinstall shellexec skipifsilent unchecked

[UninstallRun]
; ปิดเฉพาะ php.exe ของโฟลเดอร์นี้ (เครื่องอาจมี XAMPP php.exe ชื่อเดียวกัน)
Filename: "{sys}\WindowsPowerShell\v1.0\powershell.exe"; Parameters: "-NoProfile -ExecutionPolicy Bypass -Command ""Get-CimInstance Win32_Process -Filter \""Name='php.exe'\"" | Where-Object {{ $_.ExecutablePath -eq '{app}\php\php.exe' } | ForEach-Object {{ Stop-Process -Id $_.ProcessId -Force }"""; Flags: runhidden; RunOnceId: "StopPhp"

[Code]
var
  IpPage: TInputQueryWizardPage;
  IpDetected: Boolean;
  NewConfig: Boolean;

function ConfigPath(Dir: String): String;
begin
  Result := AddBackslash(Dir) + 'api\config.php';
end;

{ วง /24 ของการ์ดเครือข่ายที่มี gateway เช่น 10.91.114.0/24 (หาไม่ได้ = ว่าง) }
function DetectSubnet(): String;
var
  Tmp: String;
  Code: Integer;
  Lines: TArrayOfString;
begin
  Result := '';
  Tmp := ExpandConstant('{tmp}\subnet.txt');
  if Exec(ExpandConstant('{sys}\WindowsPowerShell\v1.0\powershell.exe'),
      '-NoProfile -ExecutionPolicy Bypass -Command "$a = Get-NetIPConfiguration | Where-Object { $_.IPv4DefaultGateway } | Select-Object -First 1; ' +
      'if ($a) { $p = $a.IPv4Address[0].IPAddress.Split(''.''); Set-Content -Encoding ascii -Path ''' + Tmp + ''' -Value ($p[0]+''.''+$p[1]+''.''+$p[2]+''.0/24'') }"',
      '', SW_HIDE, ewWaitUntilTerminated, Code) then
    if LoadStringsFromFile(Tmp, Lines) and (GetArrayLength(Lines) > 0) then
      Result := Trim(Lines[0]);
end;

procedure InitializeWizard;
begin
  IpPage := CreateInputQueryPage(wpSelectTasks, CustomMessage('IpTitle'), CustomMessage('IpDesc'), CustomMessage('IpHelp'));
  IpPage.Add(CustomMessage('IpLabel'), False);
  IpPage.Values[0] := '127.0.0.1, ::1';
end;

function ShouldSkipPage(PageID: Integer): Boolean;
begin
  { ลงทับ: config.php เดิมมีค่าอยู่แล้ว ไม่ถามซ้ำ }
  Result := (PageID = IpPage.ID) and FileExists(ConfigPath(WizardDirValue));
end;

procedure CurPageChanged(CurPageID: Integer);
var
  Net: String;
begin
  if (CurPageID = IpPage.ID) and not IpDetected then begin
    IpDetected := True;
    Net := DetectSubnet();
    if Net <> '' then
      IpPage.Values[0] := '127.0.0.1, ::1, ' + Net;
  end;
end;

function AllowIps(): String;
begin
  Result := Trim(ExpandConstant('{param:ALLOWIPS|}'));
  if Result = '' then
    Result := Trim(IpPage.Values[0]);
  if Result = '' then
    Result := '127.0.0.1, ::1';
end;

{ รายการสำหรับ netsh remoteip: ตัด loopback ออก ไม่เหลือ = localsubnet }
function FirewallRemoteIps(List: String): String;
var
  Item: String;
  P: Integer;
begin
  Result := '';
  StringChangeEx(List, ';', ',', True);
  StringChangeEx(List, ' ', ',', True);
  List := List + ',';
  while List <> '' do begin
    P := Pos(',', List);
    Item := Trim(Copy(List, 1, P - 1));
    Delete(List, 1, P);
    if (Item <> '') and (Item <> '127.0.0.1') and (Item <> '::1') then begin
      if Result <> '' then Result := Result + ',';
      Result := Result + Item;
    end;
  end;
  if Result = '' then Result := 'localsubnet';
end;

{ ลงทับ: เซิร์ฟเวอร์ทำงานเบื้องหลังไม่มีหน้าต่างให้ผู้ใช้ปิด ปิด php.exe ของโฟลเดอร์นี้ให้เอง (ไฟล์จะได้ไม่ถูกล็อก) }
function PrepareToInstall(var NeedsRestart: Boolean): String;
var
  Code: Integer;
  Php: String;
begin
  Result := '';
  Php := ExpandConstant('{app}\php\php.exe');
  if FileExists(Php) then begin
    StringChangeEx(Php, '''', '''''', True);
    Exec(ExpandConstant('{sys}\WindowsPowerShell\v1.0\powershell.exe'),
      '-NoProfile -ExecutionPolicy Bypass -Command "Get-Process php -ErrorAction SilentlyContinue | Where-Object { $_.Path -eq ''' + Php + ''' } | Stop-Process -Force; Start-Sleep -Milliseconds 700"',
      '', SW_HIDE, ewWaitUntilTerminated, Code);
  end;
end;

procedure CurStepChanged(CurStep: TSetupStep);
var
  Code: Integer;
  Rule: String;
begin
  if CurStep = ssInstall then
    NewConfig := not FileExists(ConfigPath(ExpandConstant('{app}')));
  if CurStep = ssPostInstall then begin
    if NewConfig or (ExpandConstant('{param:ALLOWIPS|}') <> '') then begin
      if not Exec(ExpandConstant('{app}\php\php.exe'), 'tools\allow_ips.php "' + AllowIps() + '"',
          ExpandConstant('{app}'), SW_HIDE, ewWaitUntilTerminated, Code) or (Code <> 0) then
        SuppressibleMsgBox(FmtMessage(CustomMessage('IpFail'), [IntToStr(Code)]), mbError, MB_OK, IDOK);
    end;
    if WizardIsTaskSelected('firewall') then begin
      Rule := 'name="Kiosk-CheckUP API {#Port}"';
      if not ShellExec('runas', ExpandConstant('{sys}\cmd.exe'),
          '/c netsh advfirewall firewall delete rule ' + Rule + ' >nul 2>&1 & netsh advfirewall firewall add rule ' + Rule +
          ' dir=in action=allow protocol=TCP localport={#Port} remoteip=' + FirewallRemoteIps(AllowIps()),
          '', SW_HIDE, ewWaitUntilTerminated, Code) then
        SuppressibleMsgBox(CustomMessage('FwFail'), mbInformation, MB_OK, IDOK);
    end;
  end;
end;
