"""Local mode (php artisan usb:watch): options, config and esptool lookup.
No broker, serial port or board needed."""

import json
import os
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import azra_agent  # noqa: E402


class OptionTest(unittest.TestCase):
    def test_space_and_equals_forms(self):
        args = ["--local", "--config", "C:/a b/agent.json", "--parent-pid=42"]
        self.assertEqual(azra_agent.option(args, "--config"), "C:/a b/agent.json")
        self.assertEqual(azra_agent.option(args, "--parent-pid"), "42")
        self.assertIsNone(azra_agent.option(args, "--missing"))

    def test_own_process_is_alive(self):
        self.assertTrue(azra_agent.process_alive(os.getpid()))


class RunLocalTest(unittest.TestCase):
    def test_missing_config_option(self):
        self.assertEqual(azra_agent.run_local(["--local"]), 2)

    def test_invalid_config_file(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "agent.json"
            path.write_text(json.dumps({"agent_id": "agent-local"}), encoding="utf-8")
            self.assertEqual(azra_agent.run_local(["--local", "--config", str(path)]), 1)

    def test_valid_config_runs_agent_without_installing(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "agent.json"
            path.write_text(json.dumps({
                "agent_id": "agent-local", "token": "t", "broker_host": "127.0.0.1",
                "broker_port": 1883, "website_url": "http://127.0.0.1:8000",
            }), encoding="utf-8")
            with mock.patch.dict(os.environ, {"LOCALAPPDATA": tmp}), \
                    mock.patch.object(azra_agent.Agent, "run", side_effect=KeyboardInterrupt) as run, \
                    mock.patch.object(azra_agent.Agent, "stop") as stop, \
                    mock.patch.object(azra_agent.installer, "install") as install:
                self.assertEqual(azra_agent.run_local(["--local", "--config", str(path)]), 0)
            run.assert_called_once_with()
            stop.assert_called_once()
            install.assert_not_called()


class EsptoolTest(unittest.TestCase):
    def test_platformio_copy_is_a_candidate(self):
        with mock.patch.dict(os.environ, {"USERPROFILE": "C:/Users/x"}):
            candidates = azra_agent.esptool_candidates("")
        self.assertIn(str(Path("C:/Users/x") / ".platformio" / "packages" / "tool-esptool" / "esptool.exe"), candidates)

    def test_configured_path_comes_first(self):
        self.assertEqual(azra_agent.esptool_candidates("D:/tools/esptool.exe")[0], "D:/tools/esptool.exe")


if __name__ == "__main__":
    unittest.main()
