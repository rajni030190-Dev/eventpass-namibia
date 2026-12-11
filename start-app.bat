@echo off
setlocal
set "ERRORLEVEL="
title EventPass Namibia - Application Server
color 0B

echo ============================================================================
echo                     EVENTPASS NAMIBIA - APPLICATION SERVER
echo               Every Event. One Pass.  (WordPress 6.x + MySQL 8.0)
echo ============================================================================
echo.

:: 1. Verify MySQL Service
echo [1/3] Checking MySQL Database Service...
sc query "MySQL_Server" | find "RUNNING" >nul 2>&1
if not errorlevel 1 (
    echo [OK] MySQL Service [MySQL_Server] is RUNNING.
) else (
    echo [INFO] Starting MySQL_Server service...
    net start "MySQL_Server" >nul 2>&1
    echo [INFO] Continuing to launch web server...
)
echo.

:: 2. Locate PHP Binary (LocalWP lightning-services, XAMPP, Laragon, C:\php, or PATH)
echo [2/3] Starting EventPass Web Server on http://localhost:8080 ...
set "PHP_BIN="
set "PHP_INI=%~dp0php.ini"
set "WP_DIR=%~dp0wordpress"
set "ROUTER=%~dp0wordpress\router.php"

if exist "C:\Users\USER A\AppData\Roaming\Local\lightning-services\php-8.2.29+0\bin\win64\php.exe" (
    set "PHP_BIN=C:\Users\USER A\AppData\Roaming\Local\lightning-services\php-8.2.29+0\bin\win64\php.exe"
)

if not defined PHP_BIN (
    for /f "delims=" %%F in ('dir /b /s "%APPDATA%\Local\lightning-services\php.exe" 2^>nul') do (
        if not defined PHP_BIN set "PHP_BIN=%%F"
    )
)

if not defined PHP_BIN (
    for %%P in (
        "C:\xampp\php\php.exe"
        "C:\php\php.exe"
        "C:\tools\php\php.exe"
    ) do (
        if not defined PHP_BIN if exist %%~P set "PHP_BIN=%%~P"
    )
)

if not defined PHP_BIN (
    for /f "delims=" %%F in ('dir /b /s "C:\laragon\bin\php\php.exe" 2^>nul') do (
        if not defined PHP_BIN set "PHP_BIN=%%F"
    )
)

if not defined PHP_BIN (
    for /f "delims=" %%F in ('dir /b /s "%LOCALAPPDATA%\Microsoft\WinGet\Packages\php.exe" 2^>nul') do (
        if not defined PHP_BIN set "PHP_BIN=%%F"
    )
)

if not defined PHP_BIN (
    for /f "delims=" %%F in ('where php.exe 2^>nul') do (
        if not defined PHP_BIN set "PHP_BIN=%%F"
    )
)

if not defined PHP_BIN (
    echo [ERROR] Could not find php.exe on this system.
    echo         Checked: LocalWP lightning-services, C:\xampp\php, C:\laragon\bin\php, C:\php, and PATH.
    echo         Please install PHP 8.2+ ^(e.g. winget install PHP.PHP.8.2^) or add php.exe to PATH.
    pause
    exit /b 1
)

for %%D in ("%PHP_BIN%") do set "PHP_EXT_DIR=%%~dpDext"
echo [OK] Using PHP: %PHP_BIN%

:: 3. Open Browser only after port 8080 is listening
echo [3/3] Waiting for web server on port 8080 before opening browser...
start /b "" powershell -NoProfile -WindowStyle Hidden -Command "for($i=0;$i -lt 60;$i++){try{$c=New-Object Net.Sockets.TcpClient('127.0.0.1',8080);$c.Close();Start-Process 'http://localhost:8080/';break}catch{Start-Sleep -Milliseconds 500}}"

echo.
echo ============================================================================
echo   APPLICATION RUNNING AT:   http://localhost:8080
echo.
echo   Key URLs:
echo   - Public Website:         http://localhost:8080/
echo   - Explore Events:         http://localhost:8080/explore-events/
echo   - Platform Admin Hub:     http://localhost:8080/admin-dashboard/
echo   - Organiser Dashboard:    http://localhost:8080/organiser-dashboard/
echo   - Gate QR Scanner:        http://localhost:8080/gate-scanner/
echo.
echo   Press Ctrl+C to stop the server at any time.
echo ============================================================================
echo.

if exist "%PHP_EXT_DIR%" (
    "%PHP_BIN%" -c "%PHP_INI%" -d "extension_dir=%PHP_EXT_DIR%" -S 127.0.0.1:8080 -t "%WP_DIR%" "%ROUTER%"
) else (
    "%PHP_BIN%" -c "%PHP_INI%" -S 127.0.0.1:8080 -t "%WP_DIR%" "%ROUTER%"
)

pause
