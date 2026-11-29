#!/usr/bin/env python3
"""Read-only diagnostics and guided installation for a new local Rise instance."""
from __future__ import annotations

import argparse
import fcntl
import hashlib
import http.client
import json
import os
from pathlib import Path
import re
import shutil
import signal
import socket
import stat
import subprocess
import sys
import tempfile
import time

# Source-only verification must not create unmanifested Python cache files.
sys.dont_write_bytecode = True

ROOT = Path(__file__).resolve().parent.parent
MIN_PHP = (8, 4, 1)
INSTALL_RECEIPT = "storage/install-progress.json"
MANIFEST = "SOURCE_SHA256.json"
PHP_EXTENSIONS = (
    "dom", "exif", "fileinfo", "gd", "iconv", "intl", "json", "libxml",
    "mbstring", "openssl", "pcre", "pdo_mysql",
)
STORAGE_DIRS = (
    "storage/app/public",
    "storage/framework/cache/data",
    "storage/framework/sessions",
    "storage/framework/views",
    "storage/logs",
    "bootstrap/cache",
    "DB_BACKUPS",
)


def safe_call(args: list[str], timeout: int = 12) -> tuple[int, str]:
    """Bounded, no-shell, non-interactive READ-ONLY subprocess execution."""
    try:
        p = subprocess.run(args, cwd=ROOT, input="", capture_output=True,
                           text=True, timeout=timeout, check=False,
                           env={**os.environ, "COMPOSER_DISABLE_NETWORK": "1",
                                "PYTHONDONTWRITEBYTECODE": "1"})
        return p.returncode, p.stdout + "\n" + p.stderr
    except (OSError, subprocess.TimeoutExpired):
        return 127, ""


def source_check() -> tuple[str, str]:
    if (ROOT / ".git").exists():
        return "BLOCKED", "Export a clean source tree with git archive before verifying the manifest."
    if ((ROOT / "vendor").exists() or (ROOT / ".env").exists()
            or (ROOT / ".env.testing").exists()
            or any(p.is_symlink() or (p.is_file() and p.name != ".gitignore")
                   for part in STORAGE_DIRS for p in (ROOT / part).rglob("*"))):
        return "BLOCKED", "Runtime or environment files already exist. Retain the initial source verification receipt and keep your runtime files."
    manifest = ROOT / "SOURCE_SHA256.json"
    if not manifest.is_file() or manifest.is_symlink():
        return "BLOCKED", "SOURCE_SHA256.json is missing or a symbolic link. Use the manifest shipped with the source."
    rc, output = safe_call([sys.executable, str(ROOT / "scripts/verify-source-manifest.py"), "SOURCE_SHA256.json"], 35)
    if rc == 0 and "PASS:" in output:
        return "PASS", output.strip()
    return "BLOCKED", "Source paths or hashes could not be verified. Check the clean export and its official manifest."


