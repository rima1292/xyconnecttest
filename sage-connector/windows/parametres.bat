@echo off
rem ======================================================================
rem  Parametres communs aux scripts Windows du connecteur Sage -> Shopify
rem  Adaptez PHP_EXE au chemin de votre php.exe (PHP 8.1 minimum)
rem ======================================================================

set "PHP_EXE=C:\php\php.exe"

rem Dossier racine du connecteur (parent du dossier windows)
set "CONNECTOR_DIR=%~dp0.."

if not exist "%PHP_EXE%" (
    echo [ERREUR] php.exe introuvable : %PHP_EXE%
    echo Modifiez PHP_EXE dans windows\parametres.bat
    exit /b 2
)
exit /b 0
