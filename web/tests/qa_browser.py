"""Exercise the production-mode fixtures using an isolated Chromium test runner."""

import base64
import contextlib
import hashlib
import hmac
import json
import os
from pathlib import Path
import re
import runpy
import shutil
import sqlite3
import struct
import subprocess
import sys
import tempfile
import time
import traceback
from urllib.parse import urlsplit

from playwright.sync_api import Error as BrowserError, expect, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
SMOKE = runpy.run_path(str(ROOT / "web/tests/xfrp_smoke.py"))
PHP = ["php", "-d", "display_errors=0", "-d", "log_errors=1"]
ADMIN_PASSWORD = "smoke-admin-password"
MEMBER_PASSWORD = "Fixture-Web-2026!"
RESULTS = []
STATE = {}
DIAGNOSTICS = []


def url_is(path):
    return re.compile(re.escape(path) + r"(?:[?#].*)?$")


def run(case_id, title, check, needs=()):
    if any(not STATE.get(dep) for dep in needs):
        result = dict(id=case_id, title=title, result="blocked", detail="precondition failed")
    else:
        try:
            detail = check()
            result = dict(id=case_id, title=title, result="pass", detail=detail or "")
        except Exception as error:
            frames = traceback.extract_tb(error.__traceback__)
            local_frames = [f for f in frames if f.filename.endswith("qa_browser.py") and f.name != "run"]
            frame = local_frames[-1] if local_frames else frames[-1]
            parts = [str(error).strip().splitlines()[0] if str(error).strip() else "",
                     f"{frame.name}:{frame.lineno} {frame.line or ''}"]
            debug = str(error).splitlines()[1:6]
            result = dict(id=case_id, title=title, result="fail",
                          detail=f"{type(error).__name__}: " + " ".join(parts + debug))
    RESULTS.append(result)
    STATE[case_id] = result["result"] == "pass"
    print("QA_RESULT " + json.dumps(result, ensure_ascii=False), flush=True)


def request(api, base, path, method="GET", payload=None, status=200, headers=None):
    options = {"method": method, "headers": {"accept": "application/json", **(headers or {})}}
    if payload is not None:
        options["data"] = payload
    response = api.fetch(base + path, **options)
    assert response.status == status, f"{method} {path}: expected {status}, got {response.status}"
    doc = response.json()
    if status == 200:
        assert doc["code"] == 0, f"{method} {path}: application code {doc['code']}"
    return doc["data"] if status == 200 else doc


def login(page, base, user="admin", password=ADMIN_PASSWORD):
    page.goto(base + "/admin/login")
    page.get_by_placeholder("请输入用户名", exact=True).fill(user)
    page.get_by_placeholder("请输入密码", exact=True).fill(password)
    page.get_by_role("button", name=re.compile(r"^登\s*录$")).click()


def row(page, name):
    return page.locator("tr").filter(has_text=name).first


