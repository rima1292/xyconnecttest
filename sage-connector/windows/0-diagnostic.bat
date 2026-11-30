@echo off
rem Diagnostic du serveur : versions de PHP, extensions, SQL Server, ODBC, acces a la base Sage.
rem Aucune modification. Le resultat est aussi enregistre dans diagnostic.txt
cd /d "%~dp0"
powershell -NoProfile -ExecutionPolicy Bypass -Command "& '%~dp00-diagnostic.ps1' *>&1 | Tee-Object -FilePath '%~dp0diagnostic.txt'"
echo.
echo Resultat enregistre dans : %~dp0diagnostic.txt
pause
