@echo off
setlocal
rem Kiosk-CheckUP: start the PHP built-in server and open the staff page
rem Usage: start.bat [port] [lan]
rem   start.bat           -> http://localhost:8082/ (this PC only, listens on 127.0.0.1)
rem   start.bat 8090      -> other port
rem   start.bat 8082 lan  -> listen on all network cards (other PCs / HOSxP menu link)
rem   start.bat 8082 lan nobrowser -> same, server window minimized, no browser (Startup shortcut)
rem Keep this file ASCII only (Thai text breaks cmd.exe parsing).

cd /d "%~dp0"

set "PORT=%~1"
if "%PORT%"=="" set "PORT=8082"
rem 127.0.0.1 not "localhost": php -S localhost listens on IPv6 [::1] only and 127.0.0.1 gets no answer
set "HOST=127.0.0.1"
if /i "%~2"=="lan" set "HOST=0.0.0.0"
set "NOBROWSER="
if /i "%~3"=="nobrowser" set "NOBROWSER=1"
if "%CHECKUP_NO_BROWSER%"=="1" set "NOBROWSER=1"

rem ---- find php.exe (bundled by the installer first, then PATH, then XAMPP) ----
set "PHP=php"
set "BUNDLED="
if exist "%~dp0php\php.exe" (
  set "PHP=%~dp0php\php.exe"
  set "BUNDLED=1"
  goto phpfound
)
where php >nul 2>nul
if errorlevel 1 (
  if exist "C:\xampp\php\php.exe" (
    set "PHP=C:\xampp\php\php.exe"
  ) else (
    echo [ERROR] php.exe not found. Install XAMPP or add PHP to PATH.
    pause
    exit /b 1
  )
)

:phpfound
if not exist "api\config.php" (
  echo [ERROR] api\config.php not found.
  echo         Copy api\config.example.php to api\config.php and edit it first.
  pause
  exit /b 1
)

rem ---- MySQL / MariaDB (checkup_ tables) ----
rem installed copy: the database is usually on another server, skip the local port check
if defined BUNDLED goto skipdb
netstat -ano | findstr /r /c:":3306 .*LISTENING" >nul
if errorlevel 1 (
  echo [WARNING] Nothing is listening on port 3306.
  echo           Start MySQL in the XAMPP Control Panel, or the pages will show a database error.
  echo.
)

:skipdb
rem ---- already running? just open the page ----
netstat -ano | findstr /r /c:":%PORT% .*LISTENING" >nul
if errorlevel 1 goto startserver

rem 0.0.0.0 or [::] = listens on all network cards (other PCs can connect)
set "ALLNICS=0"
netstat -ano | findstr /r /c:" 0\.0\.0\.0:%PORT% .*LISTENING" /c:" \[::\]:%PORT% .*LISTENING" >nul
if not errorlevel 1 set "ALLNICS=1"
set "OLDPID="
for /f "tokens=5" %%p in ('netstat -ano ^| findstr /r /c:":%PORT% .*LISTENING"') do if not defined OLDPID set "OLDPID=%%p"

rem asked for lan but the running server is this-PC-only: starting again would silently do nothing
if /i "%HOST%"=="0.0.0.0" if "%ALLNICS%"=="0" goto lanblocked

echo Server is already running on port %PORT% (PID %OLDPID%).
if "%ALLNICS%"=="1" echo It listens on all network cards: other PCs can connect.
if "%ALLNICS%"=="0" echo It accepts this PC only. For other PCs close it and run: start.bat %PORT% lan
goto open

:lanblocked
echo.
echo [WARNING] Port %PORT% is already used by a server that accepts THIS PC ONLY (PID %OLDPID%).
echo           Other PCs cannot connect, and a LAN server cannot start on the same port.
echo           1. Close the "Kiosk-CheckUP server port %PORT%" window (or end PID %OLDPID% in Task Manager)
echo           2. Run again:  start.bat %PORT% lan
echo           Or use another port:  start.bat 8090 lan
echo.
pause
exit /b 1

:startserver
echo Starting server on %HOST%:%PORT% ...
set "MIN="
if defined NOBROWSER set "MIN=/min"
rem request log goes to logs\server.log, not the window: a click in the console window (QuickEdit "Select")
rem pauses console output and the single-threaded PHP server would hang on its next log line
if not exist "%~dp0logs" mkdir "%~dp0logs"
start "Kiosk-CheckUP server port %PORT% (close this window to stop)" %MIN% cmd /c ""%PHP%" -S %HOST%:%PORT% router.php >> "%~dp0logs\server.log" 2>&1"
rem wait about 3 seconds for the server to come up (first start can be slow)
ping -n 4 127.0.0.1 >nul

:open
echo.
echo   Staff page : http://localhost:%PORT%/
echo   Kiosk      : http://localhost:%PORT%/kiosk/
if /i "%HOST%"=="0.0.0.0" echo   Other PCs  : http://%COMPUTERNAME%:%PORT%/
echo   BMS Session: http://localhost:%PORT%/?bms-session-id=...
echo.
echo To stop the server, close the "Kiosk-CheckUP server" window.
echo Server log: %~dp0logs\server.log
if not defined NOBROWSER start "" "http://localhost:%PORT%/"
exit /b 0
