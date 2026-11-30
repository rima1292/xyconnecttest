<#
.SYNOPSIS
  Diagnostic du serveur avant installation du connecteur Sage -> Shopify.
  - Trouve toutes les installations de PHP (version, 32/64 bits, extensions utiles)
  - Liste les instances SQL Server et les sources ODBC
  - Teste l'acces au serveur SQL de Sage
  Aucune modification n'est faite sur le serveur.

.EXAMPLE
  Clic droit sur 0-diagnostic.bat > Executer en tant qu'administrateur
  ou : powershell -ExecutionPolicy Bypass -File .\0-diagnostic.ps1
#>
param(
    [string]$SqlServer = "SONOMUSIC-SRV\SAGE100",
    [string]$Database = "SONO_STORE"
)

$ErrorActionPreference = "SilentlyContinue"
function Titre($t) { Write-Host ""; Write-Host "=== $t ===" -ForegroundColor Cyan }

Titre "Systeme"
Write-Host ("Windows : " + (Get-CimInstance Win32_OperatingSystem).Caption + " - " + $(if ([Environment]::Is64BitOperatingSystem) { "64 bits" } else { "32 bits" }))
Write-Host ("Ordinateur : " + $env:COMPUTERNAME)

# ---------------------------------------------------------------------------
Titre "Installations de PHP"
$candidats = @()
$cmd = Get-Command php.exe -All
if ($cmd) { $candidats += $cmd | ForEach-Object { $_.Source } }
$dossiers = @(
    "C:\php", "C:\php*", "C:\Program Files\PHP\*", "C:\Program Files (x86)\PHP\*",
    "C:\xampp\php", "C:\wamp64\bin\php\*", "C:\wamp\bin\php\*", "C:\laragon\bin\php\*",
    "C:\Program Files\iis express\PHP\*", "C:\Program Files (x86)\Plesk\Additional\PHP*",
    "C:\Program Files (x86)\Parallels\Plesk\Additional\PHP*", "C:\inetpub\php*", "D:\php*"
)
foreach ($d in $dossiers) {
    Get-ChildItem -Path $d -Filter php.exe -Recurse -Depth 2 -File | ForEach-Object { $candidats += $_.FullName }
}
# PHP declare dans IIS (FastCGI)
$fcgi = & "$env:windir\system32\inetsrv\appcmd.exe" list config -section:system.webServer/fastCgi 2>$null
if ($fcgi) {
    [regex]::Matches(($fcgi -join "`n"), 'fullPath="([^"]+php-cgi\.exe)"') | ForEach-Object {
        $candidats += (Join-Path (Split-Path $_.Groups[1].Value) "php.exe")
        Write-Host ("IIS FastCGI utilise : " + $_.Groups[1].Value)
    }
}
$candidats = $candidats | Where-Object { $_ -and (Test-Path $_) } | Sort-Object -Unique

if (-not $candidats) {
    Write-Host "Aucun PHP trouve sur ce serveur." -ForegroundColor Yellow
    Write-Host "=> Installez PHP 8.3 NTS x64 : https://windows.php.net/download/  (dezipper dans C:\php)"
} else {
    foreach ($php in $candidats) {
        Write-Host ""
        Write-Host $php -ForegroundColor Green
        $version = (& $php -r "echo PHP_VERSION . ' - ' . (PHP_INT_SIZE * 8) . ' bits - ' . (PHP_ZTS ? 'TS' : 'NTS') . ' - php.ini : ' . (php_ini_loaded_file() ?: 'AUCUN');" 2>&1)
        Write-Host ("  Version : " + $version)
        $mods = (& $php -m 2>&1) -join " "
        foreach ($ext in @("curl", "mbstring", "openssl", "pdo_sqlsrv", "pdo_odbc", "sqlsrv")) {
            $okExt = $mods -match "(?i)\b$ext\b"
            Write-Host ("  {0,-11}: {1}" -f $ext, $(if ($okExt) { "OK" } else { "absent" })) -ForegroundColor $(if ($okExt) { "Gray" } else { "Yellow" })
        }
        $v = (& $php -r "echo PHP_VERSION_ID;" 2>&1)
        if ([int]$v -lt 80100) { Write-Host "  => Trop ancien pour le connecteur (8.1 minimum)" -ForegroundColor Red }
    }
}

# ---------------------------------------------------------------------------
Titre "Instances SQL Server (services)"
Get-Service | Where-Object { $_.Name -like "MSSQL*" -or $_.Name -like "SQLAgent*" -or $_.Name -eq "SQLBrowser" } |
    Format-Table Name, DisplayName, Status -AutoSize | Out-String | Write-Host

Titre "Pilotes ODBC SQL Server installes"
Get-OdbcDriver | Where-Object { $_.Name -like "*SQL Server*" } |
    Format-Table Name, Platform -AutoSize | Out-String | Write-Host

Titre "Sources ODBC (DSN)"
Get-OdbcDsn | Format-Table Name, DriverName, Platform, DsnType -AutoSize | Out-String | Write-Host
Write-Host "Rappel : un PHP 64 bits ne voit que les DSN 'Platform = 64-bit'."

# ---------------------------------------------------------------------------
Titre "Test de connexion SQL : $SqlServer / base $Database (authentification Windows)"
try {
    $cn = New-Object System.Data.SqlClient.SqlConnection("Server=$SqlServer;Database=$Database;Integrated Security=SSPI;Connect Timeout=10")
    $cn.Open()
    $q = $cn.CreateCommand()
    $q.CommandText = "SELECT @@VERSION AS V, (SELECT COUNT(*) FROM F_ARTICLE) AS NB_ART, (SELECT COUNT(*) FROM F_DEPOT) AS NB_DEP"
    $r = $q.ExecuteReader()
    if ($r.Read()) {
        Write-Host ("Connexion OK - " + $r["NB_ART"] + " articles, " + $r["NB_DEP"] + " depots") -ForegroundColor Green
        Write-Host (($r["V"] -split "`n")[0])
    }
    $r.Close()
    $q.CommandText = "SELECT name FROM sys.databases WHERE database_id > 4 ORDER BY name"
    $r = $q.ExecuteReader()
    $bases = @(); while ($r.Read()) { $bases += $r["name"] }
    $r.Close(); $cn.Close()
    Write-Host ("Bases presentes sur l'instance : " + ($bases -join ", "))
} catch {
    Write-Host ("Echec : " + $_.Exception.Message) -ForegroundColor Red
    Write-Host "Pistes : nom d'instance, nom de base (= nom de la societe Sage), droits du compte Windows courant ($env:USERDOMAIN\$env:USERNAME)."
}

Write-Host ""
Write-Host "Copiez tout ce texte (ou le fichier diagnostic.txt) et envoyez-le." -ForegroundColor Cyan
