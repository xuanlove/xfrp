"""Run against fresh frps/frpc binaries and a temporary ThinkPHP SQLite site."""
import contextlib
import ctypes
from ctypes import wintypes
import json
import os
from pathlib import Path
import shutil
import socket
import sqlite3
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
PHP = ["php"]
if os.name == "nt":
    PHP += ["-d", "extension=pdo_sqlite", "-d", "extension=sqlite3"]

NODE_ID = 1


def local_ports(count):
    with contextlib.ExitStack() as stack:
        sockets = [stack.enter_context(socket.socket()) for _ in range(count)]
        for sock in sockets:
            sock.bind(("127.0.0.1", 0))
        return [sock.getsockname()[1] for sock in sockets]


def request(url, method="GET", body=None, headers=None):
    req = urllib.request.Request(
        url, data=None if body is None else json.dumps(body).encode(),
        method=method, headers={"Content-Type": "application/json", **(headers or {})},
    )
    with urllib.request.urlopen(req, timeout=4) as response:
        result = json.load(response)
    if result["code"] != 0:
        raise RuntimeError(f"{method} {url}: {result['msg']}")
    return result["data"]


def eventually(action, label, timeout=25):
    end = time.monotonic() + timeout
    while True:
        try:
            result = action()
            if result:
                return result
        except (OSError, ValueError, RuntimeError, KeyError):
            if time.monotonic() >= end:
                raise
        if time.monotonic() >= end:
            raise RuntimeError(f"Timed out waiting for {label}")
        time.sleep(0.25)


@contextlib.contextmanager
def windows_process_tree(task):
    """Track the frps successor even after its original process exits."""
    kernel = ctypes.WinDLL("kernel32", use_last_error=True)
    kernel.CreateJobObjectW.argtypes = (ctypes.c_void_p, wintypes.LPCWSTR)
    kernel.CreateJobObjectW.restype = wintypes.HANDLE
    kernel.AssignProcessToJobObject.argtypes = (wintypes.HANDLE, wintypes.HANDLE)
    kernel.AssignProcessToJobObject.restype = wintypes.BOOL
    kernel.TerminateJobObject.argtypes = (wintypes.HANDLE, wintypes.UINT)
    kernel.TerminateJobObject.restype = wintypes.BOOL
    kernel.CloseHandle.argtypes = (wintypes.HANDLE,)
    kernel.CloseHandle.restype = wintypes.BOOL
    kernel.QueryInformationJobObject.argtypes = (
        wintypes.HANDLE, ctypes.c_int, ctypes.c_void_p, wintypes.DWORD, ctypes.c_void_p,
    )
    kernel.QueryInformationJobObject.restype = wintypes.BOOL

    class Accounting(ctypes.Structure):
        _fields_ = [
            ("total_user_time", ctypes.c_longlong), ("total_kernel_time", ctypes.c_longlong),
            ("period_user_time", ctypes.c_longlong), ("period_kernel_time", ctypes.c_longlong),
            ("page_faults", wintypes.DWORD), ("total", wintypes.DWORD),
            ("active", wintypes.DWORD), ("terminated", wintypes.DWORD),
        ]

    job = kernel.CreateJobObjectW(None, None)
    if not job:
        raise ctypes.WinError(ctypes.get_last_error())
    try:
        # Popen's Windows process handle keeps the identity stable across PID reuse.
        if not kernel.AssignProcessToJobObject(job, int(task._handle)):
            raise ctypes.WinError(ctypes.get_last_error())
        try:
            yield
        finally:
            if not kernel.TerminateJobObject(job, 1):
                raise ctypes.WinError(ctypes.get_last_error())

            def stopped():
                info = Accounting()
                if not kernel.QueryInformationJobObject(job, 1, ctypes.byref(info), ctypes.sizeof(info), None):
                    raise ctypes.WinError(ctypes.get_last_error())
                return info.active == 0

            eventually(stopped, "frps process tree shutdown", timeout=5)
    finally:
        kernel.CloseHandle(job)


