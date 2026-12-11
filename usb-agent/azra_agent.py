"""RS Azra IoT USB agent.

Runs on the PC where new ESP32 boards are plugged in. It:
  * watches the COM ports and keeps those with a known USB-serial chip
    (CP210x, CH340/CH9102, FTDI, Espressif native USB);
  * greets each board over serial ("AZRA?") to learn whether it already runs
    the Azra firmware (MAC, version, adopted or waiting in the lobby);
  * reports the list to the website over MQTT (retained, so the website
    always sees the current list);
  * only when the website asks (an admin clicked "Pasang"), flashes the
    secret-free firmware with esptool and sends Wi-Fi / server / lobby
    password over serial ("AZRA-SET:"). It never flashes on its own.

MQTT topics, <base> = rsazra/agents/<agent id>:
  <base>/status  retained "online" / "offline" (last will)
  <base>/ports   retained JSON {"ports": [...], "agent": {...}}
  <base>/cmd     from the website:
                 {"cmd":"install","port":"COM7","erase":false,"force":false,
                  "firmware":{"version":"2.2.0","sha256":"..","size":123},
                  "settings":{...}}
                 {"cmd":"provision","port":"COM7","settings":{...}}
                 {"cmd":"probe","port":"COM7"}

Install: double-click azra-usb-agent.exe once (see installer.py).

Local mode (the PC that runs the website): `php artisan usb:watch` in the
website folder writes the config and starts
    python azra_agent.py --local --config <file> [--parent-pid <pid>]
in the foreground. Nothing is installed, no Downloads folder is read, and the
agent stops when the website command stops.

Configuration: agent.json made on the website (page "Pasang via USB" >
"Buat agent"). The agent picks the downloaded file up from the Downloads
folder by itself and keeps it in %ProgramData%\AzraUsbAgent (see
agent_config.py); agent.json next to the program still works. Passwords from
the website are kept in memory only and never written to the log.
"""

from __future__ import annotations

import hashlib
import json
import logging
import logging.handlers
import os
import re
import shutil
import subprocess
import sys
import threading
import time
import urllib.request
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any

import paho.mqtt.client as mqtt
import serial
from serial.tools import list_ports

import installer
from agent_config import ConfigStore, app_dir, read_config

AGENT_VERSION = "1.3.0"
TOPIC_ROOT = "rsazra/agents"
SCAN_SECONDS = 1.5
REPROBE_AZRA_SECONDS = 30
RETRY_BUSY_SECONDS = 10
PROBE_SECONDS = 6
PROVISION_SECONDS = 30
FLASH_BAUD = "460800"
# A full erase + write takes well under 2 minutes at 460800 baud.
FLASH_SILENT_SECONDS = 90
FLASH_MAX_SECONDS = 300

# USB-serial chips found on ESP32 boards: (VID, PID or None for any) -> name
KNOWN_CHIPS: dict[tuple[int, int | None], str] = {
    (0x10C4, 0xEA60): "CP210x",
    (0x10C4, 0xEA70): "CP210x",
    (0x1A86, 0x7523): "CH340",
    (0x1A86, 0x5523): "CH341",
    (0x1A86, 0x55D4): "CH9102",
    (0x0403, 0x6001): "FTDI",
    (0x0403, 0x6010): "FTDI",
    (0x0403, 0x6014): "FTDI",
    (0x0403, 0x6015): "FTDI",
    (0x303A, None): "ESP USB",
}

CONFIG_CHECK_SECONDS = 5

log = logging.getLogger("azra-agent")


def chip_name(vid: int | None, pid: int | None) -> str | None:
    if vid is None:
        return None
    return KNOWN_CHIPS.get((vid, pid)) or KNOWN_CHIPS.get((vid, None))


def open_quiet(port: str, timeout: float = 0.2) -> serial.Serial:
    """Opens a port without toggling DTR/RTS, so the board is not reset."""
    ser = serial.Serial()
    ser.port = port
    ser.baudrate = 115200
    ser.timeout = timeout
    ser.dtr = False
    ser.rts = False
    ser.open()
    return ser


