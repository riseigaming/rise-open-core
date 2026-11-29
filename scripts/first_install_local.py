"""Orchestrate the Run34 local installation using native tools and Artisan."""

from __future__ import annotations

import base64
import fcntl
import getpass
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import signal
import shlex
import shutil
import socket
import stat
import subprocess
import sys
import tempfile
import time
import warnings
from urllib.error import URLError
from urllib.request import ProxyHandler, build_opener

SCHEMA = "rise_b1_candidate"
DB_USER = "rise_install_local"
STATE_DIR = "storage/app/.rise-install"
RUNTIME_DIRS = ("vendor", "storage", "bootstrap/cache", "DB_BACKUPS")
RUNTIME_FILES = (".env", "public/storage")
SOURCE_MANIFEST = "SOURCE_SHA256.json"
SNAPSHOT = "rise-first-install.sql"


class InstallStop(Exception):
    def __init__(self, status: str, detail: str):
        super().__init__(detail)
        self.status = status


def require(condition: bool, detail: str) -> None:
    if not condition:
        raise InstallStop("BLOCKED", detail)


def report(status: str, detail: str) -> None:
    print(f"{status} — {detail}", flush=True)


def digest(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def trusted(path: Path, kind, private: bool = True) -> bool:
    try:
        info = path.lstat()
        forbidden = 0o077 if private else 0o022
        return kind(info.st_mode) and info.st_uid == os.getuid() and not info.st_mode & forbidden
    except FileNotFoundError:
        return False


def present(path: Path) -> bool:
    return path.exists() or path.is_symlink()


def private_write(path: Path, data: bytes) -> None:
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, "wb") as stream:
        stream.write(data)
        stream.flush()
        os.fsync(stream.fileno())


def state_read(root: Path) -> dict:
    folder = root / STATE_DIR
    for parent in (root, root / "storage", root / "storage/app"):
        require(trusted(parent, stat.S_ISDIR, private=False), "Unsafe installation directory ancestry.")
    require(trusted(folder, stat.S_ISDIR), "Unsafe local installation directory.")
    require(trusted(folder / "state.json", stat.S_ISREG), "Installation receipt is missing or unsafe.")
    try:
        data = json.loads((folder / "state.json").read_bytes())
        require(data["root"] == str(root), "Installation receipt belongs to a different source root.")
        return data
    except (KeyError, TypeError, ValueError):
        raise InstallStop("BLOCKED", "Installation receipt is invalid.") from None


def verify_sources(root: Path, expected: str) -> None:
    manifest = root / SOURCE_MANIFEST
    require(manifest.is_file() and not manifest.is_symlink(), "Source manifest is missing or unsafe.")
    raw = manifest.read_bytes()
    require(digest(raw) == expected, "Source manifest changed since the clean export was verified.")
    entries = json.loads(raw)
    for name, expected_hash in entries.items():
        path = root
        for component in Path(name).parts:
            path = path / component
            require(not path.is_symlink(), f"Source path became a symlink: {name}")
        require(path.is_file() and digest(path.read_bytes()) == expected_hash, f"Source changed: {name}")
    for current, dirs, files in os.walk(root):
        parent = Path(current)
        for name in dirs[:]:
            path = parent / name
            relative = path.relative_to(root).as_posix()
            if relative in (*RUNTIME_DIRS, "public/storage"):
                dirs.remove(name)
            else:
                require(not path.is_symlink() and relative != ".git", f"Unexpected source path: {relative}")
        for name in files:
            relative = (parent / name).relative_to(root).as_posix()
            require(relative in entries or relative in (*RUNTIME_FILES, SOURCE_MANIFEST),
                    f"Unexpected source file: {relative}")


def reserved_ports() -> tuple[int, int]:
    with socket.socket() as db, socket.socket() as http:
        db.bind(("127.0.0.1", 0))
        http.bind(("127.0.0.1", 0))
        return db.getsockname()[1], http.getsockname()[1]


