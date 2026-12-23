"""Two PHP servers, synthetic accounts and loopback-only SMTP and webhook receivers."""
import concurrent.futures
import contextlib
import hashlib
import hmac
import http.server
import json
import os
from pathlib import Path
import shutil
import socketserver
import subprocess
import tempfile
import threading
import time
import urllib.error

from rollout_smoke import database
from xfrp_smoke import PHP, ROOT, eventually, local_ports, process, request, seed_site


class Receiver(http.server.BaseHTTPRequestHandler):
    def do_POST(self):
        body = self.rfile.read(int(self.headers['Content-Length']))
        self.server.received.append((self.headers, body))
        if self.server.reply == 0:
            time.sleep(10)
            return
        self.send_response(self.server.reply)
        self.end_headers()

    def log_message(self, *args):
        pass


class SMTP(socketserver.StreamRequestHandler):
    def handle(self):
        self.connection.settimeout(12)
        self.wfile.write(b"220 fixture ESMTP\r\n")
        while line := self.rfile.readline():
            cmd = line.split()[0].upper()
            if cmd == b'QUIT':
                self.wfile.write(b"221 bye\r\n")
                return
            if cmd == b'RCPT' and not self.server.accept:
                self.wfile.write(b"550 refused\r\n")
                return
            if cmd == b'DATA':
                self.wfile.write(b"354 proceed\r\n")
                while self.rfile.readline() not in (b'.\r\n', b''):
                    pass
                self.server.accepted += 1
            self.wfile.write(b"250 OK\r\n")


@contextlib.contextmanager
def fixture():
    with contextlib.ExitStack() as stack:
        tmp = Path(stack.enter_context(tempfile.TemporaryDirectory(prefix="xfrp-directory-")))
        site = tmp / "site"
        site.mkdir()
        ports = local_ports(4)
        db = seed_site(site, ports[2], ports[3])
        shutil.copyfile(ROOT / 'web/think', site / 'think')
        sql = database(stack, site, db)
        sql("UPDATE xfrp_users SET email='admin@example.invalid' WHERE username='admin'")
        for name, role in [('a-user','viewer'), ('b-user','viewer'), ('reviewer','admin')]:
            sql(f"""INSERT INTO xfrp_users (username,password,email,role,status,must_change_password)
                SELECT '{name}',password,'{name}@example.invalid','{role}',1,0 FROM xfrp_users WHERE username='admin'""")
        receiver = stack.enter_context(http.server.ThreadingHTTPServer(('127.0.0.1',0), Receiver))
        receiver.received, receiver.reply = [], 204
        smtp = stack.enter_context(socketserver.ThreadingTCPServer(('127.0.0.1',0), SMTP))
        smtp.accepted, smtp.accept = 0, True
        for srv in (receiver,smtp):
            threading.Thread(target=srv.serve_forever, daemon=True).start()
            stack.callback(srv.shutdown)
        if os.environ.get('QA_ENGINE'):
            public = ROOT / 'web/public'
            shutil.copytree(public/'admin', site/'public/admin')
            shutil.copytree(public/'static', site/'public/static')
            shutil.copyfile(public/'index.html', site/'public/index.html')
        bases = [f'http://127.0.0.1:{p}' for p in ports[:2]]
        for port in ports[:2]:
            stack.enter_context(process(tmp / f'{port}.log', [*PHP,'-S',f'127.0.0.1:{port}','-t','public','public/router.php'],site))

        def login(name):
            token = request(bases[0]+'/admin/auth/login','POST',
                            {'username':name,'password':'smoke-admin-password'})['token']
            return {'Authorization': 'Bearer '+token}

        try:
            users = {name:eventually(lambda: login(name),name) for name in ['admin','a-user','b-user','reviewer']}

            def api(path, user='admin', data=None, code=200, method=None, instance=0):
                try:
                    out = request(bases[instance]+path, method or ('POST' if data is not None else 'GET'),
                                  data, users.get(user))
                except urllib.error.HTTPError as exc:
                    with exc:
                        assert exc.code == code, (path,exc.code,exc.read()[:260])
                        return exc.code
                assert code == 200, (path,code)
                return out
            yield site, bases[0], api, sql, receiver, smtp
        except Exception:
            for log in (site/'runtime').rglob('*.log'):
                print([l[:195] for l in log.read_text(encoding='utf8', errors='replace').splitlines()
                       if 'error' in l.lower()][-3:])
            raise


