"""Build the deployable Web ZIP from a clean Git snapshot, never a running site."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[2]
FILES = {
    "think", "LICENSE.txt", "composer.json", "composer.lock",
    "database/install.sql", "database/install.sqlite.sql",
    "public/.htaccess", "public/index.php", "public/install.php",
    "public/install.sh", "public/router.php", "public/robots.txt", "public/favicon.ico",
    "extend/.gitignore", "view/README.md", "deploy/INSTALL.md",
    "deploy/crontab.example", "deploy/xfrp-queue-work.conf", "deploy/xfrp-queue-work.service",
}


def checksum(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def include(path):
    if any(p in (".git", "node_modules", "runtime", "tests", ".github", ".installed.lock")
           or p.startswith(".env") or p.endswith((".sqlite", ".sqlite3", ".sqlite-wal", ".sqlite-shm", ".key"))
           for p in path.parts):
        return False
    return (path.as_posix() in FILES or path.parts[0] in ("app", "config", "route", "vendor")
            or path.as_posix() == "public/index.html"
            or path.as_posix().startswith(("public/admin/", "public/static/public/")))


def build(version, output):
    revision = subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip()
    version = version or revision[:12]
    if not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9._-]{0,99}", version):
        raise ValueError("invalid version")
    output.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix="xfrp-web-build-") as d:
        source = Path(d) / "source.zip"
        subprocess.run(["git", "archive", "--format=zip", "-o", source, "HEAD", "web"], cwd=ROOT, check=True)
        with zipfile.ZipFile(source) as z:
            z.extractall(d)
        site = Path(d) / "web"
        # Omit tracked data and any previously built assets before generating either app.
        for folder in ("vendor", "public/admin", "public/static/public", "frontend/node_modules", "runtime"):
            if (site / folder).exists():
                shutil.rmtree(site / folder)
        if (site / ".env").exists() or (site / "database/.installed.lock").exists():
            raise RuntimeError("refusing to build from initialized source")
        subprocess.run(["composer", "install", "--no-interaction", "--no-dev", "--prefer-dist",
                        "--optimize-autoloader", "--no-plugins"], cwd=site, check=True)
        subprocess.run(["npm", "ci"], cwd=site / "frontend", check=True)
        subprocess.run(["npm", "run", "build:all"], cwd=site / "frontend", check=True)
        installed = json.loads((site / "vendor/composer/installed.json").read_text(encoding="utf8"))
        packages = {p["name"]: p["version"] for p in installed["packages"]}
        locked = json.loads((site / "composer.lock").read_text(encoding="utf8"))
        if installed.get("dev", True) or packages != {p["name"]: p["version"] for p in locked["packages"]}:
            raise RuntimeError("installed dependencies differ from production lock")
        paths = sorted(p.relative_to(site) for p in site.rglob("*")
                       if p.is_file() and include(p.relative_to(site)))
        required = FILES | {"vendor/autoload.php", "public/index.html", "public/admin/index.html"}
        missing = required - {p.as_posix() for p in paths}
        if missing:
            raise RuntimeError(f"missing package files: {sorted(missing)}")
        manifest = {"version": version, "revision": revision, "php": ">=8.2", "packages": packages,
                    "requirements": "deploy/INSTALL.md", "frontend_lock_sha256": checksum(site / "frontend/package-lock.json")}
        (site / "manifest.json").write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf8")
        paths.append(Path("manifest.json"))
        (site / "SHA256SUMS").write_text("".join(f"{checksum(site / p)}  {p.as_posix()}\n" for p in paths),
                                         encoding="utf8", newline="\n")
        paths.append(Path("SHA256SUMS"))
        archive = output / f"xfrp-web-{version}.zip"
        with zipfile.ZipFile(archive, "w", zipfile.ZIP_DEFLATED) as z:
            for path in paths:
                z.write(site / path, "xfrp-web/" + path.as_posix())
        digest = checksum(archive)
        (output / (archive.name + ".sha256")).write_text(f"{digest}  {archive.name}\n", encoding="utf8", newline="\n")
        print(f"Web ZIP {archive.name} at {revision} with {len(packages)} production packages, SHA-256 {digest}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--version")
    parser.add_argument("--output", type=Path, required=True)
    args = parser.parse_args()
    build(args.version, args.output.resolve())
