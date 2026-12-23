"""Production UI, real worker, five local nodes. Run with QA_ENGINE and built Web assets."""
import os
import re

from playwright.sync_api import expect, sync_playwright

from rollout_smoke import fleet
from xfrp_smoke import PHP, process


def exercise(page, base, servers, relay, sql):
    def button(name):
        return page.get_by_role("button", name=name, exact=True)

    def login(username):
        page.goto(base + "/admin/login")
        page.get_by_placeholder("请输入用户名").fill(username)
        page.get_by_placeholder("请输入密码").fill("smoke-admin-password")
        page.locator(".login-btn").first.click()
        page.wait_for_url("**/admin/dashboard")

    login("observer")
    expect(page.get_by_text("分批变更", exact=True)).to_have_count(0)
    page.goto(base + "/admin/rollouts")
    page.wait_for_url("**/admin/dashboard")
    page.context.clear_cookies()
    login("admin")
    page.get_by_text("分批变更", exact=True).first.click()
    page.get_by_placeholder("例如 华东节点端口调整").fill("浏览器验收")
    for name in ["smoke", "relay-2", "relay-3", "relay-4", "relay-5"]:
        page.locator(".choices .el-checkbox").filter(has_text=name).click()
    expect(page.locator(".sequence .el-tag")).to_have_count(5)
    page.get_by_placeholder("分组名称").fill("临时测试分组")
    button("保存所选分组").click()
    expect(button("删除分组")).to_be_visible()
    page.get_by_placeholder("例如 10000-20000,30000").fill("1000-65535")
    button("创建并预检").click()
    page.wait_for_url(re.compile(r".*/admin/rollouts\?plan=\d+"))
    expect(button("试点第一台")).to_be_enabled()
    page.reload()
    expect(button("试点第一台")).to_be_enabled()
    button("试点第一台").click()
    button("取消").click()
    assert int(sql("SELECT SUM(config_version) FROM xfrp_nodes")[0][0]) == 5
    servers[0].healthy = False
    button("试点第一台").click()
    button("确认操作").click()
    expect(page.locator("table")).to_contain_text("受控隧道收发失败")
    expect(button("执行第 2 批")).to_have_count(0)
    assert int(sql("SELECT SUM(config_version) FROM xfrp_nodes WHERE id>1")[0][0]) == 4
    servers[0].healthy = True
    button("复核结果").click()
    button("确认操作").click()
    for batch in (2, 3):
        button(f"执行第 {batch} 批").click()
        button("确认操作").click()
    note = page.get_by_placeholder("记录验证方法和结果，请勿填写凭据")
    expect(note).to_be_visible()
    expect(button("验收通过")).to_be_disabled()
    assert relay(5)
    note.fill("第五台真实回环收发通过")
    button("验收通过").click()
    button("确认操作").click()
    expect(page.get_by_text("全部通过", exact=True)).to_be_visible()
    page.reload()
    page.locator("tbody tr").first.locator(".el-checkbox").click()
    button("回滚选中节点").click()
    button("确认操作").click()
    expect(page.get_by_text("本次回滚已结束", exact=True)).to_be_visible()
    assert [int(r[0]) for r in sql("SELECT config_version FROM xfrp_nodes ORDER BY id")] == [3, 2, 2, 2, 2]
    assert relay(1)
    print("Role gates, group, preview refresh, cancellation, failed pilot, recovery, waves, manual check and selective rollback passed")


if __name__ == "__main__":
    with fleet() as (base, admin, site, sql, servers, relay, login), sync_playwright() as pw:
        with process(site.parent / "worker.log", [*PHP, "think", "xfrp:queue-work", "--sleep=1"], site):
            browser = getattr(pw, os.environ["QA_ENGINE"]).launch()
            page = browser.new_page(viewport={"width": 1440, "height": 1000})
            page.set_default_timeout(40000)
            expect.set_options(timeout=40000)
            try:
                exercise(page, base, servers, relay, sql)
            except Exception:
                print(page.locator("body").inner_text()[-1250:])
                raise
            finally:
                browser.close()
