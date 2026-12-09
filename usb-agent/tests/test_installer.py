"""Which mode the agent starts in. Nothing is installed by these tests.
    .venv\Scripts\python.exe -m unittest discover -s tests
"""

import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import installer  # noqa: E402


class DecideModeTest(unittest.TestCase):
    def test_double_clicked_exe_installs(self):
        self.assertEqual(installer.decide_mode([], frozen=True, system=False), "install")

    def test_scheduled_task_as_system_runs(self):
        self.assertEqual(installer.decide_mode([], frozen=True, system=True), "run")

    def test_python_script_runs(self):
        self.assertEqual(installer.decide_mode([], frozen=False, system=False), "run")

    def test_flags(self):
        self.assertEqual(installer.decide_mode(["--run"], True, False), "run")
        self.assertEqual(installer.decide_mode(["--install"], True, True), "install")
        self.assertEqual(installer.decide_mode(["--uninstall"], True, False), "uninstall")
        self.assertEqual(installer.decide_mode(["C:/x/agent.json"], True, False), "config-file")

    def test_local_mode_never_installs(self):
        # Started by the website (php artisan usb:watch): even a double-click
        # style exe must not try to install itself.
        self.assertEqual(installer.decide_mode(["--local", "--config", "C:/x/a.json"], True, False), "local")
        self.assertEqual(installer.decide_mode(["--config=C:/x/a.json"], False, False), "local")


class CopyFilesTest(unittest.TestCase):
    def test_copies_exe_and_esptool_and_skips_same_file(self):
        with tempfile.TemporaryDirectory() as tmp:
            src, dst = Path(tmp) / "src", Path(tmp) / "dst"
            src.mkdir()
            (src / installer.EXE_NAME).write_bytes(b"exe")
            (src / "esptool.exe").write_bytes(b"tool")
            self.assertEqual(installer.copy_files(src, dst), [installer.EXE_NAME, "esptool.exe"])
            self.assertEqual((dst / "esptool.exe").read_bytes(), b"tool")
            # Double-clicking the installed exe itself copies nothing.
            self.assertEqual(installer.copy_files(dst, dst), [])


if __name__ == "__main__":
    unittest.main()