class LocalInstall:
    def __init__(self, wizard, php: str, composer: str):
        self.wizard = wizard
        self.root = wizard.ROOT
        self.php = str(Path(shutil.which(php) or php).absolute())
        self.composer = shutil.which(composer) or composer
        self.folder = self.root / STATE_DIR
        self.owner = getpass.getuser()
        self.env = {name: value for name, value in os.environ.items()
                    if name in {"HOME", "PATH", "USER", "LOGNAME", "TERM", "TMPDIR", "LANG"}
                    or name.startswith("LC_")}
        self.env["PATH"] = str(Path(self.php).parent) + os.pathsep + self.env.get("PATH", os.defpath)
        self.env["MYSQL_HISTFILE"] = "/dev/null"
        self.env["PYTHONDONTWRITEBYTECODE"] = "1"
        self.state = {}

    def run(self, args: list[str], label: str, *, input_text: str | None = None, stdout=None) -> str:
        result = subprocess.run(args, cwd=self.root, env=self.env, check=False,
                                input=input_text or "", text=True,
                                stdout=stdout or subprocess.PIPE, stderr=subprocess.PIPE)
        if result.returncode:
            raise InstallStop("FAILED", f"{label} returned {result.returncode}. Resolve the failure and rerun ./rise install.")
        return result.stdout or ""

    def artisan(self, *args: str, input_text: str | None = None) -> str:
        return self.run([self.php, "artisan", *args], f"Artisan {args[0]}", input_text=input_text)

    def save(self) -> None:
        fd, name = tempfile.mkstemp(dir=self.folder, prefix="state-")
        with os.fdopen(fd, "wb") as stream:
            stream.write(json.dumps(self.state, indent=2).encode())
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(name, self.folder / "state.json")

    def initial_state(self) -> None:
        status, detail = self.wizard.source_check()
        require(status == "PASS", detail)
        require(sys.stdin.isatty(), "Run ./rise install in a terminal to approve a new isolated installation.")
        report("PASS", detail)
        if input("Create a new local MariaDB instance and install locked Composer packages? [y/N] ").strip().lower() not in ("y", "yes"):
            raise InstallStop("ACTION_REQUIRED", "Approve a new isolated installation to continue.")
        status, detail = self.wizard.prepare_storage(True)
        require(status == "PASS", detail)
        self.folder.mkdir(mode=0o700)
        socket_dir = Path(tempfile.mkdtemp(prefix="rise-install-", dir=Path("/tmp").resolve()))
        db_port, http_port = reserved_ports()
        self.state = {
            "root": str(self.root), "source_sha256": digest((self.root / SOURCE_MANIFEST).read_bytes()),
            "socket_dir": str(socket_dir), "db_port": db_port, "http_port": http_port,
            "server_id": secrets.randbelow(2**31 - 1) + 1, "db_password": secrets.token_hex(32),
        }
        self.save()

    def database_paths(self) -> None:
        self.data = self.folder / "mariadb"
        self.socket_dir = Path(self.state["socket_dir"])
        require(self.socket_dir.parent == Path("/tmp").resolve()
                and self.socket_dir.name.startswith("rise-install-"), "Unexpected MariaDB socket path.")
        if not present(self.socket_dir):
            self.socket_dir.mkdir(mode=0o700)
        require(trusted(self.socket_dir, stat.S_ISDIR), "Unsafe MariaDB socket directory.")
        self.sock = self.socket_dir / "db.sock"
        self.pidfile = self.socket_dir / "db.pid"
        self.port = self.state["db_port"]
        self.server_id = self.state["server_id"]
        self.client = self.folder / "client.cnf"
        self.provision = [
            "mariadbd", "--no-defaults", f"--datadir={self.data}", f"--socket={self.sock}",
            f"--pid-file={self.pidfile}", f"--port={self.port}", f"--server-id={self.server_id}",
            "--bind-address=127.0.0.1", "--general-log=0", "--skip-log-bin",
        ]

    def process_id(self) -> int:
        for path, kind in ((self.pidfile, stat.S_ISREG), (self.sock, stat.S_ISSOCK)):
            if not present(path):
                raise InstallStop("BLOCKED", "MariaDB PID file or socket is unavailable.")
            info = path.lstat()
            require(kind(info.st_mode) and info.st_uid == os.getuid(), "Unsafe MariaDB PID file or socket.")
        try:
            pid = int(self.pidfile.read_text())
            require(pid > 1, "Invalid MariaDB PID.")
            process = self.run(["/bin/ps", "-ww", "-p", str(pid), "-o", "uid=", "-o", "command="],
                               "MariaDB OS process lookup")
        except (InstallStop, ValueError):
            raise InstallStop("BLOCKED", "MariaDB PID is stale or belongs to another process.") from None
        uid, args = process.strip().split(None, 1)
        argv = shlex.split(args)
        require(uid == str(os.getuid()) and Path(argv[0]).name == "mariadbd"
                and all(arg in argv for arg in self.provision[1:]), "MariaDB OS identity does not match this installation.")
        return pid

    def sql(self, query: str, admin: bool = False) -> list[str]:
        if admin:
            args = ["--no-defaults", "--protocol=SOCKET", f"--socket={self.sock}", f"--user={self.owner}"]
        else:
            args = [f"--defaults-file={self.client}", SCHEMA]
        output = self.run(["mariadb", *args, "--batch", "--skip-column-names", "--connect-timeout=3"],
                          "MariaDB query", input_text=query)
        return output.splitlines()

    def socket_client(self) -> bytes:
        return (f"[client]\nprotocol=TCP\nhost=127.0.0.1\nport={self.port}\n"
                f"user={DB_USER}\npassword={self.state['db_password']}\n").encode()

    def runtime_identity(self, admin: bool = False) -> None:
        self.process_id()
        query = ("SELECT DATABASE(),@@socket,@@pid_file,@@datadir,@@port,@@server_id,"
                 "@@general_log,@@foreign_key_checks,CURRENT_USER();")
        user = f"{self.owner}@localhost" if admin else f"{DB_USER}@127.0.0.1"
        actual = self.sql(query, admin)
        expected = ["NULL" if admin else SCHEMA, str(self.sock), str(self.pidfile), str(self.data) + "/",
                    str(self.port), str(self.server_id), "0", "1", user]
        require(actual == ["\t".join(expected)], "MariaDB socket, port, datadir, server_id or user mismatch.")

    def start_database(self) -> None:
        if not self.state.get("initialized"):
            require(not present(self.data), "Unverified MariaDB datadir already exists. Preserve it for manual review.")
            self.run(["mariadb-install-db", "--no-defaults", f"--datadir={self.data}",
                      "--auth-root-authentication-method=socket", f"--auth-root-socket-user={self.owner}"],
                     "New MariaDB data directory initialization")
            self.state["initialized"] = True
            self.save()
        require(trusted(self.data, stat.S_ISDIR), "Missing or unsafe MariaDB data directory.")
        if not present(self.sock) and not present(self.pidfile):
            with socket.socket() as probe:
                probe.bind(("127.0.0.1", self.port))
            with (self.folder / "mariadb.log").open("ab") as log:
                process = subprocess.Popen(self.provision, cwd=self.root, env=self.env, start_new_session=True,
                                           stdin=subprocess.DEVNULL, stdout=log, stderr=subprocess.STDOUT)
            for _ in range(150):
                if process.poll() is not None:
                    raise InstallStop("FAILED", "MariaDB did not start. Inspect the private mariadb.log.")
                if self.sock.is_socket() and self.pidfile.is_file():
                    break
                time.sleep(0.1)
        self.runtime_identity(admin=True)

    def manifest(self) -> bytes:
        payload = {"schema": "rise-local-instance-v2", "application_root": str(self.root),
                   "runtime_datadir": str(self.data), "runtime_server_id": str(self.server_id),
                   "scopes": [{"environment": "local", "connection": "mysql", "database": SCHEMA}]}
        return (json.dumps(payload, indent=2) + "\n").encode()

    def provision_schema(self) -> None:
        manifest = self.folder / "review-instance.json"
        expected = self.manifest()
        if not present(manifest):
            private_write(manifest, expected)
        require(trusted(manifest, stat.S_ISREG) and manifest.read_bytes() == expected,
                "Reviewed instance manifest changed.")
        enroll = [str(self.root / "scripts/enroll-local-instance.py"), "--manifest", str(manifest),
                  "--sha256", digest(expected), "--pid", str(self.process_id()), "--port", str(self.port)]
        if not self.state.get("provisioned"):
            require(not present(self.client), "Existing database credentials cannot be adopted.")
            try:
                self.run([sys.executable, *enroll, "--preflight", "--socket", str(self.sock),
                          "--pid-file", str(self.pidfile), "--owner", self.owner], "Read-only Run34 preflight")
            except InstallStop:
                raise InstallStop("BLOCKED", "Run34 preflight rejected the target. A failed or partial provisioning must be reviewed before any further writes.") from None
            password = self.state["db_password"]
            require(bool(re.fullmatch("[a-f0-9]{64}", password)), "Invalid local database configuration.")
            self.sql(f"CREATE DATABASE {SCHEMA};\n"
                     f"CREATE USER '{DB_USER}'@'127.0.0.1' IDENTIFIED BY '{password}';\n"
                     f"GRANT ALL ON {SCHEMA}.* TO '{DB_USER}'@'127.0.0.1';", admin=True)
            private_write(self.client, self.socket_client())
            self.runtime_identity()
            require(not self.tables(), "The newly provisioned schema is not empty.")
            self.state["provisioned"] = True
            self.save()
        require(trusted(self.client, stat.S_ISREG) and self.client.read_bytes() == self.socket_client(),
                "Local database credentials changed or are unsafe.")
        self.runtime_identity()
        report("PASS", "Dedicated schema and MariaDB instance identity.")
        pin = self.wizard.enrollment_path()
        if not present(pin):
            require(not self.tables(), "An existing populated installation has lost its root-owned enrollment. Review Run34.")
            report("ACTION_REQUIRED", f"Review {manifest} and the empty schema. "
                   "Then run this single administrator command in your terminal and rerun ./rise install.")
            for row in self.sql("SELECT DATABASE(),@@datadir,@@port,@@server_id,@@foreign_key_checks;"):
                print(row, flush=True)
            # -I prevents a caller's Python environment from changing this privileged invocation.
            print(shlex.join(["sudo", "/usr/bin/python3", "-I", *enroll]), flush=True)
            raise InstallStop("ACTION_REQUIRED", "Root-owned instance enrollment is required.")
        self.verify_enrollment(pin)
        report("PASS", "Root-owned enrollment matches the reviewed instance.")

    def verify_enrollment(self, pin: Path) -> None:
        status, detail = self.wizard.enrollment_check()
        require(status == "PASS_RECORD_ONLY" and pin.read_bytes() == self.manifest(),
                "The root-owned enrollment does not match the reviewed instance. " + detail)

    def tables(self) -> list[str]:
        return self.sql("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE();")

    def snapshot(self, needed: bool) -> None:
        folder = self.root / "DB_BACKUPS"
        file = folder / SNAPSHOT
        require(trusted(folder, stat.S_ISDIR, private=False), "Unsafe snapshot directory.")
        if not self.state.get("snapshot"):
            require(not self.tables() and not present(file), "The snapshot requires the verified empty schema and an unused filename.")
            folder.chmod(0o700)
            fd, name = tempfile.mkstemp(dir=self.folder, prefix="dump-")
            try:
                self.runtime_identity()
                with os.fdopen(fd, "wb") as stream:
                    self.run(["mariadb-dump", f"--defaults-file={self.client}", "--single-transaction",
                              "--skip-lock-tables", SCHEMA], "Native MariaDB snapshot", stdout=stream)
                    stream.flush()
                    os.fsync(stream.fileno())
                staged = Path(name)
                require(staged.stat().st_size > 0, "MariaDB returned an empty snapshot.")
                os.link(staged, file)
                self.state["snapshot"] = digest(file.read_bytes())
                self.save()
            finally:
                Path(name).unlink()
        self.verify_snapshot(needed)
        report("PASS", f"Native snapshot verified by SHA-256 ({file.name}).")

    def verify_snapshot(self, recent: bool = True) -> None:
        file = self.root / "DB_BACKUPS" / SNAPSHOT
        require(trusted(file.parent, stat.S_ISDIR) and trusted(file, stat.S_ISREG)
                and digest(file.read_bytes()) == self.state["snapshot"], "The verified snapshot is missing, unsafe or changed.")
        if recent:
            age = time.time() - file.stat().st_mtime
            require(0 <= age < 24 * 60 * 60, "The verified snapshot is outside the migration safety window. See Run34.")

    def dependencies(self) -> None:
        vendor = self.root / "vendor"
        metadata = vendor / "composer/installed.json"
        require(not vendor.is_symlink() and not metadata.is_symlink(), "Unsafe Composer dependency path.")
        if not self.state.get("composer"):
            require(not present(vendor) or self.state.get("installing_composer"),
                    "Existing Composer dependencies cannot be adopted.")
            self.state["installing_composer"] = True
            self.save()
            self.run([self.composer, "install", "--no-plugins", "--no-scripts", "--prefer-dist",
                      "--no-interaction", "--no-progress"], "Locked Composer install")
            require(metadata.is_file(), "Composer completed without dependency metadata.")
            self.state["composer"] = digest(metadata.read_bytes())
            self.save()
        require(metadata.is_file() and digest(metadata.read_bytes()) == self.state["composer"]
                and (vendor / "autoload.php").is_file(), "Installed Composer dependencies changed or are missing.")
        report("PASS", "Locked Composer dependencies.")

    def configuration(self) -> None:
        path = self.root / ".env"
        if not self.state.get("key"):
            require(not present(path), "An existing .env or APP_KEY cannot be adopted.")
            generated = self.run([self.php, "-r", "require 'vendor/autoload.php'; "
                                  "echo base64_encode(\\Illuminate\\Encryption\\Encrypter::generateKey('AES-256-CBC'));"],
                                 "Laravel application key generation")
            require(len(base64.b64decode(generated, validate=True)) == 32, "Laravel did not produce a valid application key.")
            self.state["key"] = "base64:" + generated
            self.save()
        settings = {"APP_KEY": self.state["key"], "DB_PORT": str(self.port), "DB_USERNAME": DB_USER,
                    "DB_PASSWORD": self.state["db_password"], "APP_URL": self.origin}
        template = (self.root / ".env.example").read_text()
        lines = []
        for line in template.splitlines(keepends=True):
            key = line.split("=", 1)[0]
            lines.append(f"{key}={settings[key]}\n" if key in settings else line)
        expected = "".join(lines).encode()
        if not present(path):
            require(not self.state.get("configured"), "Configured .env is missing. Preserve the existing APP_KEY and review.")
            private_write(path, expected)
        require(trusted(path, stat.S_ISREG) and path.read_bytes() == expected,
                "Existing .env or APP_KEY differs from this installation. It was preserved.")
        require(self.wizard.env_check()[0] == "PASS_CONFIG_ONLY", "The private .env did not pass the local configuration checks.")
        require(not present(self.root / "bootstrap/cache/config.php"), "Cached configuration is unsafe for a guided install.")
        self.state["configured"] = True
        self.save()
        report("PASS", "Private .env and original application key.")

    def migrate(self, tables: list[str]) -> None:
        files = sorted(path.stem for path in (self.root / "database/migrations").glob("*.php"))
        recorded = self.sql("SELECT migration FROM migrations ORDER BY migration;") if "migrations" in tables else []
        if not self.state.get("migration_started") or recorded != files:
            require(not tables, "Migration state is incomplete or the schema was already populated. Preserve the snapshot and inspect Run34 before retrying.")
            self.state["migration_started"] = True
            self.save()
            self.verify_snapshot()
            self.runtime_identity()
            self.artisan("migrate", "--no-interaction")
            recorded = self.sql("SELECT migration FROM migrations ORDER BY migration;")
        require(len(files) == 72 and recorded == files, "The migration ledger does not match the 72 source migrations.")
        report("PASS", "72 migration records match the source.")

    def bootstrap_first_admin(self) -> None:
        fields = (
            ("name", "Administrator name"),
            ("username", "Administrator username"),
            ("email", "Administrator email"),
            ("country-code", "Installation country ISO2 code"),
            ("country-name", "Installation country name"),
            ("currency-code", "Installation fiat currency code (TRY, USD or EUR)"),
        )
        options = [f"--{name}={input(prompt + ': ').strip()}" for name, prompt in fields]
        # getpass switches off terminal echo before displaying either prompt.
        # Refuse its fallback, which would read the password with echo enabled.
        with warnings.catch_warnings():
            warnings.simplefilter("error", getpass.GetPassWarning)
            try:
                password = getpass.getpass("Password (minimum 12 characters): ")
                confirmation = getpass.getpass("Confirm password: ")
            except getpass.GetPassWarning:
                raise InstallStop("ACTION_REQUIRED", "Terminal echo cannot be disabled. Use a private interactive terminal.") from None
        if password != confirmation:
            raise InstallStop("FAILED", "Passwords did not match. Rerun ./rise install.")
        self.artisan("app:admin-bootstrap", *options, "--password-stdin", "--no-interaction", input_text=password + "\n")

    def first_admin(self) -> None:
        existing = self.sql("SELECT role,registration_source FROM cms_users ORDER BY id;")
        if not self.state.get("complete"):
            if not self.state.get("bootstrap_started") or not existing:
                require(not existing, "The first administrator cannot adopt an existing CMS identity.")
                require(sys.stdin.isatty(), "Enter the first administrator identity and password in your terminal.")
                self.state["bootstrap_started"] = True
                self.save()
                self.verify_snapshot()
                self.runtime_identity()
                self.bootstrap_first_admin()
                existing = self.sql("SELECT role,registration_source FROM cms_users ORDER BY id;")
            require(existing == ["admin\tapp:admin-bootstrap"], "First administrator identity is incomplete or unexpected.")
            self.runtime_identity()
            self.artisan("app:install:check", "--no-interaction", "--no-ansi")
        link = self.root / "public/storage"
        if not present(link):
            self.artisan("storage:link", "--no-interaction", "--no-ansi")
        require(link.is_symlink() and link.resolve() == (self.root / "storage/app/public").resolve(),
                "The public storage link does not match this application.")
        self.state["complete"] = True
        self.save()
        report("PASS", "First administrator and neutral installation check.")

    def serve(self) -> int:
        port = self.state["http_port"]
        self.runtime_identity()
        with socket.socket() as probe:
            probe.bind(("127.0.0.1", port))
        args = [self.php, "artisan", "serve", "--host=127.0.0.1", f"--port={port}", "--tries=1", "--no-reload"]
        server = subprocess.Popen(args, cwd=self.root, env=self.env, start_new_session=True)
        try:
            opener = build_opener(ProxyHandler({}))
            for _ in range(60):
                if server.poll() is not None:
                    raise InstallStop("FAILED", "The local CMS server exited before it was ready.")
                try:
                    with opener.open(self.origin + "/", timeout=1) as response:
                        if response.status == 200:
                            break
                except (OSError, URLError):
                    time.sleep(0.25)
            else:
                raise InstallStop("FAILED", "The local CMS did not return HTTP 200.")
            report("PASS", f"Local CMS is ready at {self.origin}/cms/admin. Press Ctrl-C to stop HTTP.")
            server.wait()
            raise InstallStop("FAILED", "The local CMS server exited.")
        except KeyboardInterrupt:
            return 0
        finally:
            if server.poll() is None:
                os.killpg(server.pid, signal.SIGTERM)
                server.wait(timeout=10)

    def install(self) -> int:
        require(sys.platform == "darwin" or sys.platform.startswith("linux"), "Use macOS or Linux with native MariaDB.")
        require(not re.search(r"\s", str(self.folder)), "Use a physical source path without whitespace for native Run34 process verification.")
        require(Path(self.php).is_file(), "Select an installed PHP executable with --php.")
        for tool in ("mariadb", "mariadbd", "mariadb-install-db", "mariadb-dump"):
            require(shutil.which(tool) is not None, f"Install the required native tool {tool} before continuing.")
        status, details = self.wizard.runtime_check(self.php, self.composer)
        require(status == "PASS", "Resolve the prerequisites with ./rise doctor. " + json.dumps(details))
        report("PASS", "PHP, Composer lock platform and native MariaDB prerequisites.")
        if not present(self.folder):
            self.initial_state()
        self.state = state_read(self.root)
        lock_path = self.folder / "install.lock"
        fd = os.open(lock_path, os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600)
        try:
            require(trusted(lock_path, stat.S_ISREG), "Unsafe installation lock.")
            try:
                fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except BlockingIOError:
                raise InstallStop("BLOCKED", "Another ./rise install is already running for this source.") from None
            self.state = state_read(self.root)
            verify_sources(self.root, self.state["source_sha256"])
            report("PASS", "Pinned source hashes match the original clean verification.")
            require(self.wizard.storage_status()[0] == "PASS", "Local storage is missing or unsafe.")
            self.origin = f"http://127.0.0.1:{self.state['http_port']}"
            self.database_paths()
            pin = self.wizard.enrollment_path()
            if present(pin) or self.state.get("snapshot"):
                self.verify_enrollment(pin)
            self.start_database()
            self.provision_schema()
            self.snapshot(needed=not self.state.get("complete"))
            self.dependencies()
            self.configuration()
            self.migrate(self.tables())
            self.first_admin()
            return self.serve()
        finally:
            os.close(fd)


def install(wizard, php: str, composer: str) -> int:
    previous_umask = os.umask(0o077)
    try:
        return LocalInstall(wizard, php, composer).install()
    except InstallStop as error:
        report(error.status, str(error))
        return {"ACTION_REQUIRED": 2, "BLOCKED": 1, "FAILED": 1}[error.status]
    except (KeyboardInterrupt, EOFError):
        report("ACTION_REQUIRED", "Stopped. Rerun ./rise install to verify and resume completed steps.")
        return 2
    except (OSError, ValueError, KeyError):
        report("BLOCKED", "A local file, port or receipt is unavailable. Preserve the installation and inspect the reported stage.")
        return 1
    finally:
        os.umask(previous_umask)
