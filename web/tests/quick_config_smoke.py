"""Exercise the same frpc file through authenticated trials, restarts and recovery."""
import base64
import contextlib
import http.server
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import threading
import urllib.error
import urllib.request

from xfrp_smoke import ROOT, eventually, local_ports, process


class Origin(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        self.send_response(200)
        self.end_headers()
        self.wfile.write(b"xfrpc-phase-two")

    def log_message(self, *_):
        pass


def test_switch(work, binaries):
    a, b, api, local, remote, visitor, closed = local_ports(7)
    ext = ".exe" if os.name == "nt" else ""
    frps, frpc = (str(binaries / (name + ext)) for name in ("frps", "frpc"))
    cert, key = work / "tls.crt", work / "tls.key"
    if os.environ.get("TEST_CERT_DIR"):
        for dst in (cert, key):
            shutil.copyfile(Path(os.environ["TEST_CERT_DIR"]) / dst.name, dst)
    else:
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes",
                        "-days", "1", "-subj", "/CN=smoke", "-addext", "subjectAltName=IP:127.0.0.1",
                        "-keyout", str(key), "-out", str(cert)], check=True, stderr=subprocess.DEVNULL)

    cfg = work / "client.toml"
    proxy = f"""
[[proxies]]
name = "echo"
type = "tcp"
localIP = "127.0.0.1"
localPort = {local}
remotePort = {remote}

[[visitors]]
name = "preserved"
type = "stcp"
serverName = "private"
secretKey = "fixture-visitor"
bindAddr = "127.0.0.1"
bindPort = {visitor}
"""
    original = f"""# keep this comment
serverAddr = "127.0.0.1"
serverPort = {a} # primary listener
auth.token = "fixture-A"
transport.tls.trustedCaFile = {json.dumps(cert.as_posix())}
webServer.addr = "127.0.0.1"
webServer.port = {api}
webServer.user = "local"
webServer.password = "fixture-web"
{proxy}""".encode()
    cfg.write_bytes(original)
    auth = base64.b64encode(b"local:fixture-web").decode()

    def call(action="quick", body=None, expected=200):
        req = urllib.request.Request(f"http://127.0.0.1:{api}/api/config/{action}",
                                     headers={"Authorization": "Basic " + auth, "Content-Type": "application/json"},
                                     data=None if body is None else json.dumps(body).encode())
        try:
            resp = urllib.request.urlopen(req, timeout=18)
        except urllib.error.HTTPError as exc:
            resp = exc
        with resp:
            assert resp.status == expected, (action, resp.status, resp.read()[:180])
            assert resp.headers.get("Cache-Control") == "no-store"
            return json.load(resp)

    def attempt(port=b, token="fixture-B", expected=200):
        return call("apply", {"config_json": {
            "serverAddr": "127.0.0.1", "serverPort": port, "auth": {"method": "token", "token": token},
            "transport": {"protocol": "tcp", "tls": {"enable": True, "trustedCaFile": cert.as_posix()}},
            "webServer": {"port": 1, "password": "ignored"},
        }}, expected)

    # Two servers on one host need separate proxy listeners, as on two machines.
    # This also checks the relay on the intended node, never a lingering old session.
    listeners = {a: "127.0.0.1", b: "127.0.0.2"}
    direct = urllib.request.build_opener(urllib.request.ProxyHandler({}))

    def relay(port):
        with direct.open(f"http://{listeners[port]}:{remote}/", timeout=2) as resp:
            return resp.read() == b"xfrpc-phase-two"

    def verify(port):
        eventually(lambda: (s := call())["connected"] and s["port"] == port, "client login")
        eventually(lambda: relay(port), f"TLS relay via {listeners[port]}")

    with contextlib.ExitStack() as stack:
        server = stack.enter_context(http.server.HTTPServer(("127.0.0.1", local), Origin))
        threading.Thread(target=server.serve_forever, daemon=True).start()
        stack.callback(server.shutdown)
        nodes = {}
        for name, port in (("A", a), ("B", b)):
            path = work / f"{name}.toml"
            path.write_text(f"""
bindAddr = "127.0.0.1"
bindPort = {port}
proxyBindAddr = "{listeners[port]}"
auth.token = "fixture-{name}"
transport.tls.force = true
transport.tls.certFile = {json.dumps(cert.as_posix())}
transport.tls.keyFile = {json.dumps(key.as_posix())}
""", encoding="utf8")
            node = stack.enter_context(process(work / f"{name}.log", [frps, "-c", str(path)], work))

            nodes[name] = node

            def ready():
                if node.poll() is not None:
                    raise AssertionError(f"node {name} exited: " + (work / f"{name}.log").read_text()[-500:])
                with socket.create_connection(("127.0.0.1", port), timeout=1):
                    return True
            eventually(ready, f"start node {name}")

        @contextlib.contextmanager
        def start(n):
            log = work / f"client-{n}.log"
            with process(log, [frpc, "-c", str(cfg)], work) as client:
                try:
                    yield client
                except Exception:
                    print(log.read_text(errors="replace")[-900:])
                    raise

        with start(1):
            verify(a)
            attempt(token="[PROTECTED]", expected=400)
            attempt(token="wrong", expected=502)
            attempt(port=closed, expected=502)
            verify(a)
            state = attempt()["state"]
            assert state.get("trial") and state["disk"] == "different", state
            verify(b)
            assert cfg.read_bytes() == original
            print("Failed login and unavailable destination preserved A; trial B relayed TLS without writing")
        with start(2):
            verify(a)
            trial = attempt()["state"]["trial"]
            cfg.chmod(0o400)
            try:
                blocked = call()
                assert blocked["reason"] and not blocked.get("trial")
                call("save", {"id": trial}, 500)
                assert cfg.read_bytes() == original
            finally:
                cfg.chmod(0o600)
            edited = original + b"\n# concurrent edit\n"
            cfg.write_bytes(edited)
            call("save", {"id": trial}, 409)
            assert cfg.read_bytes() == edited
            verify(b)
            print("Restart returned to A, concurrent edit rejected")
        cfg.write_bytes(original)
        cfg.chmod(0o400)
        try:
            with start(3):
                verify(a)
                state = attempt()["state"]
                assert state["reason"] and not state.get("trial")
                verify(b)
                assert cfg.read_bytes() == original
        finally:
            cfg.chmod(0o600)
        with start(4):
            verify(a)
            fresh = attempt()["state"]["trial"]
            call("save", {"id": trial}, 409)
            result = call("save", {"id": fresh})
            assert result["disk"] == "saved" and result["restore"]
            assert cfg.read_bytes().endswith(proxy.encode())
            assert b"fixture-A" not in cfg.read_bytes() and b"# primary listener" in cfg.read_bytes()
            backup = Path(result["backup"])
            assert backup.read_bytes().endswith(original)
            if os.name != "nt":
                assert not backup.stat().st_mode & 0o077
            print("Read-only and stale trials blocked; explicit B save retained proxies, visitors and private backup")
        with start(5):
            verify(b)
            result = call("restore", {"id": call()["restore"]})
            assert result["disk"] == "different" and cfg.read_bytes() == original
            verify(b)
        with start(6):
            verify(a)
            print("Restart retained B, restoration recovered A byte-for-byte and TLS relay passed")
            trial = attempt()["state"]["trial"]
            verify(b)
            # Simulate an abrupt outage of our private test child. A graceful
            # frps shutdown may intentionally keep established connections alive.
            nodes["B"].kill()
            nodes["B"].wait(timeout=8)
            eventually(lambda: not call()["connected"], "trial connection lost")
            assert not call().get("trial")
            call("save", {"id": trial}, 409)
            assert cfg.read_bytes() == original
            print("Loss of B after trial blocked persistence and preserved A")
        with start(7):
            verify(a)
            if os.name != "nt":
                nodes["A"].terminate()
                assert nodes["A"].wait(timeout=8) == 0
                eventually(lambda: not call()["connected"], "graceful shutdown of A")
                assert cfg.read_bytes() == original
                print("After losing B the client restarted on A; frps handled SIGTERM cleanly")


if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="xfrp-switch-") as directory:
        test_switch(Path(directory), Path(os.environ.get("XFRP_BIN_DIR", ROOT / "frp/bin")).resolve())