def wait_for_windows_log_release(path):
    kernel = ctypes.WinDLL("kernel32", use_last_error=True)
    kernel.CreateFileW.argtypes = (
        wintypes.LPCWSTR, wintypes.DWORD, wintypes.DWORD, ctypes.c_void_p,
        wintypes.DWORD, wintypes.DWORD, wintypes.HANDLE,
    )
    kernel.CreateFileW.restype = wintypes.HANDLE
    kernel.CloseHandle.argtypes = (wintypes.HANDLE,)
    kernel.CloseHandle.restype = wintypes.BOOL

    def released():
        # Request DELETE access without deleting the log. Sharing this access
        # requires every inherited output handle to have been released.
        handle = kernel.CreateFileW(str(path), 0x10000, 7, None, 3, 0, None)
        if handle != ctypes.c_void_p(-1).value:
            kernel.CloseHandle(handle)
            return True
        error = ctypes.get_last_error()
        if error == 32:
            return False
        raise RuntimeError(f"Cannot check Windows log sharing: {ctypes.WinError(error)}")

    eventually(released, "frps log handle release", timeout=5)


@contextlib.contextmanager
def process(log_path, command, cwd, track_restarts=False):
    track_windows_tree = track_restarts and os.name == "nt"
    with log_path.open("wb") as log:
        task = subprocess.Popen(command, cwd=cwd, stdout=log, stderr=subprocess.STDOUT)
        try:
            tracking = windows_process_tree(task) if track_windows_tree else contextlib.nullcontext()
            with tracking:
                yield task
        finally:
            if task.poll() is None:
                task.terminate()
                try:
                    task.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    task.kill()
                    task.wait()
            if track_windows_tree:
                log.close()
                wait_for_windows_log_release(log_path)


def seed_site(site, dashboard_port, bind_port):
    web = ROOT / "web"
    for name in ("app", "config", "public"):
        if name == "public":
            (site / name).mkdir()
            for file in ("index.php", "router.php"):
                shutil.copy2(web / name / file, site / name / file)
        else:
            shutil.copytree(web / name, site / name)
    shutil.copytree(web / "vendor", site / "vendor")
    (site / "database").mkdir()
    (site / "database/.installed.lock").touch()
    (site / ".env").write_text(
        "DB_DRIVER = sqlite\n"
        "APP_DEBUG = false\n"
        "ENCRYPT_KEY = smoke-encryption-key-for-local-fixture\n"
        "JWT_SECRET = smoke-signing-key-with-at-least-32-bytes\n",
        encoding="utf-8",
    )
    code = r"""
require 'vendor/autoload.php';
use app\common\service\Encryptor;
$key = 'smoke-encryption-key-for-local-fixture';
echo json_encode([
    password_hash('smoke-admin-password', PASSWORD_DEFAULT),
    Encryptor::encryptWith('smoke-dashboard-password', $key),
    Encryptor::encryptWith('smoke-heartbeat-token', $key),
    Encryptor::encryptWith('smoke-config-signing-token', $key)
]);
"""
    password, dashboard_secret, heartbeat_secret, admin_secret = json.loads(
        subprocess.check_output([*PHP, "-r", code], cwd=site)
    )
    database = site / "database/xfrp.sqlite"
    with contextlib.closing(sqlite3.connect(database)) as db, db:
        db.executescript((web / "database/install.sqlite.sql").read_text(encoding="utf-8"))
        db.execute(
            "UPDATE xfrp_users SET password = ?, must_change_password = 0 WHERE username = 'admin'",
            (password,),
        )
        db.execute(
            """INSERT INTO xfrp_nodes (id, name, server_addr, server_port, api_base_url, api_user,
                api_password_encrypted, node_token_encrypted, admin_secret_encrypted,
                config_version, full_config_json)
                VALUES (?, 'smoke', '127.0.0.1', ?, ?, 'smoke', ?, ?, ?, 1, ?)""",
            (NODE_ID, bind_port, f"http://127.0.0.1:{dashboard_port}", dashboard_secret,
             heartbeat_secret, admin_secret, '{"auth":{"token":"smoke-proxy-token"}}'),
        )
        db.execute(
            """INSERT INTO xfrp_node_configs (node_id, version, config_json, apply_status)
               VALUES (?, 1, ?, 'applied')""",
            (NODE_ID, '{"auth":{"token":"smoke-proxy-token"}}'),
        )
    return database