def exchange(port: str, line: str, answers: tuple[str, ...], seconds: float, resend: float) -> tuple[str, str] | None:
    """Sends `line` every `resend` s until a line starting with one of
    `answers` comes back. Returns (prefix, rest) or None on timeout."""
    with open_quiet(port) as ser:
        ser.reset_input_buffer()
        deadline = time.monotonic() + seconds
        last_send = 0.0
        buffer = b""
        while time.monotonic() < deadline:
            if time.monotonic() - last_send >= resend:
                ser.write(b"\n" + line.encode() + b"\n")
                ser.flush()
                last_send = time.monotonic()
            buffer += ser.read(512)
            while b"\n" in buffer:
                raw, buffer = buffer.split(b"\n", 1)
                text = raw.decode("utf-8", "replace").strip()
                for prefix in answers:
                    if text.startswith(prefix):
                        return prefix, text[len(prefix):]
            if len(buffer) > 4096:
                buffer = buffer[-1024:]
    return None


def probe(port: str) -> dict[str, Any] | None:
    """Asks the board who it is. None = no Azra firmware answered."""
    answer = exchange(port, "AZRA?", ("AZRA:",), PROBE_SECONDS, 0.7)
    if not answer:
        return None
    try:
        hello = json.loads(answer[1])
    except ValueError:
        return None
    return hello if isinstance(hello, dict) else None


@dataclass
class PortState:
    port: str
    vid: int
    pid: int
    chip: str
    serial_number: str | None
    description: str
    state: str = "probing"  # probing | azra | unknown | busy | working
    hello: dict[str, Any] | None = None
    job: dict[str, Any] | None = None
    checked_at: float = 0.0
    busy_thread: threading.Thread | None = field(default=None, repr=False)

    def public(self) -> dict[str, Any]:
        return {
            "port": self.port,
            "vid": f"{self.vid:04X}",
            "pid": f"{self.pid:04X}",
            "chip": self.chip,
            "serial_number": self.serial_number,
            "description": self.description,
            "state": self.state,
            "hello": self.hello,
            "job": self.job,
            "checked_at": int(self.checked_at),
        }


