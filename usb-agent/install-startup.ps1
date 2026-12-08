# Starts azra-usb-agent.exe automatically when this PC boots (also before
# anyone logs in) and restarts it if it stops. Run once as administrator,
# from the folder with azra-usb-agent.exe, esptool.exe and agent.json:
#   powershell -ExecutionPolicy Bypass -File install-startup.ps1
# Remove again: Unregister-ScheduledTask -TaskName 'RS Azra USB agent'
$ErrorActionPreference = 'Stop'
$exe = Join-Path $PSScriptRoot 'azra-usb-agent.exe'
if (-not (Test-Path $exe)) { throw "azra-usb-agent.exe not found next to this script" }
if (-not (Test-Path (Join-Path $PSScriptRoot 'agent.json'))) { throw "agent.json not found: download it from the website (Pasang via USB > Tambah agent)" }

$action   = New-ScheduledTaskAction -Execute $exe -WorkingDirectory $PSScriptRoot
$trigger  = New-ScheduledTaskTrigger -AtStartup
$settings = New-ScheduledTaskSettingsSet -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) `
            -ExecutionTimeLimit ([TimeSpan]::Zero) -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
Register-ScheduledTask -TaskName 'RS Azra USB agent' -Action $action -Trigger $trigger -Settings $settings `
    -User 'SYSTEM' -RunLevel Highest -Force | Out-Null
Start-ScheduledTask -TaskName 'RS Azra USB agent'
Write-Host 'Agent installed and started. Log: agent.log in this folder.'
