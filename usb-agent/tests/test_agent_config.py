"""Config discovery of the USB agent. Temp folders only, no broker, no
real Downloads folder.
    .venv\Scripts\python.exe -m unittest discover -s tests
"""

import json
import os
import sys
import tempfile
import time
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from agent_config import ConfigStore, read_config, validate  # noqa: E402


def config(agent_id="agent-abc123", token="tok-1", **extra):
    data = {
        "agent_id": agent_id,
        "token": token,
        "broker_host": "127.0.0.1",
        "broker_port": 1883,
        "website_url": "http://127.0.0.1:8000",
        "esptool": "",
    }
    data.update(extra)
    return data


class ConfigStoreTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        root = Path(self.tmp.name)
        self.program_data = root / "ProgramData" / "AzraUsbAgent"
        self.local = root / "Local" / "AzraUsbAgent"
        self.exe_dir = root / "exe"
        self.downloads = root / "Users" / "ryan" / "Downloads"
        self.other_downloads = root / "Users" / "other" / "Downloads"
        for d in (self.exe_dir, self.downloads, self.other_downloads):
            d.mkdir(parents=True)
        self.restricted = []
        self.store = self.make_store()

    def tearDown(self):
        self.tmp.cleanup()

    def make_store(self, config_dirs=None):
        return ConfigStore(
            config_dirs=config_dirs or [self.program_data, self.local],
            download_dirs=[self.downloads, self.other_downloads, self.downloads / "missing"],
            exe_dir=self.exe_dir,
            restrict=self.restricted.append,
        )

    def write(self, path: Path, data, age: float = 0.0) -> Path:
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(data if isinstance(data, str) else json.dumps(data), encoding="utf-8")
        stamp = time.time() - age
        os.utime(path, (stamp, stamp))
        return path

    def installed(self):
        return json.loads((self.program_data / "agent.json").read_text(encoding="utf-8"))

    # ---- validation ----

    def test_validate_needs_the_website_keys(self):
        self.assertIsNotNone(validate(config()))
        for key in ("agent_id", "token", "broker_host", "website_url"):
            broken = config()
            broken[key] = ""
            self.assertIsNone(validate(broken), key)
            del broken[key]
            self.assertIsNone(validate(broken), key)
        self.assertIsNone(validate([1, 2]))
        self.assertIsNone(validate(config(agent_id="../../evil")))
        self.assertIsNone(validate(config(broker_port="abc")))

    def test_read_config_rejects_garbage_and_huge_files(self):
        self.assertIsNone(read_config(self.write(self.downloads / "agent.json", "{not json")))
        self.assertIsNone(read_config(self.write(self.downloads / "agent.json", "x" * 70000)))
        self.assertIsNone(read_config(self.downloads / "nothing.json"))

    # ---- startup ----

    def test_nothing_anywhere_returns_none(self):
        self.assertIsNone(self.store.load())

    def test_picks_newest_valid_download_and_deletes_it(self):
        self.write(self.downloads / "agent.json", config(token="old"), age=300)
        newest = self.write(self.downloads / "azra-usb-agent-pc-server (1).json", config(token="new"), age=10)
        self.write(self.other_downloads / "agent-notes.json", {"hello": "not a config"}, age=0)
        self.write(self.downloads / "random.json", config(token="ignored-name"), age=0)

        found = self.store.load()

        self.assertEqual(found.config["token"], "new")
        self.assertEqual(found.source, self.program_data / "agent.json")
        self.assertEqual(self.installed()["token"], "new")
        self.assertFalse(newest.exists())
        # Older copy is not applied later.
        self.assertIsNone(self.store.check_newer(found.config))
        self.assertEqual(self.installed()["token"], "new")
        self.assertEqual(self.restricted, [self.program_data])

    def test_other_users_downloads_are_scanned(self):
        source = self.write(self.other_downloads / "azra-usb-agent-pc.json", config(token="from-other"))
        self.assertEqual(self.store.load().config["token"], "from-other")
        self.assertFalse(source.exists())

    def test_installed_copy_is_used_without_downloads(self):
        self.write(self.program_data / "agent.json", config(token="installed"))
        found = self.store.load()
        self.assertEqual(found.config["token"], "installed")
        self.assertEqual(found.source, self.program_data / "agent.json")

    def test_agent_json_beside_exe_is_copied_and_kept(self):
        beside = self.write(self.exe_dir / "agent.json", config(token="beside"))
        found = self.store.load()
        self.assertEqual(found.config["token"], "beside")
        self.assertEqual(self.installed()["token"], "beside")
        self.assertTrue(beside.exists())
        # Second start: same file, nothing changes.
        self.assertEqual(self.store.load().config["token"], "beside")

    def test_newer_beside_exe_replaces_installed_but_older_does_not(self):
        self.write(self.program_data / "agent.json", config(token="installed"), age=100)
        self.write(self.exe_dir / "agent.json", config(token="older"), age=500)
        self.assertEqual(self.store.load().config["token"], "installed")
        self.write(self.exe_dir / "agent.json", config(token="newer"), age=0)
        self.assertEqual(self.store.load().config["token"], "newer")

    def test_download_older_than_installed_is_ignored(self):
        self.write(self.program_data / "agent.json", config(token="installed"), age=10)
        stale = self.write(self.downloads / "agent.json", config(token="stale"), age=1000)
        self.assertEqual(self.store.load().config["token"], "installed")
        self.assertTrue(stale.exists())

    def test_falls_back_to_local_appdata_when_program_data_is_not_writable(self):
        blocker = Path(self.tmp.name) / "ProgramData"
        blocker.write_text("a file, so the folder cannot be made", encoding="utf-8")
        self.write(self.downloads / "agent.json", config(token="t"))
        found = self.store.load()
        self.assertEqual(found.source, self.local / "agent.json")
        # And it is found there on the next start.
        self.assertEqual(self.make_store().load().source, self.local / "agent.json")

    def test_esptool_from_a_download_is_dropped(self):
        self.write(self.downloads / "agent.json", config(esptool=r"C:\Users\x\evil.exe"))
        found = self.store.load()
        self.assertNotIn("esptool", found.config)
        self.assertNotIn("esptool", self.installed())

    # ---- while running ----

    def test_check_newer_returns_a_reissued_token(self):
        current = self.store.load() or None
        self.assertIsNone(current)
        self.write(self.downloads / "agent.json", config(token="first"), age=60)
        current = self.store.load().config
        self.assertIsNone(self.store.check_newer(current))

        self.write(self.downloads / "azra-usb-agent-pc.json", config(token="second"))
        newer = self.store.check_newer(current)
        self.assertEqual(newer["token"], "second")
        self.assertEqual(self.installed()["token"], "second")
        self.assertEqual(list(self.downloads.iterdir()), [])

    def test_check_newer_same_identity_does_not_reconnect(self):
        self.write(self.downloads / "agent.json", config(), age=60)
        current = self.store.load().config
        self.write(self.downloads / "agent (1).json", config())
        self.assertIsNone(self.store.check_newer(current))
        self.assertEqual(list(self.downloads.iterdir()), [])

    def test_undeletable_download_is_not_applied_again(self):
        self.write(self.downloads / "agent.json", config(token="a"), age=60)
        current = self.store.load().config
        source = self.write(self.downloads / "azra-usb-agent-pc.json", config(token="b"))
        real_unlink = Path.unlink

        def refuse(path, *args, **kwargs):
            if path == source:
                raise PermissionError("locked")
            return real_unlink(path, *args, **kwargs)

        Path.unlink = refuse
        try:
            self.assertEqual(self.store.check_newer(current)["token"], "b")
            # Installed copy now has the same time as the stuck file.
            self.assertIsNone(self.store.check_newer({**current, "token": "b"}))
        finally:
            Path.unlink = real_unlink
        self.assertTrue(source.exists())

    def test_token_is_never_logged(self):
        with self.assertLogs("azra-agent", level="INFO") as logs:
            self.write(self.downloads / "agent.json", config(token="super-secret-token"))
            self.store.load()
        self.assertFalse(any("super-secret-token" in line for line in logs.output))


if __name__ == "__main__":
    unittest.main()
