# Simpler: double-click azra-usb-agent.exe, it installs itself (installer.py).
# This script is the manual way and keeps the exe where it is.
# Starts azra-usb-agent.exe automatically when this PC boots (also before
# anyone logs in) and restarts it if it stops. Run once as administrator,
# from the folder with azra-usb-agent.exe and esptool.exe:
#   powershell -ExecutionPolicy Bypass -File install-startup.ps1
# agent.json does not have to be moved: download it from the website
# (Pasang via USB > Buat agent) before or after this, in a browser on this
# PC. The agent takes it from the Downloads folder by itself and keeps it in
# %ProgramData%\AzraUsbAgent\agent.json.
# Remove again: Unregister-ScheduledTask -TaskName 'RS Azra USB agent'
$ErrorActionPreference = 'Stop'
$exe = Join-Path $PSScriptRoot 'azra-usb-agent.exe'
if (-not (Test-Path $exe)) { throw "azra-usb-agent.exe not found next to this script" }

# The task runs as SYSTEM and reads %ProgramData%\AzraUsbAgent. A config the
# agent already took while it ran under this account is copied there.
$configDir = Join-Path $env:ProgramData 'AzraUsbAgent'
$installed = Join-Path $configDir 'agent.json'
$userConfig = Join-Path $env:LOCALAPPDATA 'AzraUsbAgent\agent.json'
if (-not (Test-Path $configDir)) {
    New-Item -ItemType Directory -Force $configDir | Out-Null
    # Holds the agent token: SYSTEM and administrators only.
    icacls $configDir /inheritance:r /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' | Out-Null
}
if ((Test-Path $userConfig) -and ((-not (Test-Path $installed)) -or
    ((Get-Item $userConfig).LastWriteTime -gt (Get-Item $installed).LastWriteTime))) {
    Copy-Item -Force $userConfig $installed
    Write-Host "agent.json copied from $userConfig"
}

$action   = New-ScheduledTaskAction -Execute $exe -WorkingDirectory $PSScriptRoot
$trigger  = New-ScheduledTaskTrigger -AtStartup
$settings = New-ScheduledTaskSettingsSet -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) `
            -ExecutionTimeLimit ([TimeSpan]::Zero) -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
Register-ScheduledTask -TaskName 'RS Azra USB agent' -Action $action -Trigger $trigger -Settings $settings `
    -User 'SYSTEM' -RunLevel Highest -Force | Out-Null
Start-ScheduledTask -TaskName 'RS Azra USB agent'
if (Test-Path $installed) {
    Write-Host 'Agent installed and started. Log: agent.log in this folder.'
} else {
    Write-Host 'Agent installed and started. It waits for agent.json: on the website click "Buat agent" (Pasang via USB) in a browser on this PC; the downloaded file is taken automatically. Log: agent.log in this folder.'
}