def sample(sql, nid):
    now = int(time.time())
    sql("UPDATE xfrp_public_nodes SET status='online',last_check_at=CURRENT_TIMESTAMP WHERE id="+str(nid))
    values = [f"({nid},{now-60-3600*i},'s{i}',{int(i!=5)})" for i in range(24) if i != 10]
    sql("INSERT INTO xfrp_public_probes (node_id,checked_at,sample_id,reachable) VALUES "+','.join(values))


def exercise(site, base, api, sql, receiver, smtp):
    def work():
        result = subprocess.run([*PHP,'think','xfrp:queue-work','--once'],cwd=site,timeout=45,capture_output=True)
        assert result.returncode==0 and not any(w in result.stdout for w in [b'retry',b'failed']),result.stdout[-240:]

    nodes = '/admin/public-nodes'
    public = '/api/public/nodes'
    fields = dict(name='Sample',server_addr='relay.example.org',server_port=7000,description='original')
    api(nodes,'a-user',{**fields,'server_addr':'127.0.0.1'},400)
    nid = int(api(nodes,'a-user',fields)['id'])
    row, anonymous = nodes+'/'+str(nid), public+'/'+str(nid)
    api(row,'b-user',code=403)
    api(row+'/revisions','b-user',dict(revision=1,description='changed'),403)
    api(row,'b-user',{'description':'changed'},403,'PUT')
    api(row,'a-user',{'description':'changed'},409,'PUT')
    assert not api(nodes+'?keyword=Sample','b-user')['items']
    api(anonymous,None,code=404)
    api(row+'/reject','admin',dict(revision=1,audit_remark='please clarify'))
    assert api(row,'a-user')['revisions'][0]['remark']=='please clarify'
    mutate = row+'/revisions'
    api(mutate,'a-user',dict(revision=1,description='accepted'))
    api(mutate,'a-user',dict(revision=1,description='duplicate'),409)
    api(row+'/approve','admin',dict(revision=1),409)
    api(row+'/approve','admin',dict(revision=2))
    assert api(anonymous,None)['description']=='accepted'
    api(mutate,'a-user',dict(revision=2,description='private draft'))
    assert 'private draft' not in json.dumps(api(row,'b-user'))
    assert api(anonymous,None)['description']=='accepted'
    assert 'private draft' in json.dumps(api(nodes+'/pending'))
    api(row+'/reject','admin',dict(revision=3,audit_remark='keep published'))
    assert api(anonymous,None)['description']=='accepted'
    api(mutate,'a-user',dict(revision=3,description='replacement'))

    def decide(i):
        try:
            api(row+'/approve',['admin','reviewer'][i],dict(revision=4),instance=i)
            return 200
        except AssertionError as ex:
            if ex.args[0][1]==409:
                return 409
            raise
    with concurrent.futures.ThreadPoolExecutor(2) as pool:
        assert sorted(pool.map(decide,range(2)))==[200,409]
    assert len(api(row,'a-user')['revisions'])==4 and api(anonymous,None)['description']=='replacement'
    assert int(sql(f"SELECT COUNT(DISTINCT event_id) FROM xfrp_notification_attempts WHERE node_id={nid}")[0][0])==4
    print('Ownership, published snapshot, reject/resubmit, stale and concurrent decisions passed')

    def quality():
        return api(anonymous,None)['quality']
    def recommended():
        return api(public+'?status=recent&keyword=Sample',None)['total']
    assert quality()['state']=='disabled' and not recommended()
    api('/admin/settings','admin',dict(monitor_enabled='1',monitor_interval_minutes='60'),method='PUT')
    assert quality()['state']=='new'
    sample(sql,nid)
    q = quality()
    assert q['day']['samples']==23 and q['day']['passed']==22 and q['day']['coverage']==95.83, q
    assert q['day']['reachability']==95.65 and q['week']['covered']==23 and recommended()==1
    sql(f"UPDATE xfrp_public_probes SET checked_at=checked_at-7500 WHERE node_id={nid}")
    assert quality()['state']=='stale' and not recommended()
    sql(f"UPDATE xfrp_public_probes SET checked_at={int(time.time())-60} WHERE node_id={nid}")
    assert quality()['state']=='sparse' and quality()['day']['covered']==1 and not recommended()
    print('Disabled, new, valid, missed, expired and repeated samples passed')
    api(mutate,'a-user',dict(revision=4,description='never publish'))
    api(row+'/withdraw','a-user',{})
    api(row+'/approve','admin',dict(revision=5),409)
    api(anonymous,None,code=404)
    assert api(row,'a-user')['revisions'][0]['status']=='withdrawn'
    print('Withdrawal cancelled outstanding revision')

    event = '/admin/notifications'
    api(event,'a-user',code=403)
    api(event+'/test','reviewer',dict(confirm=True,channel='email'),403)
    api('/admin/settings','admin',dict(notify_webhook_enabled='1',
        notify_webhook_url='http://127.0.0.1:'+str(receiver.server_port), notify_email_enabled='1',
        smtp_host='127.0.0.1',smtp_port=str(smtp.server_address[1]),smtp_from_email='test@example.invalid',
        smtp_encryption='none'),method='PUT')

    def test(channel, state):
        key=api(event+'/test','admin',dict(confirm=True,channel=channel))['event_id']
        work()
        item=api(event+'?event_id='+key)['items'][0]
        assert item['state']==state and item['job_status']=='completed',(item,state)
        return item

    test('email','accepted')
    smtp.accept=False
    test('email','rejected')
    assert smtp.accepted==1
    test('webhook','accepted')
    assert 'X-XFrp-Signature' not in receiver.received[-1][0]
    with (site/'.env').open('a') as f:
        f.write('\nXFRP_WEBHOOK_SECRET = directory-test-key\n')
    receiver.reply=403
    item=test('webhook','rejected')
    headers, body=receiver.received[-1]
    signature=hmac.new(b'directory-test-key',(headers['X-XFrp-Timestamp']+'.'+item['event_id']+'.').encode()+body,
                       hashlib.sha256).hexdigest()
    assert headers['X-XFrp-Signature']=='sha256='+signature and headers['X-XFrp-Event-ID']==item['event_id']
    receiver.reply=0
    item=test('webhook','uncertain')
    sql(f"UPDATE xfrp_jobs SET status='processing',reserved_at='2000-01-01 00:00:00' WHERE id={item['job_id']}")
    work()
    assert len(receiver.received)==3
    retry=event+'/'+str(item['id'])+'/resend'
    api(retry,'admin',{},409)
    receiver.reply=204
    api(retry,'admin',dict(confirm=True))
    api(retry,'admin',dict(confirm=True),409)
    work()
    history=api(event+'?event_id='+item['event_id'])['items']
    assert [a['state'] for a in history]==['accepted','uncertain'] and len(receiver.received)==4
    assert receiver.received[3][0]['X-XFrp-Event-ID']==item['event_id']
    assert len({row['event_id'] for row in history})==1 and history[0]['operator_name']=='admin'
    print('SMTP accept/refusal, unsigned/signed webhook, timeout, no replay and confirmed resend passed')
    smtp.accept=True
    next_id=int(api(nodes,'a-user',{**fields,'name':'DeliveryFixture'})['id'])
    api(nodes+'/'+str(next_id)+'/approve','admin',dict(revision=1))
    work()
    work()
    headers, body=receiver.received[-1]
    payload=json.loads(body)
    assert payload['event']=='node_audit_result' and payload['node']['id']==next_id
    assert 'email' not in payload['node'] and smtp.accepted==2
    entries=api(event+'?event_id='+headers['X-XFrp-Event-ID'])['items']
    assert {x['channel'] for x in entries}=={'webhook','email'}
    for x in entries:
        assert x['state']=='accepted' and x['node_id']==next_id
        assert api('/admin/jobs/'+str(x['job_id']))['result']['delivery']=='accepted'
    print('One review event delivered to both channels with independent task receipts')


if __name__ == '__main__':
    with fixture() as args:
        exercise(*args)
