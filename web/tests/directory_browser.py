"""Exercise production directory, submission history, review, withdrawals and receipts."""
import os
from playwright.sync_api import expect, sync_playwright
from directory_smoke import fixture, sample
from xfrp_smoke import PHP, process


def check(browser, site, base, api, sql, receiver, smtp):
    def user(name):
        tab = browser.new_page(viewport={'width':1440,'height':960})
        tab.goto(base+'/admin/login')
        tab.get_by_placeholder('请输入用户名').fill(name)
        tab.get_by_placeholder('请输入密码').fill('smoke-admin-password')
        tab.locator('.login-btn').first.click()
        tab.wait_for_url('**/admin/dashboard')
        return tab

    def button(page, label):
        return page.get_by_role('button',name=label,exact=True)

    def approve():
        staff.goto(base+'/admin/public-nodes/audit')
        task = staff.locator('.el-table__row').filter(has_text='ChoiceFixture').first
        button(task,'通过').click()
        staff.locator('.el-message-box .el-button--primary').click()
        expect(task).to_have_count(0)

    api('/admin/settings','admin',dict(monitor_enabled='1',monitor_interval_minutes='60'),method='PUT')
    owner = user('a-user')
    owner.goto(base+'/admin/public-nodes/create')
    owner.get_by_placeholder('请输入节点名称').fill('ChoiceFixture')
    owner.get_by_placeholder('如：1.2.3.4 或 example.com').fill('relay.example.org')
    owner.get_by_placeholder('节点描述').fill('Original edition')
    button(owner,'保存').click()
    owner.wait_for_url('**/admin/public-nodes')
    record=owner.locator('.el-table__row').filter(has_text='ChoiceFixture').first
    button(record,'详情').click()
    expect(owner.locator('.history')).to_contain_text('第 1 版 · 待审核')
    nid=int(owner.url.split('/')[-1])
    staff=user('admin')
    approve()
    owner.reload()
    button(owner,'提交修订').click()
    owner.get_by_placeholder('节点说明',exact=True).fill('Revised edition')
    button(owner,'提交复审').click()
    expect(owner.locator('.history')).to_contain_text('第 2 版 · 待审核')
    sample(sql,nid)
    guest=browser.new_page(viewport={'width':390,'height':844})
    guest.goto(base+'/')
    card=guest.locator('.node-card').filter(has_text='ChoiceFixture').first
    expect(card).to_contain_text('近期可用')
    expect(card).to_contain_text('95.65%')
    card.click()
    expect(guest.locator('body')).to_contain_text('Original edition')
    expect(guest.locator('body')).not_to_contain_text('Revised edition')
    staff.reload()
    expect(staff.locator('.history').first).to_contain_text('Revised edition')
    approve()
    guest.reload()
    expect(guest.locator('body')).to_contain_text('Revised edition')
    owner.reload()
    button(owner,'撤回公开与待审版本').click()
    button(owner,'确认撤回').click()
    expect(button(owner,'撤回公开与待审版本')).to_have_count(0)
    api('/api/public/nodes/'+str(nid),None,code=404)
    owner.goto(base+'/admin/notifications')
    owner.wait_for_url('**/admin/dashboard')
    api('/admin/settings','admin',dict(notify_webhook_enabled='1',
        notify_webhook_url='http://127.0.0.1:'+str(receiver.server_port)),method='PUT')
    receiver.reply=403
    with process(site.parent/'worker.log', [*PHP,'think','xfrp:queue-work','--sleep=1'],site):
        staff.goto(base+'/admin/notifications')
        button(staff,'测试 Webhook').click()
        button(staff,'确认投递').click()
        expect(staff.locator('body')).to_contain_text('HTTP 403')
        receiver.reply=204
        button(staff,'补发').click()
        button(staff,'确认补发').click()
        expect(staff.locator('body')).to_contain_text('HTTP 204')
        expect(staff.locator('.el-table__row')).to_have_count(2)
        assert len(receiver.received)==2
    print('Owner, reviewer, mobile visitor, version replacement, withdrawal and delivery history passed')


if __name__=='__main__':
    with fixture() as args, sync_playwright() as pw:
        browser=getattr(pw,os.environ['QA_ENGINE']).launch()
        expect.set_options(timeout=20000)
        try:
            check(browser,*args)
        except Exception:
            for ctx in browser.contexts:
                for page in ctx.pages:
                    print(page.url,page.locator('body').inner_text()[-700:])
            raise
        finally:
            browser.close()