def verify_key_rotation(site, database):
    """Rotate a restored site's keys before the first Web request creates runtime."""
    shutil.copy2(ROOT / "web/think", site / "think")
    command = [*PHP, "think", "xfrp:key-rotate"]
    runtime = site / "runtime"
    lock = runtime / "key-rotate.lock"

    def snapshot():
        with contextlib.closing(sqlite3.connect(database)) as db:
            fields = db.execute(
                "SELECT api_password_encrypted, node_token_encrypted, admin_secret_encrypted "
                "FROM xfrp_nodes WHERE id = ?", (NODE_ID,),
            ).fetchone()
        return (site / ".env").read_bytes(), fields

    before = snapshot()
    subprocess.run([*command, "--dry-run"], cwd=site, capture_output=True, check=True, timeout=30)
    assert snapshot() == before and not runtime.exists()
    subprocess.run([*command, "--yes"], cwd=site, capture_output=True, check=True, timeout=30)
    after = snapshot()
    assert lock.is_file() and before[0] != after[0]
    assert all(old != new for old, new in zip(before[1], after[1]))

    # A non-file lock path must stop rotation before any environment or data writes.
    lock.unlink()
    lock.mkdir()
    try:
        result = subprocess.run([*command, "--yes"], cwd=site, capture_output=True, timeout=30)
        assert result.returncode == 1 and snapshot() == after
    finally:
        lock.rmdir()
    print("Cold key rotation, dry run and lock failure checks passed")


def check_status(database, version):
    with contextlib.closing(sqlite3.connect(database)) as db:
        row = db.execute(
            "SELECT apply_status FROM xfrp_node_configs WHERE node_id = ? AND version = ?",
            (NODE_ID, version),
        ).fetchone()
    return row[0] if row else None


def verify_installation(directory):
    directory.mkdir()
    installer = (ROOT / "web/public/install.php").read_text(encoding="utf-8")
    start = installer.index("function checkEnvironment(")
    end = installer.index("function renderInstalledPage(")
    # Run the actual setup functions without the HTTP entry point.
    harness = directory / "verify.php"
    harness.write_text(
        "<?php\ndefine('DB_DIR', __DIR__);\ndefine('ENV_FILE', __DIR__ . '/.env');\n"
        + installer[start:end]
        + r"""
$schema = DB_DIR . '/install.sqlite.sql';
$original = file_get_contents($schema);
$broken = $original . "UNRECOGNIZED INSTALL FIXTURE;\n";
file_put_contents($schema, $broken);
try {
    installDatabase('sqlite', [], 'fixture-admin', 'FixtureAdmin09');
    throw new LogicException('setup accepted an invalid statement');
} catch (PDOException $error) {
    $db = new PDO('sqlite:' . DB_DIR . '/xfrp.sqlite');
    if ($db->query("SELECT name FROM sqlite_master WHERE name='xfrp_users'")->fetchColumn() !== false) {
        throw new LogicException('partial SQLite initialization remained visible');
    }
    unset($db);
}
file_put_contents($schema, $original);
$result = installDatabase('sqlite', [], 'fixture-admin', 'FixtureAdmin09');
if ($result['tables'] < 10 || $result['resumed']) {
    throw new LogicException('fresh database initialization did not complete');
}
$resumed = installDatabase('sqlite', [], 'fixture-admin', 'FixtureAdmin09');
if (!$resumed['resumed'] || $resumed['id'] !== $result['id']) {
    throw new LogicException('setup could not resume after a database-only initialization');
}
$password = 'Fixture;Password"09';
$config = ['host'=>'127.0.0.1', 'port'=>'3306', 'user'=>'fixture', 'pass'=>$password, 'name'=>'xfrp', 'charset'=>'utf8mb4'];
$environment = parse_ini_string(buildEnvFile('mysql', $config, 'jwt', 'enc', 'token'), false, INI_SCANNER_RAW);
if ($environment['DB_PASS'] !== $password) {
    throw new LogicException('MySQL password changed during environment encoding');
}
$mysql = splitSql(file_get_contents(DB_DIR . '/install.sql'), 'mysql');
foreach ($mysql as $statement) {
    if (preg_match('/^(?:USE|CREATE DATABASE|DROP TABLE)\b/i', $statement)) {
        throw new LogicException('MySQL setup can leave or replace the selected schema');
    }
}
atomicInstallFile(ENV_FILE, "XFRP_INSTALL_ID = " . $result['id'] . "\n");
if (!isInstalledEnvironment($result['id'])) {
    throw new LogicException('an interrupted setup cannot recognize its saved environment');
}
echo "Install retry and environment round trip passed\n";
""",
        encoding="utf-8",
    )
    for schema in ("install.sqlite.sql", "install.sql"):
        shutil.copy2(ROOT / "web/database" / schema, directory / schema)
    result = subprocess.run([*PHP, "-d", "display_errors=stderr", str(harness)], capture_output=True, text=True, encoding="utf-8", errors="replace")
    if result.returncode or "Install retry and environment round trip passed" not in result.stdout:
        raise AssertionError(result.stdout + result.stderr)
    print(result.stdout.strip())


