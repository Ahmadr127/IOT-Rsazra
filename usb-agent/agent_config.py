"""Where the USB agent finds its agent.json, so nobody has to move it by hand.

Lookup order:
  1. the installed copy in a fixed folder:
     %ProgramData%\\AzraUsbAgent\\agent.json (or, when that folder cannot be
     written, %LOCALAPPDATA%\\AzraUsbAgent\\agent.json);
  2. agent.json next to azra-usb-agent.exe (the old way). It is copied into
     the fixed folder and left where it is;
  3. the Downloads folders: the file the website gives on "Buat agent"
     (azra-usb-agent-<pc>.json, also old names like agent.json and the
     browser's "agent (1).json"). The newest valid one is moved into the
     fixed folder and the Downloads copy is deleted, so the token does not
     lie around.

The agent keeps checking the Downloads folders while it runs: a newer file
(for example after "Ganti token" on the website) replaces the installed one.
The token is never written to the log.
"""

from __future__ import annotations

import json
import logging
import os
import re
import subprocess
import sys
import tempfile
from dataclasses import dataclass
from pathlib import Path
from typing import Any, Iterable

log = logging.getLogger("azra-agent")

CONFIG_NAME = "agent.json"
FOLDER_NAME = "AzraUsbAgent"
REQUIRED_KEYS = ("agent_id", "token", "broker_host", "website_url")
# What decides which broker account the agent uses.
IDENTITY_KEYS = ("agent_id", "token", "broker_host", "broker_port", "website_url")
MAX_FILE_BYTES = 64 * 1024
# Website download name (azra-usb-agent-<pc>.json) and the old agent.json,
# including browser copies like "agent (1).json".
DOWNLOAD_NAME = re.compile(r"^(azra-usb-agent-.*|agent.*)\.json$", re.IGNORECASE)
AGENT_ID = re.compile(r"^[A-Za-z0-9_.-]{1,64}$")
DOWNLOADS_GUID = "{374DE290-123F-4565-9164-39C4925E467B}"


def app_dir() -> Path:
    """Folder of the .exe (PyInstaller) or of this script."""
    if getattr(sys, "frozen", False):
        return Path(sys.executable).resolve().parent
    return Path(__file__).resolve().parent


def validate(data: Any) -> dict[str, Any] | None:
    """The config when it has the shape the website makes, else None."""
    if not isinstance(data, dict):
        return None
    for key in REQUIRED_KEYS:
        value = data.get(key)
        if not isinstance(value, str) or not value.strip():
            return None
    if not AGENT_ID.fullmatch(data["agent_id"]):
        return None
    port = data.get("broker_port", 1883)
    if isinstance(port, bool) or not isinstance(port, (int, str)) or not str(port).isdigit():
        return None
    return data


def read_config(path: Path) -> dict[str, Any] | None:
    try:
        if not path.is_file() or path.stat().st_size > MAX_FILE_BYTES:
            return None
        return validate(json.loads(path.read_text(encoding="utf-8-sig")))
    except (OSError, ValueError):
        return None


def same_identity(a: dict[str, Any], b: dict[str, Any]) -> bool:
    return all(str(a.get(k, "")) == str(b.get(k, "")) for k in IDENTITY_KEYS)


# ---------- Windows folders ----------

def known_downloads_folder() -> Path | None:
    """The Downloads folder of the account running the agent (follows a
    moved Downloads folder)."""
    if os.name != "nt":
        return None
    try:
        import ctypes
        from ctypes import wintypes

        class GUID(ctypes.Structure):
            _fields_ = [("Data1", wintypes.DWORD), ("Data2", wintypes.WORD), ("Data3", wintypes.WORD), ("Data4", ctypes.c_ubyte * 8)]

        guid = GUID()
        ctypes.oledll.ole32.CLSIDFromString(DOWNLOADS_GUID, ctypes.byref(guid))
        buffer = ctypes.c_wchar_p()
        ctypes.oledll.shell32.SHGetKnownFolderPath(ctypes.byref(guid), 0, None, ctypes.byref(buffer))
        try:
            return Path(buffer.value) if buffer.value else None
        finally:
            ctypes.windll.ole32.CoTaskMemFree(buffer)
    except (OSError, AttributeError, ValueError):
        return None


