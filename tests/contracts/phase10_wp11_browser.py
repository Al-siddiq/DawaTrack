"""Run from the repo root on a disposable Chromium profile. See WP11_Verification.md."""
import hashlib
import json
import os
import subprocess
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from playwright.sync_api import sync_playwright

stage = "old"
revision = os.environ.get("WP10_REF", "7ba2db35b2b325e4498ef2f9a45a819dd208622c")
old = {
    name: subprocess.check_output(["git", "show", f"{revision}:resources/js/shared/{name}"])
    for name in ["local-work.js", "offline-trust.js"]
}


class Fixture(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        name = self.path.split("/")[-1]
        if self.path == "/":
            data = b'<script src="/assets/vendor/dexie/dexie.min.js"></script>'
        elif self.path == "/assets/vendor/dexie/dexie.min.js":
            data = Path("public" + self.path).read_bytes()
        elif self.path == "/assets/js/shared/" + name and name.endswith(".js"):
            data = old[name] if stage == "old" and name in old else Path("public" + self.path).read_bytes()
        else:
            self.send_error(404)
            return
        self.send_response(200)
        self.send_header("Content-Type", "text/html" if self.path == "/" else "text/javascript")
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(data)


with ThreadingHTTPServer(("127.0.0.1", 0), Fixture) as server, sync_playwright() as p:
    threading.Thread(target=server.serve_forever, daemon=True).start()
    url = "http://127.0.0.1:" + str(server.server_port)
    browser = p.chromium.launch(executable_path=os.environ.get("CHROMIUM"))
    c = browser.new_context(viewport={"width": 340, "height": 600})
    page = c.new_page()
    page.goto(url)
    init="""async()=>{
    const t=await import('/assets/js/shared/offline-trust.js')
    const {localWork}=await import('/assets/js/shared/local-work.js')
    const device='10000000-0000-4000-8000-000000000001',generation='20000000-0000-4000-8000-000000000001'
    window.prod='30000000-0000-4000-8000-000000000001'
    window.a='40000000-0000-4000-8000-000000000001'
    window.b='40000000-0000-4000-8000-000000000002'
    window.start=async (id,make)=>{
    if(make) await t.setup(id,id,'pass','123456',async()=>({evidence:'proof',device,id,version:'1',marker:id,server_time:'2026-12-30 08:00:00.000000',until:'2027-01-01 08:00:00.000000',rights:{permissions:['inventory.view','sale.view','sale.record','inventory.intake','financial.view','financial.record','customer.view','debt.view','customer.manage','debt.payment.record']},profile_key:btoa((id===a?'A':'B').repeat(32))}))
    const result=await t.unlock(id,'123456')
    window.w=localWork(result,()=>true)
    window.snap={profile:id,marker:id,device,complete:true,asOf:'2026-12-30T08:00:00Z',cursor:'1',generation,lastSequence:'40',stock:false,cash:false,covered:[],rows:[{kind:'stock',id:prod,amount:'100.0000'},{kind:'money',id:'CASH',amount:'0.00'},{kind:'customer',id:b,name:'Buyer',phone:'PRIVATE'}]}
    if(make) await w.replaceBase(snap)
    }
    window.store=t.db()
    window.entry=(n,incoming=false)=>[{type:incoming?'intake.receive':'sale.complete',payload:{...(incoming?{intake_kind:'RECEIPT'}:{cash_amount:n+'.00',transfer_amount:'0.00'}),items:[{product_public_id:prod,quantity:n+'.0000',observed_unit:'pack',...(incoming?{unit_cost:'0.500000'}:{unit_selling_price:'1.00',observed_price:'1.00'})}]}}]
    window.stock=async()=> (await w.balance('stock',prod)).working
    window.fails=async call=>{try{await call()}catch(e){return e.message} throw Error('unexpected success')}
}"""
    page.evaluate(init)
    page.evaluate("""async()=>{await start(a,true);window.d=await w.saveDraft(entry(2));window.slip=await w.confirm(await w.saveDraft(entry(5)));window.cmd=(await w.claim('owner',true)).body.command}""")
    cmd=page.evaluate('cmd')
    d=page.evaluate('d')
    stage='ok'
    other=c.new_page();other.on("pageerror",lambda e:print(e));other.goto(url)
    other.evaluate(init)
    assert page.evaluate('store.verno')==5 and other.evaluate('store.verno')==6
    assert "Update stopped" in other.evaluate("async()=>await fails(()=>store.open())")
    print('PASS migration interrupted by active sender')
    other.close()
    stage='old'
    page.reload();page.evaluate(init)
    assert page.evaluate('async()=> (await store.outbox.toArray())[0].id')==cmd['operation_id']
    page.evaluate("async()=>store.leaders.update((await store.leaders.toArray())[0].device,{until:0})")
    stage='ok'
    other=c.new_page();other.on("pageerror",lambda e:print(e));other.goto(url);other.evaluate(init)
    other.evaluate('start(a,false)')
    assert other.evaluate('stock()')=='95.0000'
    assert other.evaluate('d=>w.readDraft(d)',d)['entries'][0]['type']=='sale.complete'
    print('PASS open tabs, v5 retry, saved sale, draft and balance')
    page.close();page=other
    page.evaluate("""async cmd=>{
    window.cmd=cmd
    window.caps={minimum:'1',app:[11],protocol:[1],schema:[6],commands:[1],device:snap.device,generation:snap.generation,last:'40',continuous:true,trading:true}
    window.post=async(path,body)=>{
    if(path!=='check-work')throw Error('unexpected send')
    if(body.records){
    if(body.records[0].id!==cmd.operation_id||body.records[0].hash.length!==64)throw Error('wrong digest')
    window.digest=body.records[0].hash
    }
    return caps
    }
    await fails(()=>w.negotiate(async()=>({...caps,commands:[2]})))
    await w.negotiate(post)
    caps.generation=crypto.randomUUID()
    await fails(()=>w.negotiate(post))
    await fails(stock)
    await fails(()=>w.claim('other',true))
    caps.results=[{operation_id:cmd.operation_id,state:'REVIEW'}]
    window.stagePages=async()=>{
    for(const group of ['products','customers','bills',null]){
    const req=await w.nextDownload()
    await w.applyDownload(req,{...snap,group,reset:true,complete:!group,generation:caps.generation,lastSequence:caps.last,token:crypto.randomUUID(),view:'x'.repeat(64),branding:{name:'Shop'},rows:group==='products'?[{id:prod,unit:'pack',name:'Item',price:'1.00',quantity:'95.0000'}]:[]})
    }
    }
    await w.negotiate(post,true)
    if(!(await fails(stagePages)).includes(cmd.operation_id))throw Error('missing review')
    await fails(stock)
    if(!(await store.deliveries.get(cmd.operation_id)).uncertain)throw Error('lost reply')
    }""",cmd)
    assert page.evaluate('digest')==hashlib.sha256(json.dumps(cmd,sort_keys=True,separators=(',',':')).encode()).hexdigest()
    print('PASS incompatible command, generation stop, missing receipt, original hash and uncertain record')
    page.evaluate("""async()=>{
    caps.last='41'
    caps.results=[{operation_id:cmd.operation_id,resource_id:cmd.resource_id,state:'ACCEPTED',sequence:'41',change_sequence:'99'}]
    await w.negotiate(post,true)
    await stagePages()
    await fails(stock)
    await w.applyDownload(await w.nextDownload(),{acknowledged:'1'})
    if(await stock()!=='95.0000'||await store.recovery.count())throw Error('balance or hold')
    await w.confirm(await w.saveDraft(entry(1)))
    if((await store.counters.get(snap.device)).last!=='42')throw Error('sequence')
    }""")
    print('PASS full recovery, hold through acknowledgement, next sequence 42')
    page.evaluate('''async()=>{
    const t=await import('/assets/js/shared/offline-trust.js')
    const {grant}=await t.unlock(a,'123456')
    const renew=async()=>({...grant,version:'2',marker:'renewed',profile_key:btoa('A'.repeat(32))})
    await fails(()=>t.setup(a,a,'pass','654321',async()=>({...await renew(),device:crypto.randomUUID()})))
    await t.setup(a,a,'pass','654321',renew)
    await fails(()=>t.unlock(a,'123456'))
    await t.unlock(a,'654321')
    if(await store.grants.count()!==2||await store.outbox.count()!==2)throw Error('credential recovery')
    }''')
    replacement=c.new_page()
    replacement.goto(url.replace('127.0.0.1','localhost'))
    replacement.evaluate(init)
    assert replacement.evaluate('store.profiles.count()')==0
    assert replacement.evaluate('store.outbox.count()')==0
    assert page.evaluate('store.outbox.count()')==2
    print('PASS PIN change, identity mismatch and separate origin with no inherited work')
    browser.close()
