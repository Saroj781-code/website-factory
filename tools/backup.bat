@echo off
rem Website Factory backup - for Windows Task Scheduler (see tools\restore.md).
rem Runs tools\backup.php with XAMPP's PHP and appends the result to cache\backup.log.
rem Change PHP_EXE if XAMPP is not in C:\xampp.

setlocal
set "PHP_EXE=C:\xampp\php\php.exe"
set "APP_DIR=%~dp0.."

if not exist "%PHP_EXE%" (
    echo [%date% %time%] PHP not found at %PHP_EXE% >> "%APP_DIR%\cache\backup.log"
    exit /b 1
)

"%PHP_EXE%" "%APP_DIR%\tools\backup.php" >> "%APP_DIR%\cache\backup.log" 2>&1
exit /b %errorlevel%