def users_root() -> Path:
    public = os.environ.get("PUBLIC")
    if public:
        return Path(public).parent
    return Path(os.environ.get("SystemDrive", "C:") + "\\") / "Users"


def default_download_dirs() -> list[Path]:
    """Own Downloads folder, then every user's (the agent normally runs as
    SYSTEM, whose own Downloads folder nobody uses)."""
    dirs: list[Path] = []
    own = known_downloads_folder()
    if own:
        dirs.append(own)
    profile = os.environ.get("USERPROFILE")
    if profile:
        dirs.append(Path(profile) / "Downloads")
    try:
        dirs.extend(sorted(p / "Downloads" for p in users_root().iterdir() if p.is_dir()))
    except OSError:
        pass
    unique: list[Path] = []
    seen: set[str] = set()
    for d in dirs:
        key = os.path.normcase(str(d))
        if key not in seen:
            seen.add(key)
            unique.append(d)
    return unique


def default_config_dirs() -> list[Path]:
    dirs = []
    program_data = os.environ.get("ProgramData")
    if program_data:
        dirs.append(Path(program_data) / FOLDER_NAME)
    local = os.environ.get("LOCALAPPDATA")
    if local:
        dirs.append(Path(local) / FOLDER_NAME)
    if not dirs:
        dirs.append(Path.home() / FOLDER_NAME)
    return dirs


