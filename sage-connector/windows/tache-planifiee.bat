@echo off
rem Lance par le Planificateur de taches Windows (sans affichage ni pause).
rem Le resultat est ecrit dans var\log\sync-AAAAMMJJ.log
call "%~dp0parametres.bat" || exit /b 2
cd /d "%CONNECTOR_DIR%"
"%PHP_EXE%" bin\sync.php run --quiet
exit /b %ERRORLEVEL%
