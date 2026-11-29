"""Guided install guard and resume checks without touching a host database."""

import getpass
import json
import os
import secrets
import select
import subprocess
import tempfile
import termios
import time
import warnings
from pathlib import Path
from types import SimpleNamespace
import unittest
from unittest.mock import Mock, patch

import sys
sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))
from first_install_local import InstallStop, LocalInstall, SNAPSHOT, digest, verify_sources


class InstallTests(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name).resolve()
        self.install = LocalInstall(SimpleNamespace(ROOT=self.root), sys.executable, "composer")
        self.install.folder.mkdir(parents=True, mode=0o700)
        self.install.runtime_identity = Mock()
        self.install.run = Mock()
        self.install.save = Mock()
        self.install.artisan = Mock()
        self.install.client = self.install.folder / "client.cnf"
        self.install.tables = Mock(return_value=[])
        migrations = self.root / "database/migrations"
        migrations.mkdir(parents=True)
        self.names = [f"migration_{number:02}" for number in range(72)]
        for name in self.names:
            (migrations / f"{name}.php").touch()

    def test_resumed_pin_rejects_manifest_and_source_changes(self):
        source = self.root / "test.php"
        source.write_bytes(b"first")
        entries = {f"database/migrations/{name}.php": digest(b"") for name in self.names}
        entries["test.php"] = digest(source.read_bytes())
        manifest = self.root / "SOURCE_SHA256.json"
        manifest.write_text(json.dumps(entries))
        expected = digest(manifest.read_bytes())
        verify_sources(self.root, expected)
        source.write_bytes(b"changed")
        with self.assertRaisesRegex(InstallStop, "Source changed"):
            verify_sources(self.root, expected)
        manifest.write_text("{}")
        with self.assertRaisesRegex(InstallStop, "manifest changed"):
            verify_sources(self.root, expected)

    def test_failed_snapshot_is_never_a_migration_candidate(self):
        backups = self.root / "DB_BACKUPS"
        backups.mkdir()
        self.install.run.side_effect = InstallStop("FAILED", "Native dump failed")
        with self.assertRaisesRegex(InstallStop, "Native dump failed"):
            self.install.snapshot(needed=True)
        self.assertFalse((backups / SNAPSHOT).exists())
        self.assertNotIn("snapshot", self.install.state)
        self.install.artisan.assert_not_called()

    def test_missing_or_modified_recorded_snapshot_blocks(self):
        backups = self.root / "DB_BACKUPS"
        backups.mkdir(mode=0o700)
        self.install.state["snapshot"] = digest(b"expected")
        for content in (None, b"changed"):
            if content is not None:
                snapshot = backups / SNAPSHOT
                snapshot.write_bytes(content)
                snapshot.chmod(0o600)
            with self.assertRaisesRegex(InstallStop, "snapshot is missing, unsafe or changed"):
                self.install.verify_snapshot()

    def test_failed_migration_can_retry_on_proven_empty_schema(self):
        self.install.verify_snapshot = Mock()
        self.install.artisan.side_effect = [InstallStop("FAILED", "migration command failed"), ""]
        self.install.sql = Mock(return_value=self.names)
        with self.assertRaisesRegex(InstallStop, "migration command failed"):
            self.install.migrate([])
        self.assertTrue(self.install.state["migration_started"])
        self.install.migrate([])
        self.assertEqual(self.install.artisan.call_count, 2)

    def test_populated_or_partial_schema_never_replays_migrations(self):
        self.install.sql = Mock(return_value=self.names[:1])
        for started in (False, True):
            self.install.state["migration_started"] = started
            with self.assertRaisesRegex(InstallStop, "incomplete or the schema was already populated"):
                self.install.migrate(["migrations"])
        self.install.artisan.assert_not_called()

    def test_completed_migrations_are_not_repeated(self):
        self.install.state["migration_started"] = True
        self.install.sql = Mock(return_value=self.names)
        self.install.migrate(["migrations"])
        self.install.artisan.assert_not_called()

    def test_existing_environment_and_key_are_preserved(self):
        path = self.root / ".env"
        path.write_bytes(b"APP_KEY=private-existing-key\n")
        original = path.read_bytes()
        with self.assertRaisesRegex(InstallStop, "existing .env or APP_KEY"):
            self.install.configuration()
        self.assertEqual(path.read_bytes(), original)
        self.install.run.assert_not_called()

    def test_enrollment_must_match_the_exact_reviewed_manifest(self):
        pin = self.root / "record.json"
        self.install.manifest = Mock(return_value=b"expected instance")
        self.install.wizard.enrollment_check = Mock(return_value=("PASS_RECORD_ONLY", "reviewed"))
        pin.write_bytes(b"other instance")
        with self.assertRaisesRegex(InstallStop, "does not match the reviewed instance"):
            self.install.verify_enrollment(pin)
        self.install.wizard.enrollment_check.return_value = ("NOT_READY", "missing")
        with self.assertRaisesRegex(InstallStop, "does not match the reviewed instance"):
            self.install.verify_enrollment(self.root / "missing")


    def test_password_prompt_refuses_echo_fallback(self):
        def unavailable(*args):
            warnings.warn("Terminal echo could not be disabled", getpass.GetPassWarning)
            self.fail("A fallback must stop before reading password input.")

        with patch("builtins.input", return_value="fixture"), patch("getpass.getpass", side_effect=unavailable):
            with self.assertRaisesRegex(InstallStop, "Terminal echo cannot be disabled") as stopped:
                self.install.bootstrap_first_admin()
        self.assertEqual(stopped.exception.status, "ACTION_REQUIRED")
        self.install.run.assert_not_called()

    def test_password_mismatch_stops_before_artisan(self):
        with patch("builtins.input", return_value="fixture"), patch("getpass.getpass", side_effect=["one", "two"]):
            with self.assertRaisesRegex(InstallStop, "Passwords did not match"):
                self.install.bootstrap_first_admin()
        self.install.run.assert_not_called()

    def run_bootstrap_pty(self) -> bytes:
        prompts = (
            ("Administrator name: ", "Install QA"),
            ("Administrator username: ", "ptyadmin"),
            ("Administrator email: ", "ptyadmin@example.invalid"),
            ("Installation country ISO2 code: ", "TR"),
            ("Installation country name: ", "Türkiye"),
            ("Installation fiat currency code (TRY, USD or EUR): ", "TRY"),
        )
        password = "Qa-" + secrets.token_hex(24)
        expected_args = [
            "app:admin-bootstrap", "--name=Install QA", "--username=ptyadmin",
            "--email=ptyadmin@example.invalid", "--country-code=TR", "--country-name=Türkiye",
            "--currency-code=TRY", "--password-stdin", "--no-interaction",
        ]
        (self.root / "artisan").write_text(
            "import hashlib, pathlib, sys\n"
            f"assert sys.argv[1:] == {expected_args!r}\n"
            f"assert hashlib.sha256(sys.stdin.buffer.read()).hexdigest() == {digest((password + chr(10)).encode())!r}\n"
            "pathlib.Path('stdin-verified').write_text('PASS')\n"
        )
        child_code = (
            "import sys; from pathlib import Path; from types import SimpleNamespace; "
            "sys.path.insert(0, sys.argv[1]); from first_install_local import LocalInstall; "
            "LocalInstall(SimpleNamespace(ROOT=Path.cwd()), sys.executable, 'composer').bootstrap_first_admin(); "
            "print('PASS: first-admin password handed to Artisan through stdin', flush=True)"
        )
        parent, terminal = os.openpty()
        transcript = bytearray()
        position = 0

        def read_until(marker: bytes) -> None:
            nonlocal position
            deadline = time.monotonic() + 10
            while (index := transcript.find(marker, position)) == -1:
                remaining = deadline - time.monotonic()
                self.assertGreater(remaining, 0, "Timed out waiting for the terminal prompt.")
                readable, _, _ = select.select([parent], [], [], remaining)
                self.assertTrue(readable, "Expected terminal output was not received.")
                trace = os.read(parent, 4096)
                self.assertTrue(trace, "Terminal closed before the expected prompt.")
                transcript.extend(trace)
            position = index + len(marker)

        try:
            echo = termios.tcgetattr(terminal)[3] & termios.ECHO
            self.assertTrue(echo, "The PTY starts with echo enabled.")
            with subprocess.Popen(
                [sys.executable, "-B", "-c", child_code, str(Path(__file__).resolve().parents[2] / "scripts")],
                cwd=self.root, stdin=terminal, stdout=terminal, stderr=terminal, start_new_session=True,
            ) as child:
                try:
                    for prompt, value in prompts:
                        read_until(prompt.encode())
                        os.write(parent, (value + "\n").encode())
                    for prompt in (b"Password (minimum 12 characters): ", b"Confirm password: "):
                        read_until(prompt)
                        self.assertFalse(termios.tcgetattr(terminal)[3] & termios.ECHO,
                                         "Echo is off before the password prompt appears.")
                        os.write(parent, (password + "\n").encode())
                    read_until(b"PASS: first-admin password handed to Artisan through stdin")
                    self.assertEqual(child.wait(timeout=10), 0)
                    self.assertEqual(termios.tcgetattr(terminal)[3] & termios.ECHO, echo)
                    while select.select([parent], [], [], 0)[0]:
                        transcript.extend(os.read(parent, 4096))
                finally:
                    if child.poll() is None:
                        child.kill()
        finally:
            os.close(terminal)
            os.close(parent)

        # A failure must never print or save a transcript that contains the credential.
        self.assertFalse(password.encode() in transcript, "The synthetic password was echoed.")
        self.assertEqual((self.root / "stdin-verified").read_text(), "PASS")
        return bytes(transcript)

    def test_password_is_not_echoed_on_immediate_pty_input(self):
        self.run_bootstrap_pty()
