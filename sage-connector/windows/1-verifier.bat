@echo off
rem Verifie la connexion a Sage et a Shopify (aucune modification)
chcp 65001 >nul
call "%~dp0parametres.bat" || (pause & exit /b 2)
cd /d "%CONNECTOR_DIR%"
"%PHP_EXE%" bin\sync.php check
echo.
pause