def runtime_check(php: str, composer: str) -> tuple[str, dict]:
    report: dict = {"php": "NOT_RUN", "composer": "NOT_RUN", "composer_lock_platform": "NOT_RUN",
                    "mariadb": "NOT_RUN", "python": sys.version.split()[0], "missing_php_extensions": []}
    if hasattr(os, "geteuid") and os.geteuid() == 0:
        return "BLOCKED", {**report, "reason": "Run PHP and the setup guide as an unprivileged user."}
    rc, out = safe_call([php, "-r", "echo PHP_VERSION;"])
    version = re.search(r"\b(\d+)\.(\d+)\.(\d+)\b", out) if rc == 0 else None
    if not version:
        return "BLOCKED", {**report, "reason": "PHP CLI was not found. Select the intended binary with --php."}
    report["php"] = ".".join(version.groups())
    php_ok = tuple(map(int, version.groups())) >= MIN_PHP and int(version.group(1)) == 8
    rc, modules = safe_call([php, "-m"])
    lower = set(m.strip().lower() for m in modules.splitlines()) if rc == 0 else set()
    missing = sorted(set(PHP_EXTENSIONS) - lower)
    report["missing_php_extensions"] = missing
    if "posix" not in lower:
        report["missing_php_extensions"] = sorted(set(missing + ["posix"]))
    rc, out = safe_call([composer, "--version", "--no-plugins", "--no-scripts"])
    match = re.search(r"(?m)^Composer version (2\.\d+\.\d+)\b", out) if rc == 0 else None
    if match:
        report["composer"] = match.group(1)
        platform_rc, platform_output = safe_call([composer, "check-platform-reqs", "--lock",
                                                   "--no-plugins", "--no-scripts"], 25)
        # A PHP invocation of a shell wrapper can print its source and exit 0
        # without running Composer. Require proof of actual lock verification.
        report["composer_lock_platform"] = ("PASS"
            if platform_rc == 0
            and "Checking platform requirements using the lock file" in platform_output
            and re.search(r"(?m)^php\s+\S+\s+success\b", platform_output)
            else "BLOCKED")
    else:
        report["composer"] = "BLOCKED"
        report["composer_lock_platform"] = "BLOCKED"
    rc, out = safe_call(["mariadb", "--version"])
    report["mariadb_tools_missing"] = [tool for tool in ("mariadbd", "mariadb-install-db", "mariadb-dump")
                                      if not shutil.which(tool)]
    if rc == 0 and not report["mariadb_tools_missing"]:
        report["mariadb"] = "available"
    expected = sum(1 for _ in (ROOT / "database/migrations").glob("*.php"))
    report["migrations"] = expected
    ok = (php_ok and not report["missing_php_extensions"] and report["composer"] != "NOT_RUN"
          and report["composer_lock_platform"] == "PASS" and report["mariadb"] != "NOT_RUN"
          and expected == 72)
    return ("PASS" if ok else "BLOCKED"), report


def enrollment_check() -> tuple[str, str]:
    try:
        physical = ROOT.resolve(strict=True)
        if physical != ROOT or ROOT.is_symlink():
            return "BLOCKED", "The application root must match its physical path without symlinks."
        if sys.platform == "darwin":
            parent = Path("/Library/Application Support/RiseOpenCore/instance-manifests")
        elif sys.platform.startswith("linux"):
            parent = Path("/etc/rise-open-core/instance-manifests")
        else:
            return "BLOCKED", "Root-owned enrollment is unavailable on this platform."
        f = parent / (hashlib.sha256(str(physical).encode()).hexdigest() + ".json")
        # Match the PHP guard's protected ancestry requirement; a root-owned file
        # inside a replaceable or symlinked parent is not a trusted record.
        for entry in (f, *f.parents):
            st = entry.lstat()
            kind_ok = stat.S_ISREG(st.st_mode) if entry == f else stat.S_ISDIR(st.st_mode)
            if not kind_ok or st.st_uid != 0 or st.st_mode & 0o022 or entry.is_symlink():
                return "BLOCKED", "Root-owned enrollment ancestry/permissions are not trusted."
        info = f.lstat()
        if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            return "BLOCKED", "The root-owned enrollment record has unsafe permissions or file type."
        data = json.loads(f.read_text(encoding="utf-8"))
        if data.get("schema") != "rise-local-instance-v2" or data.get("application_root") != str(physical):
            return "BLOCKED", "The enrollment record does not match the physical application root."
        if not any(isinstance(s, dict) and s.get("environment") == "local"
                   and s.get("database") == "rise_b1_candidate" and s.get("connection") == "mysql"
                   for s in data.get("scopes", [])):
            return "BLOCKED", "The enrollment record does not authorize the installation schema."
        return "PASS_RECORD_ONLY", "The record owner and application root match. Verify the running database identity separately."
    except (OSError, ValueError, TypeError, KeyError):
        return "NOT_READY", "The root-owned enrollment record for this source is missing or unreadable. See Run34 sections 2–3."