def restrict_folder(folder: Path) -> None:
    """Only SYSTEM, administrators and the account that made the folder may
    read it (it holds the agent token). Ordinary users of the PC may not
    put their own agent.json here."""
    if os.name != "nt":
        return
    grants = ["*S-1-5-18:(OI)(CI)F", "*S-1-5-32-544:(OI)(CI)F"]
    user = os.environ.get("USERNAME", "")
    if user and not user.endswith("$"):
        domain = os.environ.get("USERDOMAIN", "")
        grants.append(f"{domain + chr(92) if domain else ''}{user}:(OI)(CI)F")
    args = ["icacls", str(folder), "/inheritance:r"]
    for grant in grants:
        args += ["/grant:r", grant]
    try:
        subprocess.run(args, capture_output=True, timeout=30, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
    except (OSError, subprocess.SubprocessError):
        log.warning("Gagal membatasi akses folder %s", folder)


# ---------- the store ----------

@dataclass
class Found:
    config: dict[str, Any]
    source: Path


class ConfigStore:
    def __init__(
        self,
        config_dirs: Iterable[Path] | None = None,
        download_dirs: Iterable[Path] | None = None,
        exe_dir: Path | None = None,
        restrict=restrict_folder,
    ):
        self.config_dirs = list(config_dirs) if config_dirs is not None else default_config_dirs()
        self._download_dirs = list(download_dirs) if download_dirs is not None else None
        self.exe_dir = exe_dir if exe_dir is not None else app_dir()
        self.restrict = restrict
        # Files in Downloads that are valid but could not be deleted: not
        # applied again on every check.
        self._stuck: dict[str, float] = {}

    def download_dirs(self) -> list[Path]:
        return self._download_dirs if self._download_dirs is not None else default_download_dirs()

    # Installed copy -------------------------------------------------

    def installed_path(self) -> Path | None:
        """The installed agent.json, first folder that has a valid one."""
        for folder in self.config_dirs:
            path = folder / CONFIG_NAME
            if read_config(path):
                return path
        return None

    def writable_dir(self) -> Path:
        """First folder that can be written (created when missing)."""
        for folder in self.config_dirs:
            try:
                created = not folder.exists()
                folder.mkdir(parents=True, exist_ok=True)
                if created:
                    self.restrict(folder)
                probe = folder / f".write-test-{os.getpid()}"
                probe.write_text("", encoding="utf-8")
                probe.unlink()
                return folder
            except OSError:
                continue
        raise OSError("Tidak ada folder yang bisa ditulis untuk agent.json: " + ", ".join(map(str, self.config_dirs)))

    def install(self, config: dict[str, Any], mtime: float) -> Path:
        """Writes the config to the fixed folder; its time = the source's, so
        only newer downloads replace it."""
        folder = self.writable_dir()
        target = folder / CONFIG_NAME
        fd, tmp = tempfile.mkstemp(prefix=".agent-", suffix=".tmp", dir=folder)
        try:
            with os.fdopen(fd, "w", encoding="utf-8") as handle:
                json.dump(config, handle, indent=2)
            os.utime(tmp, (mtime, mtime))
            os.replace(tmp, target)
        except BaseException:
            try:
                os.unlink(tmp)
            except OSError:
                pass
            raise
        return target

    def installed_mtime(self) -> float:
        path = self.installed_path()
        try:
            return path.stat().st_mtime if path else 0.0
        except OSError:
            return 0.0

    # Downloads ------------------------------------------------------

    def download_candidates(self) -> list[tuple[float, Path, dict[str, Any]]]:
        """Valid config files in the Downloads folders, newest first."""
        found = []
        for folder in self.download_dirs():
            try:
                entries = list(folder.iterdir())
            except OSError:
                continue
            for path in entries:
                if not DOWNLOAD_NAME.match(path.name):
                    continue
                config = read_config(path)
                if not config:
                    continue
                try:
                    mtime = path.stat().st_mtime
                except OSError:
                    continue
                found.append((mtime, path, config))
        found.sort(key=lambda item: item[0], reverse=True)
        return found

    def pick_from_downloads(self, newer_than: float) -> Found | None:
        """Moves the newest valid download that is newer than `newer_than`
        into the fixed folder and deletes it from Downloads."""
        for mtime, path, config in self.download_candidates():
            if mtime <= newer_than:
                return None
            key = os.path.normcase(str(path))
            if self._stuck.get(key) == mtime:
                continue
            # Never point the agent at a program from a download: esptool is
            # run with the agent's (SYSTEM) rights.
            config = {k: v for k, v in config.items() if k != "esptool"}
            target = self.install(config, mtime)
            try:
                path.unlink()
            except OSError:
                self._stuck[key] = mtime
                log.warning("%s dipakai, tapi tidak bisa dihapus dari Downloads; hapus sendiri", path.name)
            log.info("Konfigurasi agent %s diambil dari %s -> %s", config["agent_id"], path, target)
            return Found(config, target)
        return None

    # Public ---------------------------------------------------------

    def load(self) -> Found | None:
        """Startup: installed copy (or a newer one next to the exe or in
        Downloads). None = no config anywhere yet."""
        installed = self.installed_path()
        installed_mtime = self.installed_mtime()

        beside = self.exe_dir / CONFIG_NAME
        beside_config = read_config(beside)
        if beside_config:
            try:
                beside_mtime = beside.stat().st_mtime
            except OSError:
                beside_mtime = 0.0
            if beside_mtime > installed_mtime:
                target = self.install(beside_config, beside_mtime)
                log.info("agent.json di samping program disalin ke %s", target)
                installed, installed_mtime = target, beside_mtime

        picked = self.pick_from_downloads(installed_mtime)
        if picked:
            return picked
        if installed:
            config = read_config(installed)
            if config:
                return Found(config, installed)
        return None

    def check_newer(self, current: dict[str, Any]) -> dict[str, Any] | None:
        """While running: a newer download with another agent/token/server.
        Returns the new config, or None to keep going as is."""
        picked = self.pick_from_downloads(self.installed_mtime())
        if not picked:
            return None
        if same_identity(picked.config, current):
            log.info("File baru dari Downloads sama dengan konfigurasi yang dipakai")
            return None
        return picked.config
