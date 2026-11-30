<#
.SYNOPSIS
  Cree (ou remplace) la tache planifiee Windows qui synchronise Sage -> Shopify toutes les N heures.

.EXAMPLE
  # PowerShell en tant qu'administrateur :
  powershell -ExecutionPolicy Bypass -File .\installer-tache.ps1
  powershell -ExecutionPolicy Bypass -File .\installer-tache.ps1 -IntervalHeures 3 -Debut "00:15"

.NOTES
  Le compte qui execute la tache doit pouvoir lire la base SQL Server de Sage
  (authentification Windows) si sage.user est vide dans config\config.php.
  Le mot de passe du compte est demande pour que la tache tourne meme sans session ouverte.
#>
param(
    [int]$IntervalHeures = 3,
    [string]$Debut = "00:15",
    [string]$NomTache = "Sage vers Shopify - synchronisation",
    [string]$Compte = "$env:USERDOMAIN\$env:USERNAME"
)

$ErrorActionPreference = "Stop"
$bat = Join-Path $PSScriptRoot "tache-planifiee.bat"
if (-not (Test-Path $bat)) { throw "Script introuvable : $bat" }

$identifiants = Get-Credential -UserName $Compte -Message "Compte Windows qui executera la synchronisation"

$action = New-ScheduledTaskAction -Execute "cmd.exe" -Argument "/c `"$bat`"" -WorkingDirectory $PSScriptRoot

# Declenchement quotidien a $Debut, repete toutes les $IntervalHeures heures pendant 24 h
$declencheur = New-ScheduledTaskTrigger -Daily -At $Debut
$repetition = New-ScheduledTaskTrigger -Once -At $Debut `
    -RepetitionInterval (New-TimeSpan -Hours $IntervalHeures) `
    -RepetitionDuration (New-TimeSpan -Hours 24)
$declencheur.Repetition = $repetition.Repetition

$parametres = New-ScheduledTaskSettingsSet `
    -StartWhenAvailable `
    -MultipleInstances IgnoreNew `
    -ExecutionTimeLimit (New-TimeSpan -Hours 2) `
    -RestartCount 2 -RestartInterval (New-TimeSpan -Minutes 10)

Register-ScheduledTask -TaskName $NomTache -Action $action -Trigger $declencheur -Settings $parametres `
    -User $identifiants.UserName -Password $identifiants.GetNetworkCredential().Password `
    -RunLevel Limited -Force | Out-Null

Write-Host ""
Write-Host "Tache '$NomTache' installee : toutes les $IntervalHeures h a partir de $Debut." -ForegroundColor Green
Write-Host "Lancer tout de suite : Start-ScheduledTask -TaskName '$NomTache'"
Write-Host "Supprimer           : Unregister-ScheduledTask -TaskName '$NomTache' -Confirm:`$false"