def env_check(require_key: bool = True) -> tuple[str, str]:
    env = ROOT / ".env"
    try:
        info = env.lstat()
    except FileNotFoundError:
        return "NOT_READY", "Create a private .env from the template with mode 0600."
    if not stat.S_ISREG(info.st_mode) or info.st_mode & 0o077 or info.st_uid != os.getuid():
        return "BLOCKED", "The .env file has an unsafe owner, type or permissions."
    values = {}
    try:
        for line in env.read_text().splitlines():
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            key, value = line.split("=", 1)
            values[key.strip()] = value.strip().strip("'").strip('"')
    except (UnicodeError, OSError):
        return "BLOCKED", "Could not read .env."
    expected = {"APP_ENV": "local", "APP_DEBUG": "false", "DB_CONNECTION": "mysql",
                "DB_HOST": "127.0.0.1", "DB_DATABASE": "rise_b1_candidate"}
    if any(values.get(k, "").lower() != v for k, v in expected.items()):
        return "BLOCKED", "The local database or application configuration failed the check."
    for k in ("CHESS_INTEGRATION_ENABLED", "CHESS_FRONT_ENABLED", "CHESS_ADMIN_ENABLED",
              "CHESS_WALLET_ENABLED", "NOVA_PAYMENTS_ENABLED", "NOVA_PAYMENTS_REMOTE_SESSIONS_ENABLED",
              "NOVA_PAYMENTS_REMOTE_CREDIT_ENABLED", "SPORTSBOOK_LOCAL_FINANCE_ENABLED",
              "SPORTSBOOK_LOCAL_FINANCE_SANDBOX"):
        if values.get(k, "false").lower() not in ("false", "0", ""):
            return "BLOCKED", "Disable external provider and finance gates for local preview."
    if values.get("SPORTSBOOK_LOCAL_WRITE_TARGET", "disabled").lower() != "disabled":
        return "BLOCKED", "Disable the external sportsbook write target."
    if values.get("DB_URL") or values.get("DATABASE_URL"):
        return "BLOCKED", "DB URL overrides must be empty; use only the verified explicit local profile."
    if values.get("DB_SAFETY_REQUIRE_RECENT_SNAPSHOT", "true").lower() not in ("true", "1"):
        return "BLOCKED", "The existing recent-snapshot safety gate must remain enabled."
    port = values.get("DB_PORT", "")
    if not port.isascii() or not port.isdigit() or not 1 <= int(port) <= 65535:
        return "BLOCKED", "Specify the new local database port."
    if values.get("DB_SOCKET", ""):
        return "BLOCKED", "Leave DB_SOCKET empty for the local TCP profile."
    from urllib.parse import urlsplit
    try:
        app_url = urlsplit(values.get("APP_URL", ""))
        if (app_url.scheme != "http" or app_url.hostname != "127.0.0.1"
                or not app_url.port or app_url.username or app_url.password or app_url.path not in ("", "/")):
            return "BLOCKED", "Set APP_URL to http://127.0.0.1:PORT using your local HTTP port."
    except ValueError:
        return "BLOCKED", "APP_URL is invalid. Verify the local loopback port."
    if (require_key and not values.get("APP_KEY")) or not values.get("DB_USERNAME") or not values.get("DB_PASSWORD"):
        return "NOT_READY", "Private database credentials or APP_KEY are missing. Keep these values private."
    return "PASS_CONFIG_ONLY", "Local .env permissions and fields passed. Database connectivity and financial flows require separate checks."


def storage_status() -> tuple[str, str]:
    bad = []
    missing = []
    for part in STORAGE_DIRS:
        dest = ROOT
        for component in part.split("/"):
            dest = dest / component
            if dest.is_symlink():
                bad.append(part)
                break
            if dest.exists():
                st = dest.stat()
                if not stat.S_ISDIR(st.st_mode) or st.st_uid != os.getuid() or (st.st_mode & 0o022):
                    bad.append(part)
                    break
            else:
                missing.append(part)
                break
    if bad:
        return "BLOCKED", "Unsafe storage owner/permissions/symlink: " + ", ".join(sorted(set(bad)))
    return ("NOT_READY", "Missing private directories: " + ", ".join(sorted(set(missing)))) if missing else ("PASS", "Private storage directories are present.")