class Agent:
    def __init__(self, config: dict[str, Any]):
        self.config = config
        self.agent_id: str = config["agent_id"]
        self.base = f"{TOPIC_ROOT}/{self.agent_id}"
        self.ports: dict[str, PortState] = {}
        self.lock = threading.RLock()
        self.publish_needed = threading.Event()
        self.firmware_dir = Path(os.environ.get("LOCALAPPDATA", app_dir())) / "AzraAgent" / "firmware"
        self.firmware_dir.mkdir(parents=True, exist_ok=True)
        # Installs on several ports run at the same time; only one of them
        # downloads and writes the shared firmware file, the others reuse it.
        self.firmware_lock = threading.Lock()
        self.mqtt = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2, client_id=f"{self.agent_id}-{os.urandom(4).hex()}")
        self.mqtt.username_pw_set(self.agent_id, config["token"])
        self.mqtt.will_set(f"{self.base}/status", "offline", qos=1, retain=True)
        self.mqtt.on_connect = self.on_connect
        self.mqtt.on_message = self.on_message
        self.mqtt.on_disconnect = lambda *a: log.warning("MQTT terputus; mencoba lagi...")
        self.mqtt.reconnect_delay_set(1, 30)

    # ---------- MQTT ----------
    def on_connect(self, client, userdata, flags, reason_code, properties=None):
        if reason_code.is_failure:
            log.error("MQTT ditolak: %s (token agent salah atau agent dihapus di website?)", reason_code)
            return
        log.info("Terhubung ke broker %s:%s sebagai %s", self.config["broker_host"], self.config["broker_port"], self.agent_id)
        client.publish(f"{self.base}/status", "online", qos=1, retain=True)
        client.subscribe(f"{self.base}/cmd", qos=1)
        self.publish_needed.set()

    def on_message(self, client, userdata, message):
        try:
            command = json.loads(message.payload.decode("utf-8"))
        except ValueError:
            log.warning("Perintah bukan JSON; diabaikan")
            return
        if not isinstance(command, dict):
            return
        threading.Thread(target=self.handle_command, args=(command,), daemon=True).start()

    def publish_ports(self) -> None:
        with self.lock:
            ports = [p.public() for p in sorted(self.ports.values(), key=lambda p: p.port)]
        payload = {
            "ports": ports,
            "agent": {"version": AGENT_VERSION, "host": os.environ.get("COMPUTERNAME", ""), "at": int(time.time())},
        }
        self.mqtt.publish(f"{self.base}/ports", json.dumps(payload), qos=1, retain=True)

    def changed(self) -> None:
        self.publish_needed.set()

    # ---------- port list ----------
    def scan(self) -> None:
        seen: dict[str, Any] = {}
        for info in list_ports.comports():
            name = chip_name(info.vid, info.pid)
            if name:
                seen[info.device] = (info, name)

        with self.lock:
            for port in list(self.ports):
                if port not in seen:
                    log.info("%s dicabut", port)
                    del self.ports[port]
                    self.changed()
            for port, (info, name) in seen.items():
                if port not in self.ports:
                    log.info("%s terdeteksi (%s)", port, name)
                    self.ports[port] = PortState(port, info.vid, info.pid, name, info.serial_number, info.description or "")
                    self.changed()
                state = self.ports[port]
                if state.busy_thread and state.busy_thread.is_alive():
                    continue
                age = time.time() - state.checked_at
                due = (
                    state.state == "probing"
                    or (state.state == "busy" and age >= RETRY_BUSY_SECONDS)
                    or (state.state == "azra" and age >= REPROBE_AZRA_SECONDS)
                )
                if due:
                    self.start_worker(state, self.do_probe)

    def start_worker(self, state: PortState, target, *args) -> bool:
        with self.lock:
            if state.busy_thread and state.busy_thread.is_alive():
                return False
            thread = threading.Thread(target=target, args=(state, *args), daemon=True)
            state.busy_thread = thread
            thread.start()
            return True

    def still_plugged(self, state: PortState) -> bool:
        with self.lock:
            return self.ports.get(state.port) is state

    def do_probe(self, state: PortState) -> None:
        try:
            hello = probe(state.port)
            new_state = "azra" if hello else "unknown"
        except (serial.SerialException, OSError) as e:
            hello, new_state = state.hello, "busy"
            log.info("%s sedang dipakai program lain (%s)", state.port, e.__class__.__name__)
        with self.lock:
            if not self.still_plugged(state):
                return
            if (new_state, hello) != (state.state, state.hello):
                self.changed()
            state.state, state.hello, state.checked_at = new_state, hello, time.time()

    # ---------- commands ----------
    def handle_command(self, command: dict[str, Any]) -> None:
        kind = command.get("cmd")
        port = str(command.get("port", ""))
        with self.lock:
            state = self.ports.get(port)
        if not state:
            log.warning("Perintah %s untuk %s, tapi port itu tidak ada", kind, port)
            return
        if kind == "probe":
            with self.lock:
                state.state = "probing"
            self.changed()
            return
        if kind not in ("install", "provision"):
            log.warning("Perintah tidak dikenal: %s", kind)
            return
        settings = command.get("settings")
        if not isinstance(settings, dict) or not settings.get("wifi_ssid") or not settings.get("mqtt_host"):
            self.set_job(state, kind, "error", 0, "Pengaturan Wi-Fi/server dari website kosong", ok=False)
            return
        # Never overwrite an adopted board unless the admin confirmed it.
        if kind == "install" and state.hello and state.hello.get("adopted") and not command.get("force"):
            self.set_job(state, kind, "error", 0, "Papan sudah diadopsi; konfirmasi dulu di website", ok=False)
            return
        with self.lock:
            running = state.job and state.job.get("ok") is None and state.state == "working"
        if running:
            # The website already shows the running job and its progress.
            log.warning("%s sedang dipasang; perintah %s diabaikan", port, kind)
            return
        # Tell the website at once that the command arrived.
        self.set_job(state, kind, "queued", 0, "Perintah diterima...")
        # The port may be in the middle of a routine check (a few seconds):
        # wait for it instead of dropping the admin's click.
        if not self.wait_until_free(state, PROBE_SECONDS + 3) or not self.start_worker(state, self.run_job, kind, command):
            log.warning("%s sibuk; perintah %s tidak dijalankan", port, kind)
            self.set_job(state, kind, "error", 0, "Port sedang dipakai agent; coba lagi", ok=False)

    def wait_until_free(self, state: PortState, seconds: float) -> bool:
        deadline = time.monotonic() + seconds
        while True:
            with self.lock:
                thread = state.busy_thread
            if not thread or not thread.is_alive():
                return True
            if time.monotonic() >= deadline:
                return False
            thread.join(0.2)

    def set_job(self, state: PortState, kind: str, step: str, progress: float, message: str, ok: bool | None = None) -> None:
        with self.lock:
            state.job = {
                "kind": kind,
                "step": step,
                "progress": round(progress, 1),
                "message": message,
                "ok": ok,
                "at": int(time.time()),
            }
        self.changed()

    def run_job(self, state: PortState, kind: str, command: dict[str, Any]) -> None:
        with self.lock:
            state.state = "working"
        try:
            if kind == "install":
                firmware = self.fetch_firmware(state, command.get("firmware") or {})
                self.flash(state, firmware, bool(command.get("erase")))
            self.set_job(state, kind, "provision", 100 if kind == "install" else 0, "Mengirim pengaturan Wi-Fi dan server...")
            time.sleep(1.5)
            answer = exchange(
                state.port,
                "AZRA-SET:" + json.dumps(command["settings"], separators=(",", ":")),
                ("AZRA-OK:", "AZRA-ERR:"),
                PROVISION_SECONDS,
                2.0,
            )
            if not answer:
                raise RuntimeError("Papan tidak menjawab lewat USB (firmware lama? coba Pasang ulang)")
            if answer[0] == "AZRA-ERR:":
                raise RuntimeError("Papan menolak pengaturan: " + answer[1])
            self.set_job(state, kind, "verify", 100, "Papan restart...")
            time.sleep(3)
            hello = probe(state.port)
            with self.lock:
                state.hello, state.checked_at = hello, time.time()
                state.state = "azra" if hello else "unknown"
            code = (hello or {}).get("code", "")
            self.set_job(state, kind, "done", 100, f"Selesai. Kode adopsi {code}" if code else "Selesai", ok=True)
            log.info("%s %s selesai (MAC %s)", state.port, kind, (hello or {}).get("mac"))
        except Exception as e:  # report every failure to the website
            log.error("%s %s gagal: %s", state.port, kind, e)
            with self.lock:
                state.state = "probing"
            self.set_job(state, kind, "error", 0, str(e), ok=False)

    def fetch_firmware(self, state: PortState, firmware: dict[str, Any]) -> Path:
        sha = str(firmware.get("sha256", "")).lower()
        if not re.fullmatch(r"[0-9a-f]{64}", sha):
            raise RuntimeError("Website tidak mengirim checksum firmware")
        path = self.firmware_dir / f"azra-{sha}.bin"
        with self.firmware_lock:
            if path.exists() and hashlib.sha256(path.read_bytes()).hexdigest() == sha:
                return path
            return self.download_firmware(state, firmware, sha, path)

    def download_firmware(self, state: PortState, firmware: dict[str, Any], sha: str, path: Path) -> Path:
        self.set_job(state, "install", "download", 0, f"Mengunduh firmware {firmware.get('version', '')}...")
        url = self.config["website_url"].rstrip("/") + "/agent-api/firmware"
        request = urllib.request.Request(url, headers={"Authorization": f"Bearer {self.config['token']}", "X-Agent-Id": self.agent_id})
        with urllib.request.urlopen(request, timeout=60) as response:
            data = response.read()
        if hashlib.sha256(data).hexdigest() != sha:
            raise RuntimeError("Firmware yang diunduh tidak cocok dengan checksum")
        tmp = path.with_suffix(".part")
        tmp.write_bytes(data)
        tmp.replace(path)
        return path

    def esptool_command(self) -> list[str]:
        for candidate in esptool_candidates(str(self.config.get("esptool") or "")):
            if candidate and Path(candidate).is_file():
                return [candidate]
        raise RuntimeError("esptool.exe tidak ditemukan; taruh di folder agent atau pasang PlatformIO")

    def flash(self, state: PortState, firmware: Path, erase: bool) -> None:
        args = self.esptool_command() + [
            "--chip", "esp32", "--port", state.port, "--baud", FLASH_BAUD,
            "--before", "default-reset", "--after", "hard-reset",
            "write-flash",
        ]
        if erase:
            args.append("--erase-all")
        args += ["0x0", str(firmware)]
        self.set_job(state, "install", "flash", 0, "Menghapus flash..." if erase else "Menulis firmware...")
        creation = subprocess.CREATE_NO_WINDOW if os.name == "nt" else 0
        process = subprocess.Popen(
            args, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, creationflags=creation,
        )
        tail: list[str] = []
        chunk = b""
        last_report = 0.0
        last_output = [time.monotonic()]
        timed_out: list[str] = []
        started = time.monotonic()

        def watchdog() -> None:
            # esptool must never hang the job: kill it when it goes silent or
            # takes far longer than a flash ever does.
            while process.poll() is None:
                now = time.monotonic()
                if now - last_output[0] > FLASH_SILENT_SECONDS:
                    timed_out.append(f"esptool tidak ada kabar {FLASH_SILENT_SECONDS} detik")
                elif now - started > FLASH_MAX_SECONDS:
                    timed_out.append(f"lebih dari {FLASH_MAX_SECONDS} detik")
                if timed_out:
                    process.kill()
                    return
                time.sleep(1)

        threading.Thread(target=watchdog, daemon=True).start()
        assert process.stdout
        while True:
            byte = process.stdout.read(1)
            if not byte:
                break
            last_output[0] = time.monotonic()
            if byte not in (b"\r", b"\n"):
                chunk += byte
                continue
            text = chunk.decode("utf-8", "replace").strip()
            chunk = b""
            if not text:
                continue
            tail = (tail + [text])[-5:]
            match = re.search(r"(\d+(?:\.\d+)?)\s?%", text)
            if match and "Writing" in text and time.monotonic() - last_report > 0.5:
                last_report = time.monotonic()
                self.set_job(state, "install", "flash", float(match.group(1)), "Menulis firmware...")
            elif "Erasing" in text and time.monotonic() - last_report > 0.5:
                last_report = time.monotonic()
                self.set_job(state, "install", "flash", 0, "Menghapus flash...")
        process.stdout.close()
        if process.wait() != 0:
            if timed_out:
                raise RuntimeError(f"Flash dihentikan: {timed_out[0]}. Cabut-colok papan lalu Pasang ulang")
            reason = next((t for t in reversed(tail) if "rror" in t or "ailed" in t), tail[-1] if tail else "")
            raise RuntimeError(f"Flash gagal: {reason}")
        log.info("%s firmware ditulis", state.port)

    # ---------- main loop ----------
    def idle(self) -> bool:
        with self.lock:
            return not any(p.busy_thread and p.busy_thread.is_alive() for p in self.ports.values())

    def stop(self) -> None:
        try:
            if self.mqtt.is_connected():
                self.mqtt.publish(f"{self.base}/status", "offline", qos=1, retain=True).wait_for_publish(3)
            self.mqtt.disconnect()
        except Exception:
            pass
        self.mqtt.loop_stop()

    def run(self, store: ConfigStore | None = None) -> dict[str, Any] | None:
        """Runs until a newer agent.json shows up in Downloads; returns it.
        Without a store (config given on the command line) it never returns."""
        self.mqtt.connect_async(self.config["broker_host"], int(self.config.get("broker_port", 1883)), keepalive=30)
        self.mqtt.loop_start()
        last_scan = 0.0
        last_config_check = time.monotonic()
        while True:
            if time.monotonic() - last_scan >= SCAN_SECONDS:
                last_scan = time.monotonic()
                try:
                    self.scan()
                except Exception:
                    log.exception("Gagal membaca daftar port")
            # A re-issued token is picked up between jobs, never mid-flash.
            if store and time.monotonic() - last_config_check >= CONFIG_CHECK_SECONDS and self.idle():
                last_config_check = time.monotonic()
                try:
                    newer = store.check_newer(self.config)
                except Exception as e:
                    newer = None
                    log.warning("Gagal memeriksa agent.json baru: %s", e)
                if newer:
                    log.info("Konfigurasi baru (%s); menyambung ulang ke broker", newer["agent_id"])
                    self.stop()
                    return newer
            # At most ~3 snapshots a second, however busy the jobs are.
            if self.publish_needed.is_set() and self.mqtt.is_connected():
                self.publish_needed.clear()
                self.publish_ports()
            time.sleep(0.3)


