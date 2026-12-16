@echo off
rem Double-click untuk menjalankan semua proses server dalam satu jendela.
rem Ctrl+C menghentikan semuanya. Ketik rs lalu Enter untuk restart mqtt:listen.
title IoT RS Azra - server
cd /d "%~dp0"
node scripts\dev.mjs %*
echo.
echo Semua proses berhenti.
pause