def prepare_storage(apply: bool) -> tuple[str, str]:
    # Must only write to a pristine source, with caller's explicit --apply and no elevated privileges.
    if hasattr(os, "geteuid") and os.geteuid() == 0:
        return "BLOCKED", "Prepare storage as an unprivileged user."
    stat_code, info = storage_status()
    if stat_code == "BLOCKED":
        return stat_code, info
    if not apply:
        return "DRY_RUN", "Directories: " + ", ".join(STORAGE_DIRS) + ". Use --apply to create missing directories."
    # Walk directory descriptors with O_NOFOLLOW: an ancestor swapped for a
    # symlink between inspection and mkdir must never redirect a browser write.
    if not hasattr(os, "O_NOFOLLOW") or not hasattr(os, "O_DIRECTORY"):
        return "BLOCKED", "Safe directory-descriptor operations are unavailable on this OS."
    flags = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
    try:
        for part in STORAGE_DIRS:
            fd = os.open(ROOT, flags)
            try:
                st = os.fstat(fd)
                if st.st_uid != os.getuid() or st.st_mode & 0o022:
                    return "BLOCKED", "Application root owner/permissions are unsafe; unchanged."
                for component in part.split("/"):
                    try:
                        os.mkdir(component, mode=0o700, dir_fd=fd)
                    except FileExistsError:
                        pass
                    child = os.open(component, flags, dir_fd=fd)
                    os.close(fd)
                    fd = child
                    st = os.fstat(fd)
                    if st.st_uid != os.getuid() or st.st_mode & 0o022:
                        return "BLOCKED", "A storage directory has unsafe ownership or permissions."
            finally:
                os.close(fd)
    except OSError:
        return "BLOCKED", "Storage path changed or is unsafe; stopped without permission changes."
    return "PASS", "Private storage, cache and DB_BACKUPS directories are ready."


def diagnostic(php: str, composer: str) -> dict:
    src, src_detail = source_check()
    rt, rt_detail = runtime_check(php, composer)
    enroll, enroll_detail = enrollment_check()
    env, env_detail = env_check()
    storage, storage_detail = storage_status()
    ready = src == "PASS" and rt == "PASS" and "BLOCKED" not in (storage, enroll, env)
    return {"source": {"status": src, "detail": src_detail},
            "runtime": {"status": rt, "details": rt_detail},
            "enrollment": {"status": enroll, "detail": enroll_detail},
            "environment": {"status": env, "detail": env_detail},
            "storage": {"status": storage, "detail": storage_detail},
            "overall": "READY_TO_INSTALL" if ready else "PARTIAL",
            "real_db_install_verified": False}


class InstallStop(Exception):
    def __init__(self, status: str, reason: str):
        super().__init__(reason)
        self.status = status


def install_command_env() -> dict:
    # Read settings from the verified private .env. Do not inherit a different
    # DB target, provider, Composer config override or PHP startup override.
    keys = ("PATH", "HOME", "USER", "LOGNAME", "TERM", "LANG", "LC_ALL", "LC_CTYPE", "TMPDIR")
    return {key: os.environ[key] for key in keys if key in os.environ}


def run_install_command(args: list[str], failure: str, **options) -> None:
    result = subprocess.run(args, cwd=ROOT, env=install_command_env(), check=False, **options)
    if result.returncode != 0:
        raise InstallStop("FAILED", failure)


def save_install_progress(progress: dict) -> None:
    dest = ROOT / INSTALL_RECEIPT
    with tempfile.NamedTemporaryFile(mode="w", dir=dest.parent, delete=False) as pending:
        try:
            json.dump(progress, pending, sort_keys=True)
            pending.write("\n")
            pending.flush()
            os.fsync(pending.fileno())
            os.replace(pending.name, dest)
        finally:
            Path(pending.name).unlink(missing_ok=True)


def load_install_progress() -> dict:
    path = ROOT / INSTALL_RECEIPT
    if (ROOT / ".git").exists():
        raise InstallStop("BLOCKED", "Use a clean git archive outside the checkout. See docs/INSTALL_WIZARD.md.")
    if not path.exists() and not path.is_symlink():
        status, detail = source_check()
        if status != "PASS":
            raise InstallStop("BLOCKED", detail)
        return {"manifest": hashlib.sha256((ROOT / MANIFEST).read_bytes()).hexdigest()}

    info = path.lstat()
    if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid()
            or info.st_mode & 0o077 or info.st_size > 8192):
        raise InstallStop("BLOCKED", "The private installation progress record is unsafe.")
    try:
        progress = json.loads(path.read_text(encoding="utf-8"))
        manifest = ROOT / MANIFEST
        if (manifest.is_symlink() or progress["manifest"] != hashlib.sha256(manifest.read_bytes()).hexdigest()):
            raise ValueError()
    except (OSError, ValueError, KeyError, TypeError):
        raise InstallStop("BLOCKED", "The clean-source receipt no longer matches the manifest.")
    status, output = safe_call([sys.executable, str(ROOT / "scripts/verify-source-manifest.py"), MANIFEST, "--runtime"], 35)
    if status != 0 or "PASS:" not in output:
        raise InstallStop("BLOCKED", "Source inventory or hashes changed since initial verification.")
    return progress