def exercise(tmp, site, frps, frpc):
    http_port, dashboard, bind, vhost, remote, local = local_ports(6)
    base = f"http://127.0.0.1:{http_port}"
    database = seed_site(site, dashboard, bind)
    verify_key_rotation(site, database)
    cert, key = tmp / "tls.crt", tmp / "tls.key"
    subprocess.run(
        ["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
         "-subj", "/CN=smoke", "-addext", "subjectAltName=IP:127.0.0.1",
         "-keyout", str(key), "-out", str(cert)],
        check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
    )
    config = tmp / "frps.toml"
    config.write_text(f"""
bindAddr = "127.0.0.1"
bindPort = {bind}
xfrpConfigVersion = 1
auth.token = "smoke-proxy-token"
transport.tls.force = true
transport.tls.certFile = {json.dumps(cert.as_posix())}
transport.tls.keyFile = {json.dumps(key.as_posix())}
webServer.addr = "127.0.0.1"
webServer.port = {dashboard}
webServer.user = "smoke"
webServer.password = "smoke-dashboard-password"
adminAPI.enable = true
adminAPI.nodeToken = "smoke-config-signing-token"
xfrpReport.enable = true
xfrpReport.apiBaseURL = "{base}"
xfrpReport.nodeId = {NODE_ID}
xfrpReport.nodeName = "smoke"
xfrpReport.nodeToken = "smoke-heartbeat-token"
xfrpReport.intervalSeconds = 1
""", encoding="utf-8")
    # Verify an inherited upgrade preserves the existing revision and listeners.
    upgraded = tmp / "upgraded.toml"
    subprocess.run(
        [str(frps), "prepare-upgrade", "-c", str(config), "--output", str(upgraded),
         "--tls-cert", str(cert), "--tls-key", str(key)],
        check=True, cwd=tmp,
    )
    client_config = tmp / "frpc.toml"
    client_config.write_text(f"""
serverAddr = "127.0.0.1"
serverPort = {bind}
auth.token = "smoke-proxy-token"
transport.tls.trustedCaFile = {json.dumps(cert.as_posix())}

[[proxies]]
name = "smoke"
type = "tcp"
localIP = "127.0.0.1"
localPort = {local}
remotePort = {remote}
""", encoding="utf-8")
    auth = {"X-Node-Id": str(NODE_ID), "X-Node-Token": "smoke-heartbeat-token"}
    login = {"username": "admin", "password": "smoke-admin-password"}
    endpoint = f"{base}/admin/nodes/{NODE_ID}/config"
    with contextlib.ExitStack() as stack:
        stack.enter_context(process(
            tmp / "php.log", [*PHP, "-S", f"127.0.0.1:{http_port}", "-t", "public", "public/router.php"], site
        ))
        token = eventually(lambda: request(base + "/admin/auth/login", "POST", login)["token"], "admin login")
        admin = {"Authorization": f"Bearer {token}"}
        stack.enter_context(process(tmp / "frps.log", [str(frps), "-c", str(upgraded)], tmp, track_restarts=True))
        eventually(lambda: request(base + "/api/nodes/check-dashboard", headers=auth)["ok"], "Dashboard")
        initial = request(endpoint + "/status", headers=admin)
        assert initial["platform_version"] == 1 and initial["confirmed_version"] is None, initial
        result = request(endpoint, "PUT", {"config": {"vhostHTTPPort": vhost}, "base_version": 1}, admin)
        assert result["apply_status"] == "pending" and result["version"] == 2, result
        eventually(lambda: check_status(database, 2) == "applied", "restart and version confirmation")
        try:
            request(endpoint, "PUT", {"config": {"maxPortsPerClient": 5}, "base_version": 1}, admin)
        except urllib.error.HTTPError as error:
            assert error.code == 409, error
        else:
            raise AssertionError("A stale baseline was accepted")
        snapshot = request(base + "/api/nodes/config-pull", headers=auth)
        assert snapshot["config"] == {"auth": {"token": "smoke-proxy-token"}, "vhostHTTPPort": vhost}, snapshot
        result = request(endpoint + "/rollback", "POST", {"version": 1}, admin)
        assert result["apply_status"] == "pending" and result["version"] == 3, result
        eventually(lambda: check_status(database, 3) == "applied", "rollback confirmation")
        snapshot = request(base + "/api/nodes/config-pull", headers=auth)
        assert snapshot["config"]["vhostHTTPPort"] is None, snapshot
        deployment = request(endpoint + "/status", headers=admin)
        assert deployment["platform_version"] == deployment["confirmed_version"] == 3, deployment
        assert deployment["latest"]["status"] == "applied" and deployment["last_heartbeat_at"], deployment
        health = request(f"{base}/admin/nodes/{NODE_ID}/check", "POST", headers=admin)
        assert health["tcp"]["ok"] and health["api"]["ok"] and health["frp_check"]["is_frp"], health

        # An unrelated listener can collide after preflight. The node must
        # recover its last working config without asking the backend to restart it again.
        with socket.socket() as occupied:
            occupied.bind(("127.0.0.1", 0))
            occupied.listen()
            result = request(endpoint, "PUT", {
                "config": {"vhostHTTPPort": occupied.getsockname()[1]},
                "base_version": 3,
            }, admin)
            assert result["apply_status"] == "pending" and result["version"] == 4, result
            eventually(lambda: check_status(database, 4) == "failed", "failed startup and automatic recovery")
            eventually(lambda: request(base + "/api/nodes/check-dashboard", headers=auth)["ok"], "recovered Dashboard")
            deployment = request(endpoint + "/status", headers=admin)
            assert deployment["confirmed_version"] == 3 and deployment["latest"]["status"] == "failed", deployment
            assert deployment["published_version"] == 3 and deployment["rejected_version"] == 4, deployment
            snapshot = request(base + "/api/nodes/config-pull", headers=auth)
            assert snapshot["config_version"] == 3 and snapshot["config"]["vhostHTTPPort"] is None, snapshot
            result = request(endpoint, "PUT", {"config": {"maxPortsPerClient": 5}, "base_version": 4}, admin)
            assert result["version"] == 5 and result["apply_status"] == "applied", result
            snapshot = request(base + "/api/nodes/config-pull", headers=auth)
            assert snapshot["config_version"] == 5 and snapshot["config"]["vhostHTTPPort"] is None, snapshot

        # A real frpc TLS login must preserve enough configuration to relay traffic after rollback.
        stack.enter_context(process(tmp / "frpc.log", [str(frpc), "-c", str(client_config)], tmp))
        stack.enter_context(process(
            tmp / "origin.log", [sys.executable, "-m", "http.server", str(local), "--bind", "127.0.0.1"], tmp
        ))
        def tunneled_http():
            with urllib.request.urlopen(f"http://127.0.0.1:{remote}/", timeout=1) as response:
                return response.status == 200

        eventually(tunneled_http, "verified TLS tunnel")


def main():
    suffix = ".exe" if os.name == "nt" else ""
    frps = ROOT / "frp/bin" / f"frps{suffix}"
    frpc = ROOT / "frp/bin" / f"frpc{suffix}"
    with tempfile.TemporaryDirectory(prefix="xfrp-smoke-") as directory:
        tmp = Path(directory)
        site = tmp / "site"
        site.mkdir()
        try:
            verify_installation(tmp / "installer")
            exercise(tmp, site, frps, frpc)
        except Exception:
            for log in sorted(tmp.glob("*.log")):
                print(f"--- {log.name} ---")
                print(log.read_text(encoding="utf-8", errors="replace")[-6000:])
            raise
    print("XFrp control plane, restart, rollback and TLS tunnel passed")


if __name__ == "__main__":
    main()
