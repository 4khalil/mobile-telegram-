@echo off
cd /d "%~dp0"

set "PHP_EXE="
where php >nul 2>&1
if %errorlevel% equ 0 (
    set "PHP_EXE=php"
)
if "%PHP_EXE%"=="" if exist "%LOCALAPPDATA%\Microsoft\WinGet\Links\php.exe" (
    set "PHP_EXE=%LOCALAPPDATA%\Microsoft\WinGet\Links\php.exe"
)
if "%PHP_EXE%"=="" (
    for /d %%D in ("%LOCALAPPDATA%\Microsoft\WinGet\Packages\PHP.PHP.8.*") do (
        if exist "%%~D\php.exe" set "PHP_EXE=%%~D\php.exe"
    )
)

if "%PHP_EXE%"=="" (
    echo [ERROR] PHP was not found. Please install PHP 8+ or run via XAMPP / Laragon.
    pause
    exit /b 1
)

echo Starting PHP web server at http://127.0.0.1:8000 ...
start "" http://127.0.0.1:8000
"%PHP_EXE%" -S 127.0.0.1:8000