def read_install_target(php: str) -> dict:
    proc = subprocess.run([php, "scripts/install-target.php"], cwd=ROOT, env=install_command_env(),
                          capture_output=True, text=True, timeout=25, check=False)
    if proc.returncode != 0:
        reason = next((line[len("BLOCKED: "):] for line in proc.stderr.splitlines()
                       if line.startswith("BLOCKED: ")), "The enrolled database identity could not be verified.")
        raise InstallStop("BLOCKED", reason)
    return json.loads(proc.stdout)


def snapshot_empty_target(php: str, target: dict) -> dict:
    backup = ROOT / "DB_BACKUPS"
    if stat.S_IMODE(backup.stat().st_mode) != 0o700:
        raise InstallStop("BLOCKED", "Set DB_BACKUPS to mode 0700 as described in the installation runbook.")
    print("Enter the dedicated local database user's password for the native snapshot.", flush=True)
    with tempfile.NamedTemporaryFile(dir=backup) as pending:
        run_install_command([
            "mariadb-dump", "--no-defaults", "--protocol=TCP", "--host=127.0.0.1",
            f"--port={target['port']}", f"--user={target['username']}", "--password",
            "--single-transaction", "--skip-lock-tables", "rise_b1_candidate",
        ], "Native snapshot failed. Run ./rise install again after correcting the database access.", stdout=pending)
        snapshot = Path(pending.name)
        contents = snapshot.read_bytes()
        if (not re.search(rb"(?m)^-- MariaDB dump ", contents[:1024])
                or not re.search(rb"(?m)^-- Host: 127\.0\.0\.1 +Database: rise_b1_candidate\r?$", contents[:1024])
                or not contents.rstrip().rsplit(b"\n", 1)[-1].startswith(b"-- Dump completed on ")
                or read_install_target(php) != target):
            raise InstallStop("FAILED", "The native snapshot or empty database identity could not be verified.")
        name = snapshot.name + "-rise_b1_candidate.sql"
        os.link(snapshot, backup / name)
    return {"name": name, "bytes": len(contents), "sha256": hashlib.sha256(contents).hexdigest()}


def verify_install_snapshot(progress: dict) -> None:
    snapshot = progress.get("snapshot", {})
    name = snapshot.get("name", "")
    if not re.fullmatch(r"[A-Za-z0-9_-]+-rise_b1_candidate\.sql", name):
        raise InstallStop("BLOCKED", "The verified native snapshot is missing from the installation record.")
    path = ROOT / "DB_BACKUPS" / name
    if path.is_symlink() or not path.is_file() or path.stat().st_uid != os.getuid() or stat.S_IMODE(path.stat().st_mode) != 0o600:
        raise InstallStop("BLOCKED", "The verified native snapshot is missing or has unsafe permissions.")
    if path.stat().st_size != snapshot.get("bytes") or hashlib.sha256(path.read_bytes()).hexdigest() != snapshot.get("sha256"):
        raise InstallStop("BLOCKED", "The native snapshot changed. Review the original snapshot before continuing.")


def serve_install(php: str, port: int) -> None:
    with socket.socket() as listener:
        try:
            listener.bind(("127.0.0.1", port))
        except OSError:
            raise InstallStop("ACTION_REQUIRED", "The CMS port is in use. Review APP_URL in the private .env.")

    server = subprocess.Popen([php, "artisan", "serve", "--host=127.0.0.1", f"--port={port}", "--no-reload"],
                              cwd=ROOT, env=install_command_env(), start_new_session=True)
    try:
        for _ in range(40):
            if server.poll() is not None:
                break
            conn = http.client.HTTPConnection("127.0.0.1", port, timeout=1)
            try:
                conn.request("GET", "/")
                if conn.getresponse().status == 200:
                    print(f"PASS: local CMS responding. Open http://127.0.0.1:{port}/cms/admin", flush=True)
                    if server.wait() != 0:
                        raise InstallStop("FAILED", "The local CMS server stopped with an error.")
                    return
            except (OSError, http.client.HTTPException):
                pass
            finally:
                conn.close()
            time.sleep(.25)
        raise InstallStop("FAILED", "The local CMS did not answer successfully. Review the server output.")
    finally:
        if server.poll() is None:
            os.killpg(server.pid, signal.SIGTERM)
            server.wait(timeout=5)


