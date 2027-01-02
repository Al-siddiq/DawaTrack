"""Disposable client measurements only. No production requests or real records."""
import json
import math
import mimetypes
import os
import tempfile
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from uuid import uuid4

from playwright.sync_api import sync_playwright


class Assets(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        if getattr(self.server, "disconnected", False):
            self.close_connection = True
            return
        path = Path('public' + self.path).resolve()
        if self.path == '/':
            data = b'<script src="/assets/vendor/dexie/dexie.min.js"></script>'
            mime = 'text/html'
        elif path.is_relative_to(Path('public/assets').resolve()) or self.path == '/service-worker.js':
            if not path.is_file():
                return self.send_error(404)
            data = path.read_bytes()
            mime = mimetypes.guess_type(str(path))[0]
        else:
            return self.send_error(404)
        self.send_response(200)
        self.send_header('Content-Type', mime)
        self.send_header('Cache-Control', 'no-store')
        self.end_headers()
        self.wfile.write(data)


def uid():
    return str(uuid4())


def fixture():
    customers = [dict(id=uid(), name=f'Buyer {i}', status='ACTIVE') for i in range(200)]
    groups = {
        'products': [dict(id=uid(), name=f'Item {i}', price='1000.00', unit='pack',
                          quantity='10.0000', version='2026-12-31 12:00:00') for i in range(1000)],
        'customers': customers,
        'bills': [dict(id=uid(), customer=buyer['id'], amount='5000.00', original_amount='5000.00',
                       collected_amount='0.00', adjustment_delta='0.00', due_date=None) for buyer in customers[:100]],
    }
    return [dict(group=name, rows=rows[i:i+50], reset=i == 0)
            for name, rows in groups.items() for i in range(0, len(rows), 50)]


class Peer:
    def __init__(self):
        self.pages = fixture()
        self.common = dict(profile=uid(), marker='a'*64, device=uid(), generation=uid())
        self.ids = set()
        self.acks = self.size = 0

    def reply(self, route):
        request = route.request
        action = request.url.split('/')[-1]
        payload = request.post_data_json
        last = str(len(self.ids))
        if action == 'check-work':
            data = dict(**self.common, app=[11], schema=[6], protocol=[1], commands=[1],
                        minimum='1', continuous=True, last=last, expense=True)
        elif action == 'push':
            cmd = payload['command']
            assert cmd['client_sequence'] == str(len(self.ids)+1)
            assert cmd['operation_id'] not in self.ids and cmd['payload']['amount'] == '1.00'
            self.ids.add(cmd['operation_id'])
            data = dict(operation_id=cmd['operation_id'], state='ACCEPTED', code='POSTED',
                        resource_id=cmd['resource_id'], change_sequence=cmd['client_sequence'])
        elif action == 'acknowledge':
            self.acks += 1
            data = dict(acknowledged=last)
        else:
            assert action in ('bootstrap', 'pull')
            i = int(payload.get('token') or 0)
            data = dict(**self.common, token=str(i+1), cash=False, stock=False, complete=i >= len(self.pages))
            if data['complete']:
                data.update(group=None, rows=[], cursor=last, lastSequence=last, view='b'*64,
                            branding=dict(name='North'), asOf='2027-01-01T00:00:00Z')
            else:
                data.update(self.pages[i])
        body = json.dumps(dict(success=True, data=data), separators=(',', ':')).encode()
        if action in ('bootstrap', 'pull') and not self.acks:
            self.size += len(body)
        # Model transfer time and RTT only. No server processing or rate limits.
        time.sleep(0.2 + (len(body) + len(request.post_data_buffer)) / 125000)
        route.fulfill(body=body, content_type='application/json')


def elapsed():
    return time.perf_counter() * 1000


def run(browser, url):
    peer = Peer()
    page = browser.new_page()
    page.route('**/api/v1/shop/sync/*', peer.reply)
    page.goto(url)
    page.evaluate("""async args => {
        const t = await import('/assets/js/shared/offline-trust.js');
        const {download} = await import('/assets/js/shared/download.js');
        const {localWork} = await import('/assets/js/shared/local-work.js');
        const id = args.profile;
        await t.setup(id,'Test','test','123456',async()=>({...args,id,version:'1',evidence:'synthetic',
            server_time:'2027-01-01 00:00:00',until:'2027-01-04 00:00:00',profile_key:btoa('A'.repeat(32)),
            rights:{permissions:['inventory.view','customer.view','debt.view','financial.view','financial.record']}}));
        window.refresh = ()=>download(id,'123456',new AbortController().signal,()=>{});
        window.store = t.db();
        window.work = localWork(await t.unlock(id,'123456'),()=>true);
    }""", peer.common)
    start = elapsed()
    page.evaluate('refresh()')
    print('snapshot bytes, ms', peer.size, round(elapsed()-start), flush=True)
    page.context.set_offline(True)
    saves = page.evaluate("""async()=>{
        const ms=[];
        for(let i=0;i<100;i++){
            const draft=await work.saveDraft([{type:'money.expense',payload:{
                description:'Delivery',amount:'1.00',channel:'TRANSFER'}}]);
            const start=performance.now();
            await work.confirm(draft);
            ms.push(performance.now()-start);
        }
        return ms;
    }""")
    usage = page.evaluate('async()=> (await navigator.storage.estimate()).usage')
    page.context.set_offline(False)
    start = elapsed()
    page.evaluate('refresh()')
    duration = elapsed()-start
    assert len(peer.ids) == 100 and peer.acks == 2
    assert page.evaluate("""async()=> (await store.outbox.count())===100 &&
        (await store.deliveries.toArray()).filter(d=>d.terminal).length===100 &&
        !(await work.prepared()).pendingAck && !(await store.overlay.count())""")
    print('confirm p95 ms, storage bytes, drain through ack ms', sorted(saves)[94], usage, round(duration), flush=True)
    page.evaluate("async()=>{await navigator.serviceWorker.register('/service-worker.js');await navigator.serviceWorker.ready}")
    page.close()


if __name__ == '__main__':
    with ThreadingHTTPServer(('127.0.0.1', 0), Assets) as server, sync_playwright() as p:
        threading.Thread(target=server.serve_forever, daemon=True).start()
        url = f'http://127.0.0.1:{server.server_port}/'
        for trial in range(3):
            with tempfile.TemporaryDirectory() as profile:
                def launch():
                    return p.chromium.launch_persistent_context(profile, executable_path=os.getenv('CHROMIUM'),
                                                                viewport={'width': 360, 'height': 720})
                context = launch()
                run(context, url)
                context.close()
                if trial == 0:
                    server.disconnected = True
                    start = elapsed()
                    context = launch()
                    page = context.new_page()
                    print(page.evaluate('navigator.userAgent'))
                    times = []
                    for _ in range(21):
                        page.goto(url)
                        page.wait_for_selector('select option', state='attached')
                        times.append(round(elapsed()-start))
                        start = elapsed()
                    print('cold ms, repeat p95 ms', times[0], sorted(times[1:])[math.ceil(20*.95)-1], flush=True)
                    context.close()
                    server.disconnected = False