def esptool_candidates(configured: str) -> list[str]:
    """Where esptool may be: the config, beside the program, the built kit
    (dist), PlatformIO's copy, then PATH."""
    profile = os.environ.get("USERPROFILE") or str(Path.home())
    return [
        configured,
        str(app_dir() / "esptool.exe"),
        str(app_dir() / "dist" / "azra-usb-agent" / "esptool.exe"),
        str(Path(profile) / ".platformio" / "packages" / "tool-esptool" / "esptool.exe"),
        shutil.which("esptool") or "",
        shutil.which("esptool.exe") or "",
    ]


def option(args: list[str], name: str) -> str | None:
    """Value of `--name value` or `--name=value`."""
    for i, arg in enumerate(args):
        if arg == name and i + 1 < len(args):
            return args[i + 1]
        if arg.startswith(name + "="):
            return arg[len(name) + 1:]
    return None


def process_alive(pid: int) -> bool:
    """True while process `pid` runs. Never signals it (on Windows os.kill
    would terminate it)."""
    if os.name == "nt":
        import ctypes

        kernel32 = ctypes.windll.kernel32
        handle = kernel32.OpenProcess(0x1000, False, pid)  # PROCESS_QUERY_LIMITED_INFORMATION
        if not handle:
            return False
        try:
            code = ctypes.c_ulong()
            if not kernel32.GetExitCodeProcess(handle, ctypes.byref(code)):
                return True
            return code.value == 259  # STILL_ACTIVE
        finally:
            kernel32.CloseHandle(handle)
    try:
        os.kill(pid, 0)
        return True
    except PermissionError:
        return True
    except OSError:
        return False