def guided_install(php: str, composer: str) -> int:
    if not sys.stdin.isatty():
        raise InstallStop("ACTION_REQUIRED", "Run ./rise install in a terminal for the installation approval and private prompts.")
    if input("Continue the local installation using the reviewed new MariaDB instance? [y/N] ").strip().lower() not in ("y", "yes"):
        raise InstallStop("ACTION_REQUIRED", "Installation approval is needed before writing local files or running commands.")

    state, detail = storage_status()
    if state == "BLOCKED":
        raise InstallStop(state, detail)
    progress = load_install_progress()
    print("PASS: source manifest")
    state, detail = runtime_check(php, composer)
    if state != "PASS":
        raise InstallStop("BLOCKED", json.dumps(detail))
    print("PASS: runtime and lock platform requirements")
    state, detail = prepare_storage(True)
    if state != "PASS":
        raise InstallStop("BLOCKED", detail)
    if not (ROOT / INSTALL_RECEIPT).is_file():
        # The verified export may contain DB_BACKUPS/.gitignore in a 0755 directory.
        backup_fd = os.open(ROOT / "DB_BACKUPS", os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            if os.fstat(backup_fd).st_uid != os.getuid():
                raise InstallStop("BLOCKED", "The snapshot directory owner changed.")
            os.fchmod(backup_fd, 0o700)
        finally:
            os.close(backup_fd)
        save_install_progress(progress)

    if not (ROOT / ".env").exists() and not (ROOT / ".env").is_symlink():
        fd = os.open(ROOT / ".env", os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
        with os.fdopen(fd, "wb") as config_file:
            config_file.write((ROOT / ".env.example").read_bytes())
        print("PASS: created the private .env template with mode 0600")

    state, detail = enrollment_check()
    if state != "PASS_RECORD_ONLY":
        raise InstallStop("ACTION_REQUIRED" if state == "NOT_READY" else "BLOCKED",
                          detail + " Prepare the new schema and user after native preflight, then have the OS administrator enroll the reviewed instance. See docs/INSTALL_RUN34.md sections 2–3.")
    state, detail = env_check(require_key=False)
    if state != "PASS_CONFIG_ONLY":
        raise InstallStop("ACTION_REQUIRED" if state == "NOT_READY" else "BLOCKED",
                          detail + " Edit the private .env for the reviewed TCP port, dedicated database user and local CMS URL.")

    if not progress.get("dependencies") or not (ROOT / "vendor/autoload.php").is_file():
        run_install_command([composer, "install", "--no-plugins", "--no-scripts", "--prefer-dist", "--no-interaction"],
                            "Locked dependency installation failed. Retry after resolving Composer's error.")
        progress["dependencies"] = True
        save_install_progress(progress)
    print("PASS: locked dependencies")

    target = read_install_target(php)
    if progress.get("instance", target["instance"]) != target["instance"]:
        raise InstallStop("BLOCKED", "The verified MariaDB instance changed since setup began.")
    if target["state"] == "empty":
        if "snapshot" not in progress:
            progress["snapshot"] = snapshot_empty_target(php, target)
            progress["instance"] = target["instance"]
            save_install_progress(progress)
        verify_install_snapshot(progress)
        print("PASS: native snapshot and SHA-256")
        if not target["has_key"]:
            run_install_command([php, "artisan", "key:generate", "--no-interaction"],
                                "APP_KEY generation failed. Inspect the private .env before resuming.")
        current_target = read_install_target(php)
        if env_check()[0] != "PASS_CONFIG_ONLY" or not current_target["has_key"] or current_target != {**target, "has_key": True}:
            raise InstallStop("BLOCKED", "The private configuration or empty database changed.")
        progress["migration_started"] = True
        save_install_progress(progress)
        run_install_command([php, "artisan", "migrate", "--no-interaction"],
                            "Migration did not complete. Review the schema and native snapshot using the runbook.")
        target = read_install_target(php)

    if (not progress.get("migration_started") or target["instance"] != progress.get("instance")
            or target["state"] not in ("needs_admin", "check_admin")):
        raise InstallStop("BLOCKED", "Schema is pre-existing, incomplete, or changed after a failed migration. Review it using the runbook before any further writes.")
    verify_install_snapshot(progress)
    if not target["has_key"] or env_check()[0] != "PASS_CONFIG_ONLY":
        raise InstallStop("BLOCKED", "A migrated install must retain its original APP_KEY and private .env.")
    print("PASS: 72 migrations on the enrolled instance")
    if target["state"] == "needs_admin":
        run_install_command([php, "artisan", "app:admin-bootstrap"],
                            "First-admin creation did not complete. Review the terminal error and run ./rise install again.")
    run_install_command([php, "artisan", "app:install:check"], "The fresh installation checker failed.")
    public_storage = ROOT / "public/storage"
    if not public_storage.is_symlink() or public_storage.resolve() != ROOT / "storage/app/public":
        run_install_command([php, "artisan", "storage:link"], "The public storage link could not be prepared.")
        if not public_storage.is_symlink() or public_storage.resolve() != ROOT / "storage/app/public":
            raise InstallStop("FAILED", "The public storage link could not be verified.")

    print("PASS: application and first-admin checks")
    serve_install(php, target["http_port"])
    return 0


def interactive(php: str, composer: str) -> int:
    print("Rise Open Core local install")
    try:
        source_root = os.open(ROOT, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            fcntl.flock(source_root, fcntl.LOCK_EX | fcntl.LOCK_NB)
            return guided_install(php, composer)
        finally:
            os.close(source_root)
    except InstallStop as stop:
        print(f"{stop.status}: {stop}")
        return 2 if stop.status == "ACTION_REQUIRED" else 1
    except BlockingIOError:
        print("BLOCKED: Another local installer is running in this source directory.")
        return 1
    except (KeyboardInterrupt, EOFError):
        print("\nACTION_REQUIRED: Local install stopped. Run ./rise install again to review its progress.")
        return 2
    except (OSError, ValueError, subprocess.TimeoutExpired):
        print("FAILED: Could not read or run a local install step. Check the terminal and the installation runbook.")
        return 1


def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description="Rise Open Core guided local setup")
    p.add_argument("action", nargs="?", choices=("doctor", "install", "setup", "web-setup"), default="install")
    p.add_argument("subaction", nargs="?", choices=("prepare-storage",))
    p.add_argument("--apply", action="store_true", help="Explicitly create only owned private storage directories")
    p.add_argument("--json", action="store_true", help="Machine-readable read-only doctor output")
    p.add_argument("--php", default="php", help="Explicit PHP CLI binary")
    p.add_argument("--composer", default="composer", help="Explicit Composer CLI binary")
    p.add_argument("--port", type=int, default=None, help="Web setup loopback port (default 18734)")
    a = p.parse_args(argv)
    if a.action == "web-setup":
        if a.subaction or a.apply or a.json:
            p.error("web-setup accepts only --port, --php and --composer")
        from first_install_web import serve
        return serve(a.port if a.port is not None else 18734, a.php, a.composer)
    if a.port is not None:
        p.error("--port is for web-setup")
    if a.action != "setup" and a.subaction:
        p.error("prepare-storage requires setup")
    if a.action == "setup":
        if a.subaction != "prepare-storage":
            p.error("setup requires prepare-storage")
        if a.apply and source_check()[0] != "PASS":
            print("BLOCKED: Verify the clean source manifest first.")
            return 1
        status, result = prepare_storage(a.apply)
        print(status + ": " + result)
        return 0 if status in ("PASS", "DRY_RUN") else 1
    if a.action == "doctor":
        report = diagnostic(a.php, a.composer)
        if a.json:
            print(json.dumps(report, ensure_ascii=False, indent=2, sort_keys=True))
        else:
            for k, data in report.items():
                if isinstance(data, dict):
                    print(f"{k}: {data['status']}")
            print("OVERALL:", report["overall"])
        return 0 if report["overall"] == "READY_TO_INSTALL" else 1
    if a.json or a.apply:
        p.error("--json is for doctor; --apply is for setup prepare-storage")
    return interactive(a.php, a.composer)


if __name__ == "__main__":
    raise SystemExit(main())
