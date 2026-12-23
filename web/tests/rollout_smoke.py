"""Five isolated XFrp relays. Uses the real administrative API, SQL queue and encrypted credentials."""
import contextlib
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import socketserver
import sqlite3
import subprocess
import tempfile
import threading
import time
import urllib.error

from xfrp_smoke import PHP, ROOT, eventually, local_ports, process, request, seed_site


class Echo(socketserver.StreamRequestHandler):
    def handle(self):
        self.connection.settimeout(4)
        line = self.rfile.readline(80)
        self.wfile.write(line if self.server.healthy else b"bad\n")


def database(stack, site, db):
    if not os.environ.get("XFRP_TEST_MYSQL_PORT"):
        def sql(statement):
            with contextlib.closing(sqlite3.connect(db, timeout=8)) as conn, conn:
                return conn.execute(statement).fetchall()
        return sql

    password = os.environ["XFRP_TEST_MYSQL_PASSWORD"]
    port = os.environ["XFRP_TEST_MYSQL_PORT"]
    schema = "xfrp_rollout_" + secrets.token_hex(8)

    def sql(statement, select=True):
        out = subprocess.check_output(["mysql", "--host=127.0.0.1", "--port=" + port, "-uroot", "-BN",
                                       *([schema] if select else [])], env=dict(os.environ, MYSQL_PWD=password),
                                      input=statement.encode())
        return [line.split("\t") for line in out.decode().splitlines()]

    sql(f"CREATE DATABASE {schema} CHARACTER SET utf8mb4", False)
    stack.callback(sql, f"DROP DATABASE {schema}", False)
    installer = (ROOT / "web/database/install.sql").read_text(encoding="utf8")
    sql(installer[installer.index("SET NAMES utf8mb4;"):])
    with contextlib.closing(sqlite3.connect(db)) as conn:
        for table, fields in [
            ("users", "username,password,must_change_password,role,status"),
            ("nodes", "id,name,server_addr,server_port,api_base_url,api_user,api_password_encrypted,"
                      "node_token_encrypted,admin_secret_encrypted,config_version,full_config_json"),
            ("node_configs", "node_id,version,config_json,apply_status"),
        ]:
            for row in conn.execute(f"SELECT {fields} FROM xfrp_{table}"):
                values = ",".join("'" + str(value).replace("'", "''") + "'" for value in row)
                if table == "users":
                    sql(f"UPDATE xfrp_users SET password='{row[1]}',must_change_password=0 WHERE username='admin'")
                else:
                    sql(f"INSERT INTO xfrp_{table} ({fields}) VALUES ({values})")
    env = site / ".env"
    env.write_text(env.read_text().replace("DB_DRIVER = sqlite", "DB_DRIVER = mysql")
                   + f"\nDB_HOST = 127.0.0.1\nDB_PORT = {port}\nDB_NAME = {schema}\nDB_USER = root\nDB_PASS = {password}\n")
    return sql


