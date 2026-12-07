# Richtet den Druck-Agent in der Windows-Aufgabenplanung ein: Start bei der Anmeldung,
# ohne Fenster (pythonw), ohne Zeitlimit, Neustart bei Absturz.
#
# Aufruf (PowerShell, im Ordner print-agent, KEINE Admin-Rechte nötig):
#   powershell -ExecutionPolicy Bypass -File .\aufgabe-einrichten.ps1
# Entfernen:
#   powershell -ExecutionPolicy Bypass -File .\aufgabe-einrichten.ps1 -Entfernen

param([switch]$Entfernen)

$ErrorActionPreference = 'Stop'
$Name = 'Inventar Druck-Agent'
$Ordner = $PSScriptRoot

if ($Entfernen) {
    Unregister-ScheduledTask -TaskName $Name -Confirm:$false
    Write-Host "Aufgabe '$Name' entfernt."
    return
}

$Pythonw = Join-Path $Ordner '.venv\Scripts\pythonw.exe'
if (-not (Test-Path $Pythonw)) {
    throw "Nicht gefunden: $Pythonw. Zuerst die virtuelle Umgebung anlegen (README, Schritt 2)."
}
if (-not (Test-Path (Join-Path $Ordner 'config.ini'))) {
    throw "config.ini fehlt (README, Schritt 5)."
}

$Aktion = New-ScheduledTaskAction -Execute $Pythonw -Argument "`"$Ordner\agent.py`"" -WorkingDirectory $Ordner
$Ausloeser = New-ScheduledTaskTrigger -AtLogOn -User "$env:USERDOMAIN\$env:USERNAME"
$Einstellungen = New-ScheduledTaskSettingsSet `
    -ExecutionTimeLimit ([TimeSpan]::Zero) `
    -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries `
    -MultipleInstances IgnoreNew
$Benutzer = New-ScheduledTaskPrincipal -UserId "$env:USERDOMAIN\$env:USERNAME" -LogonType Interactive -RunLevel Limited

Register-ScheduledTask -TaskName $Name -Action $Aktion -Trigger $Ausloeser -Settings $Einstellungen `
    -Principal $Benutzer -Description 'Druckt Etiketten der Inventarverwaltung (print-agent)' -Force | Out-Null

Start-ScheduledTask -TaskName $Name
Write-Host "Aufgabe '$Name' eingerichtet und gestartet. Log: $Ordner\agent.log"