def run_local(args: list[str]) -> int:
    """Local mode: started by `php artisan usb:watch` on the website's own PC
    with a config it wrote. Foreground, logs to the console only."""
    fmt = "%(asctime)s %(levelname)s %(message)s"
    if sys.stdout is not None:
        logging.basicConfig(level=logging.INFO, format=fmt, stream=sys.stdout)
    else:  # windowed exe: no console to write to
        logging.basicConfig(level=logging.INFO, format=fmt, filename=str(app_dir() / "agent-local.log"), encoding="utf-8")
    path = option(args, "--config")
    if not path:
        log.error("Mode lokal butuh --config <file>")
        return 2
    config = read_config(Path(path))
    if not config:
        log.error("%s tidak ada atau bukan konfigurasi agent yang valid", path)
        return 1
    parent = option(args, "--parent-pid")
    parent_pid = int(parent) if parent and parent.isdigit() else None
    agent = Agent(config)
    if parent_pid:
        def watch_parent() -> None:
            # The website command was closed without Ctrl+C: do not keep the
            # COM ports busy on our own.
            while process_alive(parent_pid):
                time.sleep(2)
            log.info("Proses website (%s) berhenti; agent berhenti juga", parent_pid)
            agent.stop()
            os._exit(0)

        threading.Thread(target=watch_parent, daemon=True).start()
    log.info("RS Azra USB agent %s mulai, mode lokal (%s)", AGENT_VERSION, config["agent_id"])
    try:
        agent.run()
    except KeyboardInterrupt:
        log.info("Dihentikan")
        agent.stop()
    return 0