@contextlib.contextmanager
def fleet():
    with contextlib.ExitStack() as stack:
        tmp = Path(stack.enter_context(tempfile.TemporaryDirectory(prefix="xfrp-rollout-")))
        site = tmp / "site"
        site.mkdir()
        ports = iter(local_ports(21))
        base = f"http://127.0.0.1:{next(ports)}"
        machines = [(next(ports), next(ports), next(ports), next(ports)) for _ in range(5)]
        db = seed_site(site, *machines[0][:2])
        shutil.copyfile(ROOT / "web/think", site / "think")
        sql = database(stack, site, db)
        for i, (dash, bind, _, _) in enumerate(machines[1:], 2):
            sql(f"""INSERT INTO xfrp_nodes (id,name,server_addr,server_port,api_base_url,api_user,
                api_password_encrypted,node_token_encrypted,admin_secret_encrypted,config_version,full_config_json)
                SELECT {i},'relay-{i}',server_addr,{bind},'http://127.0.0.1:{dash}',api_user,
                api_password_encrypted,node_token_encrypted,admin_secret_encrypted,1,full_config_json
                FROM xfrp_nodes WHERE id=1""")
            sql(f"""INSERT INTO xfrp_node_configs (node_id,version,config_json,apply_status)
                SELECT {i},1,config_json,apply_status FROM xfrp_node_configs WHERE node_id=1""")
        sql("""INSERT INTO xfrp_users (username,password,role,status,must_change_password)
            SELECT 'observer',password,'operator',1,0 FROM xfrp_users WHERE username='admin'""")
        probes = ",".join(f"{i}=>['name'=>'echo-{i}','port'=>{row[2]}]" for i, row in enumerate(machines[:4], 1))
        (site / "config/rollout.php").write_text("<?php return ['probes'=>[" + probes + "]];")
        if os.environ.get("QA_ENGINE"):
            shutil.copytree(ROOT / "web/public/admin", site / "public/admin")
        cert, key = tmp / "tls.crt", tmp / "tls.key"
        if os.environ.get("TEST_CERT_DIR"):
            for dest in (cert, key):
                shutil.copyfile(Path(os.environ["TEST_CERT_DIR"]) / dest.name, dest)
        else:
            subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes",
                            "-days", "1", "-subj", "/CN=smoke", "-addext", "subjectAltName=IP:127.0.0.1",
                            "-keyout", str(key), "-out", str(cert)], check=True, stderr=subprocess.DEVNULL)
        binaries = Path(os.environ.get("XFRP_BIN_DIR", ROOT / "frp/bin")).resolve()
        ext = ".exe" if os.name == "nt" else ""
        stack.enter_context(process(tmp / "php.log", [*PHP, "-S", base[7:], "-t", "public", "public/router.php"], site))

        def login(username):
            token = request(base + "/admin/auth/login", "POST",
                            {"username": username, "password": "smoke-admin-password"})["token"]
            return {"Authorization": "Bearer " + token}

        admin = eventually(lambda: login("admin"), "login")
        servers = []
        for i, (dash, bind, remote, local) in enumerate(machines, 1):
            server = stack.enter_context(socketserver.ThreadingTCPServer(("127.0.0.1", local), Echo))
            server.healthy = True
            servers.append(server)
            threading.Thread(target=server.serve_forever, daemon=True).start()
            stack.callback(server.shutdown)
            cfg = tmp / f"node{i}.toml"
            cfg.write_text(f"""
bindAddr = "127.0.0.1"
bindPort = {bind}
xfrpConfigVersion = 1
auth.token = "smoke-proxy-token"
transport.tls.force = true
transport.tls.certFile = {json.dumps(cert.as_posix())}
transport.tls.keyFile = {json.dumps(key.as_posix())}
webServer.addr = "127.0.0.1"
webServer.port = {dash}
webServer.user = "smoke"
webServer.password = "smoke-dashboard-password"
adminAPI.enable = true
adminAPI.nodeToken = "smoke-config-signing-token"
xfrpReport.enable = true
xfrpReport.apiBaseURL = "{base}"
xfrpReport.nodeId = {i}
xfrpReport.nodeName = "{'smoke' if i == 1 else 'relay-' + str(i)}"
xfrpReport.nodeToken = "smoke-heartbeat-token"
xfrpReport.intervalSeconds = 1
""", encoding="utf8")
            client = tmp / f"client{i}.toml"
            client.write_text(f"""
serverAddr = "127.0.0.1"
serverPort = {bind}
auth.token = "smoke-proxy-token"
transport.tls.trustedCaFile = {json.dumps(cert.as_posix())}
loginFailExit = false
[[proxies]]
name = "echo-{i}"
type = "tcp"
localIP = "127.0.0.1"
localPort = {local}
remotePort = {remote}
""", encoding="utf8")
            for binary, path in [("frps", cfg), ("frpc", client)]:
                stack.enter_context(process(path.with_suffix(".log"), [str(binaries / (binary + ext)), "-c", str(path)], tmp))

        def relay(idx):
            with socket.create_connection(("127.0.0.1", machines[idx-1][2]), timeout=3) as sock:
                sock.sendall(b"business-test\n")
                return sock.recv(128) == b"business-test\n"

        try:
            for i in range(1, 6):
                eventually(lambda: relay(i), f"relay {i}")
            eventually(lambda: int(sql("SELECT COUNT(*) FROM xfrp_ops_signals WHERE signal_key LIKE 'versions:%'")[0][0]) == 5,
                       "heartbeat evidence")
            print("Five authenticated XFrp nodes, five independent TLS echo relays and heartbeats ready", flush=True)
            yield base, admin, site, sql, servers, relay, login
        except Exception:
            for log in (site / "runtime").rglob("*.log"):
                lines = log.read_text(encoding="utf8", errors="replace").splitlines()
                print(log.name, [l[:180] for l in lines[-20:] if "error" in l.lower()][-3:])
            raise


