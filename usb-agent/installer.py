"""The agent installs itself: double-click azra-usb-agent.exe once (from
Downloads, a USB stick, anywhere) and it

  * asks for administrator rights (Windows UAC prompt);
  * copies itself and esptool.exe to %ProgramFiles%\\RS Azra USB Agent;
  * registers the scheduled task "RS Azra USB agent" (runs as SYSTEM at boot,
    restarts when it stops) and starts it;
  * takes agent.json from beside the exe or from Downloads, if it is there.

Double-clicking a newer exe later updates the installed one the same way.
  azra-usb-agent.exe --uninstall   removes the task (config is kept)
  azra-usb-agent.exe --run         runs the agent in this window (testing)
  azra_agent.py --local --config <file>
                                   local mode: started by the website itself
                                   (php artisan usb:watch) on the PC that runs
                                   it; no install, no Downloads pickup
"""

from __future__ import annotations

import ctypes
import os
import shutil
import subprocess
import sys
import time
from pathlib import Path

from agent_config import ConfigStore, app_dir

TASK_NAME = "RS Azra USB agent"
INSTALL_FOLDER = "RS Azra USB Agent"
EXE_NAME = "azra-usb-agent.exe"
TITLE = "RS Azra USB agent"
NO_WINDOW = getattr(subprocess, "CREATE_NO_WINDOW", 0)


def is_system_account() -> bool:
    """SYSTEM (the scheduled task) runs with USERNAME = '<PC name>$'."""
    return os.environ.get("USERNAME", "").endswith("$")


def decide_mode(args: list[str], frozen: bool, system: bool) -> str:
    """run | install | uninstall | config-file | local"""
    if any(a in ("--local", "--config") or a.startswith("--config=") for a in args):
        return "local"
    if "--uninstall" in args:
        return "uninstall"
    if "--install" in args:
        return "install"
    if "--run" in args:
        return "run"
    if args and not args[0].startswith("--"):
        return "config-file"
    # Double-clicked exe by a person: install. The task (SYSTEM) and
    # `python azra_agent.py` run the agent.
    if frozen and not system:
        return "install"
    return "run"


def install_dir() -> Path:
    return Path(os.environ.get("ProgramFiles", r"C:\Program Files")) / INSTALL_FOLDER


def message(text: str, error: bool = False) -> None:
    if os.name == "nt":
        ctypes.windll.user32.MessageBoxW(None, text, TITLE, 0x10 if error else 0x40)
    else:
        print(text)


def is_admin() -> bool:
    try:
        return bool(ctypes.windll.shell32.IsUserAnAdmin())
    except (AttributeError, OSError):
        return False


def relaunch_as_admin(flag: str) -> bool:
    """Starts this exe again with the UAC prompt. False = refused."""
    result = ctypes.windll.shell32.ShellExecuteW(None, "runas", sys.executable, flag, str(app_dir()), 1)
    return int(result) > 32


def powershell(script: str, env: dict[str, str]) -> subprocess.CompletedProcess:
    # Paths go in through the environment, so no quoting problems.
    return subprocess.run(
        ["powershell", "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-Command", script],
        capture_output=True, text=True, timeout=120, env={**os.environ, **env}, creationflags=NO_WINDOW,
    )


STOP_SCRIPT = r"""
$ErrorActionPreference = 'SilentlyContinue'
if (Get-ScheduledTask -TaskName $env:AZRA_TASK) { Stop-ScheduledTask -TaskName $env:AZRA_TASK }
Get-Process -Name 'azra-usb-agent' | Where-Object { $_.Path -eq $env:AZRA_EXE -and $_.Id -ne [int]$env:AZRA_SELF } | Stop-Process -Force
Start-Sleep -Seconds 1
"""

