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
import socket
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

        route.write("\nRoute::get('qa-http-error', static function () { throw new \\think\\exception\\HttpException(503, 'qa-synthetic-http-failure'); });\n")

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

    def evidence(locator, name):
        try:
            locator.screenshot(path=f"qa-captures/{name}.png", animations="disabled", timeout=6000)
            print("QA_CAPTURE "+name, flush=True)
        except BrowserError:
            print("QA_CAPTURE_FAILED "+name, flush=True)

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
            request(viewer.request,base,"/admin/operations",status=403)
            request(viewer.request,base,"/admin/jobs",status=403)
            expect(page.locator(".el-menu").get_by_text("任务中心",exact=True)).to_have_count(0)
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
            stats=[]
            page.on("response", lambda r: stats.append(r.status) if urlsplit(r.url).path in {"/api/config/fetch","/api/config/apply"} else None)
            page.goto(client_url+"/static/#/quick-config")
            page.get_by_placeholder(re.compile("如：http")).fill(base+"/api")
            page.get_by_placeholder(re.compile("私有节点需要填写")).fill("smoke-heartbeat-token")
            with page.expect_response(lambda r: urlsplit(r.url).path=="/api/config/fetch" and r.request.method=="POST" and r.status!=401) as fetched:
                page.get_by_role("button",name="拉取配置",exact=True).click()
            assert fetched.value.ok, f"fetch returned {fetched.value.status}"
            expect(page.get_by_text("配置预览",exact=True)).to_be_visible()
            page.get_by_placeholder("frpc 所在机器上的 CA PEM 路径").fill(str(cert))
            page.get_by_role("button",name="一键应用配置",exact=True).click()
            with page.expect_response(lambda r: urlsplit(r.url).path=="/api/config/apply" and r.request.method=="POST" and r.status!=401) as applied:
                page.locator(".el-message-box .el-button--primary").click()
            assert applied.value.ok and applied.value.json().get("applied"), f"apply returned {applied.value.status}"
            page.get_by_role("link",name="Proxies",exact=True).click()
            expect(page.get_by_text("qa-browser-proxy",exact=True).first).to_be_visible()
        finally:
            c.close()
        return "successful fetch, CA and apply; proxy retained; HTTP sequence "+str(stats)

    def quick_save_restore():
        context=browser.new_context(http_credentials={"username":"qa-client","password":"qa-client-fixture"})
        before=client_config.read_bytes()
        try:
            page=context.new_page()
            page.goto(client_url+"/static/#/quick-config")
            save=page.get_by_role("button",name="保存，重启后继续使用",exact=True)
            expect(save).to_be_disabled()
            page.get_by_placeholder(re.compile("如：http")).fill(base+"/api")
            page.get_by_placeholder(re.compile("私有节点需要填写")).fill("smoke-heartbeat-token")
            page.get_by_role("button",name="拉取配置",exact=True).click()
            expect(page.get_by_text("配置预览",exact=True)).to_be_visible()
            assert "smoke-proxy-token" not in page.locator(".config-preview").inner_text()
            page.get_by_placeholder("frpc 所在机器上的 CA PEM 路径").fill(str(cert))
            page.get_by_placeholder("默认使用节点地址",exact=True).fill("127.0.0.1")
            page.get_by_role("button",name="一键应用配置",exact=True).click()
            page.locator(".el-message-box .el-button--primary").click()
            expect(save).to_be_enabled()
            assert client_config.read_bytes()==before
            page.reload()
            expect(save).to_be_enabled()
            awaitable=page.locator(".quick-status")
            expect(awaitable).to_contain_text("transport.tls.serverName")
            evidence(awaitable,"P201-trial")
            save.click()
            page.get_by_role("button",name="取消",exact=True).click()
            assert client_config.read_bytes()==before
            save.click()
            with page.expect_response(lambda r:urlsplit(r.url).path=="/api/config/save" and r.status!=401) as saved:
                page.get_by_role("button",name="确认保存",exact=True).click()
            assert saved.value.ok and saved.value.json()["disk"]=="saved"
            assert b"transport.tls.serverName" in client_config.read_bytes()
            expect(save).to_be_disabled()
            page.get_by_role("button",name="恢复上次备份",exact=True).click()
            with page.expect_response(lambda r:urlsplit(r.url).path=="/api/config/restore" and r.status!=401) as restored:
                page.get_by_role("button",name="确认恢复",exact=True).click()
            assert restored.value.ok and client_config.read_bytes()==before
            expect(awaitable).to_contain_text("已恢复原文件")
            proxy()
            return "preview masked, trial survived refresh, cancel and save, backup recovery and TLS confirmed"
        finally:
            context.close()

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
        STATE["factor_secret"]=secret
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


    def edit_user():
        admin.goto(base+"/admin/users")
        account=row(admin,"qa-viewer")
        account.get_by_role("button",name="编辑",exact=True).click()
        dialog=admin.get_by_role("dialog")
        dialog.get_by_placeholder("请输入昵称").fill("验收用户 Ω")
        dialog.get_by_placeholder("请输入邮箱").fill("qa-viewer@example.test")
        dialog.get_by_role("button",name="保存",exact=True).click()
        expect(account).to_contain_text("验收用户 Ω")
        admin.reload()
        expect(account).to_contain_text("验收用户 Ω")
        user=request(pctx.request,base,"/admin/users?keyword=qa-viewer")["items"][0]
        assert user["email"]=="qa-viewer@example.test"
        return "Unicode nickname and test email persisted after refresh"

    def disable_and_restore():
        admin.goto(base+"/admin/users")
        viewer=request(pctx.request,base,"/admin/users?keyword=qa-viewer")["items"][0]
        path="/admin/users/"+str(viewer["id"])
        target=row(admin,"qa-viewer")
        expect(target).to_be_visible()
        expect(target.get_by_role("button",name="删除",exact=True)).to_have_count(0)
        button=target.get_by_role("button",name="禁用",exact=True)
        button.click()
        box=admin.locator(".el-message-box")
        expect(box).to_contain_text("禁用用户")
        expect(box).to_contain_text("无法登录")
        expect(box).to_contain_text("历史记录会保留")
        expect(box).to_contain_text("可重新启用")
        expect(box).not_to_contain_text("不可恢复")
        evidence(box,"UI30-disable-confirmation")
        box.get_by_role("button",name=re.compile(r"取\s*消")).click()
        expect(box).to_be_hidden()
        assert request(pctx.request,base,path)["status"]==1
        button.click()
        with admin.expect_response(lambda r: urlsplit(r.url).path==path and r.request.method=="DELETE") as reply:
            box.get_by_role("button",name="确认禁用",exact=True).click()
        assert reply.value.status==200 and reply.value.json()["code"]==0
        expect(admin.get_by_text("用户已禁用",exact=True)).to_be_visible()
        assert request(pctx.request,base,path)["status"]==0
        expect(target.get_by_role("button",name="启用",exact=True)).to_be_visible()
        c=browser.new_context()
        try:
            payload={"username":"qa-viewer","password":MEMBER_PASSWORD}
            request(c.request,base,"/admin/auth/login","POST",payload,status=403)
            admin.locator(".el-form-item").filter(has_text="状态").locator(".el-select").first.click()
            admin.locator(".el-select-dropdown__item:visible").filter(has_text="禁用").first.click()
            with admin.expect_response(lambda r: urlsplit(r.url).path=="/admin/users" and "status=0" in r.url) as filtered:
                admin.get_by_role("button",name="搜索",exact=True).click()
            result=filtered.value.json()["data"]["items"]
            assert any(i["id"]==viewer["id"] for i in result) and all(i["status"]==0 for i in result)
            expect(admin.locator(".el-loading-mask:visible")).to_have_count(0)
            evidence(admin,"UI30-disabled-filter")
            target.get_by_role("button",name="启用",exact=True).click()
            expect(box).to_contain_text("原账号登录")
            with admin.expect_response(lambda r: urlsplit(r.url).path==path and r.request.method=="PUT") as enabled:
                box.get_by_role("button",name="确认启用",exact=True).click()
            assert enabled.value.status==200 and enabled.value.json()["code"]==0
            expect(admin.get_by_text("用户已启用",exact=True)).to_be_visible()
            expect(target).to_have_count(0)
            admin.get_by_role("button",name="重置",exact=True).click()
            expect(target.get_by_role("button",name="禁用",exact=True)).to_be_visible()
            request(c.request,base,"/admin/auth/login","POST",payload)
            assert request(c.request,base,"/admin/auth/profile")["id"]==viewer["id"]
        finally:
            c.close()
        return "cancel preserved access; UI disable confirmed, sign-in refused, status=0 filter worked, UI re-enabled the same identity and sign-in succeeded"

    def password_flow():
        c=browser.new_context()
        try:
            admin_api=pctx.request
            username="qa_password"
            request(admin_api,base,"/admin/users","POST",{"username":username,"password":MEMBER_PASSWORD,"role":"viewer"},headers=xhr)
            page=c.new_page()
            login(page,base,username,MEMBER_PASSWORD)
            expect(page).to_have_url(url_is("/admin/dashboard"))
            page.goto(base+"/admin/change-password")
            page.get_by_placeholder("请输入旧密码").fill(MEMBER_PASSWORD)
            new_password="New-Fixture-2026!"
            page.get_by_placeholder(re.compile("^新密码")).fill(new_password)
            page.get_by_placeholder("请再次输入新密码").fill(new_password)
            with page.expect_response(lambda r: r.request.method=="PUT" and r.url.endswith("/auth/password")) as reply:
                page.get_by_role("button",name="确认修改",exact=True).click()
            assert reply.value.status==200 and reply.value.json()["code"]==0
            request(c.request,base,"/admin/auth/profile",status=401)
            request(c.request,base,"/admin/auth/login","POST",{"username":username,"password":MEMBER_PASSWORD},status=400)
            request(c.request,base,"/admin/auth/login","POST",{"username":username,"password":new_password})
            assert request(c.request,base,"/admin/auth/profile")["username"]==username
        finally:
            c.close()
        return "password change page accepted new password; old session and password rejected; new sign-in succeeded"

    def self_protect():
        who=request(pctx.request,base,"/admin/auth/profile")
        path="/admin/users/"+str(who["id"])
        request(pctx.request,base,path,"PUT",{"status":0},400,xhr)
        request(pctx.request,base,path,"DELETE",status=400,headers=xhr)
        assert request(pctx.request,base,"/admin/auth/profile")["role"]=="superadmin"
        return "administrator self-disable and self-delete refused; profile still usable"

    def reject_node():
        guest.goto(base+"/admin/public-nodes/create")
        guest.get_by_placeholder("请输入节点名称").fill("qa-reject-node")
        guest.get_by_placeholder("如：1.2.3.4 或 example.com",exact=True).fill("qa-node.example.test")
        with guest.expect_response(lambda r: r.request.method=="POST" and r.url.endswith("/admin/public-nodes")) as reply:
            guest.get_by_role("button",name="保存",exact=True).click()
        data=reply.value.json()
        assert data["code"]==0 and data["data"]["audit_status"]=="pending", "member creation should enter review"
        node_id=data["data"]["id"]
        admin.goto(base+"/admin/public-nodes/audit")
        row(admin,"qa-reject-node").get_by_role("button",name="拒绝",exact=True).click()
        box=admin.locator(".el-message-box")
        box.get_by_role("button",name="确定拒绝").click()
        expect(box.get_by_text("请输入拒绝原因",exact=True)).to_be_visible()
        box.get_by_placeholder("请输入拒绝原因（必填）").fill("验收资料不完整")
        with admin.expect_response(lambda r: r.request.method=="POST" and r.url.endswith("/reject")) as decision:
            box.get_by_role("button",name="确定拒绝").click()
        assert decision.value.json()["code"]==0
        saved=request(pctx.request,base,f"/admin/public-nodes/{node_id}")
        assert saved["audit_status"]=="rejected" and saved["audit_remark"]=="验收资料不完整"
        assert not request(ctx.request,base,"/api/public/nodes?keyword=qa-reject-node")["items"]
        return "member submitted via form; empty refusal reason blocked; saved reason and non-public state confirmed"

    def invitation_limits():
        for data in [{"count":0},{"count":501},{"count":1,"ttl":-1}]:
            request(pctx.request,base,"/admin/invite-codes/batch","POST",data,400,xhr)
        data=request(pctx.request,base,"/admin/invite-codes/batch","POST",{"count":2,"remark":"qa-withdraw"},headers=xhr)
        assert data["count"]==2 and len(set(data["codes"]))==2
        return "zero, 501 and negative lifetime rejected; two distinct invitations created"

    def invitation_remove():
        items=request(pctx.request,base,"/admin/invite-codes?keyword=qa-withdraw")["items"]
        target_id=items[0]["id"]
        admin.goto(base+"/admin/invite-codes")
        row(admin,items[0]["code"]).get_by_role("button",name="删除",exact=True).click()
        with admin.expect_response(lambda r: r.request.method=="DELETE" and "/invite-codes/" in r.url) as reply:
            admin.locator(".el-message-box .el-button--primary").click()
        assert reply.value.json()["code"]==0
        remaining=request(pctx.request,base,"/admin/invite-codes?keyword=qa-withdraw")["items"]
        assert len(remaining)==1 and remaining[0]["id"]!=target_id
        used=request(pctx.request,base,"/admin/invite-codes?status=used")["items"]
        request(pctx.request,base,"/admin/invite-codes/"+str(used[0]["id"]),"DELETE",status=400,headers=xhr)
        return "one unused invitation removed via UI; used invitation protected"

    def favicon_flow():
        admin.goto(base+"/admin/settings")
        expect(admin.locator(".favicon-setting")).to_be_visible()
        image=admin.evaluate("""() => {
            const canvas=document.createElement('canvas');
            canvas.width=32; canvas.height=32;
            const ctx=canvas.getContext('2d');
            ctx.fillStyle='#214b91'; ctx.fillRect(0,0,32,32);
            return canvas.toDataURL('image/png').split(',')[1];
        }""")
        with admin.expect_response(lambda r:r.request.method=="POST" and r.url.endswith("/settings/favicon")) as saved:
            admin.locator('.favicon-setting input[type="file"]').set_input_files(
                {"name":"test.png","mimeType":"image/png","buffer":base64.b64decode(image)})
        assert saved.value.status==200, f"icon upload HTTP {saved.value.status}"
        icon=saved.value.json()["data"]["url"]
        assert request(ctx.request,base,"/api/auth/settings")["site_favicon"]==icon
        assert pctx.request.get(base+icon).body().startswith(b"\x89PNG")
        with admin.expect_response(lambda r:r.request.method=="DELETE" and r.url.endswith("/settings/favicon")) as removed:
            admin.locator(".favicon-setting").get_by_role("button",name="移除").click()
        assert removed.value.status==200 and not request(ctx.request,base,"/api/auth/settings")["site_favicon"]
        return "uploaded 32px PNG, read from public settings and static URL, removed in UI"

    def node_metrics():
        admin.goto(base+"/admin/nodes/1")
        admin.get_by_role("tab",name="统计",exact=True).click()
        request(pctx.request,base,"/admin/nodes/1/stats")
        request(pctx.request,base,"/admin/nodes/1/uptime")
        admin.get_by_role("tab",name="配置",exact=True).click()
        expect(admin.get_by_role("button",name="刷新历史")).to_be_visible()
        with admin.expect_response(lambda r: "/config/history" in r.url) as history:
            admin.get_by_role("button",name="刷新历史").click()
        versions=[int(item["version"]) for item in history.value.json()["data"]["items"]]
        assert len(versions)>=2 and versions==sorted(versions,reverse=True)
        return "stats and uptime endpoints returned results; version history in descending order"

    def registration_settings():
        try:
            for mode in ["closed","open"]:
                request(pctx.request,base,"/admin/settings","PUT",{"register_mode":mode},headers=xhr)
                fresh=browser.new_context()
                try:
                    page=fresh.new_page()
                    page.goto(base+"/login")
                    if mode=="closed":
                        expect(page.get_by_text("系统未开放注册，如需账号请联系管理员",exact=True)).to_be_visible()
                    else:
                        page.get_by_role("link",name="立即注册").click()
                        expect(page.get_by_placeholder(re.compile("^用户名"))).to_be_visible()
                        expect(page.get_by_placeholder("邀请码",exact=True)).to_have_count(0)
                finally:
                    fresh.close()
        finally:
            request(pctx.request,base,"/admin/settings","PUT",{"register_mode":"invite"},headers=xhr)
        return "closed and open registration views confirmed, invitation policy restored"

    def unbind():
        c=browser.new_context()
        try:
            page=c.new_page()
            login(page,base,"qa_member",MEMBER_PASSWORD)
            page.get_by_placeholder(re.compile("6 位动态验证码")).fill(totp(STATE["factor_secret"]))
            page.get_by_role("button",name=re.compile(r"^验\s*证$")).click()
            expect(page).to_have_url(url_is("/admin/dashboard"))
            page.goto(base+"/admin/two-factor")
            page.get_by_role("button",name="解绑两步验证",exact=True).click()
            box=page.get_by_role("dialog")
            box.get_by_placeholder("请输入当前 6 位验证码").fill(totp(STATE["factor_secret"]))
            with page.expect_response(lambda r: r.request.method=="POST" and r.url.endswith("/totp/disable")) as reply:
                box.get_by_role("button",name="确认解绑").click()
            assert reply.value.status==200
            expect(page).to_have_url(url_is("/login"))
            request(c.request,base,"/admin/auth/profile",status=401)
            sign_in=request(c.request,base,"/admin/auth/login","POST",{"username":"qa_member","password":MEMBER_PASSWORD})
            assert not sign_in.get("requires_totp") and not sign_in["user"]["totp_enabled"]
        finally:
            c.close()
        return "2FA disabled from UI, previous session expired, password-only login restored"

    def operator():
        name="qa_operator"
        request(pctx.request,base,"/admin/users","POST",{"username":name,"password":MEMBER_PASSWORD,"role":"operator"},headers=xhr)
        c=browser.new_context()
        try:
            page=c.new_page()
            login(page,base,name,MEMBER_PASSWORD)
            expect(page).to_have_url(url_is("/admin/dashboard"))
            page.goto(base+"/admin/nodes")
            expect(page.get_by_role("button",name="新建节点")).to_be_visible()
            request(c.request,base,"/admin/users",status=403)
            request(c.request,base,"/admin/settings",status=403)
            request(c.request,base,"/admin/nodes/1/config/history")
        finally:
            c.close()
        return "operator can manage nodes and read history; users and settings refused"

    def config_conflict():
        path="/admin/nodes/1/config"
        before=request(pctx.request,base,path+"/status")
        request(pctx.request,base,path,"PUT",{"config":{"maxPortsPerClient":17},"base_version":1},409,xhr)
        after=request(pctx.request,base,path+"/status")
        assert before["platform_version"]==after["platform_version"]==after["confirmed_version"]
        proxy()
        return "stale revision refused (409), version stable and TLS payload still delivered"

    def cli(command, *args):
        proc=subprocess.run([*PHP,"think",command,*args],cwd=site,capture_output=True,timeout=40)
        assert proc.returncode==0, f"{command} exit={proc.returncode}"
        return command+" completed"

    def account_data():
        with contextlib.closing(sqlite3.connect(database)) as db:
            return db.execute("SELECT id,username,status FROM xfrp_users ORDER BY id").fetchall()

    def cleanup_preview():
        users=account_data()
        with contextlib.closing(sqlite3.connect(database)) as db:
            count=lambda: db.execute("SELECT count(*) FROM xfrp_audit_logs").fetchone()[0]
            before=count()
            cli("xfrp:cleanup","--dry-run","--audit=1")
            assert count()==before and before>0 and account_data()==users
        return "retention preview preserved all audit records and accounts"

    def rotation_preview():
        def values():
            with contextlib.closing(sqlite3.connect(database)) as db:
                row=db.execute("SELECT api_password_encrypted,node_token_encrypted,admin_secret_encrypted FROM xfrp_nodes WHERE id=1").fetchone()
            return row,(site/".env").read_bytes()
        old=values()
        cli("xfrp:key-rotate","--dry-run")
        assert old==values()
        return "rotation dry-run kept all three node ciphertexts and environment identical"

    def rotate_isolated(cold=False):
        clone=tmp/("rotation-cold" if cold else "rotation")
        shutil.copytree(site,clone,ignore=shutil.ignore_patterns("runtime","*.sqlite-wal","*.sqlite-shm"))
        source=sqlite3.connect(database)
        copy=sqlite3.connect(clone/"database/xfrp.sqlite")
        with contextlib.closing(source), contextlib.closing(copy):
            source.backup(copy)
        def read():
            script=r"""require 'vendor/autoload.php';
            $app = new \think\App();
            $app->initialize();
            $db = new PDO('sqlite:database/xfrp.sqlite');
            $row = $db->query('SELECT api_password_encrypted,node_token_encrypted,admin_secret_encrypted FROM xfrp_nodes WHERE id=1')->fetch(PDO::FETCH_NUM);
            $enc = \app\common\service\Encryptor::instance();
            echo json_encode([array_map('sha256_fixture',$row),array_map(fn($v)=>sha256_fixture($enc->decrypt($v)),$row)]);
            function sha256_fixture($v) { return hash('sha256',$v); }"""
            return json.loads(subprocess.check_output([*PHP,"-r",script],cwd=clone))
        if not cold:
            (clone/"runtime").mkdir(exist_ok=True)
        before=read()
        if cold:
            assert not (clone/"runtime").exists()
        result=subprocess.run([*PHP,"think","xfrp:key-rotate","--yes"],cwd=clone,capture_output=True,timeout=45)
        if result.returncode:
            detail=(result.stdout+result.stderr).decode(errors="replace")
            indicators=[word for word in ("解密失败","轮换中止","无法重加密","另一个密钥","key-rotate.lock","No such file","SQLSTATE","未配置") if word in detail]
            raise AssertionError("fixture rotation exit="+str(result.returncode)+" indicators="+str(indicators))
        assert (clone/"runtime"/"key-rotate.lock").is_file()
        after=read()
        assert all(a!=b for a,b in zip(before[0],after[0])) and before[1]==after[1]
        return ("cold start; " if cold else "")+"rotated isolated SQLite copy; all three encrypted fields changed and their decrypted values match"


    def catalog_detail():
        listing=request(ctx.request,base,"/api/public/nodes?keyword=qa-community-node")["items"]
        assert len(listing)==1
        c=browser.new_context()
        try:
            page=c.new_page()
            page.goto(base+"/nodes/"+str(listing[0]["id"]))
            expect(page.get_by_role("heading",name="qa-community-node",exact=True)).to_be_visible()
            assert not listing[0]["server_addr"] and not listing[0]["server_port"]
            expect(page.get_by_text("example.test:7000",exact=True)).to_have_count(0)
            evidence(page,"UI42-public-detail")
            page.get_by_role("button",name="返回列表").click()
            expect(page.locator(".home-view")).to_be_visible()
        finally:
            c.close()
        return "unauthenticated browser sees approved detail and returns to the catalog"

    def audit_filters():
        admin.goto(base+"/admin/audit-logs")
        field=admin.get_by_placeholder("如：login/create",exact=True)
        field.fill("login")
        with admin.expect_response(lambda r:"/admin/audit-logs?" in r.url and "action=login" in r.url) as filtered:
            admin.get_by_role("button",name="搜索",exact=True).click()
        data=filtered.value.json()["data"]
        assert data["total"]>0 and all(item["action"]=="login" for item in data["items"])
        admin.get_by_role("button",name="重置",exact=True).click()
        expect(field).to_have_value("")
        return "filtered audit entries were all login actions; reset cleared the filter"

    def public_registration():
        fresh=browser.new_context()
        try:
            payload={"username":"qa_open","password":MEMBER_PASSWORD}
            request(pctx.request,base,"/admin/settings","PUT",{"register_mode":"closed"},headers=xhr)
            request(fresh.request,base,"/api/auth/register","POST",payload,status=403)
            request(pctx.request,base,"/admin/settings","PUT",{"register_mode":"open"},headers=xhr)
            request(fresh.request,base,"/api/auth/register","POST",dict(payload,email="invalid"),status=400)
            user=request(fresh.request,base,"/api/auth/register","POST",payload)
            assert user["username"]==payload["username"]
            request(fresh.request,base,"/api/auth/register","POST",payload,status=400)
            users=request(pctx.request,base,"/admin/users?keyword=qa_open")
            assert users["total"]==1
        finally:
            request(pctx.request,base,"/admin/settings","PUT",{"register_mode":"invite"},headers=xhr)
            fresh.close()
        return "closed registration returned 403; invalid email rejected; open registration created exactly one account"

    def role_admin():
        request(pctx.request,base,"/admin/users","POST",{"username":"qa_admin","password":MEMBER_PASSWORD,"role":"admin"},headers=xhr)
        c=browser.new_context()
        try:
            page=c.new_page()
            login(page,base,"qa_admin",MEMBER_PASSWORD)
            expect(page).to_have_url(url_is("/admin/dashboard"))
            page.goto(base+"/admin/users")
            expect(row(page,"qa_admin")).to_be_visible()
            request(c.request,base,"/admin/audit-logs")
            request(c.request,base,"/admin/settings",status=403)
            page.goto(base+"/admin/settings",wait_until="commit")
            expect(page).to_have_url(url_is("/admin/dashboard"))
        finally:
            c.close()
        return "administrator can read users and audit records, settings denied in UI and API"


    def home_kpis():
        admin.goto(base+"/admin/dashboard")
        for caption in ("节点总数","在线节点","今日审计日志","待执行任务","节点状态分布","最近审计日志"):
            expect(admin.get_by_text(caption,exact=True).first).to_be_visible()
        expect(admin.locator(".chart-container canvas, .chart-container svg").first).to_be_visible()
        evidence(admin.locator(".stat-row").first,"UI46-dashboard")
        admin.get_by_role("button",name="查看全部",exact=True).click()
        expect(admin).to_have_url(url_is("/admin/audit-logs"))
        expect(admin.locator("tbody tr").first).to_be_visible()
        return "dashboard metrics and chart rendered; recent audit linked to populated log"

    def put_settings(fields):
        return request(pctx.request,base,"/admin/settings","PUT",fields,headers=xhr)

    def site_label():
        original=request(ctx.request,base,"/api/auth/settings").get("site_title","")
        title="验收站点 · QA 2026"
        try:
            with admin.expect_response(lambda r: urlsplit(r.url).path=="/admin/settings" and r.request.method=="GET" and "json" in r.headers.get("content-type","")):
                admin.goto(base+"/admin/settings")
            field=admin.get_by_placeholder("请输入网站标题",exact=True)
            expect(field).to_be_visible()
            field.fill(title)
            with admin.expect_response(lambda r: urlsplit(r.url).path=="/admin/settings" and r.request.method=="PUT") as res:
                admin.get_by_role("button",name=re.compile(r"^保\s*存$")).click()
            assert res.value.json()["code"]==0, f"save status {res.value.status}"
            assert request(ctx.request,base,"/api/auth/settings")["site_title"]==title
            field.fill("discard this edit")
            admin.get_by_role("button",name=re.compile(r"^重\s*置$")).click()
            expect(field).to_have_value(title)
            admin.reload()
            expect(field).to_have_value(title)
        finally:
            put_settings({"site_title":original or ""})
        return "saved a Unicode site title in UI; public setting changed, reset discarded unsaved text and refresh kept the title"

    def admin_catalog_create():
        name="qa-admin-catalog"
        admin.goto(base+"/admin/public-nodes")
        admin.get_by_role("button",name="新建节点",exact=True).click()
        expect(admin).to_have_url(url_is("/admin/public-nodes/create"))
        button=admin.get_by_role("button",name="保存",exact=True)
        button.click()
        expect(admin.get_by_text("请输入节点名称",exact=True).first).to_be_visible()
        admin.get_by_placeholder("请输入节点名称",exact=True).fill(name)
        admin.get_by_placeholder("如：1.2.3.4 或 example.com",exact=True).fill("catalog.test")
        with admin.expect_response(lambda r: urlsplit(r.url).path=="/admin/public-nodes" and r.request.method=="POST") as reply:
            button.click()
        doc=reply.value.json()
        assert doc["code"]==0 and doc["data"]["audit_status"]=="approved"
        STATE["cat_id"]=doc["data"]["id"]
        expect(row(admin,name)).to_be_visible()
        assert len(request(ctx.request,base,"/api/public/nodes?keyword="+name)["items"])==1
        return "blank form rejected, admin created approved entry, public list returned exactly one match"

    def admin_catalog_edit():
        cat_id=STATE["cat_id"]
        admin.goto(base+"/admin/public-nodes")
        admin.get_by_placeholder("名称/地址",exact=True).fill("qa-admin-catalog")
        admin.get_by_role("button",name="搜索",exact=True).click()
        row(admin,"qa-admin-catalog").get_by_role("button",name="详情",exact=True).click()
        expect(admin).to_have_url(url_is(f"/admin/public-nodes/{cat_id}"))
        expect(admin.locator(".el-descriptions").get_by_text("catalog.test:7000",exact=True).first).to_be_visible()
        expect(admin.locator(".el-loading-mask:visible")).to_have_count(0)
        admin.get_by_role("button",name="编辑",exact=True).click()
        expect(admin).to_have_url(url_is(f"/admin/public-nodes/{cat_id}/edit"))
        expect(admin.get_by_text("编辑公共节点",exact=True).first).to_be_visible()
        name=admin.get_by_placeholder("请输入节点名称",exact=True)
        expect(name).to_have_value("qa-admin-catalog")
        evidence(admin,"UI49-catalog-editor")
        name.fill("qa-edited-catalog")
        with admin.expect_response(lambda r: urlsplit(r.url).path==f"/admin/public-nodes/{cat_id}" and r.request.method=="PUT") as res:
            admin.get_by_role("button",name="保存",exact=True).click()
        assert res.value.json()["code"]==0
        expect(row(admin,"qa-edited-catalog")).to_be_visible()
        items=request(ctx.request,base,"/api/public/nodes?keyword=qa-edited-catalog")["items"]
        assert len(items)==1 and int(items[0]["id"])==int(cat_id)
        return "searched and opened detail, edited name in form, same identifier published with new name"

    def admin_catalog_remove():
        cat_id=STATE["cat_id"]
        path=f"/admin/public-nodes/{cat_id}"
        current=request(pctx.request,base,path)["name"]
        admin.goto(base+"/admin/public-nodes")
        row(admin,current).get_by_role("button",name="删除",exact=True).click()
        with admin.expect_response(lambda r: urlsplit(r.url).path==path and r.request.method=="DELETE") as res:
            admin.locator(".el-message-box .el-button--primary").click()
        assert res.value.json()["code"]==0
        expect(row(admin,current)).to_have_count(0)
        assert not request(ctx.request,base,"/api/public/nodes?keyword="+current)["items"]
        return "confirmed dialog, listing updated, public endpoint no longer returned removed entry"

    def check_preview(public_id=None):
        path=(f"/admin/public-nodes/{public_id}" if public_id else "/admin/nodes/1")+"/config"
        version=request(pctx.request,base,path)["config_version"]
        with admin.expect_response(lambda r: urlsplit(r.url).path==path and r.request.method=="GET" and "json" in r.headers.get("content-type","")):
            admin.goto(base+path)
        validate=admin.get_by_role("button",name="校验配置",exact=True)
        expect(validate).to_be_visible()
        control=admin.locator(".el-form-item").filter(has_text="maxPortsPerClient").get_by_role("spinbutton")
        if not public_id:
            expect(control).to_have_value("9")
        control.fill("13")
        control.blur()
        with admin.expect_response(lambda r: urlsplit(r.url).path==path+"/validate" and r.request.method=="POST") as res:
            validate.click()
        doc=res.value.json()
        if public_id:
            assert res.value.status==502 and "公共节点连接目标必须是公网地址" in doc.get("msg",""), f"expected public-only target check, received HTTP {res.value.status}"
        else:
            assert doc["code"]==0 and doc["data"]["valid"], f"validation status {res.value.status} code {doc['code']}"
        admin.get_by_role("button",name="TOML 预览",exact=True).click()
        expect(admin.locator("pre.toml-preview")).to_contain_text(re.compile(r"maxPortsPerClient\s*=\s*13"))
        assert request(pctx.request,base,path)["config_version"]==version
        if public_id:
            return "public-node validation refused a loopback target with the explicit global-address requirement (HTTP 502), TOML preview reflected draft, version unchanged"
        return "server validated a draft, TOML reflected 13, saved version unchanged"

    def check_reload():
        path="/admin/nodes/1/config"
        before=request(pctx.request,base,path)["config_version"]
        admin.goto(base+path)
        expect(admin.locator(".el-form-item").filter(has_text="maxPortsPerClient").get_by_role("spinbutton")).to_have_value("9")
        admin.get_by_role("button",name="强制 reload",exact=True).click()
        with admin.expect_response(lambda r: urlsplit(r.url).path==path+"/reload" and r.request.method=="POST") as res:
            admin.locator(".el-message-box .el-button--primary").click()
        assert res.value.json()["code"]==0, f"reload status {res.value.status}"
        assert request(pctx.request,base,path)["config_version"]==before
        proxy()
        return "confirmed forced reload, stored version remained unchanged and TLS payload arrived"

    def mobile_signin():
        c=browser.new_context(viewport={"width":390,"height":844},is_mobile=os.environ.get("QA_ENGINE")!="firefox",has_touch=True)
        try:
            page=c.new_page()
            page.goto(base+"/login")
            page.get_by_placeholder("用户名",exact=True).fill("qa_member")
            page.get_by_placeholder("密码",exact=True).fill(MEMBER_PASSWORD)
            page.get_by_role("button",name="登录",exact=True).tap()
            expect(page.get_by_role("link",name="退出",exact=True)).to_be_visible()
            evidence(page,"UI53-mobile-catalog")
            assert request(c.request,base,"/admin/auth/profile")["username"]=="qa_member"
            page.get_by_role("link",name="退出",exact=True).tap()
            expect(page.get_by_role("link",name="登录",exact=True).first).to_be_visible()
            request(c.request,base,"/admin/auth/profile",status=401)
        finally:
            c.close()
        return "touch sign-in and sign-out in narrow viewport, profile transitioned from valid to 401"

    def private_settings():
        synthetic={"ai_api_key":"qa-sample-ai-placeholder","smtp_password":"qa-sample-mail-placeholder"}
        def snapshots():
            with contextlib.closing(sqlite3.connect(database)) as db:
                return dict(db.execute("select key,value from xfrp_settings where key in ('ai_api_key','smtp_password')").fetchall())
        put_settings(synthetic)
        before=snapshots()
        assert all(before.get(k) and before[k]!=v for k,v in synthetic.items())
        values={x["key"]:x for x in request(pctx.request,base,"/admin/settings")}
        assert all(values[k]["value"]=="" and values[k]["has_"+k] for k in synthetic)
        put_settings({"site_title":"QA","ai_api_key":"","smtp_password":""})
        assert snapshots()==before
        return "synthetic AI and SMTP values hidden in GET, stored differently from input and retained after blank edit; integrations disabled"

    def public_config():
        payload={"name":"qa-preview-xfrp","server_addr":"127.0.0.1","server_port":bind,"frp_type":"xfrp",
                 "api_base_url":dash_url,"api_user":"smoke","api_password":"smoke-dashboard-password",
                 "node_token":"smoke-heartbeat-token","admin_secret":"smoke-config-signing-token"}
        item=request(pctx.request,base,"/admin/public-nodes","POST",payload,headers=xhr)
        try:
            return check_preview(item["id"])
        finally:
            request(pctx.request,base,"/admin/public-nodes/"+str(item["id"]),"DELETE",headers=xhr)


    def synchronous_monitor():
        put_settings({"monitor_enabled":"1","monitor_notify_enabled":"0"})
        try:
            with contextlib.closing(sqlite3.connect(database)) as db:
                read=lambda: db.execute("select count(*) from xfrp_node_stats where node_id=1").fetchone()[0]
                before=read()
                cli("xfrp:node-monitor","--now","--all")
                assert read()>before
            proxy()
        finally:
            put_settings({"monitor_enabled":"0"})
        return "synchronous monitor appended a managed-node snapshot and the TLS tunnel remained responsive"

    def public_schedule():
        put_settings({"monitor_enabled":"1","monitor_notify_enabled":"0"})
        try:
            with contextlib.closing(sqlite3.connect(database)) as db:
                prev=db.execute("select coalesce(max(id),0) from xfrp_jobs").fetchone()[0]
                cli("xfrp:public-node-monitor")
                rows=db.execute("select type,status from xfrp_jobs where id>?",(prev,)).fetchall()
                assert any("public" in kind and status=="pending" for kind,status in rows)
        finally:
            put_settings({"monitor_enabled":"0"})
        return "public monitor scheduled a pending job, with no external worker run"

    def disabled_ai():
        put_settings({"ai_auto_apply":"0","ai_audit_enabled":"0"})
        with contextlib.closing(sqlite3.connect(database)) as db:
            listing=lambda: db.execute("select id,audit_status from xfrp_public_nodes order by id").fetchall()
            before=listing()
            p=subprocess.run([*PHP,"think","xfrp:ai-audit"],cwd=site,capture_output=True,timeout=20)
            assert p.returncode==0 and "跳过执行" in p.stdout.decode(errors="replace")
            assert before and listing()==before
        return "disabled AI policy skipped automatic audit and retained all statuses"

    def ops_copy(name):
        clone=tmp/name
        shutil.copytree(site,clone,ignore=shutil.ignore_patterns("runtime","*.sqlite-wal","*.sqlite-shm"))
        path=clone/"database/xfrp.sqlite"
        with contextlib.closing(sqlite3.connect(database)) as source, contextlib.closing(sqlite3.connect(path)) as target_db:
            source.backup(target_db)
        (clone/"runtime").mkdir(exist_ok=True)
        return clone,path

    def refresh_cli():
        clone,path=ops_copy("test-refresh")
        with contextlib.closing(sqlite3.connect(path)) as db:
            db.execute("update xfrp_nodes set token_refresh_hours=24 where id=1")
            db.commit()
            token=lambda: db.execute("select dashboard_token from xfrp_nodes where id=1").fetchone()[0]
            old=token()
            for i,args in enumerate([["--now","--all"],["--now"]]):
                p=subprocess.run([*PHP,"think","xfrp:token-refresh",*args],cwd=clone,capture_output=True,timeout=20)
                assert p.returncode==0
                if i==0:
                    fresh=token()
                    assert fresh and fresh!=old
                else:
                    assert fresh==token()
        return "forced an isolated Dashboard token refresh, immediate scheduled pass preserved the fresh value"

    def retention_cleanup():
        clone,path=ops_copy("test-cleanup")
        with contextlib.closing(sqlite3.connect(path)) as db:
            ids=lambda: set(x[0] for x in db.execute("select id from xfrp_audit_logs").fetchall())
            original=ids()
            oldest=min(original)
            db.execute("update xfrp_audit_logs set create_time='2000-01-01 00:00:00' where id=?",(oldest,))
            db.commit()
            p=subprocess.run([*PHP,"think","xfrp:cleanup","--stats=0","--jobs=0","--audit=7"],cwd=clone,capture_output=True,timeout=20)
            assert p.returncode==0 and ids()==original-{oldest}
        return "removed only the expired synthetic audit row on an isolated SQLite database"

    def rotation_guards():
        import fcntl
        clone,path=ops_copy("guard-rotation")
        runtime=clone/"runtime"
        lock=runtime/"key-rotate.lock"
        def unchanged_on_failure(label):
            before=(clone/".env").read_bytes(),path.read_bytes()
            result=subprocess.run([*PHP,"think","xfrp:key-rotate","--yes"],cwd=clone,capture_output=True,timeout=40)
            output=(result.stdout+result.stderr).decode(errors="replace")
            assert result.returncode==1 and label in output, f"expected {label}, exit {result.returncode}"
            assert before==((clone/".env").read_bytes(),path.read_bytes())
        runtime.chmod(0o500)
        try:
            unchanged_on_failure("无法打开密钥轮换锁文件")
        finally:
            runtime.chmod(0o700)
        with lock.open("wb") as fp:
            fcntl.flock(fp,fcntl.LOCK_EX|fcntl.LOCK_NB)
            unchanged_on_failure("另一个密钥轮换进程正在运行")
        lock.unlink()
        runtime.rmdir()
        runtime.write_text("synthetic file in place of runtime")
        unchanged_on_failure("无法创建运行目录")
        return "read-only directory, active lock and path collision refused before writes; environment and SQLite bytes preserved"

    def http_failure():
        reply=ctx.request.get(base+"/api/qa-http-error",headers={"accept":"application/json"})
        assert reply.status==503
        assert reply.json()=={"code":503,"msg":"服务器内部错误","data":None}
        assert "no-store" in reply.headers.get("cache-control","")
        assert any("qa-synthetic-http-failure" in f.read_text(encoding="utf-8",errors="replace") for f in (site/"runtime").rglob("*.log"))
        return "HTTP 503 preserved with generic JSON, no-store and internal diagnostic in server log"

    def error():
        reply=ctx.request.get(base+"/api/qa-production-fixture",headers={"accept":"application/json"})
        assert reply.status==500, f"expected HTTP 500, got {reply.status}"
        print("QA_ERROR_CHECK", json.dumps({"http":reply.status,"generic":reply.json()["msg"]=="服务器内部错误","shows_marker":marker in reply.text(),"no_store":"no-store" in reply.headers.get("cache-control",""),"logged":any(marker in f.read_text(encoding="utf-8",errors="replace") for f in (site/"runtime").rglob("*.log"))}), flush=True)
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
        protected=pctx.new_page()
        protected.goto(base+"/admin/nodes",wait_until="commit")
        expect(protected).to_have_url(url_is("/admin/login"))
        protected.close()
        request(pctx.request,base,"/admin/auth/profile",status=401)

    def mobile():
        ph=browser.new_page(viewport={"width":390,"height":844},is_mobile=os.environ.get("QA_ENGINE")!="firefox",has_touch=True)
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
    run("P201","Trial, save and restore via client Dashboard",quick_save_restore,("UI25",))
    run("UI14","Real TLS tunnel data",proxy)
    run("UI15","Create and delete a managed node",node_form,("UI03",))
    run("UI16","Community submission, approval and directory",submit,("UI09","UI03"))
    run("UI17","Batch health check and queue worker",jobs,("UI03",))
    def phase_operations():
        cli("xfrp:doctor")
        cli("xfrp:node-monitor")
        admin.goto(base+"/admin/dashboard")
        admin.get_by_role("button",name="检查系统运行状态",exact=True).click()
        expect(admin).to_have_url(url_is("/admin/operations"))
        expect(admin.get_by_text("Web 运行目录",exact=True)).to_be_visible()
        expect(admin.get_by_text("CLI 运行目录",exact=True)).to_be_visible()
        expect(row(admin,"xfrp:node-monitor")).to_be_visible()
        expect(admin.locator(".operations .el-table__body tbody tr")).to_have_count(6)
        with admin.expect_response(lambda r:urlsplit(r.url).path=="/admin/operations" and "json" in r.headers.get("content-type","")) as reply:
            admin.get_by_role("button",name="重新检测",exact=True).click()
        data=reply.value.json()["data"]
        assert data["migration"] and data["runtime"]=="" and data["cli"]["runtime"]==""
        assert next(x for x in data["schedules"] if x["name"]=="node-monitor")["exit"]==0
        evidence(admin.locator(".operations"),"P1-operations")
        admin.get_by_role("button",name=re.compile("任务中心")).click()
        expect(admin).to_have_url(url_is("/admin/jobs"))
        expect(admin.get_by_role("heading",name="任务中心")).to_be_visible()
        return "CLI and web filesystem probes, 6 scheduled commands and navigation verified"

    def phase_jobs():
        # One extra managed target on the fixture's closed port. No outside traffic.
        with socket.socket() as closed_port:
            closed_port.bind(("127.0.0.1",0))
            addr="127.0.0.1"
            fixture=request(pctx.request,base,"/admin/nodes","POST",{
                "name":"qa-offline-target","server_addr":addr,"server_port":closed_port.getsockname()[1],
                "api_base_url":dash_url,"api_user":"smoke","api_password":"smoke-dashboard-password",
            },headers=xhr)
            node_id=fixture["id"]
            try:
                def consume(job_id):
                    for _ in range(8):
                        cli("xfrp:queue-work","--once")
                        doc=request(pctx.request,base,f"/admin/jobs/{job_id}")
                        if doc["status"]=="completed": return doc
                    raise AssertionError("worker did not complete job")
                parent=request(pctx.request,base,"/admin/nodes/check-all","POST",headers=xhr)["job_id"]
                record=consume(parent)
                assert "payload" not in record and record["result"]["checked"]==2
                assert [x["id"] for x in record["result"]["items"] if x["recheck"]]==[node_id]
                admin.goto(base+"/admin/jobs")
                admin.get_by_placeholder("节点 ID",exact=True).fill(str(node_id))
                with admin.expect_response(lambda r: "/admin/jobs?" in r.url and f"node_id={node_id}" in r.url) as listing:
                    admin.get_by_role("button",name="查询",exact=True).click()
                assert listing.value.json()["data"]["total"]==1
                admin.get_by_role("button",name=f"#{parent}",exact=True).click()
                drawer=admin.locator(".el-drawer:visible")
                expect(drawer.get_by_text("qa-offline-target",exact=False)).to_be_visible()
                admin.reload()
                expect(drawer.get_by_text("qa-offline-target",exact=False)).to_be_visible()
                expect(drawer.get_by_role("button",name="复查",exact=True)).to_have_count(1)
                evidence(drawer,"P1-recheck")
                with admin.expect_response(lambda r:urlsplit(r.url).path==f"/admin/jobs/{parent}/recheck") as reply:
                    drawer.get_by_role("button",name="复查",exact=True).click()
                child=reply.value.json()["data"]["job_id"]
                duplicate=request(pctx.request,base,f"/admin/jobs/{parent}/recheck","POST",{"node_id":node_id},headers=xhr)
                assert duplicate["existing"] and duplicate["job_id"]==child
                request(pctx.request,base,f"/admin/jobs/{parent}/recheck","POST",{"node_id":1},409,xhr)
                record=consume(child)
                assert record["parent_id"]==parent and record["result"]["checked"]==1
                expect(drawer.get_by_text(f"原任务 #{parent}",exact=True)).to_be_visible()
                drawer.get_by_role("button",name="查看复查审计").click()
                expect(row(admin,"复查巡检任务")).to_be_visible()
                return "closed-port target identified in real batch, reloaded drawer, one audited idempotent recheck"
            finally:
                request(pctx.request,base,"/admin/nodes/"+str(node_id),"DELETE",headers=xhr)

    def phase_node():
        admin.goto(base+"/admin/nodes/1")
        expect(admin.get_by_text("接入检查",exact=True)).to_be_visible()
        expect(admin.get_by_text(re.compile("最近心跳")).first).to_be_visible()
        data=request(pctx.request,base,"/admin/nodes/1")
        assert not data["heartbeat_stale"] and data["reported_versions"]["applied"]>0
        assert data["last_probe"]["tcp"] and data["last_probe"]["api"]
        admin.get_by_role("button",name=re.compile("相关巡检")).click()
        expect(admin.get_by_placeholder("节点 ID",exact=True)).to_have_value("1")
        expect(admin.get_by_text("仅自营巡检",exact=True)).to_be_visible()
        proxy()
        return "live heartbeat and reverse Dashboard confirmed, node filter and TLS traffic verified"

    def phase_publish():
        c=browser.new_context()
        page=c.new_page()
        api="/api/public/nodes/"
        item=request(pctx.request,base,"/admin/public-nodes","POST",{
            "name":"qa-visibility","server_addr":"directory.test","server_port":7811,
            "token":"synthetic-link-only","dashboard_url":"https://dashboard.test/?token=private-fixture",
            "dashboard_token":"synthetic-dashboard-only","frp_type":"frp",
        },headers=xhr)
        rel="/admin/public-nodes/"+str(item["id"])
        addr=api+str(item["id"])
        def edit():
            admin.goto(base+rel+"/edit")
            expect(admin.get_by_placeholder("请输入节点名称",exact=True)).to_have_value("qa-visibility")
        def toggle(label):
            admin.locator(".publication .el-checkbox").filter(has_text=label).click()
        def save():
            with admin.expect_response(lambda r:urlsplit(r.url).path==rel and r.request.method=="PUT") as reply:
                admin.get_by_role("button",name="保存",exact=True).click()
            assert reply.value.json()["code"]==0
            expect(admin).to_have_url(url_is("/admin/public-nodes"))
        try:
            assert request(c.request,base,addr)["server_addr"]==""
            edit()
            for label in ("连接地址与端口","客户端连接 Token","Dashboard 入口","Dashboard 免密登录"):
                toggle(label)
            admin.get_by_role("button",name="以访客身份预览").click()
            preview=admin.get_by_role("dialog",name=re.compile("访客预览"))
            expect(preview.get_by_text("directory.test:7811")).to_be_visible()
            expect(preview.get_by_text("访客可查看并复制")).to_be_visible()
            expect(preview.get_by_text("允许匿名访问")).to_be_visible()
            assert "synthetic-link-only" not in preview.inner_text() and "private-fixture" not in preview.inner_text()
            evidence(preview,"P1-public-preview")
            admin.keyboard.press("Escape")
            expect(preview).not_to_be_visible()
            save()
            detail=request(c.request,base,addr)
            assert detail["token"]=="synthetic-link-only" and detail["dashboard_token"]=="synthetic-dashboard-only"
            page.goto(base+"/nodes/"+str(item["id"]))
            expect(page.get_by_text("directory.test:7811",exact=True)).to_be_visible()
            expect(page.get_by_text("synthetic-link-only",exact=True)).to_be_visible()
            expect(page.locator('a[href*="dashboard.test"]')).to_have_attribute("href", re.compile("token=synthetic-dashboard-only"))
            edit()
            toggle("连接地址与端口")
            toggle("Dashboard 入口")
            save()
            for doc in (request(c.request,base,addr),request(c.request,base,"/api/public/nodes?keyword=qa-visibility")["items"][0]):
                assert all(not doc[k] for k in ("server_addr","server_port","dashboard_url","token","dashboard_token"))
            page.reload()
            expect(page.get_by_role("heading",name="qa-visibility",exact=True)).to_be_visible()
            expect(page.get_by_text("directory.test:7811")).to_have_count(0)
            expect(page.locator('a[href*="dashboard.test"]')).to_have_count(0)
            return "visitor default, field preview, anonymous read and revocation on list and detail"
        finally:
            c.close()
            request(pctx.request,base,rel,"DELETE",headers=xhr)

    run("P101","Operations and task navigation",phase_operations,("UI03",))
    run("P102","Single-node recheck through the queue",phase_jobs,("UI17",))
    run("P103","Live node diagnostics",phase_node,("UI17",))
    run("P104","Publication preview and revoke",phase_publish,("UI03",))

    run("UI26","Public-site sign-out revokes shared session",public_logout,("UI09",))
    run("UI27","Captcha UI and invalid code rejection",captcha,("UI03",))
    run("UI28","Invitation cannot be reused",repeated_invite,("UI09",))
    run("UI29","Edit and reload user",edit_user,("UI05",))
    run("UI30","Disable, filter and re-enable account through UI",disable_and_restore,("UI05",))
    run("UI31","Change password, revoke and reauthenticate",password_flow,("UI03",))
    run("UI32","Current administrator is protected",self_protect,("UI03",))
    run("UI33","Community rejection form and visibility",reject_node,("UI09","UI03"))
    run("UI34","Batch invitation boundaries",invitation_limits,("UI07",))
    run("UI35","Withdraw unused invite, protect used one",invitation_remove,("UI34","UI09"))
    run("UI36","Favicon upload and removal",favicon_flow,("UI03",))
    run("UI37","Node telemetry and revision history",node_metrics,("UI11",))
    run("UI38","Closed and open registration",registration_settings,("UI07",))
    run("UI39","Operator UI and permissions",operator,("UI03",))
    run("UI40","Revision conflict and live data",config_conflict,("UI11",))
    run("UI42","Public detail and back",catalog_detail,("UI16",))
    run("UI43","Audit search and reset",audit_filters,("UI03",))
    run("UI44","Registration modes and duplicate accounts",public_registration,("UI07",))
    run("UI45","Administrator permissions",role_admin,("UI03",))
    run("UI46","Dashboard statistics and chart",home_kpis,("UI03",))
    run("UI47","Save and reset site information",site_label,("UI03",))
    run("UI48","Create public catalog entry",admin_catalog_create,("UI03",))
    run("UI49","Search, open and edit public entry",admin_catalog_edit,("UI48",))
    run("UI50","Remove public entry",admin_catalog_remove,("UI48",))
    run("UI51","Validate and preview managed node draft",check_preview,("UI11",))
    run("UI52","Manual reload followed by tunnel transfer",check_reload,("UI11",))
    run("UI53","Touch member sign-in and sign-out",mobile_signin,("UI09",))
    run("UI54","AI and mail configuration persistence",private_settings,("UI03",))
    run("UI55","Public-node loopback rejection and local TOML preview",public_config,("UI03",))
    run("UI18","Two-factor enrolment and browser verification",factor,("UI09","UI03"))
    run("UI41","Authenticator removal and re-login",unbind,("UI18",))
    run("OP01","Linux environment diagnostics",lambda: cli("xfrp:doctor"))
    run("OP02","Cleanup preview",cleanup_preview)
    run("OP03","Key rotation preview",rotation_preview)
    run("OP04","Rotate and decrypt credentials on SQLite copy",rotate_isolated)
    run("OP05","First run without generated runtime directory",lambda: rotate_isolated(True))
    run("OP06","Immediate node monitoring",synchronous_monitor,("UI03",))
    run("OP07","Public monitoring scheduler",public_schedule,("UI03",))
    run("OP08","Disabled automatic review",disabled_ai,("UI03",))
    run("OP09","Forced and periodic token refresh",refresh_cli)
    run("OP10","Expire one old audit entry on private copy",retention_cleanup)
    run("OP11","Key rotation must fail safely without write access or when busy",rotation_guards)
    run("UI56","Production HTTP 503 response and logging",http_failure)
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
                browser = getattr(playwright, os.environ.get("QA_ENGINE","chromium")).launch()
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