def exercise(base, admin, site, sql, servers, relay, login):
    root = base + "/admin/rollouts"

    def api(path="", body=None, code=200, headers=admin, method=None):
        try:
            result = request(root + path, method or ("POST" if body is not None else "GET"), body, headers)
        except urllib.error.HTTPError as exc:
            with exc:
                assert exc.code == code, (path, exc.code, exc.read()[:200])
            return
        assert code == 200, (path, code)
        assert not any(token in json.dumps(result) for token in ("smoke-proxy-token", "smoke-config-signing-token",
                                                                  "smoke-dashboard-password", "smoke-heartbeat-token"))
        return result

    def tick():
        r = subprocess.run([*PHP, "think", "xfrp:queue-work", "--once"], cwd=site,
                           capture_output=True, timeout=40)
        assert r.returncode == 0 and b"retry" not in r.stdout and b"failed" not in r.stdout, r.stdout[-500:].decode(errors="replace")

    def wait(p, state):
        for _ in range(60):
            p = api(f"/{p['id']}")
            if p["state"] not in ("previewing", "running", "rolling_back", "verifying"):
                break
            if p["state"] == "verifying":
                time.sleep(1.1)
            tick()
        assert p["state"] == state, (state, p["state"], [(i["id"], i["status"], i["message"]) for i in p["items"]])
        return p

    def act(p, action, code=200, **kw):
        return api(f"/{p['id']}/actions", dict(revision=p["revision"], action=action, **kw), code)

    def versions():
        return [int(r[0]) for r in sql("SELECT config_version FROM xfrp_nodes ORDER BY id")]

    def manual_change(i):
        version = versions()[i-1]
        result = request(f"{base}/admin/nodes/{i}/config", "PUT",
                         {"base_version": version, "config": {"maxPortsPerClient": 7}}, admin)
        assert result["version"] == version + 1

    ids = [1, 2, 3, 4, 5]
    spec = dict(title="wave test", node_ids=ids, batch_size=2, allowPorts="1000-65535")
    observer = login("observer")
    api(code=403, headers=observer)
    api(body=spec, code=403, headers=observer)
    for override in ({"auth": {}}, {"serverAddr": "other"}, {"node_ids": [1, 1]}, {"allowPorts": "0-3100"},
                     {"node_ids": [9999]}, {"allowPorts": ""}, {"batch_size": 0}):
        api(body={**spec, **override}, code=409)
    blocked = wait(api(body={**spec, "allowPorts": "1"}), "blocked")
    assert all(i["affected"] for i in blocked["items"])
    act(blocked, "start", 409)
    assert versions() == [1]*5
    print("Role, immutable fields, invalid ranges and impacted live proxies blocked", flush=True)

    dash1, dash2 = [row[0] for row in sql("SELECT api_base_url FROM xfrp_nodes WHERE id IN (1,2) ORDER BY id")]
    sql(f"UPDATE xfrp_nodes SET api_base_url='{dash1}' WHERE id=2")
    try:
        mismatch = wait(api(body={**spec, "node_ids": [2]}), "blocked")
        assert "身份不符" in mismatch["items"][0]["message"], mismatch
    finally:
        sql(f"UPDATE xfrp_nodes SET api_base_url='{dash2}' WHERE id=2")
    group = api("/groups", {"name": "fleet", "node_ids": ids})
    api(body={**spec, "node_ids": ids[::-1], "group_id": group["id"]}, code=409)
    p = api(body={**spec, "group_id": group["id"]})
    api(f"/groups/{group['id']}", method="DELETE")
    p = wait(p, "ready")
    assert [i["batch"] for i in p["items"]] == [1, 2, 2, 3, 3]
    servers[0].healthy = False
    running = act(p, "start")
    act(p, "start", 409)
    p = wait(running, "paused")
    assert versions() == [2, 1, 1, 1, 1] and p["items"][0]["status"] == "probe_failed", (versions(), p["items"][0])
    servers[0].healthy = True
    p = wait(act(p, "rollback", node_ids=[1]), "rollback_done")
    assert versions() == [3, 1, 1, 1, 1] and p["items"][0]["status"] == "rolled_back"
    print("Pilot probe failed, 4 nodes untouched; selective rollback and live relay passed", flush=True)

    p = wait(api(body=spec), "ready")
    p = act(p, "start")
    tick()
    receipt = api(f"/{p['id']}")
    assert receipt["state"] == "verifying", receipt
    # Simulate loss of the worker's acknowledgement and expiry of its lease.
    sql(f"UPDATE xfrp_jobs SET status='processing',attempts=1,reserved_at='2000-01-01 00:00:00' "
        f"WHERE id={p['job_id']}")
    tick()
    p = wait(receipt, "waiting")
    assert versions() == [4, 1, 1, 1, 1]
    assert int(sql("SELECT COUNT(*) FROM xfrp_node_configs WHERE node_id=1")[0][0]) == 4
    manual_change(3)
    p = wait(act(p, "start"), "paused")
    assert versions() == [4, 2, 2, 1, 1]
    assert [i["status"] for i in p["items"]] == ["applied", "applied", "failed", "pending", "pending"]
    act(p, "start", 409)
    manual_change(2)
    p = wait(act(p, "rollback", node_ids=[1, 2]), "rollback_done")
    assert versions() == [5, 3, 2, 1, 1] and p["items"][1]["status"] == "skipped"
    print("Worker recovery, batch 2 conflict, batch 3 withheld and later manual version protected", flush=True)

    p = wait(api(body={**spec, "allowPorts": "1024-65535"}), "ready")
    p = wait(act(p, "start"), "waiting")
    p = act(p, "start")
    tick()
    # Lose trustworthy access after node 2 was sent, before the first verification.
    assert versions() == [6, 4, 2, 1, 1]
    sql(f"UPDATE xfrp_nodes SET api_base_url='{dash1}' WHERE id=2")
    try:
        p = wait(p, "paused")
        assert p["current"] == 2 and p["items"][1]["status"] == "uncertain"
        act(p, "rollback", 409, node_ids=[1])
        act(p, "start", 409)
        act(p, "resume", 409)
    finally:
        sql(f"UPDATE xfrp_nodes SET api_base_url='{dash2}' WHERE id=2")
    eventually(lambda: json.loads(sql("SELECT value_json FROM xfrp_ops_signals WHERE signal_key='versions:2'")[0][0])
               .get("applied") == 4, "node 2 heartbeat")
    p = wait(act(p, "recheck"), "paused")
    assert p["resumable"] and p["current"] == 3 and versions() == [6, 4, 2, 1, 1]
    p = wait(act(p, "resume"), "waiting")
    assert int(sql("SELECT COUNT(*) FROM xfrp_node_configs WHERE node_id=2")[0][0]) == 4
    print("Identity mismatch blocked, uncertain receipt rechecked without resend, explicit resume passed", flush=True)
    p = wait(act(p, "start"), "manual")
    assert relay(5) and p["current"] == 5
    act(p, "accept", code=409, node_id=5, note=" ")
    p = wait(act(p, "accept", node_id=5, note="Independent TCP echo verified"), "completed")
    assert all(i["status"] == "applied" and i["target"] == i["base"] + 1
               and i["events"][-1]["operator"] == "admin" and relay(i["id"]) for i in p["items"])
    assert versions() == [6, 4, 3, 2, 2]
    print("1+2+2 rollout completed with version, heartbeat, probe and manual evidence", flush=True)


if __name__ == "__main__":
    with fleet() as args:
        exercise(*args)
