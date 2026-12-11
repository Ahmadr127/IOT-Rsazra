"""Commands from the website always get an answer, and a hanging esptool
never keeps a job running forever. No broker, serial port or board needed."""

import os
import sys
import tempfile
import threading
import time
import unittest
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import azra_agent  # noqa: E402
from azra_agent import Agent, PortState  # noqa: E402

SETTINGS = {"wifi_ssid": "RS-AZRA", "wifi_pass": "x", "mqtt_host": "server", "mqtt_port": 1883, "lobby_pass": "y"}


class AgentJobTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        patcher = mock.patch.dict(os.environ, {"LOCALAPPDATA": self.tmp.name})
        patcher.start()
        self.addCleanup(patcher.stop)
        self.addCleanup(self.tmp.cleanup)
        self.agent = Agent({"agent_id": "agent-test", "token": "t", "broker_host": "127.0.0.1", "website_url": "http://x"})
        self.state = PortState("COM7", 0x10C4, 0xEA60, "CP210x", None, "")
        self.state.state = "unknown"
        self.agent.ports["COM7"] = self.state
        self.jobs = []
        original = self.agent.set_job

        def record(state, kind, step, progress, message, ok=None):
            self.jobs.append((step, ok, message))
            original(state, kind, step, progress, message, ok)

        self.agent.set_job = record

    def test_command_is_acknowledged_and_waits_for_a_running_probe(self):
        probe_done = threading.Event()
        self.agent.start_worker(self.state, lambda s: probe_done.wait(1.0))
        started = []
        self.agent.run_job = lambda state, kind, command: started.append(kind)

        self.agent.handle_command({"cmd": "install", "port": "COM7", "settings": SETTINGS})

        self.assertEqual(("queued", None), self.jobs[0][:2])
        self.assertTrue(probe_done.is_set() or not self.state.busy_thread.is_alive())
        self.state.busy_thread.join(2)
        self.assertEqual(["install"], started)

    def test_port_that_stays_busy_reports_an_error(self):
        stop = threading.Event()
        self.addCleanup(stop.set)
        self.agent.start_worker(self.state, lambda s: stop.wait(5))
        with mock.patch.object(azra_agent, "PROBE_SECONDS", -2.5):
            self.agent.handle_command({"cmd": "install", "port": "COM7", "settings": SETTINGS})

        self.assertEqual(("error", False), self.jobs[-1][:2])

    def test_silent_esptool_is_killed_and_reported(self):
        fake = Path(self.tmp.name) / "fake_esptool.py"
        fake.write_text("import time\nprint('Connecting...', flush=True)\ntime.sleep(30)\n")
        self.agent.esptool_command = lambda: [sys.executable, str(fake)]
        firmware = Path(self.tmp.name) / "fw.bin"
        firmware.write_bytes(b"\xff")

        began = time.monotonic()
        with mock.patch.object(azra_agent, "FLASH_SILENT_SECONDS", 1):
            with self.assertRaises(RuntimeError) as caught:
                self.agent.flash(self.state, firmware, erase=False)

        self.assertLess(time.monotonic() - began, 10)
        self.assertIn("Flash dihentikan", str(caught.exception))

    def test_two_ports_installing_at_once_download_the_firmware_once(self):
        import hashlib

        data = b"\xe9firmware" * 100
        sha = hashlib.sha256(data).hexdigest()
        downloads = []

        class Response:
            def __enter__(self):
                downloads.append(1)
                time.sleep(0.2)  # long enough for the other port to arrive meanwhile
                return self

            def __exit__(self, *args):
                return False

            def read(self):
                return data

        other = PortState("COM8", 0x10C4, 0xEA60, "CP210x", None, "")
        self.agent.ports["COM8"] = other
        paths, errors = [], []

        def fetch(state):
            try:
                paths.append(self.agent.fetch_firmware(state, {"version": "2.4.1", "sha256": sha}))
            except Exception as error:  # noqa: BLE001 - the test reports it
                errors.append(error)

        with mock.patch.object(azra_agent.urllib.request, "urlopen", return_value=Response()):
            threads = [threading.Thread(target=fetch, args=(s,)) for s in (self.state, other)]
            for t in threads:
                t.start()
            for t in threads:
                t.join(5)

        self.assertEqual([], errors)
        self.assertEqual(1, len(downloads))
        self.assertEqual(1, len(set(paths)))
        self.assertEqual(data, paths[0].read_bytes())


if __name__ == "__main__":
    unittest.main()
