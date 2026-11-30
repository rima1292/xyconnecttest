@echo off
rem Simulation complete : calcule les changements SANS rien modifier dans Shopify,
rem puis ouvre le dossier des rapports CSV (lisibles dans Excel)
chcp 65001 >nul
call "%~dp0parametres.bat" || (pause & exit /b 2)
cd /d "%CONNECTOR_DIR%"
"%PHP_EXE%" bin\sync.php run --dry-run
echo.
if exist "%CONNECTOR_DIR%\var\reports" explorer "%CONNECTOR_DIR%\var\reports"
pause
