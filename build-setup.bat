@echo off
rem ===========================================================
rem  Build the ONE-FILE installer: dist\Kiosk-CheckUP-Setup-<yyyy.mm.dd>.exe
rem    1) installer\prep.php: copy the app to build\app and a trimmed
rem       portable PHP (curl mbstring openssl pdo_mysql pdo_pgsql) to build\php
rem    2) pack it with Inno Setup 6 (installer\KioskCheckUP.iss)
rem  Copy that single setup file to the other PC and double-click it
rem  (per-user install, no admin rights, no XAMPP needed there).
rem  Needs on THIS PC only: XAMPP PHP 8.2 x64 and Inno Setup 6.
rem
rem  Never packed: api\config.php, api\keys\*, tests, teaser files.
rem
rem  build-setup.bat nopause   = do not wait for a key / open Explorer
rem  ASCII only on purpose - Thai text breaks cmd.exe parsing.
rem ===========================================================
setlocal EnableExtensions
title Kiosk-CheckUP - build setup
pushd "%~dp0"
set "NOPAUSE="
if /i "%~1"=="nopause" set "NOPAUSE=1"

set "PHP=C:\xampp\php\php.exe"
if not exist "%PHP%" (
  set "PHP=php"
  where php >nul 2>nul
  if errorlevel 1 goto nophp
)

set "ISCC=%ProgramFiles(x86)%\Inno Setup 6\ISCC.exe"
if not exist "%ISCC%" set "ISCC=%ProgramFiles%\Inno Setup 6\ISCC.exe"
if not exist "%ISCC%" goto noiscc

echo [1/2] Preparing installer files...
"%PHP%" "installer\prep.php"
if errorlevel 1 goto failed

echo.
echo [2/2] Packing the installer with Inno Setup...
"%ISCC%" /Q "installer\KioskCheckUP.iss"
if errorlevel 1 goto failed

echo.
echo ============================================================
echo   DONE. One file to copy to the other PC:
dir /b "dist\Kiosk-CheckUP-Setup-*.exe"
echo   (folder: %~dp0dist)
echo ============================================================
if not defined NOPAUSE start "" explorer "%~dp0dist"
goto end

:nophp
echo ERROR: PHP was not found (C:\xampp\php\php.exe or php on PATH).
set "ERR=1"
goto end

:noiscc
echo ERROR: Inno Setup 6 not found.
echo Install it from https://jrsoftware.org/isdl.php then run this again.
set "ERR=1"
goto end

:failed
echo.
echo BUILD FAILED - read the messages above.
set "ERR=1"

:end
popd
if not defined NOPAUSE pause
if defined ERR exit /b 1
exit /b 0
