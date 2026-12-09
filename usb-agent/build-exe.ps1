# Builds dist\azra-usb-agent\ with azra-usb-agent.exe and esptool.exe.
# Copy that folder to the PC where boards are plugged in and double-click
# azra-usb-agent.exe once: it asks for administrator rights and installs
# itself (see installer.py). agent.json (website: Pasang via USB > Buat
# agent, downloaded in a browser on that PC) is taken from the Downloads
# folder by the agent; it does not have to be moved.
#   powershell -ExecutionPolicy Bypass -File build-exe.ps1
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot

if (-not (Test-Path .venv)) { python -m venv .venv }
& .venv\Scripts\python.exe -m pip install -q -r requirements.txt
& .venv\Scripts\python.exe -m PyInstaller --noconfirm --clean --onefile --noconsole --name azra-usb-agent azra_agent.py
if ($LASTEXITCODE -ne 0) { throw 'PyInstaller failed' }

$out = Join-Path $PSScriptRoot 'dist\azra-usb-agent'
New-Item -ItemType Directory -Force $out | Out-Null
Move-Item -Force dist\azra-usb-agent.exe $out
Copy-Item -Force (Join-Path $env:USERPROFILE '.platformio\packages\tool-esptool\esptool.exe') $out
Copy-Item -Force install-startup.ps1 $out
Write-Host "Done: $out"
