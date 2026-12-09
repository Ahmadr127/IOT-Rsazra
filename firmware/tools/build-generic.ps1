# Builds the secret-free firmware for "Pasang perangkat baru" (USB agent)
# and merges bootloader + partitions + app into one file written at 0x0:
#   powershell -ExecutionPolicy Bypass -File tools\build-generic.ps1
# Output: .pio\build\generic\azra-esp32-generic.bin
# Then publish it to the website:
#   php artisan firmware:publish "firmware\.pio\build\generic\azra-esp32-generic.bin" --fw=<version>
#   (run from the repository root)
$ErrorActionPreference = 'Stop'

$project = Join-Path $PSScriptRoot '..' | Resolve-Path
$pio     = Join-Path $env:USERPROFILE '.platformio\penv\Scripts\pio.exe'
$esptool = Join-Path $env:USERPROFILE '.platformio\packages\tool-esptool\esptool.exe'
$bootApp = Join-Path $env:USERPROFILE '.platformio\packages\framework-arduinoespressif32\tools\partitions\boot_app0.bin'
$build   = Join-Path $project '.pio\build\generic'
$out     = Join-Path $build 'azra-esp32-generic.bin'

Write-Host 'Building firmware (generic, no secrets)...'
& $pio run -d $project -e generic
if ($LASTEXITCODE -ne 0) { throw 'Build failed' }

Write-Host 'Merging into one file...'
& $esptool --chip esp32 merge-bin -o $out --flash-mode dio --flash-freq 40m --flash-size 4MB `
    0x1000  (Join-Path $build 'bootloader.bin') `
    0x8000  (Join-Path $build 'partitions.bin') `
    0xe000  $bootApp `
    0x10000 (Join-Path $build 'firmware.bin')
if ($LASTEXITCODE -ne 0) { throw 'Merge failed' }

Write-Host "Done: $out"
Write-Host 'Publish it with: php artisan firmware:publish "<that path>"'