REGISTER_SCRIPT = r"""
$ErrorActionPreference = 'Stop'
$action   = New-ScheduledTaskAction -Execute $env:AZRA_EXE -WorkingDirectory $env:AZRA_DIR
$trigger  = New-ScheduledTaskTrigger -AtStartup
$settings = New-ScheduledTaskSettingsSet -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) `
            -ExecutionTimeLimit ([TimeSpan]::Zero) -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
Register-ScheduledTask -TaskName $env:AZRA_TASK -Action $action -Trigger $trigger -Settings $settings `
    -User 'SYSTEM' -RunLevel Highest -Force | Out-Null
Start-ScheduledTask -TaskName $env:AZRA_TASK
"""

UNREGISTER_SCRIPT = r"""
$ErrorActionPreference = 'SilentlyContinue'
if (Get-ScheduledTask -TaskName $env:AZRA_TASK) {
    Stop-ScheduledTask -TaskName $env:AZRA_TASK
    Unregister-ScheduledTask -TaskName $env:AZRA_TASK -Confirm:$false
}
Get-Process -Name 'azra-usb-agent' | Where-Object { $_.Path -eq $env:AZRA_EXE -and $_.Id -ne [int]$env:AZRA_SELF } | Stop-Process -Force
"""


def copy_files(source: Path, target: Path) -> list[str]:
    """Copies the exe and esptool.exe; returns the names copied."""
    target.mkdir(parents=True, exist_ok=True)
    copied = []
    for name in (EXE_NAME, "esptool.exe"):
        src = source / name
        if not src.exists():
            continue
        dst = target / name
        if dst.exists() and os.path.samefile(src, dst):
            continue
        for attempt in range(10):  # the old agent may need a moment to exit
            try:
                shutil.copy2(src, dst)
                break
            except PermissionError:
                if attempt == 9:
                    raise
                time.sleep(1)
        copied.append(name)
    return copied


def install() -> int:
    if not is_admin():
        if not relaunch_as_admin("--install"):
            message("Pemasangan dibatalkan: agent perlu izin administrator.", error=True)
            return 1
        return 0
    source = app_dir()
    target = install_dir()
    env = {"AZRA_TASK": TASK_NAME, "AZRA_EXE": str(target / EXE_NAME), "AZRA_DIR": str(target), "AZRA_SELF": str(os.getpid())}
    try:
        powershell(STOP_SCRIPT, env)
        copy_files(source, target)
        if not (target / "esptool.exe").exists():
            message("esptool.exe tidak ada di samping azra-usb-agent.exe. Agent tetap dipasang, "
                    "tapi tidak bisa menulis firmware sampai esptool.exe ditaruh di " + str(target), error=True)
        # agent.json beside the double-clicked exe, or already in Downloads.
        found = ConfigStore(exe_dir=source).load()
        result = powershell(REGISTER_SCRIPT, env)
        if result.returncode != 0:
            raise RuntimeError((result.stderr or result.stdout).strip()[-400:])
    except Exception as e:
        message(f"Pemasangan gagal: {e}", error=True)
        return 1
    if found:
        message(f"Agent terpasang di {target} dan berjalan (juga setelah PC restart).\n"
                f"Agent: {found.config['agent_id']}. Cek status di website, halaman Pasang via USB.")
    else:
        message(f"Agent terpasang di {target} dan berjalan (juga setelah PC restart).\n\n"
                "Langkah terakhir: di website buka Pasang via USB > Buat agent, lalu klik Unduh di browser PC ini. "
                "File diambil otomatis dari folder Downloads, tidak perlu dipindahkan.")
    return 0


def uninstall() -> int:
    if not is_admin():
        return 0 if relaunch_as_admin("--uninstall") else 1
    target = install_dir()
    env = {"AZRA_TASK": TASK_NAME, "AZRA_EXE": str(target / EXE_NAME), "AZRA_SELF": str(os.getpid())}
    powershell(UNREGISTER_SCRIPT, env)
    message(f"Agent dihentikan dan tidak lagi berjalan otomatis.\nFile program di {target} "
            "dan konfigurasi di %ProgramData%\\AzraUsbAgent tidak dihapus; hapus sendiri bila perlu.")
    return 0