def wait_for_config(store: ConfigStore) -> dict[str, Any]:
    """Finds agent.json; without one, waits for it in Downloads."""
    announced = 0.0
    while True:
        try:
            found = store.load()
        except OSError as e:
            found = None
            log.error("%s", e)
        if found:
            return found.config
        if time.monotonic() - announced >= 300:
            announced = time.monotonic()
            log.info("Menunggu agent.json dari website (klik Buat agent di halaman Pasang via USB); "
                     "file di folder Downloads diambil otomatis")
        time.sleep(CONFIG_CHECK_SECONDS)


def setup_logging() -> None:
    handler = logging.handlers.RotatingFileHandler(app_dir() / "agent.log", maxBytes=1_000_000, backupCount=2, encoding="utf-8")
    handlers: list[logging.Handler] = [handler]
    if sys.stdout is not None:
        handlers.append(logging.StreamHandler(sys.stdout))
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s", handlers=handlers)


def main() -> None:
    args = sys.argv[1:]
    mode = installer.decide_mode(args, bool(getattr(sys, "frozen", False)), installer.is_system_account())
    if mode == "local":
        raise SystemExit(run_local(args))
    if mode == "install":
        raise SystemExit(installer.install())
    if mode == "uninstall":
        raise SystemExit(installer.uninstall())
    setup_logging()
    if mode == "config-file":
        # Explicit file (testing): used as is, no Downloads pickup.
        config = read_config(Path(args[0]))
        if not config:
            log.error("%s tidak ada atau bukan agent.json yang valid", args[0])
            raise SystemExit(1)
        log.info("RS Azra USB agent %s mulai (%s)", AGENT_VERSION, config["agent_id"])
        Agent(config).run()
        return
    store = ConfigStore()
    config = wait_for_config(store)
    while True:
        log.info("RS Azra USB agent %s mulai (%s)", AGENT_VERSION, config["agent_id"])
        config = Agent(config).run(store) or config


if __name__ == "__main__":
    main()
