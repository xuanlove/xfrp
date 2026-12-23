"""Test the actual Web ZIP with only PHP and database tools on the application PATH."""
import contextlib
import gzip
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import urllib.request
import zipfile

from xfrp_smoke import eventually, local_ports, process, request


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def verify(site):
    lines = (site / "SHA256SUMS").read_text(encoding="utf8").splitlines()
    listed = {}
    for line in lines:
        sha, name = line.split("  ", 1)
        assert sha == digest(site / name), name
        listed[name] = sha
    assert set(listed) == {p.relative_to(site).as_posix() for p in site.rglob("*") if p.is_file()} - {"SHA256SUMS"}
    for name in listed:
        parts = Path(name).parts
        assert not any(p.startswith(".env") or p in ("node_modules", "runtime", ".installed.lock", ".git",
                       "tests", "phpunit", "frontend") or p.endswith((".sqlite", ".sqlite3", ".pem", ".key"))
                       for p in parts), name
    manifest = json.loads((site / "manifest.json").read_text())
    assert manifest["revision"] == os.environ["GITHUB_SHA"]
    assert all(not k.startswith("phpunit/") for k in manifest["packages"])


def exercise(site, driver, legacy):
    port, offline = local_ports(2)
    base = f"http://127.0.0.1:{port}"
    initial = "Initial7-" + secrets.token_hex(8)
    updated = "Updated9-" + secrets.token_hex(8)
    args = dict(admin_user="webadmin", admin_pass=initial, db_driver=driver)
    dbfile = site / "database/xfrp.sqlite"
    environment = site / ".env"
    saved = site.parent / "saved"
    saved.mkdir()
    schemas = []
    mysql_args = ["mysql", "-h127.0.0.1", "-uroot", "-P" + os.environ["XFRP_TEST_MYSQL_PORT"]]
    mysql_env = dict(os.environ, MYSQL_PWD=os.environ["XFRP_TEST_MYSQL_PASSWORD"])

    def mysql(*params, data=None):
        subprocess.run([*mysql_args, *params], env=mysql_env, input=data, check=True)

    def new_db():
        name = "xfrp_web_" + secrets.token_hex(8)
        mysql("-e", f"CREATE DATABASE {name} CHARACTER SET utf8mb4")
        schemas.append(name)
        return name

    def cli(*params):
        result = subprocess.run(["php", "think", *params], cwd=site, capture_output=True, timeout=60)
        if result.returncode:
            raise RuntimeError(f"CLI {params[0]} exited {result.returncode}")
        return result.stdout

    def serve():
        return process(site.parent / "http.log", ["php", "-S", f"127.0.0.1:{port}", "-t", "public",
                                                  "public/router.php"], site)

    def login(password):
        result = request(base + "/admin/auth/login", "POST", {"username": "webadmin", "password": password})
        return {"Authorization": "Bearer " + result["token"]}

    def page(route):
        with urllib.request.urlopen(base + route, timeout=4) as response:
            return response.read()

    try:
        if driver == "mysql":
            args.update(mysql_name=new_db(), mysql_user="root", mysql_port=os.environ["XFRP_TEST_MYSQL_PORT"],
                        mysql_host="127.0.0.1", mysql_pass=os.environ["XFRP_TEST_MYSQL_PASSWORD"])
        schema = "install.sql" if driver == "mysql" else "install.sqlite.sql"
        schema_file = site / "database" / schema
        new_sql = schema_file.read_bytes()
        if legacy:
            previous = Path(sys.argv[2])
            shutil.copyfile(previous / "public/install.php", site / "public/install.php")
            old_sql = previous / "database" / schema
            assert b"public_fields" not in old_sql.read_bytes()
            shutil.copyfile(old_sql, schema_file)
        with serve():
            eventually(lambda: page("/install.php"), "installer")
            for url in ("/", "/admin/"):
                html = page(url).decode()
                asset = re.search(r'src="(/[^"]+\.js)"', html)
                assert asset and page(asset[1]), url
            result = request(base + "/install.php", "POST", args)
            assert result["driver"] == driver
        assert (site / "database/.installed.lock").is_file()
        (site / "public/install.php").unlink()
        schema_file.write_bytes(new_sql)
        shutil.copy2(environment, saved / ".env")
        shutil.copy2(site / "database/.installed.lock", saved / ".installed.lock")
        if legacy:
            if driver == "sqlite":
                shutil.copy2(dbfile, saved / "v0701.sqlite")
            else:
                with (saved / "v0701.sql").open("wb") as stream:
                    subprocess.run(["mysqldump", *mysql_args[1:], "--single-transaction", schemas[0]],
                                   stdout=stream, env=mysql_env, check=True)
            cli("xfrp:install", "--upgrade", "--preview-public")
            for _ in range(2):
                cli("xfrp:install", "--upgrade")
            assert environment.read_bytes() == (saved / ".env").read_bytes()
            assert (site / "database/.installed.lock").read_bytes() == (saved / ".installed.lock").read_bytes()
        with serve():
            eventually(lambda: page("/"), "new site")
            request(base + "/admin/auth/password", "PUT", {"old_password": initial, "new_password": updated}, login(initial))
            admin = login(updated)
            entry = request(base + "/admin/public-nodes", "POST",
                            dict(name="directory-fixture", server_addr="relay.example.org", server_port=7000), admin)
            directory_id = int(entry["id"])
            def verify_directory(headers):
                row = request(base + f"/admin/public-nodes/{directory_id}", headers=headers)
                assert row["revisions"][0]["after"]["name"] == "directory-fixture"
                public = request(base + f"/api/public/nodes/{directory_id}")
                assert public["quality"]["day"]["samples"] == 0
                assert "items" in request(base + "/admin/notifications", headers=headers)
            verify_directory(admin)
            node = request(base + "/admin/nodes", "POST", dict(name="package-fixture", server_addr="127.0.0.1",
                           server_port=offline, api_base_url=f"http://127.0.0.1:{offline}",
                           api_user="local", api_password="fixture-key"), admin)
            job = request(base + "/admin/nodes/check-all", "POST", headers=admin)["job_id"]
            cli("xfrp:queue-work", "--max-jobs=1")
            task = request(base + f"/admin/jobs/{job}", headers=admin)
            assert task["status"] == "completed" and task["result"]["checked"] == 1
            item = task["result"]["items"][0]
            # MySQL can return the last inserted primary key as a decimal string.
            assert item["id"] == int(node["id"]), (item["id"], node["id"])
            assert task["result"]["problems"] == 1 and item["recheck"], task["result"]
        cli("xfrp:backup")
        backup, = (site / "runtime/backups").glob("*.sqlite" if driver == "sqlite" else "*.sql.gz")
        if driver == "sqlite":
            dbfile.rename(site.parent / "post-install.sqlite")
            shutil.copy2(backup, dbfile)
        else:
            db = new_db()
            mysql(db, data=gzip.decompress(backup.read_bytes()))
            assert schemas[0] in environment.read_text()
            environment.write_text(environment.read_text().replace(schemas[0], db))
        with serve():
            eventually(lambda: page("/"), "restored site")
            restored = login(updated)
            assert request(base + f"/admin/jobs/{job}", headers=restored)["status"] == "completed"
            verify_directory(restored)
            print(driver, "directory history, sample queries and notification tables verified after restore")
        if legacy:
            if driver == "sqlite":
                with contextlib.closing(sqlite3.connect(saved / "v0701.sqlite")) as before:
                    assert before.execute("SELECT username FROM xfrp_users").fetchone()[0] == "webadmin"
                    assert "public_fields" not in [x[1] for x in before.execute("PRAGMA table_info(xfrp_nodes)")]
            else:
                old_db = new_db()
                mysql(old_db, data=(saved / "v0701.sql").read_bytes())
                rows = subprocess.check_output([*mysql_args, old_db, "-BN", "-e",
                    "SELECT username FROM xfrp_users; SHOW COLUMNS FROM xfrp_nodes LIKE 'public_fields'"], env=mysql_env)
                assert rows.strip() == b"webadmin"
        print(driver, "v0.70.1 schema, repeated upgrade and preserved snapshot" if legacy else "fresh install",
              "login, worker, first check and restored site passed", flush=True)
    finally:
        for name in schemas:
            mysql("-e", f"DROP DATABASE {name}")


def main():
    archive, = Path(sys.argv[1]).glob("xfrp-web-*.zip")
    assert Path(str(archive) + ".sha256").read_text().split()[0] == digest(archive)
    for tool in ("node", "npm", "composer"):
        assert not shutil.which(tool), f"unexpected build tool in deployment environment: {tool}"
    print("Clean deployment:", subprocess.check_output(["php", "-r", "echo PHP_VERSION;"]).decode(),
          "without node, npm or composer", flush=True)
    with tempfile.TemporaryDirectory() as tmp:
        work = Path(tmp)
        bins = work / "tools"
        bins.mkdir()
        for name in ("php", "mysql", "mysqldump"):
            (bins / name).symlink_to(shutil.which(name))
        os.environ["PATH"] = str(bins)
        assert not shutil.which("composer") and not shutil.which("node") and not shutil.which("npm")
        for driver in ("sqlite", "mysql"):
            for legacy in (False, True):
                parent = work / f"{driver}-{legacy}"
                with zipfile.ZipFile(archive) as z:
                    z.extractall(parent)
                site = parent / "xfrp-web"
                verify(site)
                exercise(site, driver, legacy)


if __name__ == "__main__":
    main()