def totp(secret, offset=0):
    key = base64.b32decode(secret + "=" * (-len(secret) % 8))
    digest = hmac.new(key, struct.pack(">Q", int(time.time()) // 30 + offset), hashlib.sha1).digest()
    start = digest[-1] & 15
    return f"{(int.from_bytes(digest[start:start + 4], 'big') & 0x7fffffff) % 1000000:06d}"


def config(path, content):
    path.write_text(content, encoding="utf-8")
    return path


def make_site(path):
    for name in ("app", "config", "database", "extend", "public", "route", "vendor"):
        origin = ROOT / "web" / name
        shutil.copytree(origin, path / name)
    shutil.copyfile(ROOT / "web/think", path / "think")


def exercise(browser, tmp, stack):
    web_port, installer_port, dashboard, bind, target, local, client_dash = SMOKE["local_ports"](7)
    base = f"http://127.0.0.1:{web_port}"
    installer_url = f"http://127.0.0.1:{installer_port}"
    dash_url = f"http://127.0.0.1:{dashboard}"
    client_url = f"http://127.0.0.1:{client_dash}"
    site = tmp / "web"
    installer = tmp / "installer"
    site.mkdir()
    database = SMOKE["seed_site"](site, dashboard, bind)
    shutil.copytree(ROOT / "web/public", site / "public", dirs_exist_ok=True)
    make_site(installer)
    shutil.copyfile(ROOT / "web/think", site / "think")
    for name in ("extend","route"):
        shutil.copytree(ROOT/"web"/name,site/name)
    marker = "qa-production-failure-marker"
    with (site / "app/api/route/app.php").open("a", encoding="utf-8") as route:
        route.write("\nRoute::get('qa-production-fixture', static function () { throw new \\RuntimeException('" + marker + "'); });\n")

    def serve(directory, port):
        return stack.enter_context(SMOKE["process"](
            tmp / f"php-{port}.log", [*PHP, "-S", f"127.0.0.1:{port}", "-t", "public", "public/router.php"], directory
        ))

    serve(site, web_port)
    serve(installer, installer_port)
    cert, key = tmp / "loopback.crt", tmp / "loopback.key"
    subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                    "-subj", "/CN=qa", "-addext", "subjectAltName=IP:127.0.0.1",
                    "-keyout", str(key), "-out", str(cert)], check=True,
                   stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    server_config = config(tmp / "frps.toml", f"""
bindAddr = "127.0.0.1"
bindPort = {bind}
xfrpConfigVersion = 1
auth.token = "smoke-proxy-token"
transport.tls.force = true
transport.tls.certFile = {json.dumps(str(cert))}
transport.tls.keyFile = {json.dumps(str(key))}
webServer.addr = "127.0.0.1"
webServer.port = {dashboard}
webServer.user = "smoke"
webServer.password = "smoke-dashboard-password"
adminAPI.enable = true
adminAPI.allowInsecureHTTP = true
adminAPI.nodeToken = "smoke-config-signing-token"
xfrpReport.enable = true
xfrpReport.apiBaseURL = "{base}"
xfrpReport.nodeId = 1
xfrpReport.nodeName = "smoke"
xfrpReport.nodeToken = "smoke-heartbeat-token"
xfrpReport.intervalSeconds = 1
""")
    client_config = config(tmp / "frpc.toml", f"""
serverAddr = "127.0.0.1"
serverPort = {bind}
auth.token = "smoke-proxy-token"
transport.tls.trustedCaFile = {json.dumps(str(cert))}
loginFailExit = false
webServer.addr = "127.0.0.1"
webServer.port = {client_dash}
webServer.user = "qa-client"
webServer.password = "qa-client-fixture"
[[proxies]]
name = "qa-browser-proxy"
type = "tcp"
localIP = "127.0.0.1"
localPort = {local}
remotePort = {target}
""")
    def start(name, args):
        return stack.enter_context(SMOKE["process"](tmp / f"{name}.log", args, tmp))
    start("origin", [sys.executable, "-m", "http.server", str(local), "--bind", "127.0.0.1", "--directory", str(site/"public")])
    start("frps", [str(ROOT/"frp/bin/frps"), "-c", str(server_config)])
    import urllib.request
    def dashboard_ready():
        with urllib.request.urlopen(dash_url+"/healthz", timeout=2) as response:
            return response.status==200
    SMOKE["eventually"](dashboard_ready,"frps Dashboard readiness")
    start("frpc", [str(ROOT/"frp/bin/frpc"), "-c", str(client_config)])

    def wire_page(page):
        page.set_default_timeout(9500)
        page.on("pageerror", lambda e: DIAGNOSTICS.append(("page",urlsplit(page.url).path,str(e)[:200])))
        page.on("response", lambda r: DIAGNOSTICS.append(("asset",urlsplit(r.url).path,r.status))
                if r.status >= 400 and r.request.resource_type in {"script","stylesheet","document"} else None)
        page.on("console", lambda m: DIAGNOSTICS.append(("console",urlsplit(page.url).path,m.text[:200]))
                if m.type == "error" else None)

    pctx = browser.new_context()
    pctx.on("page",wire_page)
    admin = pctx.new_page()
    ctx = browser.new_context()
    ctx.on("page",wire_page)
    guest = ctx.new_page()

    def open_app():
        SMOKE["eventually"](lambda: request(ctx.request,base,"/api/auth/settings"), "public settings")
        guest.goto(base + "/")
        expect(guest.locator(".home-view")).to_be_visible(timeout=10000)
        guest.get_by_role("button", name="搜索", exact=True).click()
        guest.get_by_role("button", name="重置", exact=True).click()
        guest.get_by_role("link",name="安装",exact=True).first.click()
        expect(guest).to_have_url(url_is("/install"))
        expect(guest.get_by_role("heading", level=1)).to_be_visible(timeout=10000)
        return "catalog search, reset and installation guide"

    def install():
        guest.goto(installer_url + "/install.php")
        expect(guest.locator("#toStep2")).to_be_enabled()
        guest.locator("#toStep2").click()
        guest.locator('input[name="admin_pass"]').fill("Fixture-Install-2026!")
        guest.get_by_role("button", name="开始安装").click()
        expect(guest.locator("#step4")).to_be_visible(timeout=20000)
        assert (installer/"database/.installed.lock").is_file()
        assert sqlite3.connect(installer/"database/xfrp.sqlite").execute(
            "SELECT role FROM xfrp_users WHERE username='admin'"
        ).fetchone()[0]=="superadmin"
        guest.reload()
        expect(guest.get_by_text("系统已经安装过了", exact=True)).to_be_visible()
        return "environment check, SQLite install and repeat-install lock"

    def authn():
        admin.goto(base + "/admin/nodes")
        expect(admin).to_have_url(url_is("/admin/login"))
        admin.get_by_placeholder("请输入用户名", exact=True).fill("admin")
        admin.get_by_placeholder("请输入密码", exact=True).fill("Incorrect-Fixture")
        with admin.expect_response(lambda r: urlsplit(r.url).path == "/admin/auth/login" and r.request.method == "POST") as bad:
            admin.get_by_role("button", name=re.compile(r"^登\s*录$")).click()
        assert bad.value.json()["code"] != 0
        login(admin, base)
        expect(admin).to_have_url(url_is("/admin/dashboard"))
        assert request(pctx.request,base,"/admin/auth/profile")["role"] == "superadmin"
        cookie = next(c for c in pctx.cookies() if c["name"] == "xfrp_token")
        assert cookie["httpOnly"] and cookie["sameSite"] == "Lax"
        admin.reload()
        expect(admin).to_have_url(url_is("/admin/dashboard"))
        return "unauthenticated redirect, invalid password, successful login and cookie persistence"

    def dashboard():
        admin.goto(base+"/admin/nodes")
        expect(row(admin,"smoke")).to_be_visible()
        admin.get_by_placeholder("名称/地址搜索").fill("qa-missing-node")
        admin.get_by_role("button", name="搜索", exact=True).click()
        expect(row(admin,"smoke")).to_have_count(0)
        admin.get_by_role("button", name="重置", exact=True).click()
        expect(row(admin,"smoke")).to_be_visible()

    def users():
        admin.goto(base+"/admin/users")
        admin.get_by_role("button",name="新建用户").click()
        dialog=admin.get_by_role("dialog")
        dialog.get_by_placeholder("请输入用户名").fill("qa-viewer")
        dialog.get_by_placeholder("请输入密码").fill(MEMBER_PASSWORD)
        dialog.get_by_role("button",name="保存",exact=True).click()
        expect(row(admin,"qa-viewer")).to_be_visible()
        data=request(pctx.request,base,"/admin/users?keyword=qa-viewer")
        fixture=data["items"][0]
        assert fixture["username"]=="qa-viewer" and fixture["role"]=="viewer"
        return "created through UI; filtered server list agrees"

    def rbac():
        viewer = browser.new_context()
        try:
            page=viewer.new_page()
            login(page,base,"qa-viewer",MEMBER_PASSWORD)
            expect(page).to_have_url(url_is("/admin/dashboard"))
            page.goto(base+"/admin/nodes")
            expect(row(page,"smoke")).to_be_visible()
            expect(page.get_by_role("button",name="新建节点")).to_have_count(0)
            request(viewer.request,base,"/admin/users",status=403)
            request(viewer.request,base,"/admin/nodes/1/config","PUT",{"config":{"maxPortsPerClient":2},"base_version":1},
                    403, {"X-Requested-With":"XMLHttpRequest"})
        finally:
            viewer.close()
        return "viewer sees nodes and cannot modify configurations or manage users"

    xhr={"X-Requested-With":"XMLHttpRequest"}
    def settings():
        admin.goto(base+"/admin/settings")
        expect(admin).to_have_url(url_is("/admin/settings"))
        request(pctx.request,base,"/admin/settings","PUT",{"register_mode":"invite"},headers=xhr)
        assert request(ctx.request,base,"/api/auth/settings")["register_mode"]=="invite"
        return "settings page reached; registration setting persisted and visible to public endpoint"

    def invite():
        admin.goto(base + "/admin/invite-codes")
        admin.get_by_role("button",name="批量生成",exact=True).click()
        dialog=admin.get_by_role("dialog")
        dialog.get_by_placeholder(re.compile("选填")).fill("QA chromium invite")
        with admin.expect_response(lambda r: "/admin/invite-codes/batch" in r.url and r.request.method=="POST") as reply:
            dialog.get_by_role("button",name=re.compile(r"生成|确定")).last.click()
        body=reply.value.json()
        assert body["code"]==0, f"invite generation returned {body['code']}"
        code=body["data"]["codes"][0]
        STATE["invite_code"]=code.get("code") if isinstance(code,dict) else code
        assert STATE["invite_code"]

    def register():
        guest.goto(base + "/register")
        guest.get_by_placeholder(re.compile("^用户名")).fill("qa_member")
        guest.get_by_placeholder(re.compile("^密码")).fill(MEMBER_PASSWORD)
        guest.get_by_placeholder("确认密码",exact=True).fill(MEMBER_PASSWORD)
        guest.get_by_placeholder("邀请码",exact=True).fill(STATE["invite_code"])
        username=guest.get_by_placeholder(re.compile("^用户名"))
        username.fill("bad-name")
        guest.get_by_role("button",name="注册",exact=True).click()
        expect(guest.get_by_text("用户名仅支持 3-32 位字母数字下划线",exact=True)).to_be_visible()
        username.fill("qa_member")
        with guest.expect_response(lambda r: "/api/auth/register" in r.url and r.request.method=="POST") as reply:
            guest.get_by_role("button",name="注册",exact=True).click()
        assert reply.value.json()["code"]==0
        login(guest,base,"qa_member",MEMBER_PASSWORD)
        expect(guest).to_have_url(url_is("/admin/dashboard"))
        return "public invite registration and first login"

    def lifecycle():
        admin.goto(base+"/admin/nodes/1")
        expect(admin.get_by_text("概览",exact=True)).to_be_visible()
        data=SMOKE["eventually"](lambda: request(pctx.request,base,"/admin/nodes/1/server-info"), "server info")
        assert isinstance(data,dict) and data
        admin.get_by_role("tab",name=re.compile("客户端")).click()
        admin.get_by_role("tab",name=re.compile("代理")).first.click()
        SMOKE["eventually"](lambda: "qa-browser-proxy" in json.dumps(request(
            pctx.request,base,"/admin/nodes/1/proxies")), "active proxy")
        expect(admin.get_by_text("qa-browser-proxy",exact=True).first).to_be_visible()
        return "server info, client tab, proxy tab and actively registered proxy"

    def config_ui():
        admin.goto(base+"/admin/nodes/1/config")
        control=admin.locator(".el-form-item").filter(has_text="maxPortsPerClient").get_by_role("spinbutton")
        expect(control).to_be_visible()
        control.fill("9")
        control.blur()
        admin.get_by_role("button",name="保存并下发",exact=True).click()
        box=admin.locator(".el-message-box")
        with admin.expect_response(lambda r: r.request.method=="PUT" and urlsplit(r.url).path=="/admin/nodes/1/config") as reply:
            box.locator(".el-button--primary").click()
        body=reply.value.json()
        assert body["code"]==0 and body["data"]["apply_status"]=="applied", f"configuration response {body['code']}"
        status=request(pctx.request,base,"/admin/nodes/1/config/status")
        assert status["confirmed_version"] >= 2
        return "edited a live node through UI, frps applied the revision and backend confirmed it"

    def frps_dash():
        c=browser.new_context(http_credentials={"username":"smoke","password":"smoke-dashboard-password"})
        try:
            page=c.new_page()
            page.goto(dash_url)
            page.get_by_role("link",name="Clients",exact=True).click()
            page.get_by_role("link",name="Proxies",exact=True).click()
            expect(page.get_by_text("qa-browser-proxy",exact=True).first).to_be_visible()
        finally:
            c.close()
        return "authenticated embedded Dashboard and verified active proxy"

    def frpc_dash():
        c=browser.new_context(http_credentials={"username":"qa-client","password":"qa-client-fixture"})
        try:
            page=c.new_page()
            page.goto(client_url)
            expect(page.get_by_text("qa-browser-proxy",exact=True).first).to_be_visible()
            page.get_by_role("link",name="Visitors",exact=True).click()
            expect(page).to_have_url(re.compile("#/visitors"))
            page.get_by_role("link",name="XFrp 一键配置",exact=True).click()
            expect(page).to_have_url(re.compile("#/quick-config"))
        finally:
            c.close()
        return "client proxy listing, visitors and quick configuration page"

    def quick_apply():
        c=browser.new_context(http_credentials={"username":"qa-client","password":"qa-client-fixture"})
        c.on("page",wire_page)
        try:
            page=c.new_page()
            page.goto(client_url+"/static/#/quick-config")
            page.get_by_placeholder(re.compile("如：http")).fill(base+"/api")
            page.get_by_placeholder(re.compile("私有节点需要填写")).fill("smoke-heartbeat-token")
            with page.expect_response(lambda r: urlsplit(r.url).path=="/api/config/fetch" and r.request.method=="POST") as fetched:
                page.get_by_role("button",name="拉取配置",exact=True).click()
            assert fetched.value.ok, f"fetch returned {fetched.value.status}"
            expect(page.get_by_text("配置预览",exact=True)).to_be_visible()
            page.get_by_placeholder("frpc 所在机器上的 CA PEM 路径").fill(str(cert))
            page.get_by_role("button",name="一键应用配置",exact=True).click()
            with page.expect_response(lambda r: urlsplit(r.url).path=="/api/config/apply" and r.request.method=="POST") as applied:
                page.locator(".el-message-box .el-button--primary").click()
            assert applied.value.ok and applied.value.json().get("applied"), f"apply returned {applied.value.status}"
            page.get_by_role("link",name="Proxies",exact=True).click()
            expect(page.get_by_text("qa-browser-proxy",exact=True).first).to_be_visible()
        finally:
            c.close()
        return "fetched common settings, used the fixture CA, applied and retained the existing proxy"

    def proxy():
        def transferred():
            try:
                response=ctx.request.get(f"http://127.0.0.1:{target}/robots.txt",timeout=3000)
            except BrowserError:
                return False
            return response.status==200 and b"User-agent" in response.body()
        SMOKE["eventually"](transferred,"TLS tunnel with HTTP payload")
        return "isolated origin reached through frps and frpc TLS tunnel"

    def node_form():
        admin.goto(base+"/admin/nodes/create")
        admin.get_by_placeholder("请输入节点名称",exact=True).fill("qa-browser-node")
        admin.get_by_placeholder("如：1.2.3.4 或 example.com",exact=True).fill("127.0.0.1")
        admin.get_by_placeholder("如：http://1.2.3.4:7500",exact=True).fill(dash_url)
        admin.get_by_placeholder("frps dashboard 用户名",exact=True).fill("smoke")
        admin.get_by_placeholder("请输入 API 密码",exact=True).fill("smoke-dashboard-password")
        with admin.expect_response(lambda r: urlsplit(r.url).path=="/admin/nodes" and r.request.method=="POST") as reply:
            admin.get_by_role("button",name="保存",exact=True).click()
        data=reply.value.json()
        assert data["code"]==0, f"node form returned {data['code']}"
        assert "install_command" in data["data"]
        node_id=data["data"]["id"]
        detail=request(pctx.request,base,f"/admin/nodes/{node_id}")
        assert detail["name"]=="qa-browser-node"
        request(pctx.request,base,f"/admin/nodes/{node_id}","DELETE",headers=xhr)
        assert not request(pctx.request,base,"/admin/nodes?keyword=qa-browser-node")["items"]
        return "browser creation, install command, detail and API deletion"

    def submit():
        data=request(ctx.request,base,"/api/public/nodes/submit","POST",
                     {"name":"qa-community-node","server_addr":"example.test","server_port":7000},headers=xhr)
        assert not any(n["name"]=="qa-community-node" for n in request(ctx.request,base,"/api/public/nodes")["items"])
        admin.goto(base+"/admin/public-nodes/audit")
        pending=row(admin,"qa-community-node")
        expect(pending).to_be_visible()
        pending.get_by_role("button",name="通过",exact=True).click()
        message=admin.locator(".el-message-box")
        with admin.expect_response(lambda r: r.request.method=="POST" and "/approve" in r.url) as reply:
            message.locator(".el-button--primary").click()
        assert reply.value.json()["code"]==0
        visible=request(browser.new_context().request,base,"/api/public/nodes?keyword=qa-community-node")["items"]
        assert len(visible)==1
        guest.goto(base+"/")
        expect(guest.get_by_text("qa-community-node",exact=True).first).to_be_visible()
        return "submitted as member, pending hidden, approved by admin, published in directory"

    def public_logout():
        c=browser.new_context()
        c.on("page",wire_page)
        try:
            page=c.new_page()
            logout_path="**/admin/auth/logout"

            def sign_in():
                page.goto(base+"/login")
                page.get_by_placeholder("用户名",exact=True).fill("qa_member")
                page.get_by_placeholder("密码",exact=True).fill(MEMBER_PASSWORD)
                page.get_by_role("button",name="登录",exact=True).click()
                expect(page.get_by_role("link",name="退出",exact=True)).to_be_visible()

            sign_in()
            sibling=c.new_page()
            sibling.goto(base)
            assert any(cookie["name"]=="xfrp_token" and cookie["httpOnly"] for cookie in c.cookies(base))

            def profile_status():
                return sibling.evaluate("""async () => (await fetch('/admin/auth/profile', {
                    headers: {Accept: 'application/json'}, cache: 'no-store'
                })).status""")

            assert profile_status()==200
            page.route(logout_path,lambda route: route.fulfill(
                status=503,json={"code":503,"msg":"QA synthetic logout unavailable"}
            ))
            page.get_by_role("link",name="退出",exact=True).click()
            expect(page.get_by_text("QA synthetic logout unavailable",exact=True)).to_be_visible()
            expect(page.get_by_role("link",name="退出",exact=True)).to_be_visible()
            assert profile_status()==200
            page.unroute(logout_path)

            page.get_by_role("link",name="退出",exact=True).click()
            expect(page.get_by_role("link",name="登录",exact=True)).to_be_visible()
            assert profile_status()==401
            assert not any(cookie["name"]=="xfrp_token" for cookie in c.cookies(base))
            page.reload()
            expect(page.get_by_role("link",name="登录",exact=True)).to_be_visible()

            sign_in()
            request(c.request,base,"/admin/auth/logout","POST",headers=xhr)
            page.get_by_role("link",name="退出",exact=True).click()
            expect(page.get_by_role("link",name="登录",exact=True)).to_be_visible()
        finally:
            c.close()
        return "logout failure leaves state for retry; real logout clears cookie across tabs; expired session clears"

    def captcha():
        request(pctx.request,base,"/admin/settings","PUT",{"captcha_login":1},headers=xhr)
        c=browser.new_context()
        c.on("page",wire_page)
        try:
            page=c.new_page()
            page.goto(base+"/admin/login")
            image=page.get_by_alt_text("验证码",exact=True)
            expect(image).to_be_visible()
            assert image.get_attribute("src").startswith("data:image/")
            page.get_by_placeholder("请输入用户名",exact=True).fill("admin")
            page.get_by_placeholder("请输入密码",exact=True).fill(ADMIN_PASSWORD)
            page.get_by_placeholder("请输入验证码",exact=True).fill("!!!!")
            with page.expect_response(lambda r: urlsplit(r.url).path=="/admin/auth/login" and r.request.method=="POST") as rejected:
                page.get_by_role("button",name=re.compile(r"^登\s*录$")).click()
            assert rejected.value.status==400 and rejected.value.json()["code"]!=0
        finally:
            c.close()
            request(pctx.request,base,"/admin/settings","PUT",{"captcha_login":0},headers=xhr)
        return "captcha image visible and invalid challenge rejected"

    def repeated_invite():
        doc=request(ctx.request,base,"/api/auth/register","POST",{"username":"qa_second",
            "password":MEMBER_PASSWORD,"invite_code":STATE["invite_code"]},status=400)
        assert "邀请码" in doc["msg"]
        return "consumed invitation cannot register a second account"

    def jobs():
        item=request(pctx.request,base,"/admin/nodes/check-all","POST",headers=xhr)
        job_id=item["job_id"]
        request(pctx.request,base,f"/admin/jobs/{job_id}")
        for _ in range(8):
            worker=subprocess.run([*PHP,"think","xfrp:queue-work","--once"],cwd=site,capture_output=True,timeout=35)
            assert worker.returncode==0, "queue worker CLI failed"
            data=request(pctx.request,base,f"/admin/jobs/{job_id}")
            if data["status"] in {"completed","failed"}:
                break
        assert data["status"]=="completed",f"job state {data['status']}"
        return "batch health check enqueued, consumed and reported completed"

    def factor():
        setup=request(ctx.request,base,"/admin/auth/totp/setup")
        secret=setup["secret"]
        enrollment=request(ctx.request,base,"/admin/auth/totp/confirm","POST",{"totp_code":totp(secret)},headers=xhr)
        request(pctx.request,base,"/admin/settings","PUT",{"totp_login":1},headers=xhr)

        def try_factor(first_code, retry_on_error=False):
            fac=browser.new_context()
            try:
                page=fac.new_page()
                login(page,base,"qa_member",MEMBER_PASSWORD)
                code=page.get_by_placeholder(re.compile("6 位动态验证码"))
                expect(code).to_be_visible()

                def verify(value):
                    code.fill(value)
                    with page.expect_response(lambda r: r.url.endswith("/admin/auth/login/totp") and r.request.method=="POST") as pending:
                        page.get_by_role("button",name=re.compile(r"^验\s*证$")).click()
                    return pending.value

                response=verify(first_code)
                if retry_on_error:
                    assert response.status==400 and response.json()["msg"]=="验证码错误", response.status
                    request(fac.request,base,"/admin/auth/profile",status=401)
                    response=verify(totp(secret))
                payload=response.json()
                assert response.ok and payload.get("code")==0, (
                    f"TOTP HTTP {response.status}, application code {payload.get('code')}, message {payload.get('msg')}"
                )
                expect(page).to_have_url(url_is("/admin/dashboard"))
                assert request(fac.request,base,"/admin/auth/profile")["totp_enabled"]
            finally:
                fac.close()

        valid_nearby={totp(secret,offset) for offset in range(-2,3)}
        wrong_code=next(f"{value:06d}" for value in range(6) if f"{value:06d}" not in valid_nearby)
        try_factor(wrong_code,retry_on_error=True)
        try_factor(enrollment["recovery_codes"][0])
        return "incorrect code rejected without login; valid dynamic code and recovery code opened dashboard"

    def audit():
        admin.goto(base+"/admin/audit-logs")
        expect(admin).to_have_url(url_is("/admin/audit-logs"))
        assert request(pctx.request,base,"/admin/audit-logs")["total"]>0

    def error():
        reply=ctx.request.get(base+"/api/qa-production-fixture",headers={"accept":"application/json"})
        assert reply.status==500, f"expected HTTP 500, got {reply.status}"
        assert marker not in reply.text(), "production HTTP 500 returned the internal exception message"
        assert reply.json()["msg"]=="服务器内部错误", "production response did not use the generic error"
        assert "no-store" in reply.headers.get("cache-control",""), "production errors must not be cached"
        assert any(marker in p.read_text(encoding="utf-8",errors="replace") for p in (site/"runtime").rglob("*.log"))
        return "generic 500 response, server-side error detail and no-store"

    def backup():
        folder=tmp/"backup"
        output=subprocess.run([*PHP,"think","xfrp:backup",f"--out={folder}"],cwd=site,capture_output=True,timeout=30)
        assert output.returncode==0, "SQLite backup command failed: " + (output.stdout+output.stderr).decode("utf-8",errors="replace")[-280:]
        files=list(folder.glob("*.sqlite"))
        assert len(files)==1
        with contextlib.closing(sqlite3.connect(files[0])) as db:
            assert db.execute("PRAGMA quick_check").fetchone()[0]=="ok"
            assert db.execute("SELECT count(*) FROM xfrp_nodes").fetchone()[0]>0
        return "restored SQLite backup opened independently and retained node data"

    def logout():
        request(pctx.request,base,"/admin/auth/logout","POST",headers=xhr)
        admin.goto(base+"/admin/nodes")
        expect(admin).to_have_url(url_is("/admin/login"))
        request(pctx.request,base,"/admin/auth/profile",status=401)

    def mobile():
        ph=browser.new_page(viewport={"width":390,"height":844},is_mobile=True,has_touch=True)
        try:
            ph.goto(base+"/")
            expect(ph.locator(".home-view")).to_be_visible()
            assert ph.locator("body").evaluate("(e) => e.scrollWidth") <= 392
        finally:
            ph.close()
        return "public homepage at 390px viewport"

    run("UI01","Public catalog, search and guide",open_app)
    run("UI02","Browser SQLite installation wizard",install)
    run("UI03","Admin sign-in, redirect and session cookie",authn)
    run("UI04","Node list search and reset",dashboard,("UI03",))
    run("UI05","Create viewer in user-management dialog",users,("UI03",))
    run("UI06","Viewer navigation and role enforcement",rbac,("UI05",))
    run("UI07","System setting and public setting synchronization",settings,("UI03",))
    run("UI08","Create invitation in browser",invite,("UI07",))
    run("UI09","Invite registration and new member sign-in",register,("UI08",))
    run("UI10","Node detail, live client/proxy tabs",lifecycle,("UI03",))
    run("UI11","Send running frps configuration from browser",config_ui,("UI03",))
    run("UI12","frps own Dashboard",frps_dash)
    run("UI13","frpc own Dashboard",frpc_dash)
    run("UI25","Fetch and apply frpc common configuration in Dashboard",quick_apply,("UI13",))
    run("UI14","Real TLS tunnel data",proxy)
    run("UI15","Create and delete a managed node",node_form,("UI03",))
    run("UI16","Community submission, approval and directory",submit,("UI09","UI03"))
    run("UI17","Batch health check and queue worker",jobs,("UI03",))
    run("UI26","Public-site sign-out revokes shared session",public_logout,("UI09",))
    run("UI27","Captcha UI and invalid code rejection",captcha,("UI03",))
    run("UI28","Invitation cannot be reused",repeated_invite,("UI09",))
    run("UI18","Two-factor enrolment and browser verification",factor,("UI09","UI03"))
    run("UI19","Audit page and history",audit,("UI03",))
    run("UI20","Production-mode error response and logging",error)
    run("UI21","SQLite backup and independent restore check",backup)
    run("UI22","Logout and unauthenticated route redirect",logout,("UI03",))
    run("UI23","Mobile-width public catalog",mobile)
    run("UI24","Unauthenticated community submission is rejected",lambda:
        request(browser.new_context().request,base,"/api/public/nodes/submit","POST",{"name":"guest-fixture"},401) and "")


def main():
    try:
        with tempfile.TemporaryDirectory(prefix="xfrp-browser-qa-") as directory:
            with sync_playwright() as playwright, contextlib.ExitStack() as stack:
                browser = playwright.chromium.launch()
                stack.callback(browser.close)
                try:
                    exercise(browser, Path(directory), stack)
                finally:
                    for line in DIAGNOSTICS[-22:]:
                        print("QA_BROWSER " + json.dumps(line, ensure_ascii=False))
                    if not RESULTS or any(item["result"] == "fail" for item in RESULTS):
                        for p in sorted(Path(directory).glob("*.log")):
                            raw = p.read_text(encoding="utf-8",errors="replace").splitlines()
                            important = [line for line in raw if any(
                                keyword in line.lower() for keyword in ("error","failed","warn","listen","login","404","500","302","proxy")
                            )]
                            for line in important[-8:]:
                                print("QA_SERVICE " + p.name + " " + line[:300])
    finally:
        counts = {status: sum(r["result"] == status for r in RESULTS)
                  for status in ("pass","fail","blocked")}
        print("QA_SUMMARY " + json.dumps(counts), flush=True)
        Path(os.environ.get("QA_OUTPUT","xfrp-browser-qa.json")).write_text(
            json.dumps({"counts":counts,"results":RESULTS}, ensure_ascii=False, indent=2) + "\n",
            encoding="utf-8"
        )
    return int(not RESULTS or counts["fail"] > 0 or counts["blocked"] > 0)


if __name__ == "__main__":
    sys.exit(main())
