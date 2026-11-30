@echo off
rem Synchronisation MANUELLE du stock uniquement (prix non modifies)
chcp 65001 >nul
call "%~dp0parametres.bat" || (pause & exit /b 2)
cd /d "%CONNECTOR_DIR%"
"%PHP_EXE%" bin\sync.php run --stock-only
echo.
pause
