@echo off
rem Synchronisation MANUELLE immediate : prix + stock Sage -> Shopify
chcp 65001 >nul
call "%~dp0parametres.bat" || (pause & exit /b 2)
cd /d "%CONNECTOR_DIR%"
echo Synchronisation Sage -^> Shopify en cours...
echo.
"%PHP_EXE%" bin\sync.php run
set "CODE=%ERRORLEVEL%"
echo.
if "%CODE%"=="0" echo Termine sans erreur.
if "%CODE%"=="1" echo Termine AVEC DES ERREURS : consultez var\log et var\reports
if "%CODE%"=="3" echo Une synchronisation automatique est deja en cours : reessayez dans quelques minutes.
pause
exit /b %CODE%
